import type { GraphEdge, GraphNode } from '../types'
import { nodeIds } from './shape'
import { clone } from '../plain'
import type { Graph } from './edit'
import { rereadNode, type FormOf } from './readers'

/** A counter: `-N` at the end, N a whole number of 2 or more written without a leading 0. */
const COUNTED = /^(.*)-([2-9]|[1-9][0-9]+)$/

/**
 * The id itself when no node has it, else counted on: an id ending in `-N` counts from N+1 on its stem, any other goes
 * to `id-2`, `id-3` ..., the first not taken.
 */
export function freeId(taken: ReadonlySet<string>, id: string): string {
  if (!taken.has(id)) {
    return id
  }

  const found = COUNTED.exec(id)
  const stem = found === null ? id : found[1]!
  const from = found === null ? 2 : Number(found[2]) + 1

  for (let n = from; ; n++) {
    if (!taken.has(`${stem}-${n}`)) {
      return `${stem}-${n}`
    }
  }
}

/**
 * The copies of nodes, in order, each non-trigger node under `freeId` of every id taken so far, so no two copies clash. Only
 * connections with both ends copied are copied; what the check says of a node where it stands (its problems, its call, its
 * loop) is left out. `pairs` hold each id as given and as copied; `triggers` lists the trigger ids left out. A copy that
 * reads a copied node reads it by the id of its copy.
 */
export function copiesOf(taken: ReadonlySet<string>, nodes: readonly GraphNode[], edges: readonly GraphEdge[], formOf: FormOf): { nodes: GraphNode[]; edges: GraphEdge[]; pairs: [string, string][]; triggers: string[] } {
  const used = new Set(taken)
  const made: GraphNode[] = []
  const pairs: [string, string][] = []
  const triggers: string[] = []
  const copies = new Map<string, string>()

  for (const found of nodes) {
    if (copies.has(found.id)) {
      continue
    }

    if (found.trigger === true) {
      triggers.push(found.id)

      continue
    }

    const copy = freeId(used, found.id)
    const { problems: _problems, call: _call, loop: _loop, ...kept } = found

    used.add(copy)
    copies.set(found.id, copy)
    pairs.push([found.id, copy])
    made.push({ ...kept, id: copy, ports: [...found.ports], config: clone(found.config), ...(found.reads === undefined ? {} : { reads: [...found.reads] }) })
  }

  const reread = made.map((copy) => rereadNode(copy, copies, formOf).node)
  const following = edges.filter((edge) => copies.has(edge.from) && copies.has(edge.to)).map((edge) => ({ from: copies.get(edge.from)!, port: edge.port, to: copies.get(edge.to)! }))

  return { nodes: reread, edges: following, pairs, triggers }
}

/**
 * The copies of a group of nodes of the graph, in the order of `ids`: `copiesOf` over the graph's ids and the nodes of
 * `ids` it has, an id the graph lacks being ignored.
 */
export function duplicatedGroup(graph: Graph, ids: readonly string[], formOf: FormOf): { nodes: GraphNode[]; edges: GraphEdge[]; pairs: [string, string][]; triggers: string[] } {
  const found = ids.flatMap((id) => graph.nodes.filter((node) => node.id === id).slice(0, 1))

  return copiesOf(nodeIds(graph.nodes), found, graph.edges, formOf)
}

/** The copy of one node: the one-id case of `duplicatedGroup`; null for a trigger and for a node the graph lacks. */
export function duplicated(graph: Graph, id: string, formOf: FormOf): { node: GraphNode; edges: GraphEdge[] } | null {
  const made = duplicatedGroup(graph, [id], formOf)

  return made.nodes.length === 0 ? null : { node: made.nodes[0]!, edges: made.edges }
}
