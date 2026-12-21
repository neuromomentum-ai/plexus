import { describe, expect, it } from 'vitest'
import type { GuardDetail } from '../../types'
import { emptyOf, kindOf, nameFault, refusalsOf, rowsOf, written, type OptionRow } from './options'

const row = (key: number, name: string, value: unknown, added = false): OptionRow => ({ key, name, kind: kindOf(value), value, added })

describe('kindOf', () => {
  // Fails without: each of the four kinds read from what is stored, and Text for an option not stored yet.
  it.each([
    ['a text', 'pounds', 'Text'],
    ['an empty text', '', 'Text'],
    ['nothing stored', undefined, 'Text'],
    ['a number', 0.5, 'Number'],
    ['a yes or no', false, 'Yes or no'],
    ['a list of texts', ['a', 'b'], 'List of texts'],
    ['an empty list', [], 'List of texts'],
  ])('reads %s', (_, value, kind) => {
    expect(kindOf(value)).toBe(kind)
  })

  // Fails without: a value of none of the four kinds left unchosen, so its row shows it as stored.
  it.each([
    ['an object', { a: 1 }],
    ['a list of numbers', [1, 2]],
    ['a null', null],
  ])('reads %s as none', (_, value) => {
    expect(kindOf(value)).toBeNull()
  })
})

describe('rowsOf', () => {
  // Fails without: the required options first, one not stored among them, then every other key beside the node's own in the stored order.
  it('gives the required options first, then the others in their stored order', () => {
    const rows = rowsOf({ use: 'money', zeta: 1, lang: 'lt', text: 'Hi', alpha: true }, ['use', 'text'], ['lang', 'currency'])

    expect(rows.map((one) => [one.name, one.kind, one.value])).toEqual([
      ['lang', 'Text', 'lt'],
      ['currency', 'Text', undefined],
      ['zeta', 'Number', 1],
      ['alpha', 'Yes or no', true],
    ])
  })
})

describe('written', () => {
  const OWN = ['use', 'text', 'route']
  const STORED = { use: 'money', lang: 'lt', text: 'Hi', shape: { a: 1 }, count: 2 }

  // Fails without: the very object given back where no row changed, an option of none of the kinds among them.
  it('gives the config back untouched', () => {
    expect(written(STORED, rowsOf(STORED, OWN, ['lang']), OWN)).toBe(STORED)
  })

  // Fails without: a value changed in its place, a new option last, and an option given no value or removed taken out.
  it('writes each option where it stands, a new one last, and takes out one with no value', () => {
    const rows = [row(0, 'lang', 'en'), row(1, 'shape', undefined), row(3, 'unit', 'kg', true)]

    expect(Object.entries(written(STORED, rows, OWN))).toEqual([
      ['use', 'money'],
      ['lang', 'en'],
      ['text', 'Hi'],
      ['unit', 'kg'],
    ])
  })

  // Fails without: the first row of a name writing it, and no row writing a name the node keeps for itself or an empty one.
  it('writes a name once, and never a name of the node, stored or not, or none', () => {
    const rows = [row(0, 'lang', 'lt'), row(1, 'lang', 'en', true), row(2, 'route', 'other', true), row(3, '', 'x', true), row(4, 'count', 2)]

    expect(written(STORED, [...rows, row(5, 'shape', { a: 1 })], OWN)).toEqual(STORED)
  })
})

describe('emptyOf', () => {
  // Fails without: a kind changed writing its own empty value where a control shows one, and nothing where a box is empty.
  it.each([
    ['Text', undefined],
    ['Number', undefined],
    ['Yes or no', false],
    ['List of texts', []],
  ] as const)('empties %s', (kind, value) => {
    expect(emptyOf(kind)).toEqual(value)
  })
})

describe('nameFault', () => {
  const rows = [row(0, 'lang', 'lt'), row(1, '', undefined, true), row(2, 'lang', undefined, true), row(3, 'pattern', undefined, true), row(4, 'unit', undefined, true)]

  // Fails without: a name an option cannot have refused on the row it was typed in, and the stored row never at fault.
  it.each([
    [0, null],
    [1, 'An option needs a name.'],
    [2, 'Two options are named lang.'],
    [3, 'pattern has a field of its own above.'],
    [4, null],
  ])('says the fault of row %i', (at, fault) => {
    expect(nameFault(rows, rows[at]!, ['use', 'text', 'pattern'])).toBe(fault)
  })
})

describe('refusalsOf', () => {
  // Fails without: the refusals held in an object with no prototype, so a field keyed constructor reads none.
  it('gives no refusal for a key an object inherits', () => {
    const guard = { name: 'shape', requires: ['constructor'], fields: [] } as unknown as GuardDetail

    expect(refusalsOf([], guard)['constructor']).toBeUndefined()
  })
})
