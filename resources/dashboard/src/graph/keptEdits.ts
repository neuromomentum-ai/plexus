import { nodePath, type Unsent } from '../components/fields/unsent'
import { drawsModelBlock, MODEL_BLOCK, modelBoxes, numberFault, numberFrom, takesTemperature, withValueAt } from '../components/fields/values'
import { clone, has, sentence } from '../plain'
import { fieldsOf } from '../registry'
import type { GraphEdge, Registry } from '../types'
import type { CanvasEdits } from './canvasEdits'
import { graphToSend, type Graph } from './edit'
import type { Positions } from './shape'
import { addedNode } from './shapeEdit'

/** Raised when `KeptVersion` changes, so a draft of the shape before is shown and not opened. */
export const VERSION_SHAPE = 1

/** The edits of a version as the browser keeps them: what the person changed, and nothing the server says of it. */
export interface KeptVersion {
  graph: { nodes: { id: string; type: string; config: Record<string, unknown> }[]; edges: GraphEdge[] }
  /** For each node of the edited graph, the id it had in the stored one, or null for one added. */
  origins: [string, string | null][]
  /** The places of the nodes the stored version does not hold. */
  places: Positions
  /** The places of the stored nodes taken out, by their stored ids. */
  gone: Positions
  note: string
  unsent: [string, string][]
}

/** What there is to keep; null with no edit and no text a box cannot send. */
export function keptOf(edits: Pick<CanvasEdits, 'graph' | 'isEdited' | 'origin' | 'positions' | 'gone'>, note: string, unsent: Unsent): KeptVersion | null {
  const graph = edits.graph.value

  if (graph === null || (!edits.isEdited.value && unsent.size === 0)) {
    return null
  }

  const { nodes, edges } = graphToSend(graph, {})
  const places = edits.positions.value

  return {
    graph: { nodes, edges },
    origins: nodes.map(({ id }) => [id, edits.origin(id)]),
    places: Object.fromEntries(nodes.filter(({ id }) => edits.origin(id) === null && has(places, id)).map(({ id }) => [id, places[id]!])),
    gone: edits.gone.value,
    note,
    unsent: [...unsent],
  }
}

/** The kept edits with each number that the box of its model's setting takes by now in the settings, as the box sends it. */
export function withTaken(kept: KeptVersion, registry: Registry | null): KeptVersion {
  const unsent = new Map(kept.unsent)

  const nodes = kept.graph.nodes.map((node) => {
    const form = fieldsOf(registry, node.type)

    if (!drawsModelBlock(form)) {
      return node
    }

    const { temperature, settings } = modelBoxes(nodePath(node.id, MODEL_BLOCK), sentence(node.config.model), node.config, registry, takesTemperature(node.type, form))
    const boxes = [...(temperature === null || temperature.off ? [] : [temperature]), ...settings.filter(({ setting }) => setting.kind === 'number')]

    return boxes.reduce((now, { id, path, min, max }) => {
      const read = numberFrom(unsent.get(id) ?? '', false)

      if (!read.ok || read.value === undefined || numberFault(read, min, max) !== null) {
        return now
      }

      unsent.delete(id)

      return { ...now, config: withValueAt(now.config, path, read.value, null) }
    }, node)
  })

  return { ...kept, graph: { ...kept.graph, nodes }, unsent: [...unsent] }
}

/**
 * The kept graph over the stored one of now: what the server says of a node is the stored node's, and a node whose origin
 * the stored graph lacks is an added one.
 */
export function resumed(kept: KeptVersion, stored: Graph): { graph: Graph; origins: Map<string, string | null> } {
  const was = new Map(kept.origins)
  const origins = new Map<string, string | null>()

  const nodes = kept.graph.nodes.map(({ id, type, config }) => {
    const node = stored.nodes.find((one) => one.id === was.get(id))

    origins.set(id, node?.id ?? null)

    return node === undefined ? addedNode(type, id, clone(config)) : { ...node, id, config: clone(config) }
  })

  return { graph: { nodes, edges: clone(kept.graph.edges) }, origins }
}
