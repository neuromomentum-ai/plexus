import { describe, expect, it } from 'vitest'
import type { InputField } from '../components/fields/inputFields'
import { inputField } from '../components/fields/testing'
import type { FieldState } from '../runInputForm'
import { changedRow, emptyRow, fieldsOfGiven, fits, givenFrom, givenState, missing, notTaken, recast, type GivenRow, type GivenState } from './given'

const TITLE = inputField('title', { required: true })
const COUNT = inputField('count', { type: 'integer' })
const TONE = inputField('tone', { values: ['warm', 'plain'] })
const TAGS = inputField('tags', { list: true })
const EXTRA = inputField('extra', { type: 'any' })
const LINES = inputField('lines', { type: 'group', list: true, fields: [inputField('item'), inputField('amount', { type: 'integer' })] })
const NOTICE = inputField('notice', { type: 'group', required: true, fields: [TITLE, COUNT] })
const OUTER = inputField('outer', { type: 'group', fields: [NOTICE] })

/** What is written of the entries once they are read, with nothing changed. */
const back = (fields: Parameters<typeof givenState>[0], stored: Record<string, unknown>): unknown => givenFrom(fields, givenState(fields, stored))

/** The state with a row of it changed. */
const changed = (state: GivenState, field: InputField, part: Partial<GivenRow>): GivenState => ({ ...state, [field.name]: changedRow(field, state[field.name]!, part) })

