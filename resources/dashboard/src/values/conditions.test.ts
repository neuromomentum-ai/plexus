import { describe, expect, it } from 'vitest'
import { compares, conditionsFrom, conditionsToStore } from './conditions'

const PAID = { field: 'status', equals: 'paid' }
const NOT_SEVEN = { field: 'id', not_equals: 7 }
const AMONG = { field: 'total', in: ['184.50', 184.5, true, null] }
const CHANGED = { field: 'total', changed: true }
const CLEARED = { field: 'note', equals: null }

describe('conditionsFrom and conditionsToStore', () => {
  // Fails without: each of the four operators that take any value, a null value and an "in" of mixed kinds written back as they were stored.
  it('writes back what it reads, for every operator and kind', () => {
    const stored = [PAID, NOT_SEVEN, AMONG, CHANGED, CLEARED]

    expect(conditionsToStore(conditionsFrom(stored)!)).toStrictEqual(stored)
  })

  // Fails without: the two text words written as the trigger stores them and read back into rows.
  it('writes and reads the two text words', () => {
    const stored = [
      { field: 'subject', contains: 'invoice' },
      { field: 'subject', not_contains: 'out of office' },
    ]

    expect(conditionsFrom(stored)!.map((row) => [row.is, row.value])).toEqual([
      ['contains', 'invoice'],
      ['not_contains', 'out of office'],
    ])
    expect(conditionsToStore(conditionsFrom(stored)!)).toStrictEqual(stored)
  })

  // Fails without: a text word holding what is no text shown as stored, not drawn in a text box.
  it('is null for a text word with no text', () => {
    expect(conditionsFrom([{ field: 'status', contains: 5 }])).toBeNull()
    expect(conditionsFrom([{ field: 'status', not_contains: null }])).toBeNull()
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
  // Fails without: "changed" offered only to a record trigger whose events list updated, and the two text words only for a field of text or of no known type.
  it('offers changed to a record listening to updated, and the text words where the value may be a text', () => {
    expect(compares('trigger.record', ['created', 'updated'], null)).toEqual(['equals', 'not_equals', 'in', 'contains', 'not_contains', 'changed'])
    expect(compares('trigger.record', ['created'], 'number')).toEqual(['equals', 'not_equals', 'in'])
    expect(compares('trigger.event', [], 'string')).toEqual(['equals', 'not_equals', 'in', 'contains', 'not_contains'])
    expect(compares('trigger.event', [], 'boolean')).toEqual(['equals', 'not_equals', 'in'])
    expect(compares('trigger.flow', ['updated'], 'number')).toEqual(['equals', 'not_equals', 'in'])
  })
})
