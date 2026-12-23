import { describe, expect, it } from 'vitest'
import {
  LEVELS,
  TYPES,
  added,
  faults,
  lines,
  listed,
  moved,
  newField,
  reasonSentence,
  schemaOf,
  stored,
  typesAt,
  valueFault,
  withRequired,
  withType,
  withoutStored,
  type Answer,
  type AnswerField,
} from './answer'
import { news } from '../testing'

/** A `decide` node as a host's live flow stores it, its keys by code unit. */
const decide = {
  additionalProperties: false,
  properties: {
    kind: { enum: ['answer', 'decline', 'escalate', 'clarify', 'greet', 'other'], type: 'string' },
    lang: { enum: ['lt', 'en'], type: 'string' },
    subject: { type: 'string' },
    text: { type: 'string' },
  },
  required: ['kind', 'lang', 'text', 'subject'],
  type: 'object',
}

const field = (name: string, more: Partial<AnswerField> = {}): AnswerField => ({ name, type: 'string', required: true, what: '', values: [], fields: [], also: {}, each: {}, ...more })

const object = (properties: unknown, more: Record<string, unknown> = {}): Record<string, unknown> => ({ type: 'object', properties, ...more })

const text = { type: 'string' }

function answerOf(value: unknown): Answer {
  const result = listed(value)

  if ('reason' in result) {
    throw new Error(`not listed: ${result.reason}`)
  }

  return result
}

const reasonOf = (value: unknown): string | null => {
  const result = listed(value)

  return 'reason' in result ? result.reason : null
}

const names = (fields: AnswerField[]): string[] => fields.map((one) => one.name)

/** A field as the rows hold it: with a key of its own, which no edit may lose and no schema holds. */
interface Keyed extends AnswerField {
  key: number
  fields: Keyed[]
}

const keyed = (key: number, name: string, more: Partial<Keyed> = {}): Keyed => ({ ...field(name), key, fields: [], ...more })

