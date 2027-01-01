/**
 * The operations that change a graph's shape, each pure: it answers a new graph and never changes the one given. An
 * operation that would change nothing answers the very graph it was given, so a caller can tell by identity.
 */
import type { GraphEdge, GraphNode } from '../types'
import { sameConfig, type Graph } from './edit'
import { rereadNode, type FormOf } from './readers'
import { edgeKeys, nodeIds } from './ids'
import type { Positions } from './shape'

type Config = Record<string, unknown>

/** The engine's own rule for an id (`Graph::fromArray()`): one or more letters, digits, - and _. */
const ID = /^[A-Za-z0-9_-]+$/

export const isId = (id: string): boolean => ID.test(id)

const NOT_AN_ID = 'An id may hold only letters, digits, - and _.'

const has = (graph: Graph, id: string): boolean => graph.nodes.some((node) => node.id === id)

/**
 * The id a new node of this type is given: the type's last word after a dot, any character but a letter, a digit, - or _
 * turned to -, then `-2`, `-3` ... until no node has it. A type with no letter, digit or _ to go by gives `node`.
 */
export function nextId(graph: Graph, type: string): string {
  const word = (type.split('.').pop() ?? '').replace(/[^A-Za-z0-9_-]/g, '-')
  const base = /[A-Za-z0-9_]/.test(word) ? word : 'node'
  const taken = nodeIds(graph.nodes)

  if (!taken.has(base)) {
    return base
  }

  for (let n = 2; ; n++) {
    if (!taken.has(`${base}-${n}`)) {
      return `${base}-${n}`
    }
  }
}

/** A node added here, with no ports until the server has read it. */
export const addedNode = (type: string, id: string, config: Config): GraphNode => ({ id, type, known: true, trigger: null, calls_model: null, ports: [], config })

/**
 * The graph with a node of this type, with no ports and the starting settings given (none unless given), added last.
 * The id is not checked: see `idProblem`.
 */
export function withNode(graph: Graph, type: string, id: string, config: Config = {}): Graph {
  return { nodes: [...graph.nodes, addedNode(type, id, config)], edges: graph.edges }
}

export function withoutNode(graph: Graph, id: string): Graph {
  if (!has(graph, id)) {
    return graph
  }

  return { nodes: graph.nodes.filter((node) => node.id !== id), edges: graph.edges.filter((edge) => edge.from !== id && edge.to !== id) }
}

/** The graph without the nodes, and without every connection from or to any of them; the very graph given when none is in it. */
export function withoutNodes(graph: Graph, ids: readonly string[]): Graph {
  const gone = new Set(ids.filter((id) => has(graph, id)))

  if (gone.size === 0) {
    return graph
  }

  return { nodes: graph.nodes.filter((node) => !gone.has(node.id)), edges: graph.edges.filter((edge) => !gone.has(edge.from) && !gone.has(edge.to)) }
}

/**
 * The graph with the node's id changed, the ends of every connection that named it, and each setting that reads it (the
 * node's own too), and the loop a step names, with how many settings were rewritten. The new id is not checked: see `idProblem`.
 */
export function renamed(graph: Graph, from: string, to: string, formOf: FormOf): { graph: Graph; changed: number } {
  if (!has(graph, from) || from === to) {
    return { graph, changed: 0 }
  }

  const end = (id: string): string => (id === from ? to : id)
  const ids = new Map([[from, to]])
  let changed = 0
  const nodes = graph.nodes.map((node) => {
    const read = rereadNode(node, ids, formOf)
    changed += read.changed

    if (node.id === from) {
      return { ...read.node, id: to }
    }

    return node.loop === from ? { ...read.node, loop: to } : read.node
  })

  return {
    graph: { nodes, edges: graph.edges.map((edge) => (edge.from === from || edge.to === from ? { ...edge, from: end(edge.from), to: end(edge.to) } : edge)) },
    changed,
  }
}

/** What is wrong with `to` as the new id of `from`, in a sentence; null when it is `from` itself or free and valid. */
export function idProblem(graph: Graph, from: string, to: string): string | null {
  if (to === from) {
    return null
  }

  if (!isId(to)) {
    return NOT_AN_ID
  }

  return has(graph, to) ? `Another node is named ${to}.` : null
}

/**
 * The graph in which the one connection leaving `from` by `port` leads to `to`: it is added last when the port led
 * nowhere, else the first connection leaving the port is changed in place and any others leaving it are dropped.
 */
