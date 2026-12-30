import { describe, expect, it } from 'vitest'
import type { Given } from '../types'
import {
  actionOf,
  actionsOffered,
  actionWords,
  fieldsOffered,
  joinWords,
  mayAdd,
  newAction,
  shapedMoved,
  shapedNames,
  shapedRows,
  type Action,
} from './shaped'

const row = (from: unknown, then?: unknown) => ({ name: 'a', from, ...(then === undefined ? {} : { then }) })

const FIELDS = [{ path: 'title', words: 'title' }]

describe('shapedRows', () => {
  // Fails without: every shape the form stores read back as it is stored, an absent value as no rows.
  it('draws each stored shape as it is, and an absent value as no rows', () => {
    const rows = [
      { name: 'titles', from: { path: 'nodes.feed.items' }, then: [{ take: 'title' }, { first: 1 }, { join: '' }] },
      { name: 'count', from: { path: 'input.items' }, then: [{ count: true }] },
      { name: 'count', from: 'Hello {{ input.name }}' },
      { name: '', from: { path: '' }, then: [] },
      { name: 'not a name', from: { value: 0 } },
      { name: 'b', from: { value: false } },
      { name: 'c', from: { value: '' } },
      { name: 'd', from: { path: 'input.a' }, then: null },
      { name: 'e', from: 'x', then: null },
    ]

    expect(shapedRows(rows)).toEqual(rows)
    expect([shapedRows(undefined), shapedRows(null), shapedRows([])]).toEqual([[], [], []])
  })

  // Fails without: what the server refuses by P1, P5, P6, P7, P8 or P9 handed on as stored, not drawn as rows.
  it.each([
    ['a map', { a: 'x' }],
    ['a row that is no object', ['x']],
    ['a row with no name', [{ from: 'x' }]],
    ['no from', [{ name: 'a' }]],
    ['a from of two keys', [row({ path: 'input.a', value: 1 })]],
    ['a path that is no text', [row({ path: 5 })]],
    ['a group of entries', [row({ fields: { a: 'x' } })]],
    ['a fixed value that is null', [row({ value: null })]],
    ['a fixed value that is a list', [row({ value: [1] })]],
    ['actions on a text', [row('x', [{ count: true }])]],
    ['actions that are no list', [row({ path: 'input.a' }, { count: true })]],
    ['an action of two keys', [row({ path: 'input.a' }, [{ first: 1, count: true }])]],
    ['an unknown action', [row({ path: 'input.a' }, [{ last: 1 }])]],
    ['a take of no field', [row({ path: 'input.a' }, [{ take: '' }])]],
    ['a first of 0', [row({ path: 'input.a' }, [{ first: 0 }])]],
    ['a first that is not whole', [row({ path: 'input.a' }, [{ first: 1.5 }])]],
    ['a first past the safe integers', [row({ path: 'input.a' }, [{ first: 1e21 }])]],
    ['a join with no text', [row({ path: 'input.a' }, [{ join: 1 }])]],
    ['a count of false', [row({ path: 'input.a' }, [{ count: false }])]],
    ['two takes', [row({ path: 'input.a' }, [{ take: 'a' }, { take: 'b' }])]],
    ['an action after join', [row({ path: 'input.a' }, [{ join: ' ' }, { first: 1 }])]],
    ['an action after count', [row({ path: 'input.a' }, [{ count: true }, { first: 1 }])]],
  ])('cannot draw %s', (_what, value) => {
    expect(shapedRows(value)).toBeNull()
  })
})

describe('the words of an action', () => {
  // Fails without: the three texts a join is offered with, each by its words, and any other as the person's own.
  it('names the three texts of a join and no other', () => {
    expect(['\n', ', ', ' ', ','].map(joinWords)).toEqual(['a new line', 'a comma', 'a space', null])
  })

  // Fails without: each action's read-only line, a text of your own kept apart from the words.
  it('says each action in a line', () => {
    const actions: Action[] = [{ take: 'author.name' }, { first: 3 }, { join: '\n' }, { join: ' / ' }, { count: true }]

    expect(actions.map(actionWords)).toEqual([
      { words: 'Take one field of each item: author › name', own: null },
      { words: 'Keep the first: 3', own: null },
      { words: 'Join into one text: a new line', own: null },
      { words: 'Join into one text:', own: ' / ' },
      { words: 'Count the items', own: null },
    ])
  })
})