describe('listed', () => {
  // Fails without: the names of required read first, in their order, and a key of the top kept beside the rows
  it('reads the decide node in the order of required, and keeps the other keys beside the rows', () => {
    const { fields, also } = answerOf(decide)

    expect(fields).toEqual([field('kind', { values: ['answer', 'decline', 'escalate', 'clarify', 'greet', 'other'] }), field('lang', { values: ['lt', 'en'] }), field('text'), field('subject')])
    expect(also).toEqual({ additionalProperties: false })
  })

  // Fails without: description read as what a field is, and an enum on a number and a whole number read a value a text
  it('reads what a field is, and the values of a number and of a whole number as texts', () => {
    const value = object({ score: { type: 'number', description: 'How sure', enum: [0.5, 1, 1e21] }, count: { type: 'integer', enum: [1, -2] } }, { required: ['score', 'count'] })

    expect(answerOf(value).fields).toEqual([field('score', { type: 'number', what: 'How sure', values: ['0.5', '1', '1e+21'] }), field('count', { type: 'integer', values: ['1', '-2'] })])
  })

  // Fails without: an object with properties read as a group and an array of such as a list of groups, down to the third level
  it('reads a group and a list of groups, three levels deep', () => {
    const value = object({ notice: object({ inner: object({ leaf: text }, { required: ['leaf'] }) }), items: { type: 'array', items: object({ link: text }, { required: ['link'] }) } }, { required: ['items'] })

    expect(answerOf(value).fields).toEqual([
      field('items', { type: 'group[]', fields: [field('link')] }),
      field('notice', { type: 'group', required: false, fields: [field('inner', { type: 'group', required: false, fields: [field('leaf')] })] }),
    ])
  })

  // Fails without: a required that is absent or empty read as none required, at each level
  it.each([
    ['absent', {}],
    ['empty', { required: [] }],
  ])('reads every field as not required, by name, where required is %s, at the top and in a group', (_, more) => {
    const { fields } = answerOf(object({ b: text, g: object({ y: text, x: text }, more), a: text }, more))

    expect(fields.map((one) => [one.name, one.required])).toEqual([
      ['a', false],
      ['b', false],
      ['g', false],
    ])
    expect(fields[2]!.fields.map((one) => [one.name, one.required])).toEqual([
      ['x', false],
      ['y', false],
    ])
  })

  // Fails without: the rows ordered by required at each level, never by the order of properties
  it('reads required in another order than properties, at the top and in a group', () => {
    const { fields } = answerOf(object({ a: text, b: text, c: object({ p: text, q: text }, { required: ['q', 'p'] }) }, { required: ['c', 'a'] }))

    expect(names(fields)).toEqual(['c', 'a', 'b'])
    expect(names(fields[0]!.fields)).toEqual(['q', 'p'])
  })

  // Fails without: each key the rows do not hold kept in also of the top, of a field and of a group, and in each of a list's items
  it('keeps the keys the rows do not draw beside the field they stand on', () => {
    const value = {
      $schema: 'https://json-schema.org/draft/2020-12/schema',
      type: 'object',
      additionalProperties: false,
      properties: {
        when: { type: 'string', format: 'date', description: 'When it happened' },
        tags: { type: 'array', minItems: 1, items: { type: 'string', format: 'email', enum: ['a'] } },
        flag: { type: 'boolean', enum: [true] },
        listed: { type: 'array', enum: [['a']], items: text },
        notice: { type: 'object', additionalProperties: false, enum: [{}], properties: { n: { type: 'number', minimum: 0 } } },
        items: { type: 'array', maxItems: 3, items: { type: 'object', additionalProperties: false, properties: { link: text } } },
        size: { type: 'integer', description: 3 },
      },
    }
    const answer = answerOf(value)
    const kept = Object.fromEntries(answer.fields.map((one) => [one.name, { also: one.also, each: one.each }]))

    expect(answer.also).toEqual({ $schema: 'https://json-schema.org/draft/2020-12/schema', additionalProperties: false })
    expect(kept).toEqual({
      when: { also: { format: 'date' }, each: {} },
      tags: { also: { minItems: 1 }, each: { format: 'email', enum: ['a'] } },
      flag: { also: { enum: [true] }, each: {} },
      listed: { also: { enum: [['a']] }, each: {} },
      notice: { also: { additionalProperties: false, enum: [{}] }, each: {} },
      items: { also: { maxItems: 3 }, each: { additionalProperties: false } },
      size: { also: { description: 3 }, each: {} },
    })
    expect(answer.fields.find((one) => one.name === 'notice')!.fields).toEqual([field('n', { type: 'number', required: false, also: { minimum: 0 } })])
    expect(answer.fields.find((one) => one.name === 'when')!.what).toBe('When it happened')
  })

  // Fails without: an array of a simple type read as a list of it
  it('reads a list of each simple type', () => {
    const value = object(
      {
        tags: { type: 'array', items: { type: 'string' } },
        scores: { type: 'array', items: { type: 'number' } },
        counts: { type: 'array', items: { type: 'integer' } },
        flags: { type: 'array', items: { type: 'boolean' } },
      },
      { required: ['tags'] },
    )

    expect(answerOf(value).fields).toEqual([
      field('tags', { type: 'string[]' }),
      field('counts', { type: 'integer[]', required: false }),
      field('flags', { type: 'boolean[]', required: false }),
      field('scores', { type: 'number[]', required: false }),
    ])
  })

  // Fails without: the fields that are not required sorted by code unit, never by locale
  it('puts the fields that are not required after the required, by code unit', () => {
    const value = object({ b: { type: 'number' }, a: { type: 'boolean' }, Z: { type: 'integer' }, c: text }, { required: ['c'] })

    expect(answerOf(value).fields.map((one) => [one.name, one.required])).toEqual([
      ['c', true],
      ['Z', false],
      ['a', false],
      ['b', false],
    ])
  })

  // Fails without: properties stored as [] read as no property, as an empty object arrives from the server, at the top and in a group
  it('reads an object of no property, stored as {} or as [], with no row, and a group of no field the same', () => {
    expect(listed(object({}))).toEqual({ fields: [], also: {} })
    expect(listed(object([]))).toEqual({ fields: [], also: {} })
    expect(answerOf(object({ g: object([]) })).fields).toEqual([field('g', { type: 'group', required: false })])
  })

  // Fails without: a text's values kept as they are where One of keeps them
  it('keeps a value with a space inside it, as it is', () => {
    expect(answerOf(object({ a: { type: 'string', enum: ['two words'] } })).fields[0]!.values).toEqual(['two words'])
  })

  // Fails without: a text's enum refused where One of would not keep its values as they are
  it.each([
    ['a repeated value', ['x', 'x']],
    ['a value with a line break', ['x', 'two\nlines']],
    ['a value with a carriage return', ['two\rlines']],
    ['a value with a space before it', [' x']],
    ['a value with a space after it', ['x ']],
    ['an empty value', ['x', '']],
  ])('does not read a text holding %s, which One of could not keep as it is', (_, values) => {
    expect(reasonOf(object({ a: { type: 'string', enum: values } }))).toBe('the property a holds enum')
  })

  it.each([
    // Fails without: anyOf refused before the type is read
    ['anyOf on the first level', { a: { anyOf: [text, { type: 'null' }] } }, 'the property a holds anyOf'],
    // Fails without: oneOf refused where a type stands beside it
    ['oneOf on the first level', { a: { type: 'string', oneOf: [text] } }, 'the property a holds oneOf'],
    // Fails without: $ref refused, never kept as a key the rows do not draw
    ['$ref on the first level', { a: { $ref: '#/$defs/a' } }, 'the property a holds $ref'],
    // Fails without: a group's fields read with their path, down to the third level
    ['anyOf on the third level', { g: object({ h: object({ x: { anyOf: [] } }) }) }, 'the property g › h › x holds anyOf'],
    // Fails without: a list of groups' fields read with the path of the list
    ['oneOf on the third level, in a list of groups', { l: { type: 'array', items: object({ h: object({ x: { oneOf: [] } }) }) } }, 'the property l › h › x holds oneOf'],
    // Fails without: $ref refused on the third level
    ['$ref on the third level', { g: object({ h: object({ x: { $ref: '#' } }) }) }, 'the property g › h › x holds $ref'],
    // Fails without: a list's items refused for $ref
    ["$ref on a list's items", { a: { type: 'array', items: { $ref: '#/$defs/a' } } }, 'the property a holds $ref'],
    // Fails without: a type that is a list of types refused
    ['a type that is a list', { a: { type: ['string', 'null'] } }, 'the property a is of more than one type'],
    // Fails without: a type the rows do not offer refused by its name
    ['null as a type', { a: { type: 'null' } }, 'the property a is of the type null'],
    // Fails without: an object with no properties refused, never read as a group
    ['an object with no properties', { a: { type: 'object' } }, 'the property a is of the type object'],
    // Fails without: an object whose properties is a list that is not empty refused
    ['an object whose properties are a list', { a: { type: 'object', properties: [text] } }, 'the property a is of the type object'],
    // Fails without: a list whose items are lists refused
    ['a list of lists', { a: { type: 'array', items: { type: 'array', items: text } } }, 'the property a is a list of lists'],
    // Fails without: a list with no items refused
    ['a list with no items', { a: { type: 'array' } }, 'the property a lists what the list cannot show'],
    // Fails without: a list of objects with no properties refused
    ['a list of objects with no properties', { a: { type: 'array', items: { type: 'object' } } }, 'the property a lists what the list cannot show'],
    // Fails without: a group refused on the third level
    ['a group on the third level, with a field', { g: object({ h: object({ i: object({ x: text }) }) }) }, 'the property g › h › i is a group on the third level'],
    // Fails without: the level read before the fields, so a group of no field on the third level is refused
    ['a group on the third level, with none', { g: object({ h: object({ i: object({}) }) }) }, 'the property g › h › i is a group on the third level'],
    // Fails without: a list of groups refused on the third level
    ['a list of groups on the third level', { g: object({ h: object({ i: { type: 'array', items: object({ x: text }) } }) }) }, 'the property g › h › i is a list of groups on the third level'],
    // Fails without: required of a group naming a field checked
    ['required naming a stranger in a group', { g: object({ a: text }, { required: ['b'] }) }, 'the property g requires b, which is no field of it'],
    // Fails without: required of a list of groups' items naming a field checked
    ['required naming a stranger in a list of groups', { l: { type: 'array', items: object({ a: text }, { required: ['b'] }) } }, 'the property l requires b, which is no field of it'],
    // Fails without: required of a group that is no list refused
    ['required of a group that is a text', { g: object({ a: text }, { required: 'a' }) }, 'the property g requires what is no list of its fields'],
    // Fails without: required of a group naming a field twice refused
    ['required of a group naming a field twice', { g: object({ a: text }, { required: ['a', 'a'] }) }, 'the property g requires what is no list of its fields'],
    // Fails without: a number's enum read only where every value is a number
    ['an enum of mixed kinds on a number', { a: { type: 'number', enum: [1, 'x'] } }, 'the property a holds enum'],
    // Fails without: a whole number's enum read only where every value is a whole number
    ['an enum on a whole number holding 1.5', { a: { type: 'integer', enum: [1, 1.5] } }, 'the property a holds enum'],
    // Fails without: a text's enum read only where every value is a text
    ['an enum of mixed kinds on a text', { a: { type: 'string', enum: ['x', 2] } }, 'the property a holds enum'],
    // Fails without: an empty enum refused
    ['an empty enum', { a: { type: 'string', enum: [] } }, 'the property a holds enum'],
    // Fails without: an enum that is no list refused
    ['an enum that is no list', { a: { type: 'number', enum: 1 } }, 'the property a holds enum'],
    // Fails without: a property that is no object refused
    ['a property that is a string', { a: 'string' }, 'the property a is not an object'],
    // Fails without: a property with no type refused
    ['a property with no type', { a: {} }, 'the property a says no type'],
  ])('does not read %s', (_, properties, reason) => {
    expect(reasonOf(object(properties))).toBe(reason)
  })

  // Fails without: required at the top naming a property checked
  it('does not read required naming a stranger at the top', () => {
    expect(reasonOf(object({ a: text }, { required: ['a', 'b'] }))).toBe('required names b, which is no property')
  })

  // Fails without: the fields read in the order of the rows, depth first, a field's own reason before those of its fields
  it('names the first reason by the order of the rows, a group before its fields', () => {
    expect(reasonOf(object({ a: { type: 'thing' }, b: object({ c: { type: 'nothing' } }) }, { required: ['b'] }))).toBe('the property b › c is of the type nothing')
    expect(reasonOf(object({ g: object({ x: { type: 'thing' } }, { required: ['y'] }) }))).toBe('the property g requires y, which is no field of it')
  })

  it.each([
    // Fails without: properties that are a list refused at the top
    ['properties a list', { type: 'object', properties: [text] }],
    // Fails without: an answer with no properties refused
    ['properties absent', { type: 'object' }],
    // Fails without: an answer that is no object refused
    ['the type no object', { type: 'array', properties: { a: text } }],
    // Fails without: an answer with no type refused
    ['no type', { properties: { a: text } }],
    // Fails without: required at the top that is no list refused
    ['required no list', object({ a: text }, { required: 'a' })],
    // Fails without: required at the top naming one twice refused
    ['required naming one twice', object({ a: text }, { required: ['a', 'a'] })],
    // Fails without: required at the top holding what is no name refused
    ['required holding no string', object({ a: text }, { required: [1] })],
    // Fails without: a list read as no answer
    ['a list', [{ type: 'object' }]],
    // Fails without: a text read as no answer
    ['a string', 'object'],
    // Fails without: null read as no answer
    ['null', null],
  ])('does not read %s', (_, value) => {
    expect(reasonOf(value)).toBe('it is not an object of properties')
  })

  // Fails without: names read from their own entries and written through Object.fromEntries, at each level
  it('keeps names such as __proto__ and constructor, through the round trip, at each level', () => {
    const value = JSON.parse(
      '{"type":"object","properties":{"__proto__":{"type":"object","properties":{"__proto__":{"type":"object","properties":{"__proto__":{"type":"string","enum":["a"]},"constructor":{"type":"number"}},"required":["__proto__"]}},"required":["__proto__"]},"toString":{"__proto__":2,"type":"array","items":{"__proto__":1,"type":"boolean"}}},"required":["toString","__proto__"],"__proto__":{"x":1}}',
    ) as Record<string, unknown>
    const answer = answerOf(value)

    expect(names(answer.fields)).toEqual(['toString', '__proto__'])
    expect(names(answer.fields[1]!.fields[0]!.fields)).toEqual(['__proto__', 'constructor'])
    expect(Object.hasOwn(answer.also, '__proto__')).toBe(true)
    expect(Object.hasOwn(answer.fields[0]!.also, '__proto__')).toBe(true)
    expect(Object.hasOwn(answer.fields[0]!.each, '__proto__')).toBe(true)

    const back = schemaOf(answer)!
    /** An own key's value, never one the prototype answers for `__proto__`. */
    const own = (holder: unknown, key: string): Record<string, unknown> => Object.getOwnPropertyDescriptor(holder, key)!.value as Record<string, unknown>
    const properties = own(back, 'properties')
    const second = own(own(own(properties, '__proto__'), 'properties'), '__proto__')

    expect(back).toEqual(value)
    expect(Object.getPrototypeOf(back)).toBe(Object.prototype)
    expect(Object.hasOwn(back, '__proto__')).toBe(true)
    expect(Object.keys(properties)).toEqual(['toString', '__proto__'])
    expect(Object.keys(own(second, 'properties'))).toEqual(['__proto__', 'constructor'])
    expect(own(second, 'required')).toEqual(['__proto__'])
    expect(Object.hasOwn(own(own(properties, 'toString'), 'items'), '__proto__')).toBe(true)
  })
})

