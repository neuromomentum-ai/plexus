import { eventListenerOf, flowListenerOf, listenerOf, mailListenerOf } from '../listener/fixture'
import { agentsOf } from '../offers/fixture'
import type { ScheduleLast, SchedulesRead, TriggersFlow, TriggersRead } from '../types'

const LISTENER_KEYS: Pick<TriggersFlow['listener'], 'flow' | 'config' | 'when' | 'coalesce' | 'pending'> = { flow: null, config: {}, when: [], coalesce: null, pending: 0 }

/** A scheduler that ran forty seconds before the read. */
export const schedulerOf = (over: Partial<SchedulesRead['scheduler']> = {}): SchedulesRead['scheduler'] => ({ known: true, ran_at: '2026-12-13T14:19:20+00:00', now: '2026-12-13T14:20:00+00:00', ...over })

/** The scheduler the server answers with a trigger that has a window, and with no other. */
const schedulerFor = ({ coalesce }: Partial<TriggersFlow['listener']>) => ({ scheduler: coalesce ? schedulerOf() : null })

/** A record trigger as `GET api/triggers` gives it: every key present. */
export const triggerListenerOf = (over: Partial<TriggersFlow['listener']> = {}): TriggersFlow['listener'] => ({ ...listenerOf(), ...LISTENER_KEYS, ...schedulerFor(over), ...over })

/** An event trigger as `GET api/triggers` gives it. */
export const triggerEventListenerOf = (over: Partial<TriggersFlow['listener']> = {}): TriggersFlow['listener'] => ({ ...eventListenerOf(), ...LISTENER_KEYS, ...schedulerFor(over), ...over })

/** A mail trigger as `GET api/triggers` gives it. */
export const triggerMailListenerOf = (over: Partial<TriggersFlow['listener']> = {}): TriggersFlow['listener'] => ({ ...listenerOf(), ...LISTENER_KEYS, ...mailListenerOf(), scheduler: null, ...over })

/** A trigger at the end of a flow's run as `GET api/triggers` gives it. */
export const triggerFlowListenerOf = (over: Partial<TriggersFlow['listener']> = {}): TriggersFlow['listener'] => ({ ...listenerOf(), ...LISTENER_KEYS, ...flowListenerOf(), flow: { slug: 'order-follow-up', name: 'Order follow-up' }, scheduler: null, ...over })

export const lastOf = (over: Partial<ScheduleLast> = {}): ScheduleLast => ({ id: 5131, status: 'done', failure: null, expired: false, at: '2026-12-13T10:42:00+00:00', cost_usd: null, called_model: false, ...over })

export const triggersFlowOf = (over: Partial<TriggersFlow> = {}): TriggersFlow => ({ slug: 'order-follow-up', name: 'Order follow-up', listener: triggerListenerOf(), last: lastOf(), day: { started: 38, refused: 2 }, ...over })

/** One flow of each state the boards draw, each with a stamp of its own. */
export function statesOf(): TriggersFlow[] {
  const gathering = { coalesce: { seconds: 30, subject: true }, when: [{ field: 'status', is: 'equals' as const, value: 'paid' }] }

  return [
    triggersFlowOf({ slug: 'order-follow-up', name: 'Order follow-up', listener: triggerListenerOf({ ...gathering, mode: 'on', given: 'on', pending: 2 }) }),
    triggersFlowOf({ slug: 'paid-thanks', name: 'Paid thanks', listener: triggerEventListenerOf({ coalesce: { seconds: 1, subject: true } }), last: null, day: { started: 0, refused: 0 } }),
    triggersFlowOf({ slug: 'paid-order-thanks', name: 'Paid order thanks', listener: triggerListenerOf({ ...gathering }), last: lastOf({ id: 5100, status: 'failed', failure: 'exception' }), day: { started: 0, refused: 2 } }),
    triggersFlowOf({ slug: 'invoice-sent', name: 'Invoice sent', listener: triggerListenerOf({ source: 'invoices', mode: 'off', given: 'off' }), last: null, day: { started: 0, refused: 0 } }),
    triggersFlowOf({
      slug: 'product-changed',
      name: 'Product changed',
      listener: triggerListenerOf({ source: 'products', fixed: true, watched: null, watched_since: null, note: { words: 'Version 4 listens to more than version 3 did: deleted was added.', names: ['deleted'] } }),
      last: null,
      day: { started: 0, refused: 0 },
    }),
  ].map((flow) => ({ ...flow, listener: { ...flow.listener, stamp: `stamp of ${flow.slug}` } }))
}

/** The read of the states above, for one who may set a trigger. */
export const triggersReadOf = (over: Partial<TriggersRead> = {}): TriggersRead => ({
  migrated: true,
  queue: null,
  can: { trigger: true },
  registered: { records: ['orders', 'products', 'invoices'], events: ['order-paid'], mailboxes: [] },
  flows: statesOf(),
  agents: agentsOf(),
  ...over,
})
