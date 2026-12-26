import { describe, expect, it } from 'vitest'
import { NOTHING_SAID, type ReturnsRead } from '../../returns'
import type { Field, Registry, ReturnedField } from '../../types'
import { optionsOf } from '../../registry'
import { startSource } from './registered'
import { choiceOptions } from './values'
import { triggerNode } from '../../graph/testing'

describe('startSource', () => {
  // Fails without: the answer for the two triggers alone; a host's choice with no list would be taken for an event's.
  it("is null for a host's own type whose choice names no list, though its value is a registered event", () => {
    const field = { key: 'event', label: 'Event', kind: 'choice', options: null } as unknown as Field

    expect(startSource(triggerNode('acme.watch', { event: 'order-paid' }), [field], { records: [], events: ['order-paid'] } as unknown as Registry)).toBeNull()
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

    expect(startSource(triggerNode('trigger.record', { record: 'orders', on: ['updated', 'created', 7] }), [record], registry)).toEqual({
      kind: 'record',
      name: 'orders',
      named: [{ name: 'id', type: 'integer', list: false }],
      on: ['created', 'updated'],
    })
    expect(startSource(triggerNode('trigger.event', { event: 'order-paid' }), [event], registry)!.named).toEqual([{ name: 'total', type: 'number', list: false }])
    expect(startSource(triggerNode('trigger.event', { event: 'order-left' }), [event], registry)!.named).toEqual([])
    expect(startSource(triggerNode('trigger.event', { event: 'cart-left' }), [event], registry)).toBeNull()
  })

  describe('of a flow trigger', () => {
    const form = [
      { key: 'flow', label: 'Flow', kind: 'choice', options: 'flows' },
      { key: 'fields', label: 'Fields', kind: 'returns', of: 'flow' },
    ] as Field[]
    const of = (config: Record<string, unknown>, read: ReturnsRead | null) => startSource(triggerNode('trigger.flow', config), form, null, read)
    const rows: ReturnedField[] = [
      { path: 'order', type: 'group', list: false, ends: null, refused: null },
      { path: 'order.id', type: 'integer', list: false, ends: null, refused: null },
      { path: 'tags', type: 'string', list: true, ends: null, refused: null },
    ]

    // Fails without: the ticked paths with the types the flow's version gives them, one it lacks as any value, and the endings in their order.
    it('is the chosen flow with its ticked fields by type and the endings listened to', () => {
      expect(of({ flow: 'order-follow-up', on: ['refused', 'done'], fields: ['order', 'order.id', 'gone'] }, { version: 5, active: 5, endings: [], rows })).toEqual({
        kind: 'flow',
        name: 'order-follow-up',
        named: [
          { name: 'order', type: 'group', list: false },
          { name: 'order.id', type: 'integer', list: false },
          { name: 'gone', type: 'any', list: false },
        ],
        on: ['done', 'refused'],
        reading: false,
      })
    })

    // Fails without: a flow that is gone kept as the one chosen, told from no flow chosen and from one being read.
    it('is there for a flow nothing is known of, and null with none chosen', () => {
      expect(of({ flow: 'gone', fields: ['id'] }, NOTHING_SAID)).toMatchObject({ name: 'gone', named: [{ name: 'id', type: 'any' }], reading: false })
      expect(of({ flow: 'late', fields: ['id'] }, null)).toMatchObject({ name: 'late', reading: true })
      expect(of({ fields: ['id'] }, null)).toBeNull()
      expect(of({ flow: '' }, null)).toBeNull()
    })
  })
})

describe('the choice of a mailbox', () => {
  const field: Field = { key: 'mailbox', label: 'Mailbox', kind: 'choice', options: 'mailboxes' }
  const offered = (...names: string[]) => optionsOf(field, { registry: { mailboxes: names.map((name) => ({ name, fields: [] })) } as unknown as Registry, knowledge: [], skills: [], graph: { nodes: [] } })

  // Fails without: a mailbox field offers nothing, or sorts what the registry hands in its own order.
  it('offers the registered mailboxes for a mailbox field', () => {
    expect(offered('support', 'sales').map((option) => option.value)).toEqual(['support', 'sales'])
  })

  // Fails without: a stored mailbox that is gone is dropped from the list, or said as a value outside a fixed one.
  it('keeps a stored mailbox that is not registered, marked as gone', () => {
    expect(choiceOptions('billing', offered('support'), 'mailboxes')).toEqual([
      { value: 'support', label: 'support' },
      { value: 'billing', label: 'billing (not registered here)' },
    ])
  })
})
