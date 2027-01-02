import { describe, expect, it } from 'vitest'
import type { ToolArgument } from '../tools/types'
import { argumentsOfGiven, fieldsOfArguments, givenOfArguments } from './arguments'
import { givenFrom, givenState, notTaken } from './given'

const said = (name: string, type: ToolArgument['type'], more: Partial<ToolArgument> = {}): ToolArgument => ({ name, type, required: false, description: null, ...more })

const FIELDS = fieldsOfArguments([
  said('customer', 'string', { required: true, description: 'Whose orders.' }),
  said('status', 'string', { one_of: ['open', 'paid'] }),
  said('limit', 'integer'),
  said('price', 'number'),
  said('gift', 'boolean'),
  said('tags', 'string', { list: true }),
  said('placed', 'group', { fields: [{ name: 'from', type: 'string', required: true, description: null }, { name: 'days', type: 'integer', required: false, description: null }] }),
  said('tree', 'any', { from_run: true }),
])

/** What a save writes once the form has read the arguments and nothing was edited. */
const back = (stored: Record<string, unknown>): Record<string, unknown> => {
  const given = givenOfArguments(FIELDS, stored)

  return argumentsOfGiven(FIELDS, givenFrom(FIELDS, givenState(FIELDS, given), notTaken(FIELDS, given), given), stored)
}

/** What is written for one argument given another entry. */
const edited = (name: string, entry: unknown, stored: Record<string, unknown> = {}): unknown => argumentsOfGiven(FIELDS, { ...givenOfArguments(FIELDS, stored), [name]: entry }, stored)[name]

