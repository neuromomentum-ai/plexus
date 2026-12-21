import { describe, expect, it } from 'vitest'
import { casesFrom, casesToStore, comparesFor, kindFor, kindOf, neverEqual, read } from './cases'

const URGENT = { port: 'urgent', path: 'nodes.sort.structured.urgent', equals: true }
const REFUND = { port: 'refund', path: 'nodes.sort.structured.kind', in: ['refund', 'return'] }

describe('casesFrom', () => {
  // Fails without: casesFrom() reading a list of cases and a keyed map alike, the map in its stored order.
  it('reads a list and a keyed map as the same rows, the map in its order', () => {
    const rows = casesFrom([URGENT, REFUND])

    expect(rows).toEqual(casesFrom({ urgent: URGENT, refund: REFUND }))
    expect(rows!.map((row) => [row.port, row.path, row.compare])).toEqual([
      ['urgent', 'nodes.sort.structured.urgent', 'equals'],
      ['refund', 'nodes.sort.structured.kind', 'in'],
    ])
    expect(rows![0]!.value).toBe(true)
    expect(rows![1]!.values).toEqual(['refund', 'return'])
  })

  // Fails without: casesFrom() answering null for each stored shape whose rows could not write it back unchanged.
  it('is null for what rows cannot draw', () => {
    const one = (more: Record<string, unknown>) => [{ port: 'a', path: 'input.text', ...more }]

    expect(casesFrom('urgent')).toBeNull()
    expect(casesFrom(5)).toBeNull()
    expect(casesFrom(null)).toBeNull()
    expect(casesFrom({ 0: URGENT, urgent: REFUND })).toBeNull()
    expect(casesFrom(['urgent'])).toBeNull()
    expect(casesFrom(one({ equals: 'a', matches: '/a/' }))).toBeNull()
    expect(casesFrom([{ port: 1, path: 'input.text', equals: 'a' }])).toBeNull()
    expect(casesFrom([{ path: 'input.text', equals: 'a' }])).toBeNull()
    expect(casesFrom([{ port: 'a', path: ['input'], equals: 'a' }])).toBeNull()
    expect(casesFrom(one({ equals: null }))).toBeNull()
    expect(casesFrom(one({ equals: { a: 1 } }))).toBeNull()
    expect(casesFrom(one({ in: ['a', null] }))).toBeNull()
    expect(casesFrom(one({ in: { a: 'b' } }))).toBeNull()
    expect(casesFrom(one({ matches: 5 }))).toBeNull()
    expect(casesFrom(one({ exists: 'yes' }))).toBeNull()
  })

  // Fails without: an empty map or list being no case at all, which rows draw as none.
  it('is no row for an empty list or map', () => {
    expect(casesFrom([])).toEqual([])
    expect(casesFrom({})).toEqual([])
  })
})

describe('casesToStore', () => {
  // Fails without: a case with no way of comparing read as a row of no value, and such a row written with none.
  it('reads and writes back a case with no way of comparing, and writes one of no value with none', () => {
    const open = [{ port: 'a', path: 'input.text', note: 'kept' }]

    expect(casesFrom(open)![0]).toMatchObject({ port: 'a', path: 'input.text', compare: 'equals', none: true })
    expect(JSON.stringify(casesToStore(casesFrom(open)!))).toBe(JSON.stringify(open))
    expect(casesToStore([{ ...casesFrom([REFUND])![0]!, values: [] }])).toEqual([{ port: 'refund', path: REFUND.path }])
  })

  // Fails without: casesToStore() writing port, path, the one operator, then the keys the row does not show.
  it('writes back what it read, for every way of comparing, an unknown key kept', () => {
    const stored = [
      { port: 'urgent', path: 'nodes.sort.structured.urgent', equals: true, note: 'kept' },
      { port: 'refund', path: 'nodes.sort.structured.kind', in: ['refund', 5, false] },
      { port: 'long', path: 'input.text', matches: '/.{600,}/s' },
      { port: 'some', path: 'input.order', exists: true },
      { port: 'none', path: 'input.order', exists: false },
    ]

    expect(casesToStore(casesFrom(stored)!)).toEqual(stored)
    expect(JSON.stringify(casesToStore(casesFrom(stored)!))).toBe(JSON.stringify(stored))
  })
})

describe('kinds', () => {
  // Fails without: kindOf() telling a text, a number and a yes or no apart, as the node's === does.
  it('says the kind of a compared value', () => {
    expect(kindOf(5)).toBe('number')
    expect(kindOf('5')).toBe('string')
    expect(kindOf(true)).toBe('boolean')
    expect(kindOf(null)).toBeNull()
  })

  // Fails without: kindFor() fixing the kind where the chosen value's type is one, and leaving it to the person otherwise.
  it('fixes the kind by a known type alone', () => {
    expect(kindFor({ type: 'integer' })).toBe('number')
    expect(kindFor({ type: 'string' })).toBe('string')
    expect(kindFor({ type: 'boolean' })).toBe('boolean')
    expect(kindFor({ type: 'any' })).toBeNull()
    expect(kindFor(null)).toBeNull()
    expect(kindFor({ type: 'group' })).toBeNull()
    expect(kindFor({ type: 'string', list: true })).toBeNull()
  })

  // Fails without: comparesFor() offering "is there" and "is not there" alone for a group or a list.
  it('offers the two of "is there" alone for a group or a list', () => {
    expect(comparesFor({ type: 'string', list: true })).toEqual(['exists', 'missing'])
    expect(comparesFor({ type: 'group' })).toEqual(['exists', 'missing'])
    expect(comparesFor({ type: 'integer' })).toEqual(['equals', 'in', 'matches', 'exists', 'missing'])
    expect(comparesFor(null)).toEqual(['equals', 'in', 'matches', 'exists', 'missing'])
  })

  // Fails without: neverEqual() telling a type from a value of another kind, or a fraction from a whole number.
  it('says when a value can never equal what it is compared with', () => {
    expect(neverEqual({ type: 'integer' }, '4')).toBe(true)
    expect(neverEqual({ type: 'integer' }, 4)).toBe(false)
    expect(neverEqual({ type: 'integer' }, 2.5)).toBe(true)
    expect(neverEqual({ type: 'number' }, 2.5)).toBe(false)
    expect(neverEqual({ type: 'any' }, 'x')).toBe(false)
    expect(neverEqual(null, 'x')).toBe(false)
    expect(neverEqual({ type: 'string', list: true }, 'x')).toBe(true)
  })

  // Fails without: neverEqual() true of a group, which no text, number or yes or no equals.
  it('says a group is never equal to a compared value', () => {
    expect(neverEqual({ type: 'group' }, 'x')).toBe(true)
    expect(neverEqual({ type: 'group' }, 5)).toBe(true)
  })

  // Fails without: read() taking a number's text strictly, and a text as it is.
  it('reads a typed text in a kind', () => {
    expect(read('5', 'number')).toBe(5)
    expect(read('-2.5', 'number')).toBe(-2.5)
    expect(read('5a', 'number')).toBeNull()
    expect(read('', 'number')).toBeNull()
    expect(read(' 5', 'number')).toBeNull()
    expect(read('0x10', 'number')).toBeNull()
    expect(read('Infinity', 'number')).toBeNull()
    expect(read('5', 'string')).toBe('5')
    expect(read('Yes', 'boolean')).toBe(true)
    expect(read('No', 'boolean')).toBe(false)
    expect(read('', 'boolean')).toBeNull()
  })
})
