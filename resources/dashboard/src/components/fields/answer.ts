/**
 * An agent's structured answer (a JSON Schema of an object) as a tree of fields three levels deep, and back. Names may
 * be `__proto__`: objects are made with `Object.fromEntries` and read with `has`.
 */

import { FIELD_FAULTS, TYPE_WORDS, typeWords, type InputType } from './inputFields'
import { pathWords } from '../../format'
import { numberFrom } from './values'
import { sameConfig } from '../../graph/edit'
import { compare, has, isObject, isStrings, removedAt, swapped, without } from '../../plain'

export type SimpleType = 'string' | 'number' | 'integer' | 'boolean'

export type FieldType = SimpleType | `${SimpleType}[]` | 'group' | 'group[]'

export interface AnswerField {
  name: string
  type: FieldType
  required: boolean
  /** "What it is": the property's description, '' for none. */
  what: string
  /** "One of", a text a row as typed, an empty row too; on a number each is read as a number when written. */
  values: string[]
  /** The fields of a group, or of each item of a list of groups. */
  fields: AnswerField[]
  /** The keys of this property the rows do not draw, as stored. */
  also: Record<string, unknown>
  /** The same of a list's `items`. */
  each: Record<string, unknown>
  kept?: AsStored
}

/** What was stored in a shape the rows do not tell apart, written back while what it stands for is the same. */
export interface AsStored {
  /** An empty "What it is". */
  what?: true
  /** An empty `required` of a group or of a list's items. */
  required?: true
  /** A number's One of that repeats a value, as rows. */
  values?: string[]
}

export interface Answer {
  fields: AnswerField[]
  also: Record<string, unknown>
  /** An empty `required` of the top was stored. */
  noneRequired?: true
}

/** A key the rows do not draw, by its path as the list says it and by where it stands: the places of its fields, down. */
export interface StoredKey {
  path: string[]
  value: unknown
  at: { place: number[]; item: boolean; key: string }
}

/** The levels of fields an answer holds: a group and a list of groups stand on the first and the second. */
export const LEVELS = 3

const SIMPLE: readonly SimpleType[] = ['string', 'number', 'integer', 'boolean']
const GROUPS: readonly FieldType[] = ['group', 'group[]']
const ORDER: readonly FieldType[] = [...SIMPLE, ...SIMPLE.map((type) => `${type}[]` as const), ...GROUPS]
const SAID: Partial<Record<FieldType, string>> = { group: 'fields of its own', 'group[]': "items that each hold the group's fields" }

/** The types a field may be chosen as, with the words the select says and, for a group, what it holds. */
export const TYPES: { value: FieldType; label: string; said?: string }[] = ORDER.map((value) => ({ value, label: TYPE_WORDS[value]!, ...(SAID[value] === undefined ? {} : { said: SAID[value] }) }))

/** The types a field on a level may be chosen as: neither kind of group on the last. */
export function typesAt(level: number): typeof TYPES {
  return level >= LEVELS ? TYPES.filter((type) => !GROUPS.includes(type.value)) : TYPES
}

/** The words of the field and of its dialog. */
export const ANSWER = {
  name: 'Name',
  type: 'Type',
  required: 'Required',
  what: 'What it is',
  addWhat: 'Add what it is',
  addValues: 'Add values',
  oneOf: 'One of',
  itsFields: 'Its fields',
  fieldsOfEachItem: 'The fields of each item',
  addField: 'Add a field',
  addFieldTo: (name: string): string => `Add a field to ${name}`,
  moveUp: 'Move up',
  moveDown: 'Move down',
  remove: 'Remove',
  newField: 'New field',
  anyText: 'With none, any text.',
  anyNumber: 'With none, any number.',
  anyWholeNumber: 'With none, any whole number.',
  notNumber: 'This is not a number.',
  notWholeNumber: 'This is not a whole number.',
  order: 'The model is asked for the required fields in this order; the others follow by name.',
  noAnswer: 'No structured answer: the model answers in text.',
  noField: 'No field yet.',
  alsoStored: 'Also stored in this answer',
  alsoStoredHelp: 'Keys of the schema the list does not draw. They are kept as they are.',
  alsoStoredLast: 'They are removed with the last field.',
  paste: 'Paste a schema',
  pasteHelp: "A JSON Schema, as a model's documentation or your code holds one. It is read once into the fields of the list, in the place of what the list holds now.",
  cancel: 'Cancel',
  readIn: 'Read it into the list',
  notJson: 'This is not valid JSON.',
  noFields: 'This schema names no fields.',
  cannotHold: (reason: string): string => `The list cannot hold this: ${reason}. Nothing was changed.`,
}

