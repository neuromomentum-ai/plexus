import { edgeKey, nodeIds, type GraphEdge } from './shape'
import { RUN_STATUS } from '../runs/names'

/** What a page needs of a step to tell the one at work. */
export type LiveStep = {
  sequence: number
  node_id: string
  port: string | null
  duration_ms: number | null
  /** How long the step at work has run, by the server's clock; absent from an older application's reply. */
  running_ms?: number | null
  /** A going on undid what this step did. */
  undone?: boolean
}

/**
 * The step at work: the last of a run being played, while the server says it runs (an older application, which says
 * no time, by its having no duration yet). Between two steps there is none: the last has ended and the next is not
 * written yet. A run that is not being played has none, though its last step never ended.
 */
export function atWork<S extends LiveStep>(status: string, steps: readonly S[]): S | null {
  const last = steps.at(-1)

  if (status !== RUN_STATUS.running || last === undefined) {
    return null
  }

  const runs = last.running_ms === undefined ? last.duration_ms === null : last.running_ms !== null

  return runs ? last : null
}

/** The connection the run took into the step at work, from the last step before it that no going on undid; none when the graph has no such connection. */
export function into(steps: readonly LiveStep[], edges: readonly GraphEdge[], nodes: readonly { id: string }[], at: LiveStep | null): string | null {
  const index = at === null ? -1 : steps.indexOf(at)
  const before = index > 0 ? steps.slice(0, index).reverse().find((step) => step.undone !== true) : undefined

  if (at === null || before === undefined || before.port === null) {
    return null
  }

  const known = nodeIds(nodes)
  const key = edgeKey({ from: before.node_id, port: before.port, to: at.node_id })

  return known.has(before.node_id) && known.has(at.node_id) && edges.some((edge) => edgeKey(edge) === key) ? key : null
}

/** The nodes of the graph a run visited more than once, with how many times, in the order first visited. */
export function visits(steps: readonly { node_id: string }[], nodes: readonly { id: string }[]): Map<string, number> {
  const known = nodeIds(nodes)
  const counts = new Map<string, number>()

  for (const step of steps) {
    if (known.has(step.node_id)) {
      counts.set(step.node_id, (counts.get(step.node_id) ?? 0) + 1)
    }
  }

  return new Map([...counts].filter(([, count]) => count > 1))
}