describe('fieldsOffered', () => {
  // Fails without: no answer for a source with no row or no list, and 'none' for a list that says no field.
  it('answers null where there is no list, and none where a list says no fields', () => {
    const lists = ['any', 'string', 'number', 'boolean', 'group'].map((type) => fieldsOffered({ type, list: true }))

    expect([fieldsOffered(null), fieldsOffered({ type: 'group', list: false, fields: [] })]).toEqual([null, null])
    expect(lists).toEqual(['none', 'none', 'none', 'none', 'none'])
    expect(fieldsOffered({ type: 'group', list: true, fields: [] })).toBe('none')
  })

  // Fails without: the fields of one item offered in words, without its lists and what stands under them.
  it('offers the fields of one item that are no list and stand under none', () => {
    const fields: Given[] = [
      { path: 'title', type: 'string' },
      { path: 'author', type: 'group' },
      { path: 'author.name', type: 'string' },
      { path: 'last', type: 'string' },
      { path: 'tags', type: 'group', list: true },
      { path: 'tags.name', type: 'string' },
    ]

    expect(fieldsOffered({ type: 'group', list: true, fields })).toEqual([
      { path: 'title', words: 'title' },
      { path: 'author', words: 'author' },
      { path: 'author.name', words: 'author › name' },
      { path: 'last', words: 'last' },
    ])
  })
})

describe('the actions of a chain', () => {
  // Fails without: a second take, and a join or a count before the last place, left out of the choice.
  it('offers at each place only what leaves the chain sound', () => {
    const then: Action[] = [{ take: 'title' }, { first: 1 }]

    expect(actionsOffered(then, 0)).toEqual(['take', 'first'])
    expect(actionsOffered(then, 1)).toEqual(['first', 'join', 'count'])
    expect(actionsOffered(then, 2)).toEqual(['first', 'join', 'count'])
    expect(actionsOffered([], 0)).toEqual(['take', 'first', 'join', 'count'])
  })

  // Fails without: nothing added after a join or a count.
  it('may add after a take or a first only', () => {
    expect([[], [{ take: 'a' }], [{ first: 1 }]].map((then) => mayAdd(then as Action[]))).toEqual([true, true, true])
    expect([[{ join: '' }], [{ count: true }]].map((then) => mayAdd(then as Action[]))).toEqual([false, false])
  })

  // Fails without: a new action that takes the first field where it can, and keeps the first ten where it cannot.
  it('starts a new action as a take of the first field, else as the first ten', () => {
    expect(newAction(['take', 'first'], FIELDS)).toEqual({ take: 'title' })
    const without = [newAction(['first'], FIELDS), newAction(['take'], 'none'), newAction(['take'], null)]

    expect(without).toEqual(Array(3).fill({ first: 10 }))
  })

  // Fails without: what an action holds once its choice is turned, and no take of an empty name.
  it('gives a turned choice what its action holds', () => {
    const turned = (['take', 'first', 'join', 'count'] as const).map((kind) => actionOf(kind, FIELDS))

    expect(turned).toEqual([{ take: 'title' }, { first: 10 }, { join: '\n' }, { count: true }])
    expect(actionOf('take', 'none')).not.toHaveProperty('take')
  })
})

describe('shapedNames and shapedMoved', () => {
  // Fails without: the names in order, the nameless left out, also of a value the form cannot draw.
  it('names the rows that have a name, whatever else they hold', () => {
    expect(shapedNames([{ name: 'b', from: 7 }, { name: '' }, 'x', { name: 3 }, { name: 'a' }])).toEqual(['b', 'a'])
    expect([shapedNames(undefined), shapedNames({ name: 'a' })]).toEqual([[], []])
  })

  // Fails without: only each row's from handed on, and the very value where nothing moves.
  it('hands each from to the move and touches nothing else', () => {
    const value = [{ name: 'a', from: 'x', then: [{ join: 'x' }] }, 'x', { name: 'x' }]

    expect(shapedMoved(value, (entry) => (entry === 'x' ? 'y' : entry))).toEqual([
      { name: 'a', from: 'y', then: [{ join: 'x' }] },
      'x',
      { name: 'x' },
    ])
    expect(shapedMoved(value, (entry) => entry)).toBe(value)
  })
})
