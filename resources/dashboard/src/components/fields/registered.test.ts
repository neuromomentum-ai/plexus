import { describe, expect, it } from 'vitest'
import type { Field, GraphNode, Registry } from '../../types'
import { startSource } from './registered'

const node = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'start', type, known: true, trigger: true, calls_model: false, ports: ['out'], config })

describe('startSource', () => {
  // Fails without: the answer for the two triggers alone; a host's choice with no list would be taken for an event's.
  it("is null for a host's own type whose choice names no list, though its value is a registered event", () => {
    const field = { key: 'event', label: 'Event', kind: 'choice', options: null } as unknown as Field

    expect(startSource(node('acme.watch', { event: 'order-paid' }), [field], { records: [], events: ['order-paid'] } as unknown as Registry)).toBeNull()
  })

  // Fails without: an event's fields taken from its registration, and its events from the trigger as ticked, in their order.
  it("gives a record's typed fields and the events as ticked, and an event's holds", () => {
    const registry = {
      records: [{ name: 'orders', fields: ['id'], typed: [{ name: 'id', type: 'integer', list: false }] }],
      events: ['order-paid', 'order-left'],
      event_details: [{ name: 'order-paid', holds: [{ name: 'total', type: 'number', list: false }] }],
    } as unknown as Registry
    const record = { key: 'record', label: 'Record', kind: 'choice', options: 'records' } as Field
    const event = { key: 'event', label: 'Event', kind: 'choice', options: 'events' } as Field

    expect(startSource(node('trigger.record', { record: 'orders', on: ['updated', 'created', 7] }), [record], registry)).toEqual({
      kind: 'record',
      name: 'orders',
      named: [{ name: 'id', type: 'integer', list: false }],
      on: ['created', 'updated'],
    })
    expect(startSource(node('trigger.event', { event: 'order-paid' }), [event], registry)!.named).toEqual([{ name: 'total', type: 'number', list: false }])
    expect(startSource(node('trigger.event', { event: 'order-left' }), [event], registry)!.named).toEqual([])
    expect(startSource(node('trigger.event', { event: 'cart-left' }), [event], registry)).toBeNull()
  })
})