describe("a tool step's arguments as the entries of a form, and back", () => {
  // Fails without: a description, a taker and the run alone told to the form with the field.
  it('makes a field of each argument', () => {
    expect(FIELDS[0]).toEqual({ name: 'customer', type: 'string', list: false, required: true, values: [], fields: [], taker: 'tool', what: 'Whose orders.' })
    expect(FIELDS[5]).toMatchObject({ type: 'string', list: true })
    expect(FIELDS[6]!.fields.map((field) => [field.name, field.type, field.taker])).toEqual([['from', 'string', 'tool'], ['days', 'integer', 'tool']])
    expect(FIELDS[7]).toMatchObject({ type: 'any', runAlone: true })
  })

  // Fails without: a fixed text read as the type the tool declares, and a lone placeholder as a value of the run.
  it('reads each stored text as its type', () => {
    expect(givenOfArguments(FIELDS, { customer: '{{ input.name }}', status: 'paid', limit: ' 5 ', price: '1e3', gift: 'Yes', tags: '{{ nodes.a.tags }}', placed: '{{nodes.a.placed}}', tree: '{{ last.tree }}' })).toEqual({
      customer: '{{ input.name }}',
      status: { value: 'paid' },
      limit: { value: 5 },
      price: { value: 1000 },
      gift: { value: true },
      tags: { path: 'nodes.a.tags' },
      placed: { path: 'nodes.a.placed' },
      tree: { path: 'last.tree' },
    })
  })

  // Fails without: a number with allowed values kept as the text its choice holds, so that it opens as the one chosen.
  it.each([['integer', '512', '512'], ['integer', ' 512 ', '512'], ['number', '0.5', '0.5']] as const)('reads a %s with allowed values, %j, as the choice made', (type, text, held) => {
    const fields = fieldsOfArguments([said('size', type, { one_of: ['256', '512', '0.5'] })])
    const given = givenOfArguments(fields, { size: text })

    expect(given).toEqual({ size: { value: held } })
    expect(givenFrom(fields, givenState(fields, given), notTaken(fields, given), given)).toEqual(given)
    expect(JSON.stringify(givenState(fields, given))).toContain(`"choice":"${held}"`)
    expect(argumentsOfGiven(fields, given, { size: text })).toEqual({ size: text })
    expect(argumentsOfGiven(fields, { size: { value: '256' } }, { size: text })).toEqual({ size: '256' })
  })

  // Fails without: an argument nobody edited written exactly as it was stored, its spaces and its spelling too.
  it.each([
    ['texts', { customer: ' Jonas ', status: 'paid', limit: ' 5 ', price: '1.50', gift: 'yes' }],
    ['placeholders', { customer: 'Mr {{ input.name }}', status: '{{input.status}}', limit: ' {{  nodes.a.b }} ', gift: '{{ last.ok }}', tags: '{{nodes.a.tags}}', placed: '{{nodes.a.placed}}', tree: '{{last.tree}}' }],
    ['a list and a group by hand', { tags: { value: ['a', 'b'] }, placed: { fields: { from: '2026-01-01', days: '7' } } }],
    ['a group of entries', { placed: { fields: { from: { path: 'input.from' }, days: { value: 7 } } } }],
    ['entries of plain types', { limit: { value: 5 }, gift: { path: 'input.gift' }, customer: { path: 'input.name' } }],
    ['empty texts', { customer: '', status: '', limit: '', gift: '', tags: '', placed: '', tree: '' }],
    ['texts that do not read', { limit: 'two', price: '1,5', gift: 'maybe', tags: 'a, b', placed: '{}', tree: '{"a":1}', status: 'lost' }],
    ['mixed texts', { limit: '{{ input.a }}{{ input.b }}', gift: 'x{{ input.a }}', tags: 'a {{ input.a }}' }],
    ['a whole number past what the page can hold', { limit: '12345678901234567890' }],
    ['names the tool does not take', { extra: 'x', more: { value: [1] }, customer: 'Jonas' }],
  ])('writes %s as they were', (_, stored) => {
    expect(back(stored)).toEqual(stored)
    expect(Object.keys(back(stored))).toEqual(Object.keys(stored))
  })

  // Fails without: a text that does not read as its type kept for the form to show as it is stored.
  it('leaves a text that does not read as its type to be shown as stored', () => {
    const stored = { limit: 'two', price: '1,5', gift: 'maybe', tags: 'a, b', placed: '{}', tree: 'x' }
    const state = givenState(FIELDS, givenOfArguments(FIELDS, stored))

    expect(Object.fromEntries(Object.keys(stored).map((name) => [name, state[name]!.stored]))).toEqual(stored)
  })

  // Fails without: each edited argument written as a text, and a list and a group as the entries they are.
  it('writes an edited argument as a text, a list and a group as entries', () => {
    expect(edited('limit', { value: 6 }, { limit: '5' })).toBe('6')
    expect(edited('gift', { value: false })).toBe('false')
    expect(edited('status', { value: 'open' }, { status: 'paid' })).toBe('open')
    expect(edited('limit', { path: 'nodes.a.b' }, { limit: '5' })).toBe('{{ nodes.a.b }}')
    expect(edited('tags', { path: 'nodes.a.tags' })).toBe('{{ nodes.a.tags }}')
    expect(edited('tags', { value: ['a'] }, { tags: '{{ nodes.a.tags }}' })).toEqual({ value: ['a'] })
    expect(edited('placed', { fields: { from: '{{ input.from }}' } })).toEqual({ fields: { from: '{{ input.from }}' } })
    expect(edited('tree', { path: 'last.tree' })).toBe('{{ last.tree }}')
  })

  // Fails without: the entries of a group each kept as stored but the one that was edited.
  it('writes the unedited entries of an edited group as they were', () => {
    const stored = { placed: { fields: { from: '2026-01-01', days: ' 7' } } }

    expect(edited('placed', { fields: { from: '2026-02-01', days: { value: 7 } } }, stored)).toEqual({ fields: { from: '2026-02-01', days: ' 7' } })
  })

  // Fails without: a value a text cannot say kept as an entry.
  it('keeps as an entry what its text would not say', () => {
    const held = fieldsOfArguments([said('mark', 'string', { one_of: ['{{ x }}'] })])

    expect(argumentsOfGiven(held, { mark: { value: '{{ x }}' } }, {})).toEqual({ mark: { value: '{{ x }}' } })
  })

  // Fails without: an argument emptied or removed left out.
  it('leaves out an argument that is given no more', () => {
    expect(argumentsOfGiven(FIELDS, {}, { limit: '5', extra: 'x' })).toEqual({})
  })
})
