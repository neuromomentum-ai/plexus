import { describe, expect, it } from 'vitest'
import type { InputField } from './components/fields/inputFields'
import { alsoGivenParts, changedPaths, formFieldsOf, inputFrom, itemAdded, itemMoved, itemRemoved, stateFrom, under, unshown, untouchedAsRead, type FormState, type ItemsState } from './runInputForm'

const field = (name: string, more: Partial<InputField> = {}): InputField => ({ name, type: 'string', list: false, required: false, values: [], fields: [], ...more })

/** The fields of "Run order-note now". */
const ORDER_NOTE = [field('order', { type: 'integer', required: true }), field('tone', { values: ['warm', 'plain'] }), field('tags', { list: true })]

/** The fields of "Run tenders now". */
const TENDERS = [
  field('notice', { type: 'group', required: true, fields: [field('title', { required: true }), field('value', { type: 'number' }), field('above_threshold', { type: 'boolean' })] }),
  field('documents', { list: true }),
]

/** The news example: a list of groups. */
const listOf = (state: FormState): ItemsState => state.items as ItemsState
const items = (required: boolean): InputField[] => [field('items', { type: 'group', list: true, required, fields: [field('title', { required: true }), field('link')] })]

describe('inputFrom', () => {
  // Fails without: a box's text written by the field's type, so a whole number would go as the text "1042".
  it('writes each type as the run takes it', () => {
    const fields = [
      ...ORDER_NOTE,
      field('ready', { type: 'boolean' }),
      field('late', { type: 'boolean' }),
      field('counts', { type: 'integer', list: true }),
      field('marks', { type: 'boolean', list: true }),
      field('price', { type: 'number' }),
    ]
    const state: FormState = {
      order: { text: '1042' },
      tone: { choice: 'warm' },
      tags: { values: ['late', 'fragile'] },
      ready: { choice: 'true' },
      late: { choice: 'false' },
      counts: { values: ['1', '2'] },
      marks: { values: ['true', 'false'] },
      price: { text: '-3.25' },
    }

    expect(inputFrom(fields, state)).toEqual({ order: 1042, tone: 'warm', tags: ['late', 'fragile'], ready: true, late: false, counts: [1, 2], marks: [true, false], price: -3.25 })
  })

  // Fails without: the comma read as a decimal mark, or a box that reads as no number dropped instead of sent for the server to name.
  it('reads a point or a comma as the decimal mark and sends what reads as no number as typed', () => {
    const fields = [field('value', { type: 'number' })]

    expect(inputFrom(fields, { value: { text: '184000,50' } })).toEqual({ value: 184000.5 })
    expect(inputFrom(fields, { value: { text: '184000.50' } })).toEqual({ value: 184000.5 })
    expect(inputFrom(fields, { value: { text: 'abc' } })).toEqual({ value: 'abc' })
  })

  // Fails without: a number with an exponent, as a start may hold it, read as a number and not sent as its text.
  it('reads a number written with an exponent as that number, and a comma still as the decimal mark', () => {
    const fields = [field('value', { type: 'number' })]

    expect(inputFrom(fields, { value: { text: '1e-7' } })).toEqual({ value: 1e-7 })
    expect(inputFrom(fields, { value: { text: '2,5E+3' } })).toEqual({ value: 2500 })
    expect(inputFrom(fields, { value: { text: '1,000' } })).toEqual({ value: 1 })
  })

  // Fails without: a whole-number box read with a decimal mark, so `1,000` goes as 1 and the server takes it.
  it('reads a whole-number box as a number only where it is digits alone, with a minus', () => {
    const fields = [field('order', { type: 'integer' }), field('counts', { type: 'integer', list: true })]
    const given = (text: string): unknown => inputFrom(fields, { order: { text }, counts: { values: [text] } })

    for (const text of ['1,000', '3.5', '3.0']) {
      expect(given(text)).toEqual({ order: text, counts: [text] })
    }
    expect(given('12')).toEqual({ order: 12, counts: [12] })
    expect(given(' -4 ')).toEqual({ order: -4, counts: [-4] })
  })

  // Fails without: an empty optional box sent as '' or a group sent with nothing in it, which the run would then hold.
  it('gives nothing for an optional field left empty and an optional group whose fields are all empty', () => {
    const fields = [field('note'), field('value', { type: 'number' }), field('tone', { values: ['warm'] }), field('tags', { list: true }), field('notice', { type: 'group', fields: [field('title', { required: true }), field('ready', { type: 'boolean' })] })]
    const state: FormState = { note: { text: '' }, value: { text: '' }, tone: { choice: '' }, tags: { values: [] }, notice: { group: { title: { text: '' }, ready: { choice: '' } } } }

    expect(inputFrom(fields, state)).toEqual({})
  })

  // Fails without: a required text left empty sent as '', so the server never says "is required" under its box.
  it('gives nothing for a required text left empty, so the server says it is required, and a required group with what it holds', () => {
    expect(inputFrom(TENDERS, { notice: { group: { title: { text: '' }, value: { text: '' }, above_threshold: { choice: '' } } }, documents: { values: [] } })).toEqual({ notice: {} })
  })

  // Fails without: a chat trigger's own text, left empty, not given, so a chat run started with no words is refused.
  it("gives a chat trigger's own text left empty as an empty text", () => {
    const fields = formFieldsOf({ trigger: 'trigger.chat', fields: [{ name: 'text', type: 'string', required: true }, { name: 'locale', type: 'string', required: true }] })!

    expect(inputFrom(fields, { text: { text: '' }, locale: { text: '' } })).toEqual({ text: '' })
  })

  // Fails without: a field whose type nobody named written as a text always, so the number of a record's total goes as "7".
  it('gives a field of any type as a number where it reads as one, else as a text', () => {
    const fields = [field('total', { type: 'any' })]

    expect(inputFrom(fields, { total: { text: '7' } })).toEqual({ total: 7 })
    expect(inputFrom(fields, { total: { text: 'seven' } })).toEqual({ total: 'seven' })
  })

  // Fails without: the ticks written as the values that are not ticked, or as nothing where none is.
  it('gives the values ticked as a list, an empty one for none', () => {
    const fields = [field('changed', { list: true, values: ['status', 'total'] })]

    expect(inputFrom(fields, { changed: { ticked: ['total'] } })).toEqual({ changed: ['total'] })
    expect(inputFrom(fields, { changed: { ticked: [] } })).toEqual({ changed: [] })
  })

  // Fails without: a stored key that no field names dropped at a save, so a time loses what the form does not show.
  it('keeps every stored key that no field names, as it was', () => {
    expect(inputFrom(ORDER_NOTE, { order: { text: '7' }, tone: { choice: '' }, tags: { values: [] } }, { order: 1, locale: 'lt', extra: { a: [1] } })).toEqual({
      order: 7,
      locale: 'lt',
      extra: { a: [1] },
    })
  })
})

