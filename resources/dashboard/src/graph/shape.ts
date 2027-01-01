import type { GraphEdge, GraphNode } from '../types'
import { BUILT_IN_TYPES, EACH_PORT, FAILURE_PORT } from './builtIn'
import { edgeKey, edgeKeys, nodeIds } from './ids'
import { compare, NOT_SET } from '../plain'
import { cardRows, type CardStep } from './said'

export type { GraphEdge, GraphNode }
export { EACH_PORT, FAILURE_PORT, NOT_SET }
export { edgeKey, edgeKeys, nodeIds }

/** Top-left corners, as Vue Flow and the API hold them. */
export type Positions = Record<string, { x: number; y: number }>

/**
 * A card's measures, in pixels. `NodeCard` draws each part at exactly these heights, and `place()` lays cards out
 * by their sum, so the two can never disagree.
 */
export const CARD_WIDTH = 240
export const CARD_BORDER = 1
/** The header with the node's id and type, its bottom border included. */
export const CARD_HEADER = 38
/** Above and below the port rows. */
export const CARD_PORTS_PADDING = 8
/** One line under the header, of the three a card may have. */
export const CARD_LINE = 24
export const CARD_PORT_ROW = 24
/** Border, header and the ports' padding: 56. */
export const CARD_BASE = 2 * CARD_BORDER + CARD_HEADER + 2 * CARD_PORTS_PADDING

/** A card's size: 56 px, 24 px for each of its lines, 24 px for each port, at least one. */
export function cardSize(node: CardStep & Pick<GraphNode, 'ports'>): { width: number; height: number } {
  return { width: CARD_WIDTH, height: CARD_BASE + cardRows(node) * CARD_LINE + Math.max(1, node.ports.length) * CARD_PORT_ROW }
}

/** How far under a card's top the middle of its port's row stands. */
export function portRowY(node: CardStep & Pick<GraphNode, 'ports'>, row: number): number {
  return CARD_BASE - CARD_PORTS_PADDING + cardRows(node) * CARD_LINE + row * CARD_PORT_ROW + CARD_PORT_ROW / 2 - CARD_BORDER
}

/** The size of a card added with these settings, as it stands with one port until the check answers. */
export function addedCardSize(type: string, config: GraphNode['config']): { width: number; height: number } {
  // No call yet: the check has not answered for a step that is not there, and a sub-flow's line counts without it.
  return cardSize({ type, known: true, calls_model: false, config, call: undefined, ports: [] })
}

/**
 * The graph as it can be drawn: an edge whose end is not a node is left out (and one that repeats another), and an
 * edge leaving by a port its node does not list adds that port to the drawn node, after the listed ones.
 */
export function drawable(graph: { nodes: GraphNode[]; edges: GraphEdge[] }): { nodes: GraphNode[]; edges: GraphEdge[] } {
  const ids = nodeIds(graph.nodes)
  const seen = new Set<string>()
  const edges: GraphEdge[] = []
  const added = new Map<string, Set<string>>()

  for (const edge of graph.edges) {
    const key = edgeKey(edge)

    if (!ids.has(edge.from) || !ids.has(edge.to) || seen.has(key)) {
      continue
    }

    seen.add(key)
    edges.push(edge)

    const ports = added.get(edge.from) ?? new Set<string>()
    ports.add(edge.port)
    added.set(edge.from, ports)
  }

  const nodes = graph.nodes.map((node) => {
    const extra = [...(added.get(node.id) ?? [])].filter((port) => !node.ports.includes(port)).sort(compare)

    return extra.length === 0 ? node : { ...node, ports: [...node.ports, ...extra] }
  })

  return { nodes, edges }
}

/**
 * The id of the handle on a card's port row `index`. Vue Flow writes a handle's id into its class, so it is never
 * stored text: a port's name may hold a space and name a class of its own.
 */
export function handleId(index: number): string {
  return `p${index}`
}

/** The handle an edge leaves `node` by, `node` as `drawable()` gives it; null when the node has no such port. */
export function handleOf(node: Pick<GraphNode, 'ports'>, port: string): string | null {
  const index = node.ports.indexOf(port)

  return index < 0 ? null : handleId(index)
}

/**
 * The port of the row a source handle's id names, as `NodeCard` numbers the rows of `node` (the node as `drawable()` gives
 * it); null for an id the card never gives, for a row the node does not have, and for no id. It asks `handleId()`, so the
 * card and this cannot drift.
 */
export function portOf(node: Pick<GraphNode, 'ports'>, id: string | null | undefined): string | null {
  if (typeof id !== 'string') {
    return null
  }

  const index = node.ports.findIndex((_, i) => handleId(i) === id)

  return index < 0 ? null : (node.ports[index] ?? null)
}

const WORDS = new Map(BUILT_IN_TYPES.map((row) => [row.type, row.words]))

export function typeWords(type: string): string {
  return WORDS.get(type) ?? type
}
