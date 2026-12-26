import type { FlowListener, KeptFiring } from '../types'
import { MAIL_FIELDS } from '../components/fields/testing'

const STAMP = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90'

const recordFiring = (id: number, at: string, event: string, subject: string, changed: string[], fields: Record<string, unknown>): KeptFiring => ({ id, at, event, subject, changed, fields, cut: false })

/** A record trigger that only watches, as board V1 shows it. */
export function listenerOf(over: Partial<FlowListener> = {}): FlowListener {
  return {
    kind: 'record',
    source: 'orders',
    events: ['created', 'updated'],
    fields: ['id', 'status', 'total'],
    mode: 'trial',
    given: null,
    note: null,
    fixed: false,
    watched: 4012,
    watched_since: '2026-12-09T14:20:00+00:00',
    firings: [
      recordFiring(9120, '2026-12-13T10:42:31+00:00', 'updated', '4713', ['total'], { id: 4713, status: 'new', total: 58 }),
      recordFiring(9119, '2026-12-13T10:42:19+00:00', 'created', '4713', [], { id: 4713, status: 'new', total: 0 }),
      recordFiring(9118, '2026-12-13T10:42:07+00:00', 'updated', '4711', ['status'], { id: 4711, status: 'paid', total: 129.5 }),
      recordFiring(9117, '2026-12-13T10:41:55+00:00', 'created', '4712', [], { id: 4712, status: 'new', total: 42 }),
      recordFiring(9116, '2026-12-13T10:40:12+00:00', 'updated', '4698', ['status', 'total'], { id: 4698, status: 'refunded', total: 0 }),
    ],
    more: true,
    kept: 100,
    stamp: STAMP,
    ...over,
  }
}

/** A trigger at the end of a flow's run that only watches: its firings name how the run ended and the run. */
export function flowListenerOf(over: Partial<FlowListener> = {}): FlowListener {
  const { source = 'order-follow-up' } = over

  return listenerOf({
    kind: 'flow',
    source,
    flow: { slug: source, name: 'Order follow-up' },
    events: ['done', 'failed'],
    fields: ['summary', 'order.id'],
    firings: [recordFiring(9120, '2026-12-13T10:42:31+00:00', 'done', '4180', [], { summary: 'Paid.', order: { id: 1042 } })],
    kept: 1,
    more: false,
    ...over,
  })
}

/** Such a trigger whose flow is gone: nothing can start it, in any mode. */
export const goneFlowListenerOf = (): FlowListener =>
  flowListenerOf({ flow: null, fixed: true, watched: null, watched_since: null, firings: [], kept: 0, note: { words: 'No flow is named order-follow-up here any more, so nothing starts this flow.', names: ['order-follow-up'] } })

/** An event trigger that only watches: no events of its own and no fields, and its firings name neither an event nor a subject. */
export function eventListenerOf(over: Partial<FlowListener> = {}): FlowListener {
  const firing = (id: number, at: string, fields: Record<string, unknown>): KeptFiring => ({ id, at, event: null, subject: null, changed: [], fields, cut: false })

  return listenerOf({
    kind: 'event',
    source: 'order-paid',
    events: [],
    fields: null,
    firings: [firing(9120, '2026-12-13T10:42:31+00:00', { order: 4713, total: 58 }), firing(9119, '2026-12-13T10:42:19+00:00', { order: 4712, total: 42 })],
    ...over,
  })
}

/** A mail trigger that only watches: its one condition, and one kept mail. */
export function mailListenerOf(over: Partial<FlowListener> = {}): FlowListener {
  return listenerOf({
    kind: 'mail',
    source: 'support',
    events: [],
    fields: MAIL_FIELDS.map((field) => field.name),
    when: [{ field: 'subject', is: 'contains', value: 'invoice' }],
    watched: 1,
    watched_since: '2026-12-12T09:10:00+00:00',
    firings: [{ id: 1, at: '2026-12-13T09:12:44+00:00', event: null, subject: null, changed: [], fields: { from: 'anna@example.com', to: 'support@example.com', subject: 'Invoice 1042 is wrong', text: 'Hello' }, cut: false }],
    more: false,
    kept: 1,
    ...over,
  })
}