describe('inputFrom: a list of groups', () => {
  const item = (title: string, link = ''): FormState => ({ title: { text: title }, link: { text: link } })

  // Fails without: an item nobody filled sent as an item with an empty title, which the server refuses.
  it('gives the items in their order and leaves out an item whose fields are all empty', () => {
    expect(inputFrom(items(false), { items: { items: [item('A'), item(''), item('B', 'x')] } })).toEqual({ items: [{ title: 'A' }, { title: 'B', link: 'x' }] })
  })

  // Fails without: an emptied list of groups written alike whether it is required or not.
  it('gives an emptied list of groups as an empty list where it is required, and nothing where it is not', () => {
    expect(inputFrom(items(true), { items: { items: [item('')] } })).toEqual({ items: [] })
    expect(inputFrom(items(false), { items: { items: [] } })).toEqual({})
  })

  // Fails without: an item's keys that no field names kept with the state, so they are lost, or follow another item after a move.
  it("keeps an item's unnamed stored keys inside that item, after a move too", () => {
    const stored = { items: [{ title: 'A', seen: true }, { title: 'B' }] }
    const moved = itemMoved(listOf(stateFrom(items(false), stored)), 0, 1)

    expect(inputFrom(items(false), stateFrom(items(false), stored), stored)).toEqual(stored)
    expect(inputFrom(items(false), { items: moved })).toEqual({ items: [{ title: 'B' }, { title: 'A', seen: true }] })
  })
})