describe('what a called run is given, as rows and back', () => {
  // Fails without: each of the four forms of an entry read into its row and written as it was.
  it('writes back each of the four forms', () => {
    const stored = {
      title: 'Order {{ input.order }}',
      count: { value: 3 },
      tone: { value: 'warm' },
      tags: { path: 'nodes.sort.tags' },
      extra: 'any text',
      lines: { value: [{ item: 'desk', amount: 2 }] },
      outer: { fields: { notice: { fields: { title: 'Hello', count: { path: 'input.count' } } } } },
    }

    expect(back([TITLE, COUNT, TONE, TAGS, EXTRA, LINES, OUTER], stored)).toEqual(stored)
  })

  // Fails without: the side of the switch each form stands at.
  it('stands at the side its entry is of', () => {
    const state = givenState([COUNT, TAGS, EXTRA, OUTER], { count: { value: 3 }, tags: { path: 'nodes.sort.tags' }, extra: { path: 'last.text' }, outer: { path: 'nodes.sort.outer' } })

    expect(Object.values(state).map((row) => [row.side, row.path])).toEqual([
      ['fixed', ''],
      ['run', 'nodes.sort.tags'],
      ['run', 'last.text'],
      ['run', 'nodes.sort.outer'],
    ])
  })

  // Fails without: a chosen value stored for a plain text, drawn as its one piece, kept as stored until the text is another.
  it('keeps the value stored for a plain text until its text is another', () => {
    const state = givenState([TITLE], { title: { path: 'input.title' } })

    expect(state.title).toMatchObject({ side: 'fixed', text: '{{ input.title }}' })
    expect(givenFrom([TITLE], state)).toEqual({ title: { path: 'input.title' } })
    expect(givenFrom([TITLE], changed(state, TITLE, { text: 'Re: {{ input.title }}' }))).toEqual({ title: 'Re: {{ input.title }}' })
  })

  // Fails without: the side that stands written alone, whatever the other side holds.
  it('writes only the side that stands', () => {
    const state = changed(givenState([COUNT], { count: { value: 3 } }), COUNT, { side: 'run', path: 'input.count' })

    expect(givenFrom([COUNT], state)).toEqual({ count: { path: 'input.count' } })
    expect(givenFrom([COUNT], changed(state, COUNT, { side: 'fixed' }))).toEqual({ count: { value: 3 } })
    expect(givenFrom([COUNT], changed(state, COUNT, { path: '' }))).toEqual({})
  })

  // Fails without: a field left empty written as nothing, a required list and a required group too.
  it('leaves out what is left empty', () => {
    const fields = [TITLE, inputField('sizes', { type: 'number', list: true, required: true }), { ...LINES, required: true }, NOTICE, EXTRA]

    expect(back(fields, {})).toEqual({})
  })

  // Fails without: the last entry kept while a text is no number, alone, in a list and in an item, and a blank one left out.
  it('keeps the last entry while a text cannot be read as its value', () => {
    const sizes = inputField('sizes', { type: 'number', list: true })
    const typed = (field: InputField, entry: unknown, ...states: FieldState[]): unknown[] => {
      let state = givenState([field], entry === undefined ? {} : { [field.name]: entry })

      return states.map((fixed) => {
        state = changed(state, field, { fixed })

        return state[field.name]!.entry
      })
    }
    const item = (amount: string): FieldState => ({ items: [{ item: { text: 'desk' }, amount: { text: amount } }] })

    expect(typed(COUNT, { value: 12 }, { text: '12x' }, { text: '' }, { text: 'x' })).toEqual([{ value: 12 }, undefined, undefined])
    expect(typed(inputField('price', { type: 'number' }), undefined, { text: '48' }, { text: '48.' }, { text: '48.5' })).toEqual([{ value: 48 }, { value: 48 }, { value: 48.5 }])
    expect(typed(sizes, { value: [1, 2, 3] }, { values: ['1', '2x', '3'] }, { values: ['1', '', '3'] }, { values: ['1,5', '', '3'] })).toEqual([{ value: [1, 2, 3] }, { value: [1, 3] }, { value: [1.5, 3] }])
    expect(typed(LINES, { value: [{ item: 'desk', amount: 2 }] }, item('2x'), item(''))).toEqual([{ value: [{ item: 'desk', amount: 2 }] }, { value: [{ item: 'desk' }] }])
    expect(typed(inputField('extras', { type: 'any', list: true }), undefined, { values: ['1', 'x'] })).toEqual([{ value: [1, 'x'] }])
  })

  // Fails without: the path chosen on the run's side, or the entry of before, written for the fixed side that shows a text no number reads.
  it('writes nothing for a text that cannot be read once the field was turned to the run', () => {
    const typed = changed(givenState([COUNT], { count: { value: 3 } }), COUNT, { fixed: { text: '12x' } })
    const turned = changed(typed, COUNT, { side: 'run' })
    const chosen = changed(turned, COUNT, { path: 'input.count' })
    const back = changed(chosen, COUNT, { side: 'fixed' })

    expect([typed, turned, chosen, back].map((state) => givenFrom([COUNT], state))).toEqual([{ count: { value: 3 } }, {}, { count: { path: 'input.count' } }, {}])
    expect(givenFrom([COUNT], changed(back, COUNT, { fixed: { text: '12' } }))).toEqual({ count: { value: 12 } })
  })

  // Fails without: an entry a field's control cannot hold written back as it is stored.
  it.each([
    ['a text for a whole number', COUNT, { value: 'three' }],
    ['a template for a whole number', COUNT, 'Count {{ input.count }}'],
    ['a number for a text', TITLE, { value: 3 }],
    ['a fixed text that reads as a value of the run', TITLE, { value: '{{ input.title }}' }],
    ['an object for any value', EXTRA, { value: { a: 1 } }],
    ['a fixed value for a group', NOTICE, { value: { title: 'Hello' } }],
    ['fields for a text', TITLE, { fields: { a: 'b' } }],
    ['a key no field of an item names', LINES, { value: [{ item: 'desk', color: 'red' }] }],
    ['an item that is a text for a group', LINES, { value: ['x'] }],
    ['an item that is a number beside a group', LINES, { value: [{ item: 'desk' }, 3] }],
    ['no form at all', TAGS, null],
  ])('keeps as stored %s', (_, field, entry) => {
    const state = givenState([field], { [field.name]: entry })

    expect(state[field.name]!.stored).toEqual(entry)
    expect(givenFrom([field], state)).toEqual({ [field.name]: entry })
  })

  // Fails without: an empty list stored as a value drawn by its control, a list of texts, of ticks and of groups alike.
  it.each([TAGS, inputField('tones', { list: true, values: ['warm', 'plain'] }), LINES])('draws an empty list stored for $name', (field) => {
    const row = givenState([field], { [field.name]: { value: [] } })[field.name]!

    expect(row.stored).toBeUndefined()
    expect(row.fixed).toEqual(emptyRow(field).fixed)
  })

  // Fails without: an entry of a group that its fields do not name kept beside them.
  it('keeps the entries of a group that its fields do not name', () => {
    const stored = { notice: { fields: { title: 'Hello', old: { value: true } } } }
    const state = givenState([NOTICE], stored)

    expect(givenFrom([NOTICE], state)).toEqual(stored)
    expect(state.notice!.kept).toEqual({ old: { value: true } })
  })

  // Fails without: the stored entries under names the version does not have.
  it('gives the entries the version does not take', () => {
    expect(notTaken([TITLE], { title: 'a', reference: { path: 'input.id' }, urgent: { value: true } })).toEqual({ reference: { path: 'input.id' }, urgent: { value: true } })
  })
})

