/** The ids of a graph's nodes and the keys of its edges, below `shape.ts`. */
import type { GraphEdge, GraphNode } from '../types'

export const nodeIds = (nodes: readonly Pick<GraphNode, 'id'>[]): Set<string> => new Set(nodes.map((node) => node.id))

/** One key for an edge, shared by the drawing and a run's route. NUL appears in no id or port, so no two edges share a key. */
export function edgeKey(edge: GraphEdge): string {
  return `${edge.from}\u0000${edge.port}\u0000${edge.to}`
}

export const edgeKeys = (edges: readonly GraphEdge[]): Set<string> => new Set(edges.map(edgeKey))
