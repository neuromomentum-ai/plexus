/** The readings of nodes given new ids, rewritten where a setting holds them: pure, so each is tested alone. */
import type { GraphNode } from '../types'
import { piecesOf, STATES } from '../values/path'
import { holds } from './reads'

type Config = Record<string, unknown>

/** The keys a path reads a node by: its output, and each state the engine keeps under the node's id. */
const SOURCES = new Set(['nodes', ...STATES])

const isObject = (value: unknown): value is Config => typeof value === 'object' && value !== null && !Array.isArray(value)

/** The path with the node it reads under its new id; the path itself where it reads no node of `ids`. */
function moved(path: string, ids: ReadonlyMap<string, string>): string {
  const [source = '', id = '', ...rest] = path.split('.')
  const now = SOURCES.has(source) ? ids.get(id) : undefined

  return now === undefined ? path : [source, now, ...rest].join('.')
}

/** The text with the path of each placeholder that reads a moved node written anew; every other byte as it was. */
function inText(text: string, ids: ReadonlyMap<string, string>): string {
  let written = ''
  let at = 0

  for (const piece of piecesOf(text)) {
    const now = moved(piece.path, ids)

    if (now !== piece.path) {
      // The path is the one run of non-space characters inside the braces: the first found after them.
      const start = piece.from + text.slice(piece.from, piece.to).indexOf(piece.path, 2)

      written += text.slice(at, start) + now
      at = start + piece.path.length
    }
  }

  return at === 0 ? text : written + text.slice(at)
}

/** The value with every string in it read by `inText`; the very value where none changes. */
function walked(value: unknown, ids: ReadonlyMap<string, string>): unknown {
  if (typeof value === 'string') {
    return inText(value, ids)
  }

  if (Array.isArray(value)) {
    const next = value.map((inner) => walked(inner, ids))

    return next.every((inner, at) => inner === value[at]) ? value : next
  }

  if (isObject(value)) {
    const next = Object.entries(value).map(([key, inner]): [string, unknown] => [key, walked(inner, ids)])

    return next.every(([key, inner]) => inner === value[key]) ? value : Object.fromEntries(next)
  }

  return value
}

/** A condition's cases, a list or a map by port, with each case's bare `path` moved. */
function casesMoved(cases: unknown, ids: ReadonlyMap<string, string>): unknown {
  const one = (found: unknown): unknown => {
    if (!isObject(found) || typeof found.path !== 'string') {
      return found
    }

    const path = moved(found.path, ids)

    return path === found.path ? found : { ...found, path }
  }

  if (Array.isArray(cases)) {
    const next = cases.map(one)

    return next.every((found, at) => found === cases[at]) ? cases : next
  }

  if (isObject(cases)) {
    const next = Object.entries(cases).map(([port, found]): [string, unknown] => [port, one(found)])

    return next.every(([port, found]) => found === cases[port]) ? cases : Object.fromEntries(next)
  }

  return cases
}

/** A config with every reading of a node in `ids` rewritten to its new id, and how many of its settings changed. */
export function reread(config: Record<string, unknown>, ids: ReadonlyMap<string, string>): { config: Record<string, unknown>; changed: number } {
  const next = Object.entries(config).map(([key, value]): [string, unknown] => {
    // The engine compares what a case or a trigger's condition compares with as it is: of a case only its path is read.
    if (key === 'cases') {
      return [key, casesMoved(value, ids)]
    }

    if (key === 'when') {
      return [key, value]
    }

    const read = walked(value, ids)

    if (key === 'feedback_for' && typeof read === 'string') {
      const now = ids.get(read)

      return [key, now === undefined ? read : now]
    }

    return [key, read]
  })
  const changed = next.filter(([key, value]) => value !== config[key]).length

  return { config: changed === 0 ? config : Object.fromEntries(next), changed }
}

/**
 * The node with its config reread, and each path it reads, and the state of it, moved where the new config holds the
 * moved path; a reading in the type's code still reads the old id. The very node where nothing changes.
 */
export function rereadNode(node: GraphNode, ids: ReadonlyMap<string, string>): { node: GraphNode; changed: number } {
  const { config, changed } = reread(node.config, ids)

  if (changed === 0) {
    return { node, changed }
  }

  const follows = (path: string): string => {
    const now = moved(path, ids)

    return now !== path && holds(config, now) ? now : path
  }
  const states = node.states === undefined ? {} : { states: Object.fromEntries(Object.entries(node.states).map(([path, state]) => [follows(path), state])) }
  const reads = node.reads === undefined ? {} : { reads: node.reads.map(follows) }

  return { node: { ...node, config, ...reads, ...states }, changed }
}
