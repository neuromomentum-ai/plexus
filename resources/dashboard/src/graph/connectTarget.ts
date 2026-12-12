import type { GraphNode } from '../types'
import type { Graph } from './edit'
import { connected, sameGraph } from './shapeEdit'

/** What a card is to a dragged port: a card that takes the connection, a trigger, or the port's own node. */
export type Drop = 'valid' | 'trigger' | 'own'

/** The port's own node comes first, so a trigger's own card is its own; a node of a type not known here is a target like any other. */
export function dropOn(from: string, target: Pick<GraphNode, 'id' | 'trigger'>): Drop {
  if (target.id === from) {
    return 'own'
  }

  return target.trigger === true ? 'trigger' : 'valid'
}

/**
 * Whether connecting the port of `from` to `to` leaves the graph as it is. A port with several connections, one to `to`,
 * does not lead there already (letting go drops the others). The command and the words at the dragged line's end both ask it.
 */
export function leadsAlready(graph: Graph, from: string, port: string, to: string): boolean {
  const next = connected(graph, from, port, to)

  return next === graph || sameGraph(graph, next)
}
