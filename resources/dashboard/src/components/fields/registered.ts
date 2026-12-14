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

/** What a registered record or event, once chosen, may send into a run: a record's fields, or a sentence for an event. */
export type MayGo = { fields: string[]; help: string } | { text: string; help: string }

export const MAY_GO = 'Fields that may go'

/** The read-only group of a record trigger or an event trigger whose chosen name is registered; null otherwise, and for any other type. */
export function mayGo(node: GraphNode, form: Field[], registry: Registry | null): MayGo | null {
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

    return record === undefined ? null : { fields: record.fields, help: "Read from your application's code and not changed here. No other field of the record goes into a run." }
  }

  return (registry.events ?? []).includes(name) ? { text: "What your application's code answers for this event.", help: 'Not changed here.' } : null
}
