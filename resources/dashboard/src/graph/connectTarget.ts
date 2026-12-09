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
 * Whether connecting the port of `from` to `to` leaves the graph as it is: the port already leads there. It is the change
 * of `connected()` itself, so a port with several connections, one of them to `to`, does not lead there already (letting
 * go there drops the others), and one with the same connection held twice does. The connect command and the words at the
 * dragged line's end both ask it, so that they never disagree.
 */
export function leadsAlready(graph: Graph, from: string, port: string, to: string): boolean {
  const next = connected(graph, from, port, to)

  return next === graph || sameGraph(graph, next)
}
