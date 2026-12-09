import { edgeKey, type GraphEdge } from './shape'

/**
 * What a run took on its graph: the nodes its steps visited and the edges between consecutive steps (a step's node
 * and port to the next step's node) that the graph has. A step naming a node the graph does not have lights nothing.
 */
export function route(
  steps: readonly { node_id: string; port: string | null }[],
  edges: readonly GraphEdge[],
  nodes: readonly { id: string }[],
): { nodes: Set<string>; edges: Set<string> } {
  const known = new Set(nodes.map((node) => node.id))
  const keys = new Set(edges.map(edgeKey))
  const lit = { nodes: new Set<string>(), edges: new Set<string>() }

  steps.forEach((step, i) => {
    if (!known.has(step.node_id)) {
      return
    }

    lit.nodes.add(step.node_id)

    const next = steps[i + 1]

    if (step.port === null || next === undefined || !known.has(next.node_id)) {
      return
    }

    const key = edgeKey({ from: step.node_id, port: step.port, to: next.node_id })

    if (keys.has(key)) {
      lit.edges.add(key)
    }
  })

  return lit
}
