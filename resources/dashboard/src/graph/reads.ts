/** What a node reads from the run, as the API answers it for each node (`reads`): pure, so each is tested alone. */
import type { GraphNode } from '../types'
import { compare } from '../plain'

/** The id of the node a path reads (`nodes.<id>` or `nodes.<id>.<rest>`), as the engine's check reads a path; null for any other. */
export function nodeRead(path: string): string | null {
  return /^nodes\.([^.]+)(\..*)?$/s.exec(path)?.[1] ?? null
}

export interface Reading {
  path: string
  /** The node the path reads; null for a path that reads none (`input.text`). */
  node: string | null
  /** Whether the graph has that node; true for a path that reads none. */
  held: boolean
  /**
   * Whether the path reads a node and no setting of this node holds it: then the type's own code reads it, and no
   * setting changes that. Never said of a path that reads no node (a type's default reads the input).
   */
  coded: boolean
}

/**
 * A template's placeholder, as the engine finds one (Engine\Template): `{{ path }}`, with any space inside the braces.
 * A space is one of the six ASCII ones PCRE's `\s` reads with no /u; a no-break space is part of a path.
 */
export const PLACEHOLDER = /\{\{[ \t\n\v\f\r]*([^{} \t\n\v\f\r]+)[ \t\n\v\f\r]*\}\}/g

/**
 * Whether a string anywhere in the value reads the path: it is the path of one of its placeholders, or the string is the
 * path itself (the path a setting names). A longer path that begins with it, or a mention of it in prose, is not it.
 */
export function holds(value: unknown, path: string): boolean {
  if (typeof value === 'string') {
    return value === path || [...value.matchAll(PLACEHOLDER)].some((found) => found[1] === path)
  }

  return typeof value === 'object' && value !== null && Object.values(value).some((inner) => holds(inner, path))
}

/** A row for each path the node reads, in the order read; `ids` are the ids of the graph's nodes. */
export function readings(node: Pick<GraphNode, 'reads' | 'config'>, ids: ReadonlySet<string>): Reading[] {
  return (node.reads ?? []).map((path) => {
    const read = nodeRead(path)

    return { path, node: read, held: read === null || ids.has(read), coded: read !== null && !holds(node.config, path) }
  })
}

/** The ids of the other nodes that read the node, each once, by id. A type that does not say what it reads is not among them. */
export function readersOf(nodes: readonly Pick<GraphNode, 'id' | 'reads'>[], id: string): string[] {
  return nodes
    .filter((node) => node.id !== id && (node.reads ?? []).some((path) => nodeRead(path) === id))
    .map((node) => node.id)
    .sort(compare)
}
