import { describe, expect, it } from 'vitest'
import { entryWords, valueWords } from './entryWords'

describe('a given value on one line', () => {
  // Fails without: a list by its items, a group by its names, and each item of a list of groups kept apart.
  it.each([
    ['a text', 'Jonas', 'Jonas'],
    ['an empty text', '', '""'],
    ['a number', 5, '5'],
    ['a yes', true, 'Yes'],
    ['nothing', null, 'null'],
    ['a list', ['a', 2, false], 'a, 2, No'],
    ['an empty list', [], 'An empty list.'],
    ['a group', { from: '2026-01-01', days: 7 }, 'from 2026-01-01, days 7'],
    ['a list of groups', [{ item: 'desk', amount: 2 }, { item: 'lamp' }], 'item desk, amount 2; item lamp'],
    ['a list in a group', { tags: ['a', 'b'] }, 'tags a, b'],
  ])('says %s', (_, value, said) => {
    expect(valueWords(value)).toBe(said)
  })

  // Fails without: each form of an entry said, a value of the run by its path in words and a fixed value never read for one.
  it.each([
    ['a text with values', 'Mr {{ input.name }}', 'Mr input › name'],
    ['a value of the run', { path: 'nodes.sort.tags' }, 'sort › tags'],
    ['a list by hand', { value: ['a', '{{ x }}'] }, 'a, {{ x }}'],
    ['a group by hand', { fields: { from: '{{ last.day }}', days: { value: 7 } } }, 'from the step before › day, days 7'],
    ['what is no entry', { some: 1 }, '{"some":1}'],
  ])('says %s', (_, entry, said) => {
    expect(entryWords(entry)).toBe(said)
  })
})
