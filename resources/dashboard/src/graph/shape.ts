import type { GraphEdge, GraphNode } from '../types'
import { BUILT_IN_TYPES, FOR_EACH, TRANSFORM } from './builtIn'
import { compare, NOT_SET, sentence, strings } from '../plain'
import { wordsOf } from '../lineParts'
import { pathWords } from '../values/path'
import { shapedNames } from '../values/shaped'
import { callLine } from './calls'

export type { GraphEdge, GraphNode }
export { NOT_SET }

/** The port a failed step is left by, and the value of `on_failure` that says so. */
export const FAILURE_PORT = 'error'

/** The port a loop leads each item to its steps by. */
export const EACH_PORT = 'each'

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
/** The line under the header: the model a node calls, or that its type is not registered here. */
export const CARD_LINE = 24
export const CARD_PORT_ROW = 24
/** Border, header and the ports' padding: 56. */
export const CARD_BASE = 2 * CARD_BORDER + CARD_HEADER + 2 * CARD_PORTS_PADDING

export function modelOf(node: Pick<GraphNode, 'calls_model' | 'config'>): string | null {
  const model = node.config.model

  return node.calls_model === true && typeof model === 'string' ? model : null
}

/** The names a trigger's `on` may hold, by the trigger's type, in the order a version stores them. */
const ON_ORDER: Record<string, readonly string[]> = {
  'trigger.record': ['created', 'updated', 'deleted'],
  'trigger.flow': ['done', 'failed', 'refused'],
}

/**
 * The `on` of a node of the type in that order, so two people who tick alike make one version, a name outside it after
 * them in its place; a value that is no list, and that of a type with no order, as it is.
 */
export function inEventOrder(type: string, value: unknown): unknown {
  const order = ON_ORDER[type]

  if (order === undefined || !Array.isArray(value)) {
    return value
  }

  const rank = (name: unknown): number => (typeof name === 'string' && order.includes(name) ? order.indexOf(name) : order.length)

  return [...value].sort((a, b) => rank(a) - rank(b))
}

/** What a trigger that listens names as its source. */
export type SourceKind = 'record' | 'event' | 'flow' | 'mail'

/** Each trigger that listens, by its type: its kind, and the key under which its config and its input name the source. */
export const SOURCES: Record<string, { kind: SourceKind; key: string }> = {
  'trigger.record': { kind: 'record', key: 'record' },
  'trigger.event': { kind: 'event', key: 'event' },
  'trigger.flow': { kind: 'flow', key: 'flow' },
  'trigger.mail': { kind: 'mail', key: 'mailbox' },
}

/** The key of a kind's source. */
export const sourceKey = (kind: SourceKind): string => SOURCES[`trigger.${kind}`]!.key

/**
 * What a trigger that listens names: its source, null where none is named, and a record's events as stored or the
 * endings of a flow's run in their order, none without a source. Null for any other type.
 */
export function listensTo(type: string, config: GraphNode['config']): { source: string | null; events: string[] } | null {
  const key = SOURCES[type]?.key

  if (key === undefined) {
    return null
  }

  const source = sentence(config[key])
  const on = type === 'trigger.flow' ? inEventOrder(type, config.on) : config.on

  return { source, events: source === null || ON_ORDER[type] === undefined ? [] : strings(on) }
}

function triggerLine(type: string, config: GraphNode['config']): string | null {
  const heard = listensTo(type, config)

  if (heard === null) {
    return null
  }

  return heard.events.length === 0 ? (heard.source ?? NOT_SET) : `${heard.source}: ${heard.events.join(', ')}`
}

/** The names of a Transform's values as its card says them; null for another type, or one with no named value. */
function valuesLine(node: Pick<GraphNode, 'type' | 'config'>): string | null {
  return node.type === TRANSFORM ? sentence(shapedNames(node.config.values).join(', ')) : null
}

/** The list a loop repeats its steps for, in words; null for another type, or where none is chosen. */
function loopLine(node: Pick<GraphNode, 'type' | 'config'>): string | null {
  const list = node.type === FOR_EACH ? sentence(node.config.list) : null

  return list === null ? null : pathWords(list)
}

/** What the line under a card's header says, if it has one. A node that calls a flow always has one. */
export function cardLine(node: Pick<GraphNode, 'type' | 'known' | 'calls_model' | 'config' | 'call'>): string | null {
  if (!node.known) {
    return 'not registered here'
  }

  const called = callLine(node)

  if (called !== null) {
    return wordsOf(called.parts)
  }

  return modelOf(node) ?? valuesLine(node) ?? loopLine(node) ?? triggerLine(node.type, node.config)
}

export function cardSize(node: Pick<GraphNode, 'type' | 'known' | 'ports' | 'calls_model' | 'config' | 'call'>): { width: number; height: number } {
  return {
    width: CARD_WIDTH,
    height: CARD_BASE + (cardLine(node) === null ? 0 : CARD_LINE) + Math.max(1, node.ports.length) * CARD_PORT_ROW,
  }
}

export const nodeIds = (nodes: readonly Pick<GraphNode, 'id'>[]): Set<string> => new Set(nodes.map((node) => node.id))

/** One key for an edge, shared by the drawing and a run's route. NUL appears in no id or port, so no two edges share a key. */
export function edgeKey(edge: GraphEdge): string {
  return `${edge.from}\u0000${edge.port}\u0000${edge.to}`
}

export const edgeKeys = (edges: readonly GraphEdge[]): Set<string> => new Set(edges.map(edgeKey))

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
