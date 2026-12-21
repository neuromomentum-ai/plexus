import type { GraphEdge, GraphNode } from '../types'
import type { Clip } from './clipboard'
import { copiesOf } from './duplicate'
import type { Graph } from './edit'
import type { FormOf } from './readers'
import { cardSize, type Positions } from './shape'

export interface Pasted {
  nodes: GraphNode[]
  edges: GraphEdge[]
  /** The id as copied, and the id it has here; the same when it was free. */
  pairs: [string, string][]
  triggers: string[]
  /** Each pasted node's place from the top-left corner of the pasted, by its id here. */
  places: Positions
  /** The box of the pasted cards, by `cardSize`. */
  size: { width: number; height: number }
}

/**
 * What a paste of a clip makes in a graph: `copiesOf` over the graph's ids, so a node keeps its id where free and nothing is
 * replaced. Triggers are left out. A pasted node that reads another pasted one reads it by the id that one is given here.
 * `places` are re-based to the top-left of the pasted nodes, `size` is the box of their cards.
 */
export function pastedInto(graph: Graph, clip: Clip, formOf: FormOf): Pasted {
  const made = copiesOf(new Set(graph.nodes.map((node) => node.id)), clip.nodes.map(({ at: _at, ...node }) => node), clip.edges, formOf)
  const at = new Map(clip.nodes.map((node) => [node.id, node.at]))
  const where = made.pairs.map(([was, now]) => [now, at.get(was)!] as const)
  const left = Math.min(...where.map(([, place]) => place.x))
  const top = Math.min(...where.map(([, place]) => place.y))
  const places: Positions = Object.fromEntries(where.map(([now, place]) => [now, { x: place.x - left, y: place.y - top }]))
  const boxes = made.nodes.map((node) => ({ place: places[node.id]!, card: cardSize(node) }))

  return {
    nodes: made.nodes,
    edges: made.edges,
    pairs: made.pairs,
    triggers: made.triggers,
    places,
    size: { width: Math.max(0, ...boxes.map(({ place, card }) => place.x + card.width)), height: Math.max(0, ...boxes.map(({ place, card }) => place.y + card.height)) },
  }
}
