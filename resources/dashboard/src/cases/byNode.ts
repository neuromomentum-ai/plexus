import { isObject, jsonOf } from '../plain'

/** A part of a case that gives each of some nodes a list in order: its form, what the form writes back, and its read. */

/** An entry of a node's list as one kind of part draws it and writes it. */
export interface RowKind<Row> {
  /** The row of an entry; null when a row cannot show the whole of it. */
  read: (entry: unknown) => Row | null
  write: (row: Row) => unknown
}

export interface ByNodeForm<Node extends { id: string }, Row> {
  /** The nodes the form draws, each with its rows in order. */
  nodes: (Node & { rows: Row[] })[]
  /** The case's whole part as read, of any shape; undefined when the case has none. */
  kept?: unknown
}

/** What a select offers: each value with its words. */
type Options = readonly (readonly [value: string, words: string])[]

/** A row by its place and what its select says; a value the select does not offer as it is. */
export const rowLegend = (options: Options, n: number, value: string): string => `${n}. ${options.find(([one]) => one === value)?.[1] ?? value}`

/** The rows of a node's list: none when any entry of it is in a shape a row cannot show whole. */
function rowsOf<Row>(kind: RowKind<Row>, entries: unknown): Row[] {
  const rows = Array.isArray(entries) ? entries.map((entry) => kind.read(entry)) : []

  return rows.every((row): row is Row => row !== null) ? rows : []
}

/** The form of a case's part for the nodes it is asked at. */
export function byNodeForm<Node extends { id: string }, Row>(kind: RowKind<Row>, read: unknown, nodes: readonly Node[]): ByNodeForm<Node, Row> {
  const lists = new Map(isObject(read) ? Object.entries(read) : [])

  return { nodes: nodes.map((node) => ({ ...node, rows: rowsOf(kind, lists.get(node.id)) })), kept: read }
}

/**
 * The part a save sends: as read but for the nodes whose rows were changed, each in its place, and those given rows for
 * the first time after them. Undefined when no row is left, so that the case is stored without the key.
 */
export function writeByNode<Row>(kind: RowKind<Row>, form: ByNodeForm<{ id: string }, Row>): unknown {
  const read = isObject(form.kept) ? Object.entries(form.kept) : []
  const drawn = new Map(form.nodes.map((node) => [node.id, node.rows]))
  const written = read.flatMap(([id, entries]): [string, unknown][] => {
    const rows = drawn.get(id) ?? []

    if (rows.length > 0) {
      return [[id, rows.map((row) => kind.write(row))]]
    }

    // Its rows were all removed in the form.
    if (drawn.has(id) && rowsOf(kind, entries).length > 0) {
      return []
    }

    return [[id, entries]]
  })
  const added = form.nodes.filter((node) => node.rows.length > 0 && !read.some(([id]) => id === node.id)).map((node): [string, unknown] => [node.id, node.rows.map((row) => kind.write(row))])
  const entries = [...written, ...added]

  if (entries.length > 0) {
    return Object.fromEntries(entries)
  }

  return read.length > 0 ? undefined : form.kept
}

/** The part node by node as the case holds it; `other` is what no row can show, as JSON. One line without a node when it is no object. */
export function readByNode<Row>(kind: RowKind<Row>, read: unknown): { node: string; rows: Row[]; other: string }[] {
  if (read === undefined) {
    return []
  }

  return isObject(read)
    ? Object.entries(read).map(([node, entries]) => {
        const rows = rowsOf(kind, entries)

        return { node, rows, other: rows.length > 0 ? '' : jsonOf(entries) }
      })
    : [{ node: '', rows: [], other: jsonOf(read) }]
}