describe('an entry nobody touched', () => {
  const FIELDS = [
    TITLE,
    COUNT,
    inputField('price', { type: 'number' }),
    inputField('urgent', { type: 'boolean' }),
    TONE,
    TAGS,
    inputField('tones', { list: true, values: ['warm', 'plain'] }),
    inputField('sizes', { type: 'number', list: true }),
    inputField('flags', { type: 'boolean', list: true }),
    EXTRA,
    inputField('extras', { type: 'any', list: true }),
    NOTICE,
    OUTER,
    LINES,
  ]

  const ENTRIES: unknown[] = [
    '',
    'warm',
    'Order {{ input.order }}',
    { path: 'input.order' },
    { path: '' },
    ...['', 'warm', '{{ input.order }}', 3, 1.5, true, null, {}, [], ['warm'], ['x', ''], [1, 'x'], [true], [[]], [{ item: 'desk', amount: 2 }, {}], { title: 'Hello' }].map((value) => ({ value })),
    { fields: [] },
    { fields: {} },
    { fields: { old: '', count: { value: 1 }, title: { value: 'Hello' } } },
    { fields: { notice: { fields: { title: '', old: 1 } } } },
    { value: 3, more: 1 },
    null,
    3,
    [],
  ]

  // Fails without: each row's entry as it was read written until the row itself changes, in its place and at every depth.
  it.each(FIELDS)('stays as it is stored while another field is changed: $name', (field) => {
    const other = inputField('other')
    const group = inputField('group', { type: 'group', fields: [other, field] })

    for (const entry of ENTRIES) {
      const stored = { [field.name]: entry, gone: { value: 1 }, other: 'a' }
      const level = changed(givenState([other, field], stored), other, { text: 'b' })
      const inner = changed(givenState([other, group], { group: { fields: stored } }), group, { fields: level })

      expect(JSON.stringify(givenFrom([other, field], level, { gone: stored.gone }, stored))).toBe(JSON.stringify({ ...stored, other: 'b' }))
      expect(JSON.stringify(givenFrom([other, group], inner))).toBe(JSON.stringify({ group: { fields: { ...stored, other: 'b' } } }))
    }
  })

  // Fails without: an entry that stands as stored still asked for as if it gave nothing, or a group of nothing taken for one that gives.
  it.each([
    ['an empty text', { title: '', notice: { fields: { title: '' } } }, []],
    ['an empty list', { title: 'a', notice: { fields: { title: 'a' } }, tags: { value: [] } }, []],
    ['a group that gives nothing', { title: 'a', notice: { fields: [] } }, ['notice']],
  ])('is asked for only where it is no entry for the server: %s', (_, stored, asked) => {
    const fields = [TITLE, NOTICE, { ...TAGS, required: true }].filter((field) => field.name in stored)

    expect(missing(fields, givenState(fields, stored))).toEqual(asked)
  })
})