describe('schemaOf', () => {
  // Fails without: at each level also first, then type, description, enum, items with each first, properties, and required in the rows' order
  it.each([
    ['the news answer', news.schema],
    [
      'an answer with every part',
      {
        additionalProperties: false,
        type: 'object',
        properties: {
          when: { format: 'date', type: 'string', description: 'When it happened', enum: ['today', 'later'] },
          score: { type: 'number', enum: [1, 2.5] },
          tags: { minItems: 1, type: 'array', description: 'Its tags', items: { format: 'email', type: 'string' } },
          notice: { additionalProperties: false, type: 'object', description: 'A notice', properties: { count: { type: 'integer', enum: [1] }, note: text }, required: ['count'] },
          items: { type: 'array', items: { additionalProperties: false, type: 'object', properties: { seen: { type: 'boolean' } } } },
        },
        required: ['when', 'score', 'tags', 'notice', 'items'],
      },
    ],
  ])('writes back %s key for key, in the order it writes', (_, value) => {
    expect(JSON.stringify(schemaOf(answerOf(value)))).toBe(JSON.stringify(value))
  })

  // Fails without: every key that is read written back, whatever order it was stored in
  it.each([
    ['the decide node, its keys by code unit', decide],
    ['properties in another order than required', object({ a: text, b: { type: 'array', items: { type: 'integer' } }, c: object({ y: text, x: text }, { required: ['x'] }) }, { required: ['c', 'a'] })],
  ])('writes back %s as the same keys and values', (_, value) => {
    expect(schemaOf(answerOf(value))).toEqual(value)
  })

  // Fails without: the marks of an empty required, an empty description and a repeated number, read and written back.
  it('writes an empty required, an empty description and a repeated number back as stored', () => {
    const value = object(
      {
        g: object({ x: { type: 'string', description: '' } }, { required: [] }),
        l: { type: 'array', items: object({ y: text }, { required: [] }) },
        n: { type: 'number', description: '', enum: [1, 1, 2] },
      },
      { required: [] },
    )

    expect(schemaOf(answerOf(value))).toStrictEqual(value)
  })

  // Fails without: a group stored with properties [] read, and written as an object.
  it('writes a group of no field stored with properties [] as an object', () => {
    expect(schemaOf(answerOf(object({ g: { type: 'object', properties: [] } })))).toStrictEqual(object({ g: object({}) }))
  })

  // Fails without: an edited part written as ever, whatever shape the stored one had.
  it('writes an edited One of without its repeats', () => {
    const answer = answerOf(object({ n: { type: 'integer', enum: [1, 1] } }))
    const [n] = answer.fields

    expect(schemaOf({ ...answer, fields: [{ ...n!, values: ['1', '1', '3'] }] })).toEqual(object({ n: { type: 'integer', enum: [1, 3] } }))
  })

  // Fails without: withType dropping the mark of an empty required with the fields it stood for.
  it('gives a group made anew no empty required of the one before it', () => {
    const [group] = answerOf(object({ g: object({ x: text }, { required: [] }) })).fields
    const again = withType(withType(group!, 'string'), 'group')

    expect(schemaOf({ fields: [{ ...again, fields: [field('x', { required: false })] }], also: {} })).toEqual(object({ g: object({ x: text }) }))
  })

  // Fails without: a number's values written as numbers, and a text's as One of keeps them, trimmed, without empties or repeats
  it("writes the values of a number and a whole number as numbers, and a text's trimmed, without empties or repeats", () => {
    const answer = { fields: [field('a', { type: 'number', values: ['1.5', ' 2 '] }), field('b', { type: 'integer', values: ['3'] }), field('c', { values: [' x ', '', 'x', 'y'] }), field('d', { values: ['', ' '] })], also: {} }

    expect(schemaOf(answer)).toEqual(
      object({ a: { type: 'number', enum: [1.5, 2] }, b: { type: 'integer', enum: [3] }, c: { type: 'string', enum: ['x', 'y'] }, d: text }, { required: ['a', 'b', 'c', 'd'] }),
    )
  })

  // Fails without: nothing written for no field, so the key leaves the settings with the keys kept beside it
  it('is nothing for no field', () => {
    expect(schemaOf({ fields: [], also: { additionalProperties: false } })).toBeUndefined()
  })

  // Fails without: each field written from the keys of an answer's field alone
  it('never writes a key the rows hold of their own', () => {
    expect(schemaOf({ fields: [keyed(1, 'a', { type: 'group', fields: [keyed(2, 'b')] })], also: {} })).toEqual(object({ a: object({ b: text }, { required: ['b'] }) }, { required: ['a'] }))
  })
})