const NOT_AN_OBJECT = 'it is not an object of properties'
const REFUSED = ['$ref', 'anyOf', 'oneOf']

const isSimple = (value: unknown): value is SimpleType => typeof value === 'string' && (SIMPLE as readonly string[]).includes(value)

type Read<T> = T | { reason: string }

const failed = <T>(read: Read<T>): read is { reason: string } => !Array.isArray(read) && has(read as object, 'reason')

/** Whether One of keeps a text's values as they are: no empty one, no outer space, no line break, no repeat. */
const keptByOneOf = (values: unknown[]): values is string[] =>
  values.every((value) => typeof value === 'string' && value !== '' && value === value.trim() && !/[\r\n]/.test(value)) && new Set(values).size === values.length

/** A stored `enum` as rows of One of, or null where the rows cannot hold it as it is. */
function valuesOf(type: SimpleType, values: unknown): string[] | null {
  if (!Array.isArray(values) || values.length === 0) {
    return null
  }

  if (type === 'string') {
    return keptByOneOf(values) ? [...values] : null
  }

  const fits = values.every((value) => typeof value === 'number' && Number.isFinite(value) && (type === 'number' || Number.isInteger(value)))

  return fits ? values.map((value) => String(value)) : null
}

/**
 * The fields an object's `properties` and `required` hold, the required first in their order and the others by code
 * unit, or the first reason by that order.
 */
function fieldsOf(properties: Record<string, unknown>, required: string[], path: string[], level: number): Read<AnswerField[]> {
  const entries = Object.entries(properties)
  const wanted = new Set(required)
  // Each property is read from its own entry, never looked up by its name, which may be `__proto__`.
  const ordered = [
    ...required.map((name) => entries.find(([key]) => key === name)!),
    ...entries.filter(([name]) => !wanted.has(name)).sort(([a], [b]) => compare(a, b)),
  ]
  const fields: AnswerField[] = []

  for (const [name, schema] of ordered) {
    const read = fieldOf(name, schema, wanted.has(name), [...path, name], level)

    if (failed(read)) {
      return read
    }

    fields.push(read)
  }

  return fields
}

/** A group's `properties` and `required`, read; null for what is no group's. `[]` is how an empty object arrives. */
function groupOf(schema: Record<string, unknown>, path: string[], level: number): Read<AnswerField[]> | null {
  const properties = Array.isArray(schema.properties) && schema.properties.length === 0 ? {} : schema.properties

  if (!isObject(properties)) {
    return null
  }

  const required = has(schema, 'required') ? schema.required : []

  if (!isStrings(required) || new Set(required).size !== required.length) {
    return { reason: `the property ${pathWords(path)} requires what is no list of its fields` }
  }

  const stranger = required.find((name) => !has(properties, name))

  if (stranger !== undefined) {
    return { reason: `the property ${pathWords(path)} requires ${stranger}, which is no field of it` }
  }

  return fieldsOf(properties, required, path, level + 1)
}

const refusedKey = (schema: Record<string, unknown>): string | undefined => REFUSED.find((key) => has(schema, key))

const emptyRequired = (schema: Record<string, unknown>): boolean => Array.isArray(schema.required) && schema.required.length === 0