describe('stateFrom', () => {
  // Fails without: a stored input read into boxes that write another input back, so opening and saving a time changes it.
  it('gives back the state that wrote an input', () => {
    const fields = [...ORDER_NOTE, ...TENDERS, field('ready', { type: 'boolean' }), field('total', { type: 'any' }), field('changed', { list: true, values: ['a', 'b'] }), ...items(false)]
    const state: FormState = {
      order: { text: '1042' },
      tone: { choice: 'plain' },
      tags: { values: ['late'] },
      notice: { group: { title: { text: 'Road' }, value: { text: '184000.5' }, above_threshold: { choice: 'false' } } },
      documents: { values: [] },
      ready: { choice: 'true' },
      total: { text: 'seven' },
      changed: { ticked: ['b'] },
      items: { items: [{ title: { text: 'A' }, link: { text: '' } }] },
    }

    expect(stateFrom(fields, inputFrom(fields, state))).toEqual(state)
  })

  // Fails without: a required choice with no stored value started at its first value, which nobody chose.
  it('gives a required choice the input does not hold no choice', () => {
    const fields = [field('tone', { values: ['warm', 'plain'], required: true }), field('urgent', { type: 'boolean', required: true }), field('count', { type: 'integer' })]

    expect(stateFrom(fields, { count: 3 })).toEqual({ tone: { choice: '' }, urgent: { choice: '' }, count: { text: '3' } })
  })

  // Fails without: an untouched required choice written at a value, or an optional group holding one written at all.
  it('writes nothing for a required choice left unchosen, nor for an optional group it leaves empty', () => {
    const fields = [field('urgent', { type: 'boolean', required: true }), field('meta', { type: 'group', fields: [field('mood', { values: ['a', 'b'], required: true })] })]

    expect(inputFrom(fields, stateFrom(fields, {}))).toEqual({})
  })
})

describe('items', () => {
  const fields = items(false)

  // Fails without: an added item that is not empty, or a move or a removal that leaves an item's kept keys behind.
  it('adds an empty item, and moves and removes an item with its kept keys', () => {
    const start = listOf(stateFrom(fields, { items: [{ title: 'A', seen: 1 }, { title: 'B' }] }))
    const added = itemAdded(fields[0]!, start)

    expect(added.items[2]).toEqual({ title: { text: '' }, link: { text: '' } })
    expect(inputFrom(fields, { items: itemRemoved(added, 1) })).toEqual({ items: [{ title: 'A', seen: 1 }] })
    expect(inputFrom(fields, { items: itemRemoved(start, 0) })).toEqual({ items: [{ title: 'B' }] })
  })
})

describe('untouchedAsRead', () => {
  // Fails without: a stored empty text the person did not touch dropped by the save, where it is written back as stored.
  it('writes back a stored empty text the person did not touch', () => {
    const fields = [field('note', { required: true })]
    const written = inputFrom(fields, stateFrom(fields, { note: '' }))

    untouchedAsRead(fields, written, { note: '' }, [])
    expect(written).toEqual({ note: '' })
  })

  // Fails without: a stored item that is no group kept in its place, so the edit of another item does not drop it.
  it('writes back a stored item that is no group where the person edits another item', () => {
    const stored = { items: ['x', { title: 'b' }] }
    const read = stateFrom(items(false), stored)
    const list = listOf(read)
    const edited: FormState = { items: { ...list, items: [list.items[0]!, { ...list.items[1]!, title: { text: 'c' } }] } }
    const written = inputFrom(items(false), edited, stored)

    untouchedAsRead(items(false), written, stored, changedPaths(read, edited))
    expect(written).toEqual({ items: ['x', { title: 'c' }] })
  })
})