describe('the required fields a called run is not given', () => {
  // Fails without: a required group said as a whole while it gives nothing, and its own fields once it gives something.
  it('names a group left empty, and the fields of one half filled', () => {
    const of = (stored: Record<string, unknown>): string[] => missing([TITLE, COUNT, NOTICE], givenState([TITLE, COUNT, NOTICE], stored))

    expect(of({})).toEqual(['title', 'notice'])
    expect(of({ title: 'a', notice: { fields: { count: { value: 1 } } } })).toEqual(['notice.title'])
    expect(of({ title: 'a', notice: { path: 'nodes.sort.notice' } })).toEqual([])
  })

  // Fails without: a field, a list and a group that hold only a text no number reads taken for ones given nothing, or that text still counted once the field is turned to the run.
  it('asks for nothing where only a text that cannot be read stands, but for the other fields of its group', () => {
    const count = { ...COUNT, required: true }
    const lines = { ...LINES, required: true }
    const notice = { ...NOTICE, fields: [TITLE, count] }
    const fields = [count, lines, notice]
    const inner = changed(givenState(notice.fields, {}), count, { fixed: { text: '12x' } })
    const typed: [InputField, Partial<GivenRow>][] = [
      [count, { fixed: { text: '12x' } }],
      [lines, { fixed: { items: [{ item: { text: '' }, amount: { text: '2x' } }] } }],
      [notice, { fields: inner }],
    ]
    const state = typed.reduce((now, [field, part]) => changed(now, field, part), givenState(fields, {}))

    expect(missing(fields, state)).toEqual(['notice.title'])
    expect(missing(fields, changed(state, count, { side: 'run' }))).toEqual(['count', 'notice.title'])
  })

  // Fails without: a group that need not be given asked for none of its fields while it is left empty.
  it('asks nothing of a group that is left out', () => {
    expect(missing([OUTER], givenState([OUTER], {}))).toEqual([])
  })
})

describe('the rows once the version takes other fields', () => {
  // Fails without: the side that does not stand lost for a field that stays the same, or a field of another type drawn from its old row.
  it('keeps the row of a field that is the same and reads the others from what is stored', () => {
    const state = changed(givenState([COUNT, TONE], { count: { value: 3 }, tone: { value: 'warm' } }), COUNT, { side: 'run', path: 'input.count' })
    const text = inputField('tone')
    const now = recast([COUNT, text, TITLE], [COUNT, TONE], state, { count: { path: 'input.count' }, tone: { value: 'warm' }, title: 'Hello' })

    expect(now.count).toEqual(state.count)
    expect(now.tone).toMatchObject({ text: 'warm', fixed: null })
    expect(now.title!.text).toBe('Hello')
  })
})

describe('whether a value of the run may be chosen for a field', () => {
  const list = (type: string): { type: string; list: true } => ({ type, list: true })

  // Fails without: a type's own values taken, and the wider ones it takes.
  it.each([
    [TITLE, [{ type: 'integer' }, list('string'), { type: 'group' }], []],
    [TONE, [{ type: 'string' }, { type: 'boolean' }], []],
    [inputField('price', { type: 'number' }), [{ type: 'number' }, { type: 'integer' }, { type: 'any' }], [{ type: 'string' }, list('number')]],
    [COUNT, [{ type: 'integer' }, { type: 'any' }], [{ type: 'number' }, { type: 'string' }]],
    [TAGS, [list('string'), { type: 'any' }], [{ type: 'string' }, list('integer')]],
    [NOTICE, [{ type: 'group' }, { type: 'any' }], [list('group'), { type: 'string' }]],
    [LINES, [list('group')], [{ type: 'group' }]],
    [EXTRA, [{ type: 'boolean' }, list('group')], []],
  ])('of $name', (field, takes, refuses) => {
    expect(takes.filter((row) => !fits(row, field))).toEqual([])
    expect(refuses.filter((row) => fits(row, field))).toEqual([])
  })
})

describe('the fields as a form names them', () => {
  // Fails without: a kept text's field named inside a group.
  it('names each field, a group with its own under it', () => {
    expect(fieldsOfGiven([COUNT, NOTICE]).map((field) => [field.key, field.label, field.fields?.map((inner) => inner.key)])).toEqual([
      ['count', 'count', undefined],
      ['notice', 'notice', ['title', 'count']],
    ])
  })
})