describe('the edits of a field', () => {
  const list = [field('b'), field('d'), field('a', { required: false }), field('c', { required: false })]

  // Fails without: added places a new required text after the last required
  it('adds a new required text after the last required', () => {
    const next = added(list)

    expect(next[2]).toEqual(newField())
    expect(newField()).toEqual(field('', { required: true }))
    expect(names(next)).toEqual(['b', 'd', '', 'a', 'c'])
  })

  // Fails without: withRequired putting a field made optional among the others by name, and one made required last among the required
  it('puts a field made optional among the optional, by name, and one made required last among the required', () => {
    expect(names(withRequired(list, 0, false))).toEqual(['d', 'a', 'b', 'c'])
    expect(withRequired(list, 0, false)[2]!.required).toBe(false)
    expect(names(withRequired(list, 3, true))).toEqual(['b', 'd', 'c', 'a'])
    expect(withRequired(list, 3, true)[2]!.required).toBe(true)
  })

  // Fails without: moved moving a required field among the required alone
  it('moves a required field among the required, never past their ends, and never one that is not required', () => {
    expect(names(moved(list, 1, -1))).toEqual(['d', 'b', 'a', 'c'])
    expect(moved(list, 0, -1)).toBe(list)
    expect(moved(list, 1, 1)).toBe(list)
    expect(moved(list, 2, 1)).toBe(list)
  })

  // Fails without: an edit that moves or changes a field keeps the whole field, its kept keys with it
  it("keeps a field's kept keys through a rename, a move and a change of Required, in a group", () => {
    const fields = [field('a', { also: { minLength: 1 } }), field('b', { type: 'string[]', each: { format: 'email' } }), field('c', { required: false, also: { format: 'date' } })]
    const edited = withRequired(moved(fields, 1, -1), 1, false).map((one) => (one.name === 'c' ? { ...one, name: 'z' } : one))
    const group = schemaOf({ fields: [field('g', { type: 'group', fields: edited })], also: {} })!

    expect(group).toEqual(
      object({ g: object({ b: { type: 'array', items: { format: 'email', type: 'string' } }, a: { minLength: 1, type: 'string' }, z: { format: 'date', type: 'string' } }, { required: ['b'] }) }, { required: ['g'] }),
    )
  })

  // Fails without: withType keeping what a field is and the values that fit the new type, and dropping the kept keys
  it('keeps what a field is and its values where they fit a change of type, and drops the kept keys', () => {
    const numbers = field('a', { what: 'What it is', values: ['1', '2'], also: { format: 'x' } })

    expect(withType(numbers, 'number')).toEqual(field('a', { type: 'number', what: 'What it is', values: ['1', '2'] }))
    expect(withType(numbers, 'integer').values).toEqual(['1', '2'])
    expect(withType(field('a', { type: 'number', values: ['1.5'] }), 'integer').values).toEqual([])
    expect(withType(field('a', { values: ['x'] }), 'number').values).toEqual([])
    expect(withType(field('a', { type: 'number', values: ['1.5'] }), 'string').values).toEqual(['1.5'])
    expect(withType(numbers, 'string[]')).toEqual(field('a', { type: 'string[]', what: 'What it is' }))
    expect(withType(field('a', { type: 'string[]', each: { format: 'email' } }), 'number[]').each).toEqual({})
  })

  // Fails without: withType keeping the fields between a group and a list of groups alone
  it("keeps a group's fields when it becomes a list of groups, and back, and drops them otherwise", () => {
    const group = field('g', { type: 'group', fields: [field('a')] })

    expect(withType(group, 'group[]').fields).toEqual([field('a')])
    expect(withType(withType(group, 'group[]'), 'group').fields).toEqual([field('a')])
    expect(withType(group, 'string').fields).toEqual([])
  })

  // Fails without: the edits generic over the field, so a key of the rows' own goes with it
  it("keeps a field's own key through a change of type and of Required", () => {
    const rows = [keyed(1, 'a'), keyed(2, 'b', { required: false })]

    expect(withType(rows[0]!, 'number').key).toBe(1)
    expect(withRequired(rows, 1, true).map((one) => one.key)).toEqual([1, 2])
    expect(added(rows, keyed(3, '')).map((one) => one.key)).toEqual([1, 3, 2])
  })

  // Fails without: typesAt leaving both kinds of group out at the last level
  it('offers no group and no list of groups on the third level', () => {
    expect(typesAt(LEVELS - 1)).toEqual(TYPES)
    expect(typesAt(LEVELS).map((one) => one.value)).toEqual(['string', 'number', 'integer', 'boolean', 'string[]', 'number[]', 'integer[]', 'boolean[]'])
  })

  // Fails without: the types worded as a flow's input words them, and what each kind of group holds said beside it
  it("words the types as a flow's input does, and says what a group holds", () => {
    expect(TYPES).toEqual([
      { value: 'string', label: 'Text' },
      { value: 'number', label: 'Number' },
      { value: 'integer', label: 'Whole number' },
      { value: 'boolean', label: 'Yes or no' },
      { value: 'string[]', label: 'List of texts' },
      { value: 'number[]', label: 'List of numbers' },
      { value: 'integer[]', label: 'List of whole numbers' },
      { value: 'boolean[]', label: 'List of yes or no' },
      { value: 'group', label: 'Group of fields', said: 'fields of its own' },
      { value: 'group[]', label: 'List of groups', said: "items that each hold the group's fields" },
    ])
  })
})

