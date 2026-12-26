import { describe, expect, it } from 'vitest'
import { fieldProblems, fieldsFrom, fieldsToStore, newField, takenOf, typeChoices, typeInSentence, typeName, typeWords } from './inputFields'
import { inputField } from './testing'

/** A list as a trigger stores it: a whole number, a text with values, a list of texts, a group and a list of groups. */
const STORED = [
  { name: 'order', type: 'integer', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
  { name: 'tags', type: 'string', list: true },
  { name: 'notice', type: 'group', required: true, fields: [{ name: 'title', type: 'string', required: true }, { name: 'value', type: 'number' }] },
  { name: 'items', type: 'group', list: true, fields: [{ name: 'link', type: 'string', required: true }, { name: 'seen', type: 'boolean', list: true }] },
]

describe('fieldsFrom and fieldsToStore', () => {
  // Fails without: the rows read from a stored list giving back another value, so an edit of nothing changes the version.
  it('reads a stored list as rows and writes the same value back', () => {
    const rows = fieldsFrom(STORED)!

    expect(rows.map((row) => row.name)).toEqual(['order', 'tone', 'tags', 'notice', 'items'])
    expect(rows[1]!.values).toEqual(['warm', 'plain'])
    expect(rows[4]).toMatchObject({ type: 'group', list: true })
    expect(fieldsToStore(rows)).toEqual(STORED)
  })

  // Fails without: the keys written in the order they happen to be set, so two lists that say the same are other bytes.
  it('writes name, type, list, required, one_of and fields in that order, and no key that is false or empty', () => {
    const stored = fieldsToStore([
      { name: 'items', type: 'group', list: true, required: true, values: [], fields: [inputField('a', { values: ['x'], required: true })] },
      inputField('b'),
    ])!

    expect(JSON.stringify(stored)).toBe(
      '[{"name":"items","type":"group","list":true,"required":true,"fields":[{"name":"a","type":"string","required":true,"one_of":["x"]}]},{"name":"b","type":"string"}]',
    )
  })

  // Fails without: an empty list being written, so the editor leaves `input: []` where nobody named a field.
  it('writes nothing for no field, so the key leaves the settings', () => {
    expect(fieldsToStore([])).toBeUndefined()
  })

  // Fails without: what the editor writes while a row is half typed coming back as a setting rows cannot draw.
  it('reads back what the editor writes while it has problems', () => {
    const typed = [inputField(''), inputField('tone'), inputField('tone'), inputField('1st'), { ...inputField('notice'), type: 'group' as const }]

    expect(fieldsFrom(fieldsToStore(typed))).toEqual(typed)
  })

  // Fails without: a setting no row can show being drawn as rows, so its keys are lost at the first edit.
  it.each([
    ['a text', 'x'],
    ['an object', { name: 'order' }],
    ['a list of texts', ['order']],
    ['a key no row has', [{ name: 'order', type: 'integer', default: 1 }]],
    ['a type nobody named', [{ name: 'order', type: 'any' }]],
    ['a type that is none of the five', [{ name: 'order', type: 'date' }]],
    ['no type', [{ name: 'order' }]],
    ['a name that is no text', [{ name: 5, type: 'string' }]],
    ['values on a number', [{ name: 'order', type: 'integer', one_of: ['1'] }]],
    ['values on a list of texts', [{ name: 'tags', type: 'string', list: true, one_of: ['a'] }]],
    ['values that are no texts', [{ name: 'tone', type: 'string', one_of: [1] }]],
    ['fields on a text', [{ name: 'tone', type: 'string', fields: [] }]],
    ['a group inside a group', [{ name: 'a', type: 'group', fields: [{ name: 'b', type: 'group', fields: [{ name: 'c', type: 'string' }] }] }]],
    ['a list that is not true or false', [{ name: 'tags', type: 'string', list: 'yes' }]],
  ])('cannot read %s', (_, stored) => {
    expect(fieldsFrom(stored)).toBeNull()
  })

  // Fails without: a trigger nobody named a field on being drawn as a setting rows cannot draw.
  it('reads no setting, null and an empty list as no field', () => {
    expect([fieldsFrom(undefined), fieldsFrom(null), fieldsFrom([])]).toEqual([[], [], []])
  })
})

describe('the types', () => {
  // Fails without: the words of a type differing from the "Structured answer"'s, or a group's two kinds unnamed.
  it('names each type in words', () => {
    expect([typeName('integer'), typeName('string', true), typeName('group'), typeName('group', true), typeName('any')]).toEqual([
      'Whole number',
      'List of texts',
      'Group of fields',
      'List of groups',
      'Any value',
    ])
  })

  // Fails without: the type inside a sentence in lower case, with "a" before it save for a yes or no.
  it('names each type inside a sentence in lower case', () => {
    expect([typeInSentence('string'), typeInSentence('number'), typeInSentence('integer'), typeInSentence('boolean'), typeInSentence('string', true), typeInSentence('any', true)]).toEqual([
      'a text',
      'a number',
      'a whole number',
      'yes or no',
      'a list of texts',
      'a list',
    ])
  })

  // Fails without: a group offered inside a group, so a list could be deeper than one level.
  it('offers the ten types at the top and only the eight inside a group', () => {
    expect(typeChoices(false).map((choice) => choice.label)).toEqual([
      'Text',
      'Number',
      'Whole number',
      'Yes or no',
      'List of texts',
      'List of numbers',
      'List of whole numbers',
      'List of yes or no',
      'Group of fields',
      'List of groups',
    ])
    expect(typeChoices(true).map((choice) => choice.label)).not.toContain('Group of fields')
    expect(typeChoices(true).map((choice) => choice.label)).not.toContain('List of groups')
    expect(typeChoices(true)).toHaveLength(8)
  })

  // Fails without: a field of any type said in the form as "Any value", where the panel says it in lower case.
  it('says a field of any type as any value, as the panel says it', () => {
    expect(typeWords(inputField('total', { type: 'any' }))).toBe('any value')
  })

  // Fails without: the type in words leaving out that a field is required or the values a text may be.
  it('says a field in words as the forms head it', () => {
    expect([
      typeWords(inputField('order', { type: 'integer', required: true })),
      typeWords(inputField('tone', { values: ['warm', 'plain'] })),
      typeWords(inputField('tags', { list: true })),
      typeWords(inputField('notice', { type: 'group', required: true })),
    ]).toEqual(['Whole number, required', 'Text, one of warm, plain', 'List of texts', 'Group of fields, required'])
  })

  // Fails without: a new field added as a required text, which the board draws as a text not required.
  it('adds a new field as an unnamed text that is not required', () => {
    expect(newField()).toEqual(inputField(''))
  })
})

describe('fieldProblems', () => {
  // Fails without: a field with no name or a name twice let through to the save, which the server then refuses.
  it('says a name twice and a field with no name, in the form\'s manner', () => {
    expect(fieldProblems([inputField('tone'), inputField('tone', { type: 'integer' }), inputField('')], false)).toEqual(['Two fields are named tone.', 'A field needs a name.'])
  })

  // Fails without: a name a template cannot read let through.
  it('says a name that is not of the grammar', () => {
    expect(fieldProblems([inputField('1st'), inputField('a-b')], false)).toEqual([
      '1st is not a letter or _ and then letters, digits or _.',
      'a-b is not a letter or _ and then letters, digits or _.',
    ])
  })

  // Fails without: a group or a list of groups with no field of its own let through.
  it('says a group that holds no field, and reads the fields inside a group', () => {
    expect(fieldProblems([inputField('notice', { type: 'group' }), inputField('items', { type: 'group', list: true, fields: [inputField('a'), inputField('a')] })], false)).toEqual([
      'Two fields are named a.',
      'notice is a group and needs a field.',
    ])
  })

  // Fails without: a chat trigger's list naming text beside the text it always has.
  it('says text on a chat trigger only, and only at the top', () => {
    expect(fieldProblems([inputField('text')], true)).toEqual(['A chat trigger always has text.'])
    expect(fieldProblems([inputField('text')], false)).toEqual([])
    expect(fieldProblems([inputField('notice', { type: 'group', fields: [inputField('text')] })], true)).toEqual([])
  })
})

describe('takenOf', () => {
  const LIST = [{ name: 'order', type: 'integer' }]

  // Fails without: a stored version's input drawn as JSON, or another node's `input` setting read as a trigger's list.
  it("reads the input of the four triggers only, a chat trigger's text first", () => {
    expect(takenOf('trigger.manual', { input: LIST })).toEqual([inputField('order', { type: 'integer' })])
    expect(takenOf('trigger.chat', { input: LIST })).toEqual([inputField('text', { required: true }), inputField('order', { type: 'integer' })])
    expect(takenOf('acme.watch', { input: LIST })).toBeNull()
  })

  // Fails without: no list, or a setting rows cannot draw, given lines that say nothing in place of the setting as stored.
  it('reads nothing where no field is named or the setting cannot be read', () => {
    expect([takenOf('trigger.webhook', {}), takenOf('trigger.webhook', { input: [] }), takenOf('trigger.schedule', { input: 'x' })]).toEqual([null, null, null])
  })
})
