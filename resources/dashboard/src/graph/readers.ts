/** The readings of nodes given new ids, rewritten where a setting holds them: pure, so each is tested alone. */
import type { Field, GraphNode } from '../types'
import { entryForm } from '../values/entry'
import { piecesOf, STATES } from '../values/path'
import { shapedMoved } from '../values/shaped'
import { holds } from './reads'
import { isObject } from '../plain'

type Config = Record<string, unknown>

/** The fields a node's settings are read by, by its type and its config; none for a type the registry does not hold. */
export type FormOf = (type: string, config: Record<string, unknown>) => readonly Field[]

/** The keys a path reads a node by: its output, and each state the engine keeps under the node's id. */
const SOURCES = new Set(['nodes', ...STATES])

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

/** The map with each of its values as `one` gives it; the very map where none changes. */
function mapped(map: Config, one: (value: unknown, key: string) => unknown): Config {
  const next = Object.entries(map).map(([key, value]): [string, unknown] => [key, one(value, key)])

  return next.every(([key, value]) => value === map[key]) ? map : Object.fromEntries(next)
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

  return isObject(value) ? mapped(value, (inner) => walked(inner, ids)) : value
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

  return isObject(cases) ? mapped(cases, one) : cases
}

/** One stored entry with its text or chosen path moved, a group's own entries too; a fixed value as it is. */
function entryMoved(entry: unknown, ids: ReadonlyMap<string, string>): unknown {
  if (typeof entry === 'string') {
    return inText(entry, ids)
  }

  const given = entryForm(entry)

  if (given?.form === 'path' && typeof given.held === 'string') {
    return mapped(entry as Config, (path) => moved(path as string, ids))
  }

  return given?.form === 'fields' ? mapped(entry as Config, (fields) => givenMoved(fields, ids)) : entry
}

/** A sub-flow's `input`, a tool's `arguments` or a group's own entries, each moved; what is no map as it is. */
function givenMoved(entries: unknown, ids: ReadonlyMap<string, string>): unknown {
  return isObject(entries) ? mapped(entries, (entry) => entryMoved(entry, ids)) : entries
}

/** The value of a field of the form with each node it names moved: its own id, its path, or the fields of a group or of each row. */
function carried(value: unknown, field: Field, ids: ReadonlyMap<string, string>): unknown {
  if (field.kind === 'node') {
    return typeof value === 'string' ? (ids.get(value) ?? value) : value
  }

  if (field.kind === 'value') {
    return typeof value === 'string' ? moved(value, ids) : value
  }

  if (field.kind === 'group') {
    return isObject(value) ? byForm(value, field.fields ?? [], ids) : value
  }

  if (field.kind === 'rows' && Array.isArray(value)) {
    const next = value.map((row) => (isObject(row) ? byForm(row, field.fields ?? [], ids) : row))

    return next.every((row, at) => row === value[at]) ? value : next
  }

  return value
}

/** The settings with each one the form names given through `carried`; the very settings where none changes. */
function byForm(config: Config, form: readonly Field[], ids: ReadonlyMap<string, string>): Config {
  return mapped(config, (value, key) => {
    const field = form.find((found) => found.key === key)

    return field === undefined ? value : carried(value, field, ids)
  })
}

/**
 * A config with every reading of a node in `ids` rewritten to its new id, and how many of its settings changed. A setting
 * holds a node by its id alone where the form names it a field of the kind `node`; without a form none is moved so.
 */
export function reread(config: Record<string, unknown>, ids: ReadonlyMap<string, string>, form: readonly Field[] = []): { config: Record<string, unknown>; changed: number } {
  const next = Object.entries(config).map(([key, value]): [string, unknown] => {
    // The engine compares what a case or a trigger's condition compares with as it is: of a case only its path is read.
    if (key === 'cases') {
      return [key, casesMoved(value, ids)]
    }

    if (key === 'when') {
      return [key, value]
    }

    const field = form.find((found) => found.key === key)

    // A fixed value is given to the called run or the tool as it is, and never read for placeholders.
    if (field?.kind === 'given' || field?.kind === 'arguments') {
      return [key, givenMoved(value, ids)]
    }

    if (field?.kind === 'shaped') {
      return [key, shapedMoved(value, (entry) => entryMoved(entry, ids))]
    }

    const read = walked(value, ids)

    return [key, field === undefined ? read : carried(read, field, ids)]
  })
  const changed = next.filter(([key, value]) => value !== config[key]).length

  return { config: changed === 0 ? config : Object.fromEntries(next), changed }
}

/**
 * The node with its config reread, and each path it reads, and the state of it, moved where the new config holds the
 * moved path; a reading in the type's code still reads the old id. The very node where nothing changes.
 */
export function rereadNode(node: GraphNode, ids: ReadonlyMap<string, string>, formOf: FormOf): { node: GraphNode; changed: number } {
  const { config, changed } = reread(node.config, ids, formOf(node.type, node.config))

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
