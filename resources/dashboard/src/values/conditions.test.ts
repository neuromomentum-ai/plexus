import { describe, expect, it } from 'vitest'
import { compares, conditionsFrom, conditionsToStore } from './conditions'

const PAID = { field: 'status', equals: 'paid' }
const NOT_SEVEN = { field: 'id', not_equals: 7 }
const AMONG = { field: 'total', in: ['184.50', 184.5, true, null] }
const CHANGED = { field: 'total', changed: true }
const CLEARED = { field: 'note', equals: null }

describe('conditionsFrom and conditionsToStore', () => {
  // Fails without: each of the four operators, a null value and an "in" of mixed kinds written back as they were stored.
  it('writes back what it reads, for every operator and kind', () => {
    const stored = [PAID, NOT_SEVEN, AMONG, CHANGED, CLEARED]

    expect(conditionsToStore(conditionsFrom(stored)!)).toStrictEqual(stored)
  })

  // Fails without: a condition with no way of comparing read as a row of no value, and written back with none.
  it('reads and writes back a condition with no way of comparing', () => {
    const open = [{ field: 'status' }]

    expect(conditionsFrom(open)![0]).toMatchObject({ field: 'status', is: 'equals', none: true })
    expect(conditionsToStore(conditionsFrom(open)!)).toStrictEqual(open)
  })

  // Fails without: no condition written as no key, since the server refuses an empty `when`.
  it('writes no conditions as nothing', () => {
    expect(conditionsToStore([])).toBeUndefined()
  })

  // Fails without: conditionsFrom() answering null for each stored shape whose rows could not write it back unchanged.
  it('is null for what rows cannot draw', () => {
    expect(conditionsFrom({ a: PAID })).toBeNull()
    expect(conditionsFrom('status')).toBeNull()
    expect(conditionsFrom([PAID, 'status'])).toBeNull()
    expect(conditionsFrom([{ ...PAID, note: 'x' }])).toBeNull()
    expect(conditionsFrom([{ equals: 'paid' }])).toBeNull()
    expect(conditionsFrom([{ field: 5, equals: 'paid' }])).toBeNull()
    expect(conditionsFrom([{ field: 'status', equals: 'paid', in: ['paid'] }])).toBeNull()
    expect(conditionsFrom([{ field: 'status', changed: false }])).toBeNull()
    expect(conditionsFrom([{ field: 'status', equals: { a: 1 } }])).toBeNull()
    expect(conditionsFrom([{ field: 'status', in: 'paid' }])).toBeNull()
    expect(conditionsFrom([{ field: 'status', in: [['paid']] }])).toBeNull()
  })
})

describe('compares', () => {
  // Fails without: "changed" offered only to a record trigger whose events list updated.
  it('offers changed only to a record listening to updated', () => {
    expect(compares('trigger.record', ['created', 'updated'])).toEqual(['equals', 'not_equals', 'in', 'changed'])
    expect(compares('trigger.record', ['created'])).toEqual(['equals', 'not_equals', 'in'])
    expect(compares('trigger.event', [])).toEqual(['equals', 'not_equals', 'in'])
    expect(compares('trigger.flow', ['updated'])).toEqual(['equals', 'not_equals', 'in'])
  })
})