export function connected(graph: Graph, from: string, port: string, to: string): Graph {
  if (!has(graph, from) || !has(graph, to)) {
    return graph
  }

  const leaving = graph.edges.filter((edge) => edge.from === from && edge.port === port)

  if (leaving.length === 0) {
    return { nodes: graph.nodes, edges: [...graph.edges, { from, port, to }] }
  }

  if (leaving.length === 1 && leaving[0]!.to === to) {
    return graph
  }

  const first = leaving[0]!

  return {
    nodes: graph.nodes,
    edges: graph.edges.flatMap((edge): GraphEdge[] => {
      if (edge.from !== from || edge.port !== port) {
        return [edge]
      }

      return edge === first ? [{ from, port, to }] : []
    }),
  }
}

export function disconnected(graph: Graph, from: string, port: string): Graph {
  const kept = graph.edges.filter((edge) => !(edge.from === from && edge.port === port))

  return kept.length === graph.edges.length ? graph : { nodes: graph.nodes, edges: kept }
}

/** The graph with one node's settings replaced; the same graph for a node it lacks and for settings that say the same. */
export function withConfig(graph: Graph, id: string, config: Config): Graph {
  const node = graph.nodes.find((one) => one.id === id)

  if (node === undefined || sameConfig(node.config, config)) {
    return graph
  }

  return { nodes: graph.nodes.map((one) => (one === node ? { ...one, config } : one)), edges: graph.edges }
}

/**
 * The graph with the edges leaving `id` by each `from` leaving by its `to`, all read before any is written, so a swap
 * swaps. A move onto a port that an edge which stays leaves by is dropped, and its edge stays where it is.
 */
export function withPortsMoved(graph: Graph, id: string, moves: readonly { from: string; to: string }[]): Graph {
  const ports = new Set(graph.edges.filter((edge) => edge.from === id).map((edge) => edge.port))
  let standing = moves.filter((move) => ports.has(move.from) && move.from !== move.to)
  let settled = false

  while (!settled) {
    const leaving = new Set(standing.map((move) => move.from))
    const next = standing.filter((move) => !ports.has(move.to) || leaving.has(move.to))

    settled = next.length === standing.length
    standing = next
  }

  if (standing.length === 0) {
    return graph
  }

  const to = new Map(standing.map((move) => [move.from, move.to]))

  return { nodes: graph.nodes, edges: graph.edges.map((edge) => (edge.from === id && to.has(edge.port) ? { ...edge, port: to.get(edge.port)! } : edge)) }
}

/**
 * Whether two graphs are the same to the engine: the same node ids with the same types and settings, and the same
 * connections (a set of from, port and to), in any order. A node's other fields are the server's reading, not the graph.
 */
export function sameGraph(a: Graph, b: Graph): boolean {
  if (a.nodes.length !== b.nodes.length || nodeIds(a.nodes).size !== nodeIds(b.nodes).size) {
    return false
  }

  const covers = (from: Graph, other: Graph): boolean =>
    from.nodes.every((node) => {
      const found = other.nodes.find((one) => one.id === node.id)

      return found !== undefined && found.type === node.type && sameConfig(node.config, found.config)
    })

  if (!covers(a, b) || !covers(b, a)) {
    return false
  }

  const left = edgeKeys(a.edges)
  const right = edgeKeys(b.edges)

  return left.size === right.size && [...left].every((key) => right.has(key))
}

/**
 * What a layout save holds while the graph may be edited: each position under the id its node has in the stored version
 * (`origin`), then the place of each stored node the copy lacks (`gone`). A node the stored version lacks has none, so no
 * request names an id it does not hold. It is also the places after "Discard edits".
 */
export function layoutToSave(positions: Positions, origin: (id: string) => string | null, gone: Positions): Positions {
  const kept = Object.entries(positions).flatMap(([id, at]): [string, { x: number; y: number }][] => {
    const was = origin(id)

    return was === null ? [] : [[was, at]]
  })
  const held = new Set(kept.map(([id]) => id))

  return Object.fromEntries([...kept, ...Object.entries(gone).filter(([id]) => !held.has(id))])
}

/** The graph with the nodes and then the edges given added last, in order. The ids are not checked. */
export function withNodes(graph: Graph, nodes: readonly GraphNode[], edges: readonly GraphEdge[]): Graph {
  return { nodes: [...graph.nodes, ...nodes], edges: [...graph.edges, ...edges] }
}

/** The graph without any connection from or to the node; the very graph given when there is none. */
export function withoutConnections(graph: Graph, id: string): Graph {
  const kept = graph.edges.filter((edge) => edge.from !== id && edge.to !== id)

  return kept.length === graph.edges.length ? graph : { nodes: graph.nodes, edges: kept }
}
