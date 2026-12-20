import type { StartSource } from '../../startFields'
import type { Field, GraphNode, Registry } from '../../types'

/** The events of a record trigger in the order a version stores them, so two people who tick alike make one version. */
const RECORD_EVENTS = ['created', 'updated', 'deleted']

/** A record trigger's `on` in that order, a stored name outside the three after them in its place; any other value as it is. */
export function inEventOrder(value: unknown): unknown {
  if (!Array.isArray(value)) {
    return value
  }

  const rank = (name: unknown): number => (typeof name === 'string' && RECORD_EVENTS.includes(name) ? RECORD_EVENTS.indexOf(name) : RECORD_EVENTS.length)

  return [...value].sort((a, b) => rank(a) - rank(b))
}

/** Whether a node's `on` is written in that order: the record trigger's alone, as a host's own type keeps what is ticked. */
export const writesEventsInOrder = (node: GraphNode, field: Field): boolean => node.type === 'trigger.record' && field.key === 'on'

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

/**
 * The record or the event a record trigger or an event trigger has chosen, where it is registered: a record's typed
 * fields and the events as ticked, in their order, or the fields the event's registration names. Null otherwise.
 */
export function startSource(node: GraphNode, form: Field[], registry: Registry | null): StartSource | null {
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
    const on = inEventOrder(node.config.on)

    return record === undefined ? null : { kind: 'record', name, named: record.typed, on: Array.isArray(on) ? on.filter((one): one is string => typeof one === 'string') : [] }
  }

  const holds = (registry.event_details ?? []).find((one) => one.name === name)?.holds ?? []

  return (registry.events ?? []).includes(name) ? { kind: 'event', name, named: holds, on: [] } : null
}
