import { shortHash } from '../format'
import type { LinePart } from '../lineParts'
import { NOT_SET, sentence } from '../plain'
import type { GraphNode, NodeCall } from '../types'

/** The type of the node that calls another flow. */
export const SUBFLOW = 'subflow'

/** A line of a call, and whether it warns that a later version is active in the called flow. */
export interface CallLine {
  parts: LinePart[]
  warns: boolean
}

/** The sentence under the panel's ports of a node that calls a flow. */
export const PORTS_OF_A_CALL =
  "out: the called run ended done; this node puts out its output and its run. failed: it failed. refused: its flow's fences or the chain's bounds refused it, or its input did not fit."

/** The same sentence, each port's name in the mono face. */
export const PORTS_OF_A_CALL_PARTS: LinePart[] = PORTS_OF_A_CALL.split(/(out|failed|refused)(?=:)/)
  .map((part, at): LinePart => (at % 2 === 1 ? { code: part } : part))
  .filter((part) => part !== '')

/** The node's call, where it is of the flow the node's settings name now; an older one is not said of another flow. */
export function callOf(node: Pick<GraphNode, 'config' | 'call'>): NodeCall | undefined {
  return node.call?.flow?.slug === sentence(node.config.flow) ? node.call : undefined
}

/** A flow by its name, leading to its versions. */
export const flowLink = (flow: { slug: string; name: string }): LinePart => ({ text: flow.name, to: { name: 'versions', params: { slug: flow.slug } } })

/** The line of a sub-flow node: the flow by its slug and the version called, a warning as a part of its own at the end; null for another type. */
export function callLine(node: Pick<GraphNode, 'type' | 'config' | 'call'>): CallLine | null {
  if (node.type !== SUBFLOW) {
    return null
  }

  const slug = sentence(node.config.flow)

  if (slug === null) {
    return { parts: [NOT_SET], warns: false }
  }

  const call = callOf(node)
  const version = call?.version ?? null

  if (call === undefined || version === null) {
    return { parts: [slug], warns: false }
  }

  const said = `${slug}, version ${version.number}`
  const later = call.behind ? call.active : null

  return later === null ? { parts: [said], warns: false } : { parts: [said, ` (${later.number} is active)`], warns: true }
}

/**
 * What the panel says under "The version it calls", or null where no version can be named. `editing`: the call is what a
 * save would take, not what a stored version holds.
 */
export function calledVersionWords(call: NodeCall, editing: boolean): CallLine | null {
  if (call.version === null || call.flow === null) {
    return null
  }

  const { number, hash } = call.version
  const short: LinePart = { code: shortHash(hash) }
  const name = flowLink(call.flow)

  if (editing) {
    return { parts: [`Saved now, this version will call version ${number} `, short, ' of ', name, ', the one active there.'], warns: false }
  }

  if (call.behind && call.active !== null) {
    const later = call.active.number

    return {
      parts: [`Version ${number} `, short, `. Version ${later} of ${call.flow.name} is active now. This version goes on calling version ${number}; a new draft calls version ${later}.`],
      warns: true,
    }
  }

  return {
    parts: [`Version ${number} `, short, ', the version of ', name, ` that was active when this version was made. It goes on calling version ${number}, whatever is activated there later.`],
    warns: false,
  }
}

/** The graph with the call `find` answers for each sub-flow node laid on it; the same graph where it answers none. */
export function withCalls<G extends { nodes: GraphNode[] }>(graph: G, find: (node: GraphNode) => NodeCall | undefined): G {
  let laid = false

  const nodes = graph.nodes.map((node) => {
    const call = node.type === SUBFLOW ? find(node) : undefined

    if (call === undefined) {
      return node
    }

    laid = true

    return { ...node, call }
  })

  return laid ? { ...graph, nodes } : graph
}