describe('a field named like a member of every object', () => {
  const fields = ['toString', 'constructor', 'valueOf', '__proto__'].map((name) => field(name))

  // Fails without: a field's stored value read as the stored object's own key, not one its prototype holds.
  it('opens a new form with each such field empty, and gives the run nothing for them', () => {
    const state = stateFrom(fields, {})

    expect(fields.map((one) => state[one.name])).toEqual([{ text: '' }, { text: '' }, { text: '' }, { text: '' }])
    expect(JSON.stringify(inputFrom(fields, state))).toBe('{}')
  })

  // Fails without: a field's value written as an own key, where an assignment to __proto__ sets the prototype instead.
  it('reads and writes each such field as an own key, as any other name', () => {
    const stored = JSON.parse('{"toString":"a","constructor":"b","valueOf":"c","__proto__":"d"}') as Record<string, unknown>
    const written = inputFrom(fields, stateFrom(fields, stored))

    expect(JSON.stringify(written)).toBe('{"toString":"a","constructor":"b","valueOf":"c","__proto__":"d"}')
    expect(Object.getPrototypeOf(written)).toBe(Object.prototype)

    const back = inputFrom(fields, stateFrom(fields, {}))
    untouchedAsRead(fields, back, stored, [])
    expect(JSON.stringify(back)).toBe('{"toString":"a","constructor":"b","valueOf":"c","__proto__":"d"}')
  })
})

describe('unshown and under', () => {
  // Fails without: the keys the form does not draw going unnamed, so a person saves what they cannot see without knowing.
  it('names every stored key that no field names, inside a group and an item by its path', () => {
    const stored = { order: 1, locale: 'lt', notice: { title: 'x', source: 'feed' }, items: [{ title: 'A' }, { title: 'B', seen: true }], customer: 5 }

    expect(unshown([...ORDER_NOTE, ...TENDERS, ...items(false)], stored)).toEqual(['locale', 'notice.source', 'items.1.seen', 'customer'])
  })

  // Fails without: the problems of the input not read out of the server's answer, or read with their prefix still on.
  it('gives the entries under a prefix with the prefix taken off', () => {
    expect(under({ 'input.order': ['x'], input: ['y'], 'name': ['z'] }, 'input.')).toEqual({ order: ['x'] })
  })
})

describe('alsoGivenParts', () => {
  const words = (keys: string[], place: 'box' | 'form'): string => (alsoGivenParts(keys, place) ?? []).map((part) => part.text).join('')

  // Fails without: the other keys' line, so a key the box or the form does not draw goes with the run unnamed.
  it('names the keys a box or a form does not show, each key in the code face', () => {
    expect(alsoGivenParts([], 'box')).toBeNull()
    expect(words(['items'], 'box')).toBe('The run is also given items, which this box does not show.')
    expect(words(['items', 'ready'], 'form')).toBe('The run is also given items and ready, which this form does not show.')
    expect(words(['a', 'b', 'c'], 'box')).toBe('The run is also given a, b and c, which this box does not show.')

    const parts = alsoGivenParts(['a', 'b', 'c'], 'form')!
    expect(parts.filter((part) => part.code).map((part) => part.text)).toEqual(['a', 'b', 'c'])
  })
})

describe('formFieldsOf', () => {
  // Fails without: the stored list read into fields, so a form would be drawn of `one_of` it cannot read, or none at all.
  it('reads the stored list of what a version takes, and none where it names no field', () => {
    expect(formFieldsOf({ fields: [{ name: 'tone', type: 'string', one_of: ['warm', 'plain'] }] })).toEqual([field('tone', { values: ['warm', 'plain'] })])
    expect(formFieldsOf({ fields: null })).toBeNull()
    expect(formFieldsOf({ fields: [] })).toBeNull()
    expect(formFieldsOf(null)).toBeNull()
    expect(formFieldsOf(undefined)).toBeNull()
  })
})