/** One property as a field, or the first reason it cannot be one. */
function fieldOf(name: string, schema: unknown, required: boolean, path: string[], level: number): Read<AnswerField> {
  if (!isObject(schema)) {
    return { reason: `the property ${pathWords(path)} is not an object` }
  }

  const refused = refusedKey(schema)

  if (refused !== undefined) {
    return { reason: `the property ${pathWords(path)} holds ${refused}` }
  }

  if (!has(schema, 'type')) {
    return { reason: `the property ${pathWords(path)} says no type` }
  }

  const type = schema.type
  const described = typeof schema.description === 'string'
  const what = described ? (schema.description as string) : ''
  const field = (made: Pick<AnswerField, 'type' | 'values' | 'fields' | 'each'>, taken: string[]): AnswerField => {
    const group = made.type === 'group' ? schema : made.type === 'group[]' ? (schema.items as Record<string, unknown>) : null
    const kept: AsStored = {
      ...(schema.description === '' ? { what: true as const } : {}),
      ...(group !== null && emptyRequired(group) ? { required: true as const } : {}),
      ...(new Set(made.values).size < made.values.length ? { values: made.values } : {}),
    }

    return { name, required, what, ...made, also: without(schema, ['type', ...(described ? ['description'] : []), ...taken]), ...(Object.keys(kept).length > 0 ? { kept } : {}) }
  }

  if (Array.isArray(type)) {
    return { reason: `the property ${pathWords(path)} is of more than one type` }
  }

  if (type === 'array') {
    const items = schema.items

    if (!isObject(items)) {
      return { reason: `the property ${pathWords(path)} lists what the list cannot show` }
    }

    const refusedOfItems = refusedKey(items)

    if (refusedOfItems !== undefined) {
      return { reason: `the property ${pathWords(path)} holds ${refusedOfItems}` }
    }

    if (items.type === 'array') {
      return { reason: `the property ${pathWords(path)} is a list of lists` }
    }

    if (isSimple(items.type)) {
      return field({ type: `${items.type}[]`, values: [], fields: [], each: without(items, ['type']) }, ['items'])
    }

    if (items.type === 'object' && level >= LEVELS) {
      return { reason: `the property ${pathWords(path)} is a list of groups on the third level` }
    }

    const fields = items.type === 'object' ? groupOf(items, path, level) : null

    if (fields === null) {
      return { reason: `the property ${pathWords(path)} lists what the list cannot show` }
    }

    return failed(fields) ? fields : field({ type: 'group[]', values: [], fields, each: without(items, ['type', 'properties', 'required']) }, ['items'])
  }

  if (type === 'object') {
    if (level >= LEVELS) {
      return { reason: `the property ${pathWords(path)} is a group on the third level` }
    }

    const fields = groupOf(schema, path, level)

    if (fields === null) {
      return { reason: `the property ${pathWords(path)} is of the type object` }
    }

    return failed(fields) ? fields : field({ type: 'group', values: [], fields, each: {} }, ['properties', 'required'])
  }

  if (!isSimple(type)) {
    return { reason: `the property ${pathWords(path)} is of the type ${typeof type === 'string' ? type : JSON.stringify(type)}` }
  }

  if (type === 'boolean' || !has(schema, 'enum')) {
    return field({ type, values: [], fields: [], each: {} }, [])
  }

  const values = valuesOf(type, schema.enum)

  return values === null ? { reason: `the property ${pathWords(path)} holds enum` } : field({ type, values, fields: [], each: {} }, ['enum'])
}

/**
 * The structured answer as a tree of fields, or the first reason by the order of the rows that it cannot be one.
 * `also` is every top-level key but `type`, `properties` and `required`, as it is.
 */
export function listed(value: unknown): Answer | { reason: string } {
  const properties = isObject(value) && Array.isArray(value.properties) && value.properties.length === 0 ? {} : isObject(value) ? value.properties : null

  if (!isObject(value) || value.type !== 'object' || !isObject(properties)) {
    return { reason: NOT_AN_OBJECT }
  }

  const required = has(value, 'required') ? value.required : []

  if (!isStrings(required) || new Set(required).size !== required.length) {
    return { reason: NOT_AN_OBJECT }
  }

  const stranger = required.find((name) => !has(properties, name))

  if (stranger !== undefined) {
    return { reason: `required names ${stranger}, which is no property` }
  }

  const fields = fieldsOf(properties, required, [], 1)

  return failed(fields) ? fields : { fields, also: without(value, ['type', 'properties', 'required']), ...(emptyRequired(value) ? { noneRequired: true as const } : {}) }
}

/** What a row of One of holds that the field's type does not take, as said under the row; null where it fits. */
export function valueFault(type: FieldType, text: string): string | null {
  if (type !== 'number' && type !== 'integer') {
    return null
  }

  const read = numberFrom(text, false)
  const fits = read.ok && read.value !== undefined && (type === 'number' || Number.isInteger(read.value))

  return fits ? null : type === 'number' ? ANSWER.notNumber : ANSWER.notWholeNumber
}

