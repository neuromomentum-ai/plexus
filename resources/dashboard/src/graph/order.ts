import type { GraphEdge, GraphNode } from '../types'
import { drawable } from './shape'
import { compare } from '../plain'

/**
 * The nodes along the route: triggers first (by id), then breadth first by connections in port order, each node once, cycles
 * included. Nodes no trigger reaches come last, by id. Never throws; returns every node it was given.
 */
export function alongRoute(graph: { nodes: GraphNode[]; edges: GraphEdge[] }): GraphNode[] {
  const drawn = drawable(graph)
  const first = new Map<string, number>()

  drawn.nodes.forEach((node, index) => {
    if (!first.has(node.id)) {
      first.set(node.id, index)
    }
  })

  const seen = new Set<string>()
  const queue = drawn.nodes
    .filter((node, index) => node.trigger === true && first.get(node.id) === index)
    .map((node) => node.id)
    .sort(compare)
  queue.forEach((id) => seen.add(id))

  const order: number[] = []

  for (let at = 0; at < queue.length; at++) {
    const index = first.get(queue[at]!)!
    order.push(index)

    for (const port of drawn.nodes[index]!.ports) {
      const targets = drawn.edges
        .filter((edge) => edge.from === queue[at] && edge.port === port)
        .map((edge) => edge.to)
        .sort(compare)

      for (const to of targets) {
        if (!seen.has(to)) {
          seen.add(to)
          queue.push(to)
        }
      }
    }
  }

  const placed = new Set(order)
  const rest = graph.nodes.map((_, index) => index).filter((index) => !placed.has(index))
  rest.sort((a, b) => compare(graph.nodes[a]!.id, graph.nodes[b]!.id) || a - b)

  return [...order, ...rest].map((index) => graph.nodes[index]!)
}

export const idsAlongRoute = (graph: { nodes: GraphNode[]; edges: GraphEdge[] }): string[] => alongRoute(graph).map((node) => node.id)
