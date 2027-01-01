import { sentence, strings } from '../plain'
import type { GraphNode } from '../types'

/** The names a trigger's `on` may hold, by the trigger's type, in the order a version stores them. */
const ON_ORDER: Record<string, readonly string[]> = {
  'trigger.record': ['created', 'updated', 'deleted'],
  'trigger.flow': ['done', 'failed', 'refused'],
}

/**
 * The `on` of a node of the type in that order, so two people who tick alike make one version, a name outside it after
 * them in its place; a value that is no list, and that of a type with no order, as it is.
 */
export function inEventOrder(type: string, value: unknown): unknown {
  const order = ON_ORDER[type]

  if (order === undefined || !Array.isArray(value)) {
    return value
  }

  const rank = (name: unknown): number => (typeof name === 'string' && order.includes(name) ? order.indexOf(name) : order.length)

  return [...value].sort((a, b) => rank(a) - rank(b))
}

/** What a trigger that listens names as its source. */
export type SourceKind = 'record' | 'event' | 'flow' | 'mail'

/** Each trigger that listens, by its type: its kind, and the key under which its config and its input name the source. */
export const SOURCES: Record<string, { kind: SourceKind; key: string }> = {
  'trigger.record': { kind: 'record', key: 'record' },
  'trigger.event': { kind: 'event', key: 'event' },
  'trigger.flow': { kind: 'flow', key: 'flow' },
  'trigger.mail': { kind: 'mail', key: 'mailbox' },
}

/** The key of a kind's source. */
export const sourceKey = (kind: SourceKind): string => SOURCES[`trigger.${kind}`]!.key

/**
 * What a trigger that listens names: its source, null where none is named, and a record's events as stored or the
 * endings of a flow's run in their order, none without a source. Null for any other type.
 */
export function listensTo(type: string, config: GraphNode['config']): { source: string | null; events: string[] } | null {
  const key = SOURCES[type]?.key

  if (key === undefined) {
    return null
  }

  const source = sentence(config[key])
  const on = type === 'trigger.flow' ? inEventOrder(type, config.on) : config.on

  return { source, events: source === null || ON_ORDER[type] === undefined ? [] : strings(on) }
}