/** The `enum` the rows of One of stand for: a text's as One of keeps them, a number's each read as a number. */
function enumOf(field: AnswerField): unknown[] {
  if (field.type === 'string') {
    return [...new Set(field.values.map((value) => value.trim()).filter((value) => value !== ''))]
  }

  if (field.type === 'number' || field.type === 'integer') {
    const numbers = field.values.filter((value) => valueFault(field.type, value) === null).map((value) => Number(value.trim()))

    return sameConfig(field.values, field.kept?.values) ? numbers : [...new Set(numbers)]
  }

  return []
}

/** A level's `properties` and `required`, the required in the rows' order and left out when none is, unless it was stored empty. */
function propertiesOf(fields: readonly AnswerField[], noneRequired?: boolean): [string, unknown][] {
  const required = fields.filter((field) => field.required).map((field) => field.name)

  return [['properties', Object.fromEntries(fields.map((field) => [field.name, propertyOf(field)]))], ...(required.length > 0 || noneRequired === true ? ([['required', required]] as [string, unknown][]) : [])]
}

function propertyOf(field: AnswerField): Record<string, unknown> {
  const list = field.type.endsWith('[]')
  const type = list ? field.type.slice(0, -2) : field.type
  const values = enumOf(field)
  const items = list ? Object.fromEntries([...Object.entries(field.each), ['type', type === 'group' ? 'object' : type], ...(type === 'group' ? propertiesOf(field.fields, field.kept?.required) : [])]) : null

  return Object.fromEntries([
    ...Object.entries(field.also),
    ['type', list ? 'array' : type === 'group' ? 'object' : type],
    ...(field.what === '' && field.kept?.what !== true ? [] : [['description', field.what]]),
    ...(values.length > 0 ? [['enum', values]] : []),
    ...(items === null ? [] : [['items', items]]),
    ...(type === 'group' && !list ? propertiesOf(field.fields, field.kept?.required) : []),
  ])
}

/**
 * The structured answer the rows stand for: nothing for no field (the key leaves the settings, the kept keys with it),
 * else at each level the kept keys, then `type`, `description`, `enum`, `items`, `properties` and `required`.
 */
export function schemaOf(answer: Answer): Record<string, unknown> | undefined {
  if (answer.fields.length === 0) {
    return undefined
  }

  return Object.fromEntries([...Object.entries(answer.also), ['type', 'object'], ...propertiesOf(answer.fields, answer.noneRequired)])
}

/**
 * What keeps the rows from being an answer, by the field at fault at any level: no name, the name of one before it, a
 * group with no field, a row of One of its type does not take.
 */
export function faults<T extends AnswerField>(fields: T[]): Map<T, string[]> {
  const found = new Map<T, string[]>()

  const level = (rows: readonly T[]): void => {
    const seen = new Set<string>()

    for (const row of rows) {
      const own = [
        ...(row.name === '' ? [FIELD_FAULTS.unnamed] : seen.has(row.name) ? [FIELD_FAULTS.twice(row.name)] : []),
        ...(GROUPS.includes(row.type) && row.fields.length === 0 ? [FIELD_FAULTS.emptyGroup(row.name)] : []),
        ...new Set(row.values.map((value) => valueFault(row.type, value)).filter((fault): fault is string => fault !== null)),
      ]

      seen.add(row.name)

      if (own.length > 0) {
        found.set(row, own)
      }

      level(row.fields as T[])
    }
  }

  level(fields)

  return found
}

/** A field as it is added: a required text, unnamed. */
export const newField = (): AnswerField => ({ name: '', type: 'string', required: true, what: '', values: [], fields: [], also: {}, each: {} })

/** The number of required fields, which come first. */
const requiredCount = (fields: readonly AnswerField[]): number => fields.filter((field) => field.required).length

/** A level with a new field (`made`, a new required text unless given) after its last required field. */
export function added<T extends AnswerField>(fields: T[], made: T = newField() as T): T[] {
  const at = requiredCount(fields)

  return [...fields.slice(0, at), made, ...fields.slice(at)]
}

/**
 * A level with a required field moved one place up or down among the required; the same level when it cannot move (an
 * end, or a field that is not required: the others follow by name).
 */
export function moved<T extends AnswerField>(fields: T[], index: number, by: -1 | 1): T[] {
  const target = index + by

  if (fields[index]?.required !== true || target < 0 || target >= requiredCount(fields)) {
    return fields
  }

  return swapped(fields, index, by)
}

