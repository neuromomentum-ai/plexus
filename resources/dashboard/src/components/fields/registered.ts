import { inEventOrder } from '../../graph/shape'
import { sentence, strings } from '../../plain'
import { returnsIn, type ReturnsRead } from '../../returns'
import type { FlowSource, PanelSource } from '../../startFields'
import type { Field, GraphNode, Registry } from '../../types'

/** The sentence that takes the help's place under a choice of a record or an event where none is registered, split at the call it names. */
export function noneRegistered(field: Field, registry: Registry | null): { before: string; code: string } | null {
  if (registry === null || field.kind !== 'choice') {
    return null
  }

  if (field.options === 'records' && (registry.records ?? []).length === 0) {
    return { before: 'No record is registered. Your application registers one in its code with ', code: 'Plexus::record()' }
  }

  return field.options === 'events' && (registry.events ?? []).length === 0
    ? { before: 'No event is registered. Your application registers one in its code with ', code: 'Plexus::event()' }
    : null
}

/** The field that ticks among what a flow returns. */
const returnsField = (form: Field[]): Field | undefined => form.find((field) => field.kind === 'returns')

/** The flow whose returns the form ticks among, by the slug the node stores; null with none chosen, and for a form with no such field. */
export const chosenFlow = (node: GraphNode, form: Field[]): string | null => sentence(node.config[returnsField(form)?.of ?? ''])

/** The flow a flow trigger names, though it be gone, with each ticked path by its type: any value where nothing says it. */
function flowSource(node: GraphNode, form: Field[], read: ReturnsRead | null): FlowSource | null {
  const name = chosenFlow(node, form)

  if (name === null) {
    return null
  }

  const rows = returnsIn(read)?.rows ?? []
  const named = [...new Set(strings(node.config[returnsField(form)!.key]))].map((path) => {
    const { type, list } = rows.find((row) => row.path === path) ?? { type: 'any' as const, list: false }

    return { name: path, type, list }
  })

  return { kind: 'flow', name, named, on: strings(inEventOrder(node.type, node.config.on)), reading: read === null }
}

/**
 * The record or the event a record trigger or an event trigger has chosen, where it is registered: a record's typed
 * fields and the events as ticked, in their order, or the fields the event's registration names. For a flow trigger, the
 * flow it names, `read` being what that flow returns. Null otherwise.
 */
export function startSource(node: GraphNode, form: Field[], registry: Registry | null, read: ReturnsRead | null = null): PanelSource | null {
  if (node.type === 'trigger.flow') {
    return flowSource(node, form, read)
  }

  const source = node.type === 'trigger.record' ? 'records' : node.type === 'trigger.event' ? 'events' : null

  if (source === null) {
    return null
  }

  const field = form.find((one) => one.kind === 'choice' && one.options === source)
  const name = field === undefined ? undefined : node.config[field.key]

  if (registry === null || typeof name !== 'string') {
    return null
  }

  if (source === 'records') {
    const record = (registry.records ?? []).find((one) => one.name === name)

    return record === undefined ? null : { kind: 'record', name, named: record.typed, on: strings(inEventOrder(node.type, node.config.on)) }
  }

  const holds = (registry.event_details ?? []).find((one) => one.name === name)?.holds ?? []

  return (registry.events ?? []).includes(name) ? { kind: 'event', name, named: holds, on: [] } : null
}
