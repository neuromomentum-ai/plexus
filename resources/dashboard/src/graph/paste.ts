import type { GraphEdge, GraphNode } from '../types'
import type { Clip } from './clipboard'
import { copiesOf } from './duplicate'
import type { Graph } from './edit'
import { nodeRead } from './reads'
import { cardSize, type Positions } from './shape'

export interface Pasted {
  nodes: GraphNode[]
  edges: GraphEdge[]
  /** The id as copied, and the id it has here; the same when it was free. */
  pairs: [string, string][]
  triggers: string[]
  /** A pasted node that still reads a copied id which the paste renamed. */
  stale: { node: string; reads: string; now: string }[]
  /** Each pasted node's place from the top-left corner of the pasted, by its id here. */
  places: Positions
  /** The box of the pasted cards, by `cardSize`. */
  size: { width: number; height: number }
}

/**
 * What a paste of a clip makes in a graph: `copiesOf` over the graph's ids, the clip's nodes and its connections, so a
 * node keeps its id where that is free and is counted on where it is taken, and nothing of the graph is replaced. A
 * trigger is left out with its connections. A pasted node may still read a copied id that was renamed: `stale` says
 * which, once for a node and an id. `places` are the clip's, re-based to the top-left of the nodes that are pasted, and
 * `size` is the box of their cards.
 */
export function pastedInto(graph: Graph, clip: Clip): Pasted {
  const made = copiesOf(new Set(graph.nodes.map((node) => node.id)), clip.nodes.map(({ at: _at, ...node }) => node), clip.edges)
  const renamed = new Map(made.pairs.filter(([was, now]) => was !== now))
  const stale: Pasted['stale'] = []

  for (const node of made.nodes) {
    const seen = new Set<string>()

    for (const path of node.reads ?? []) {
      const read = nodeRead(path)
      const now = read === null ? undefined : renamed.get(read)

      if (read !== null && now !== undefined && !seen.has(read)) {
        seen.add(read)
        stale.push({ node: node.id, reads: read, now })
      }
    }
  }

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
    stale,
    places,
    size: { width: Math.max(0, ...boxes.map(({ place, card }) => place.x + card.width)), height: Math.max(0, ...boxes.map(({ place, card }) => place.y + card.height)) },
  }
}