/** Where a field that is not required goes among the others: by name, after those of its name. */
function optionalPlace(fields: readonly AnswerField[], name: string): number {
  const at = fields.findIndex((field) => !field.required && compare(field.name, name) > 0)

  return at === -1 ? fields.length : at
}

/** A level with a field made required (last among the required) or not (among the others, by name). */
export function withRequired<T extends AnswerField>(fields: T[], index: number, required: boolean): T[] {
  const field = fields[index]

  if (field === undefined || field.required === required) {
    return fields
  }

  const others = removedAt(fields, index)
  const at = required ? requiredCount(others) : optionalPlace(others, field.name)

  return [...others.slice(0, at), { ...field, required }, ...others.slice(at)]
}

const TAKES_VALUES: readonly FieldType[] = ['string', 'number', 'integer']

/**
 * A field of another type. What it is stays; its values stay between a text, a number and a whole number where each
 * fits, its fields between a group and a list of groups; the kept keys go.
 */
export function withType<T extends AnswerField>(field: T, type: FieldType): T {
  if (field.type === type) {
    return field
  }

  const values = TAKES_VALUES.includes(type) && TAKES_VALUES.includes(field.type) && field.values.every((value) => valueFault(type, value) === null) ? field.values : []
  const bothGroups = GROUPS.includes(type) && GROUPS.includes(field.type)
  const fields = bothGroups ? field.fields : []
  const kept = field.kept === undefined ? {} : { kept: { ...field.kept, required: bothGroups ? field.kept.required : undefined } }

  return { ...field, type, values, fields, also: {}, each: {}, ...kept }
}

/** Fields as an edit writes them, with no mark of how they were stored. */
export const unmarked = (fields: readonly AnswerField[]): AnswerField[] => fields.map(({ kept: _, ...field }) => ({ ...field, fields: unmarked(field.fields) }))

/** The keys the rows do not draw, the top's first, then each field's, its items' and its fields', in the rows' order. */
export function stored(answer: Answer): StoredKey[] {
  const entries: StoredKey[] = Object.entries(answer.also).map(([key, value]) => ({ path: [key], value, at: { place: [], item: false, key } }))

  const level = (fields: readonly AnswerField[], names: string[], place: number[]): void => {
    fields.forEach((field, at) => {
      const here = [...place, at]
      const path = [...names, field.name]

      entries.push(
        ...Object.entries(field.also).map(([key, value]) => ({ path: [...path, key], value, at: { place: here, item: false, key } })),
        ...Object.entries(field.each).map(([key, value]) => ({ path: [...path, 'each item', key], value, at: { place: here, item: true, key } })),
      )
      level(field.fields, path, here)
    })
  }

  level(answer.fields, [], [])

  return entries
}

/** The answer without the key an entry of `stored()` stands for. */
export function withoutStored(answer: Answer, entry: StoredKey): Answer {
  const { place, item, key } = entry.at

  if (place.length === 0) {
    return { ...answer, also: without(answer.also, [key]) }
  }

  const down = (fields: AnswerField[], [at, ...deeper]: number[]): AnswerField[] =>
    fields.map((field, index) => {
      if (index !== at) {
        return field
      }

      if (deeper.length > 0) {
        return { ...field, fields: down(field.fields, deeper) }
      }

      return item ? { ...field, each: without(field.each, [key]) } : { ...field, also: without(field.also, [key]) }
    })

  return { ...answer, fields: down(answer.fields, place) }
}

/** A field's type as a flow's input names it: a group with `list` for a list of groups. */
const asInput = (type: FieldType): { type: InputType; list: boolean } => (type.endsWith('[]') ? { type: type.slice(0, -2) as InputType, list: true } : { type: type as InputType, list: false })

/** A stored version's words: a line a field, depth first, by its path, its type in words as a flow's input says them and what it is. */
export function lines(answer: Answer): { path: string; words: string; what: string }[] {
  const level = (fields: readonly AnswerField[], names: string[]): { path: string; words: string; what: string }[] =>
    fields.flatMap((field) => [
      { path: pathWords([...names, field.name]), words: typeWords({ ...asInput(field.type), required: field.required, values: field.values }), what: field.what },
      ...level(field.fields, [...names, field.name]),
    ])

  return level(answer.fields, [])
}

/** A reason as a sentence of its own: its first letter upper, and a full stop. */
export const reasonSentence = (reason: string): string => `${reason.charAt(0).toUpperCase()}${reason.slice(1)}.`
