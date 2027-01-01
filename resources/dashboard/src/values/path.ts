/** A path a template reads, found in a text and put in words: pure, so each is tested alone. */
import { nodeRead, PLACEHOLDER } from '../graph/reads'
import type { Given } from '../types'

/** A placeholder of a text: where it stands, its braces included, and the path it reads. */
export interface Piece {
  from: number
  to: number
  path: string
}

/** The keys under which a node keeps state of its own, each followed by the node's id. */
export const STATES = ['visits', 'feedback', 'asked', 'loaded', 'noes', 'waits']

/** Each placeholder of the text, in order, as Engine\Template finds them; one broken across lines among them. */
export function piecesOf(text: string): Piece[] {
  return [...text.matchAll(PLACEHOLDER)].map((found) => ({
    from: found.index,
    to: found.index + found[0].length,
    path: found[1]!,
  }))
}

/** Whether the editor draws the piece as one thing: one that holds a line break stays words. */
export function drawable(piece: Piece, text: string): boolean {
  return !/[\r\n]/.test(text.slice(piece.from, piece.to))
}

export function placeholder(path: string): string {
  return `{{ ${path} }}`
}

/**
 * What a path reads: the run's input, the step before, a node, a node's own state, or none of these. The id is the
 * node's; the key is the rest of the path after its source, or the whole path where the source is none of these.
 */
export function sourceOf(path: string): { kind: 'input' | 'last' | 'node' | 'state' | 'other'; id: string | null; key: string } {
  const [first = '', id = '', ...rest] = path.split('.')

  if (first === 'input' || first === 'last') {
    return { kind: first, id: null, key: path.slice(first.length + 1) }
  }

  const node = nodeRead(path)
  if (node !== null) {
    return { kind: 'node', id: node, key: path.slice(`nodes.${node}.`.length) }
  }

  if (STATES.includes(first) && id !== '') {
    return { kind: 'state', id, key: rest.join('.') }
  }

  return { kind: 'other', id: null, key: path }
}

/** The path as a person reads it: `input` stays `input`, `last` is the step before, `nodes.{id}` is the id. */
export function pathWords(path: string): string {
  const source = sourceOf(path)
  const head = { input: 'input', last: 'the step before', node: source.id, state: null, other: null }[source.kind]

  if (head === null) {
    return path.split('.').join(' › ')
  }

  return [head, ...(source.key === '' ? [] : source.key.split('.'))].join(' › ')
}

/** What a source gives with every row past a list left out, as a list's items are not offered. */
export function unlisted(given: readonly Given[]): Given[] {
  const lists = given.filter((row) => row.list === true).map((row) => `${row.path}.`)

  return given.filter((row) => !lists.some((list) => row.path.startsWith(list)))
}

/** The start of the server's sentence of a value that cannot be read there, with its path. */
const READS = /^reads (\S+), (?=(?:and|which) )/

/** The path of a value that cannot be read there, of the server's sentence of it; null for another sentence. */
export const goneIn = (sentence: string): string | null => READS.exec(sentence)?.[1] ?? null

/** The server's sentence of such a value, `reads {path}, and …` or `…, which …`, with the path in words; others as they are. */
export function inWords(sentence: string): string {
  return sentence.replace(READS, (_whole, path: string) => `reads ${pathWords(path)}, `)
}

/**
 * The sentences of the problems that name one of the `paths`, each said of the field `name` with the path in words;
 * with no name, for a sentence that stands right under the field's label, each begins with "Reads".
 */
export function goneLines(name: string | null, paths: Iterable<string>, problems: readonly string[]): string[] {
  const read = new Set(paths)

  return problems
    .filter((problem) => {
      const path = goneIn(problem)

      return path !== null && read.has(path)
    })
    .map((problem) => (name === null ? inWords(problem).replace(/^r/, 'R') : `${name} ${inWords(problem)}`))
}
