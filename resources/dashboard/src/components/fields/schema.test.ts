import { describe, expect, it } from 'vitest'
import {
  added,
  alsoHoldsLine,
  listed,
  moved,
  noPropertyLine,
  notListedLine,
  propertyProblems,
  schemaOf,
  typeChoice,
  valuesFrom,
  withRequired,
  withType,
  type Property,
} from './schema'

/** A `decide` node as a host's live flow stores it, which an edit of nothing must leave as it is. */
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

const property = (name: string, more: Partial<Property> = {}): Property => ({ name, type: 'string', list: false, required: true, values: [], ...more })

function listing(value: unknown): { properties: Property[]; rest: Record<string, unknown> } {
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

describe('listed', () => {
  it('lists the decide node in the order of required, and keeps the other keys as they are', () => {
    const { properties, rest } = listing(decide)

    expect(properties).toEqual([
      property('kind', { values: ['answer', 'decline', 'escalate', 'clarify', 'greet', 'other'] }),
      property('lang', { values: ['lt', 'en'] }),
      property('text'),
      property('subject'),
    ])
    expect(rest).toEqual({ additionalProperties: false })
  })

  it('gives the decide node back as it was', () => {
    const { properties, rest } = listing(decide)

    expect(schemaOf(properties, rest)).toEqual(decide)
    expect(schemaOf(properties, rest)!.required).toEqual(['kind', 'lang', 'text', 'subject'])
  })

  it('lists a list of each simple type', () => {
    const value = {
      type: 'object',
      properties: {
        tags: { type: 'array', items: { type: 'string' } },
        scores: { type: 'array', items: { type: 'number' } },
        counts: { type: 'array', items: { type: 'integer' } },
        flags: { type: 'array', items: { type: 'boolean' } },
      },
      required: ['tags'],
    }
    const { properties } = listing(value)

    expect(properties).toEqual([
      property('tags', { list: true }),
      property('counts', { type: 'integer', list: true, required: false }),
      property('flags', { type: 'boolean', list: true, required: false }),
      property('scores', { type: 'number', list: true, required: false }),
    ])
    expect(schemaOf(properties, {})).toEqual(value)
  })

  it('puts the optional properties after the required, by name', () => {
    const value = { type: 'object', properties: { b: { type: 'number' }, a: { type: 'boolean' }, Z: { type: 'integer' }, c: { type: 'string' } }, required: ['c'] }

    expect(listing(value).properties.map((one) => [one.name, one.required])).toEqual([
      ['c', true],
      ['Z', false],
      ['a', false],
      ['b', false],
    ])
  })

  it('lists an object of no property, with no row', () => {
    expect(listing({ type: 'object', properties: {} })).toEqual({ properties: [], rest: {} })
  })

  it('keeps a value with a space inside it, as it is', () => {
    const value = { type: 'object', properties: { a: { type: 'string', enum: ['two words'] } } }

    expect(schemaOf(listing(value).properties, {})).toEqual(value)
  })

  it.each([
    ['a repeated value', ['x', 'x']],
    ['a value with a line break', ['x', 'two\nlines']],
    ['a value with a carriage return', ['two\rlines']],
    ['a value with a space before it', [' x']],
    ['a value with a space after it', ['x ']],
    ['an empty value', ['x', '']],
  ])('does not list a text holding %s, which One of could not keep as it is', (_, values) => {
    expect(reasonOf({ type: 'object', properties: { a: { type: 'string', enum: values } } })).toBe('the property a holds enum')
  })

  it.each([
    ['a nested object', { a: { type: 'object', properties: { b: { type: 'string' } } } }, 'the property a holds properties'],
    ['a description', { a: { type: 'string', description: 'What it is' } }, 'the property a holds description'],
    ['anyOf', { a: { anyOf: [{ type: 'string' }, { type: 'null' }] } }, 'the property a holds anyOf'],
    ['an enum on a number', { a: { type: 'number', enum: [1, 2] } }, 'the property a holds enum'],
    ['an empty enum', { a: { type: 'string', enum: [] } }, 'the property a holds enum'],
    ['an enum of numbers on a text', { a: { type: 'string', enum: ['x', 2] } }, 'the property a holds enum'],
    ['an enum that is no list', { a: { type: 'string', enum: 'x' } }, 'the property a holds enum'],
    ['an unknown type', { a: { type: 'null' } }, 'the property a is of the type null'],
    ['a list of objects', { a: { type: 'array', items: { type: 'object' } } }, 'the property a lists what the list cannot show'],
    ['a list whose items say more', { a: { type: 'array', items: { type: 'string', enum: ['x'] } } }, 'the property a lists what the list cannot show'],
    ['a list with no items', { a: { type: 'array' } }, 'the property a lists what the list cannot show'],
    ['a property that is a string', { a: 'string' }, 'it is not an object of properties'],
    ['a property with no type', { a: {} }, 'it is not an object of properties'],
  ])('does not list %s', (_, properties, reason) => {
    expect(reasonOf({ type: 'object', properties })).toBe(reason)
  })

  it('names the first unexpected key and the first property, by code unit', () => {
    expect(reasonOf({ type: 'object', properties: { b: { type: 'string', format: 'date' }, a: { type: 'string', minimum: 1, default: 'x' } } })).toBe('the property a holds default')
    expect(reasonOf({ type: 'object', properties: { b: { type: 'string' }, B: { type: 'thing' } } })).toBe('the property B is of the type thing')
  })

  it('does not list required naming a stranger', () => {
    expect(reasonOf({ type: 'object', properties: { a: { type: 'string' } }, required: ['a', 'b'] })).toBe('required names b, which is no property')
  })

  it.each([
    ['properties a list', { type: 'object', properties: [{ type: 'string' }] }],
    ['properties absent', { type: 'object' }],
    ['the type no object', { type: 'array', properties: { a: { type: 'string' } } }],
    ['no type', { properties: { a: { type: 'string' } } }],
    ['required no list', { type: 'object', properties: { a: { type: 'string' } }, required: 'a' }],
    ['required naming one twice', { type: 'object', properties: { a: { type: 'string' } }, required: ['a', 'a'] }],
    ['required holding no string', { type: 'object', properties: { a: { type: 'string' } }, required: [1] }],
    ['required empty, which an edit could not give back', { type: 'object', properties: { a: { type: 'string' } }, required: [] }],
    ['a list', [{ type: 'object' }]],
    ['a string', 'object'],
    ['null', null],
  ])('does not list %s', (_, value) => {
    expect(reasonOf(value)).toBe('it is not an object of properties')
  })

  it('keeps names such as __proto__ and constructor, through the round trip', () => {
    const value = JSON.parse(
      '{"type":"object","properties":{"__proto__":{"type":"string","enum":["a"]},"constructor":{"type":"number"},"toString":{"type":"array","items":{"type":"boolean"}}},"required":["toString","__proto__"],"__proto__":{"x":1}}',
    ) as Record<string, unknown>
    const { properties, rest } = listing(value)

    expect(properties.map((one) => one.name)).toEqual(['toString', '__proto__', 'constructor'])
    expect(Object.hasOwn(rest, '__proto__')).toBe(true)

    const back = schemaOf(properties, rest)!

    expect(back).toEqual(value)
    expect(Object.getPrototypeOf(back)).toBe(Object.prototype)
    expect(Object.hasOwn(back, '__proto__')).toBe(true)
    expect(Object.keys(back.properties as object)).toEqual(['toString', '__proto__', 'constructor'])
    expect(Object.hasOwn(back.properties as object, '__proto__')).toBe(true)
  })
})

describe('schemaOf', () => {
  it('is nothing for no property', () => {
    expect(schemaOf([], { additionalProperties: false })).toBeUndefined()
  })

  it('leaves required out when none is required', () => {
    expect(schemaOf([property('a', { required: false }), property('b', { type: 'boolean', required: false })], {})).toEqual({
      type: 'object',
      properties: { a: { type: 'string' }, b: { type: 'boolean' } },
    })
  })

  it('writes the values of a text only, and only when there is one', () => {
    expect(schemaOf([property('a', { values: [] }), property('b', { type: 'number', values: ['x'] }), property('c', { list: true, values: ['x'] })], {})).toEqual({
      type: 'object',
      properties: { a: { type: 'string' }, b: { type: 'number' }, c: { type: 'array', items: { type: 'string' } } },
      required: ['a', 'b', 'c'],
    })
  })
})

describe('propertyProblems', () => {
  it('says nothing of named properties', () => {
    expect(propertyProblems([property('a'), property('b')])).toEqual([])
  })

  it('says a property needs a name, once', () => {
    expect(propertyProblems([property(''), property('a'), property('')])).toEqual(['A property needs a name.'])
  })

  it('says which names are taken twice, once each', () => {
    expect(propertyProblems([property('a'), property('b'), property('a', { required: false }), property('b'), property('a')])).toEqual([
      'Two properties are named a.',
      'Two properties are named b.',
    ])
  })
})

describe('moved', () => {
  const list = [property('a'), property('b'), property('c'), property('x', { required: false }), property('y', { required: false })]
  const names = (properties: Property[]): string[] => properties.map((one) => one.name)

  it('moves a required property among the required', () => {
    expect(names(moved(list, 1, -1))).toEqual(['b', 'a', 'c', 'x', 'y'])
    expect(names(moved(list, 1, 1))).toEqual(['a', 'c', 'b', 'x', 'y'])
  })

  it('moves none past the ends of the required', () => {
    expect(moved(list, 0, -1)).toBe(list)
    expect(moved(list, 2, 1)).toBe(list)
  })

  it('never moves an optional property', () => {
    expect(moved(list, 3, 1)).toBe(list)
    expect(moved(list, 4, -1)).toBe(list)
  })
})

describe('the edits of a property', () => {
  const list = [property('b'), property('d'), property('a', { required: false }), property('c', { required: false })]
  const names = (properties: Property[]): string[] => properties.map((one) => one.name)

  it('adds a new required text after the last required', () => {
    const next = added(list)

    expect(next[2]).toEqual({ name: '', type: 'string', list: false, required: true, values: [] })
    expect(names(next)).toEqual(['b', 'd', '', 'a', 'c'])
  })

  it('puts a property made optional among the optional, by name', () => {
    const next = withRequired(list, 0, false)

    expect(names(next)).toEqual(['d', 'a', 'b', 'c'])
    expect(next[2]!.required).toBe(false)
  })

  it('puts a property made required last among the required', () => {
    const next = withRequired(list, 3, true)

    expect(names(next)).toEqual(['b', 'd', 'c', 'a'])
    expect(next[2]!.required).toBe(true)
  })

  it('drops the values when the type is no longer a text that is not a list', () => {
    const text = property('a', { values: ['x'] })

    expect(withType(text, 'number')).toEqual(property('a', { type: 'number' }))
    expect(withType(text, 'string[]')).toEqual(property('a', { list: true }))
    expect(withType(text, 'string')).toEqual(text)
    expect(withType(property('a', { type: 'integer', list: true }), 'string')).toEqual(property('a'))
  })

  it('chooses the type of a property by one value', () => {
    expect(typeChoice(property('a'))).toBe('string')
    expect(typeChoice(property('a', { type: 'boolean', list: true }))).toBe('boolean[]')
  })

  it('reads the values a line each, trimmed, without empty lines or repeats', () => {
    expect(valuesFrom('  answer \n\ndecline\nanswer\n two words \n')).toEqual(['answer', 'decline', 'two words'])
    expect(valuesFrom('')).toEqual([])
  })
})

describe('the lines of the field', () => {
  it('says what the list cannot show', () => {
    expect(notListedLine('the property a holds description')).toBe('This structure holds what the list cannot show (the property a holds description), so it is edited as JSON.')
  })

  it('says there is no structured answer only when the settings hold none', () => {
    expect(noPropertyLine(undefined)).toBe('No structured answer: the model answers in text.')
    expect(noPropertyLine({ type: 'object', properties: {} })).toBe('No property yet.')
  })

  it('says which other keys are kept', () => {
    expect(alsoHoldsLine({})).toBeNull()
    expect(alsoHoldsLine({ additionalProperties: false })).toBe('Also holds additionalProperties, kept as it is: edit as JSON to change it.')
    expect(alsoHoldsLine({ title: 'x', additionalProperties: false, $schema: 'y' })).toBe('Also holds title, additionalProperties and $schema, kept as they are: edit as JSON to change them.')
  })
})