describe('faults', () => {
  // Fails without: a field with no name, and the later of two fields of one name, each said at fault
  it('says a field needs a name, and which name is taken twice, on the later field', () => {
    const fields = [field(''), field('a'), field('a', { required: false })]
    const found = faults(fields)

    expect(found.get(fields[0]!)).toEqual(['A field needs a name.'])
    expect(found.has(fields[1]!)).toBe(false)
    expect(found.get(fields[2]!)).toEqual(['Two fields are named a.'])
  })

  // Fails without: a group and a list of groups with no field said to need one
  it('says a group and a list of groups with no field need one, also one whose properties were stored as []', () => {
    const stored = answerOf(object({ g: object([]) })).fields
    const unnamed = field('', { type: 'group[]' })

    expect(faults(stored).get(stored[0]!)).toEqual(['g is a group and needs a field.'])
    expect(faults([unnamed]).get(unnamed)).toEqual(['A field needs a name.', 'A field is a group and needs a field.'])
  })

  // Fails without: each One of row of a number or a whole number read, an empty one among them
  it('says a One of row of a number or a whole number is none, an empty one too, once a field', () => {
    const number = field('n', { type: 'number', values: ['1', 'abc', ''] })
    const whole = field('w', { type: 'integer', values: ['2', '1.5'] })
    const found = faults([number, whole, field('t', { values: ['', 'x'] })])

    expect(found.get(number)).toEqual(['This is not a number.'])
    expect(found.get(whole)).toEqual(['This is not a whole number.'])
    expect(found.size).toBe(2)
  })

  // Fails without: valueFault reading a row of One of by the field's type
  it('says what a row of One of holds that its type does not take', () => {
    expect(valueFault('number', ' 2.5 ')).toBeNull()
    expect(valueFault('number', '')).toBe('This is not a number.')
    expect(valueFault('integer', '1e3')).toBeNull()
    expect(valueFault('integer', 'abc')).toBe('This is not a whole number.')
    expect(valueFault('string', '')).toBeNull()
  })

  // Fails without: faults read down a group and a list of groups
  it("finds the faults of a group's fields and of a list of groups' fields", () => {
    const deep = field('')
    const twice = field('x')

    expect([...faults([field('g', { type: 'group', fields: [field('h', { type: 'group[]', fields: [deep] })] }), field('l', { type: 'group[]', fields: [field('x'), twice] })]).entries()]).toEqual([
      [deep, ['A field needs a name.']],
      [twice, ['Two fields are named x.']],
    ])
  })
})

