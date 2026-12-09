import type { GraphEdge, GraphNode } from '../types'

export type { GraphEdge, GraphNode }

/** Top-left corners, as Vue Flow and the API hold them. */
export type Positions = Record<string, { x: number; y: number }>

/**
 * A card's measures, in pixels. `NodeCard` draws each part at exactly these heights, and `place()` lays cards out
 * by their sum, so the two can never disagree.
 */
export const CARD_WIDTH = 240
/** The card's border, on each side. */
export const CARD_BORDER = 1
/** The header with the node's id and type, its bottom border included. */
export const CARD_HEADER = 38
/** Above and below the port rows. */
export const CARD_PORTS_PADDING = 8
/** The line under the header: the model a node calls, or that its type is not registered here. */
export const CARD_LINE = 24
export const CARD_PORT_ROW = 24
/** Border, header and the ports' padding: 56. */
export const CARD_BASE = 2 * CARD_BORDER + CARD_HEADER + 2 * CARD_PORTS_PADDING

/** The model a node calls, when it calls one and its config names it as a string. */
export function modelOf(node: Pick<GraphNode, 'calls_model' | 'config'>): string | null {
  const model = node.config.model

  return node.calls_model === true && typeof model === 'string' ? model : null
}

/** What the line under a card's header says, if it has one. */
export function cardLine(node: Pick<GraphNode, 'known' | 'calls_model' | 'config'>): string | null {
  return node.known ? modelOf(node) : 'not registered here'
}

export function cardSize(node: Pick<GraphNode, 'known' | 'ports' | 'calls_model' | 'config'>): { width: number; height: number } {
  return {
    width: CARD_WIDTH,
    height: CARD_BASE + (cardLine(node) === null ? 0 : CARD_LINE) + Math.max(1, node.ports.length) * CARD_PORT_ROW,
  }
}

/** One key for an edge, shared by the drawing and a run's route. NUL appears in no id or port, so no two edges share a key. */
export function edgeKey(edge: GraphEdge): string {
  return `${edge.from}\u0000${edge.port}\u0000${edge.to}`
}

/**
 * The graph as it can be drawn: an edge whose end is not a node is left out (and one that repeats another), and an
 * edge leaving by a port its node does not list adds that port to the drawn node, after the listed ones.
 */
export function drawable(graph: { nodes: GraphNode[]; edges: GraphEdge[] }): { nodes: GraphNode[]; edges: GraphEdge[] } {
  const ids = new Set(graph.nodes.map((node) => node.id))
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

const WORDS = new Map([
  ['trigger.chat', 'Chat trigger'],
  ['trigger.manual', 'Manual trigger'],
  ['trigger.schedule', 'Schedule trigger'],
  ['trigger.webhook', 'Webhook trigger'],
  ['agent', 'Agent'],
  ['classify', 'Classify'],
  ['condition', 'Condition'],
  ['guard', 'Guard'],
  ['judge', 'Judge'],
  ['tool', 'Tool'],
  ['output', 'Output'],
])

/** A built-in type in words; any other as stored. */
export function typeWords(type: string): string {
  return WORDS.get(type) ?? type
}

/** By code unit, never by locale, so the order is the same in every browser. */
export function compare(a: string, b: string): number {
  return a < b ? -1 : a > b ? 1 : 0
}
