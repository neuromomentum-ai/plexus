/** The sequence of the first step that visited a node (the lowest), or null when no step did. */
export function firstStepOf(steps: readonly { sequence: number; node_id: string }[], nodeId: string): number | null {
  let first: number | null = null

  for (const step of steps) {
    if (step.node_id === nodeId && (first === null || step.sequence < first)) {
      first = step.sequence
    }
  }

  return first
}

/** How much of the graph a run visited; a step naming a node the graph lacks is not counted. */
export function visitedSentence(steps: readonly { node_id: string }[], nodes: readonly { id: string }[]): string {
  const known = new Set(nodes.map((node) => node.id))
  const seen = new Set(steps.map((step) => step.node_id).filter((id) => known.has(id)))

  return `${seen.size} of ${known.size} ${known.size === 1 ? 'node was' : 'nodes were'} visited.`
}

/** The label of a version's disclosure button: the action it will do. */
export function graphButton(open: boolean): string {
  return open ? 'Hide its graph' : 'Show its graph'
}

/** The graph a page holds is the graph of one version; for any other version there is none yet. */
export function graphFor<G>(held: { versionId: number; graph: G | null } | null, versionId: number): G | null {
  return held !== null && held.versionId === versionId ? held.graph : null
}