describe('stored and withoutStored', () => {
  const value = object(
    {
      when: { type: 'string', format: 'date' },
      notice: object({ n: { type: 'number', minimum: 0 } }, { additionalProperties: false }),
      tags: { type: 'array', items: { type: 'string', format: 'email' } },
    },
    { $schema: 'x', required: ['when'] },
  )

  // Fails without: the top's keys listed by their name, a field's under its names and an item's under each item, in the order of the rows
  it("lists each kept key by its path: the top's by its name, a field's under its names, an item's under each item", () => {
    expect(stored(answerOf(value)).map((entry) => [entry.path, entry.value])).toEqual([
      [['$schema'], 'x'],
      [['when', 'format'], 'date'],
      [['notice', 'additionalProperties'], false],
      [['notice', 'n', 'minimum'], 0],
      [['tags', 'each item', 'format'], 'email'],
    ])
  })

  // Fails without: withoutStored() taking out the one key its entry stands for
  it('takes out the key an entry stands for, and nothing else', () => {
    const answer = answerOf(value)
    const [top, , , inGroup] = stored(answer)

    expect(schemaOf(withoutStored(answer, top!))).toEqual(object(value.properties, { required: ['when'] }))
    expect(stored(withoutStored(answer, inGroup!)).map((entry) => entry.path.join(' › '))).toEqual(['$schema', 'when › format', 'notice › additionalProperties', 'tags › each item › format'])
  })

  // Fails without: an entry that says where it stands, so a field named each item is not taken for the items
  it('tells the key of an item from the key of a field named each item', () => {
    const answer = answerOf(object({ list: { type: 'array', items: object({ 'each item': { type: 'string', format: 'a' } }, { format: 'b' }) } }))
    const entries = stored(answer)

    expect(entries.map((entry) => entry.path)).toEqual([
      ['list', 'each item', 'format'],
      ['list', 'each item', 'format'],
    ])
    expect(stored(withoutStored(answer, entries[0]!)).map((entry) => entry.value)).toEqual(['a'])
  })
})

describe('lines', () => {
  // Fails without: a line a field, depth first, its path joined by › and its words as a flow's input says them
  it('says the news answer a line a field, by its path and its type in words', () => {
    expect(lines(answerOf(news.schema)).map(({ path, words }) => ({ path, words }))).toEqual(news.lines)
  })

  // Fails without: the values and what a field is said on its line
  it('says the values of a field and what it is', () => {
    expect(lines({ fields: [field('kind', { values: ['answer', 'decline'], what: 'The kind of answer' })], also: {} })).toEqual([{ path: 'kind', words: 'Text, required, one of answer, decline', what: 'The kind of answer' }])
  })
})

describe('reasonSentence', () => {
  // Fails without: a reason said with its first letter upper and a full stop
  it('says a reason as a sentence', () => {
    expect(reasonSentence('the property when holds anyOf')).toBe('The property when holds anyOf.')
  })
})
