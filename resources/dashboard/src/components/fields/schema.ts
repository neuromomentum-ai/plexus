/**
 * A structured answer (a JSON Schema of an object) as a list of properties, and back. A stored config's keys are sorted
 * at every level and its lists keep their order, so the order of `properties` is not stored and the order of `required`
 * is: the list shows the required properties in that order, then the others by name, and gives back exactly the value it
 * read, so a node opened and saved without an edit keeps its version's hash. Names may be `__proto__` or `constructor`:
 * objects are made with `Object.fromEntries` and read with `Object.hasOwn`, never by a bare lookup.
 */

export type PropertyType = 'string' | 'number' | 'integer' | 'boolean'

export interface Property {
  name: string
  type: PropertyType
  list: boolean
  required: boolean
  /** For a text that is not a list: its `enum`, the values it may be; none for any text, and for every other type. */
  values: string[]
}

export type Listing = { properties: Property[]; rest: Record<string, unknown> }

/** A type a property may be chosen as: one of the four, or a list of one (`string[]`). */
export type TypeChoice = PropertyType | `${PropertyType}[]`

const TYPES: readonly PropertyType[] = ['string', 'number', 'integer', 'boolean']

const NAMES: Record<PropertyType, string> = { string: 'Text', number: 'Number', integer: 'Whole number', boolean: 'Yes or no' }
const LISTS: Record<PropertyType, string> = { string: 'List of texts', number: 'List of numbers', integer: 'List of whole numbers', boolean: 'List of yes or no' }

/** The types a property may be chosen as, with the words the select says. */
export const typeChoices: { value: TypeChoice; label: string }[] = [
  ...TYPES.map((type) => ({ value: type, label: NAMES[type] })),
  ...TYPES.map((type) => ({ value: `${type}[]` as TypeChoice, label: LISTS[type] })),
]

const NOT_AN_OBJECT = 'it is not an object of properties'

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

const isType = (value: unknown): value is PropertyType => typeof value === 'string' && (TYPES as readonly string[]).includes(value)

/** Strings by code unit, as a stored config sorts its keys: never by locale. */
const byCodeUnit = (a: string, b: string): number => (a < b ? -1 : a > b ? 1 : 0)

/** One property's schema as a row, or the reason it cannot be one. */
function propertyOf(name: string, schema: unknown, required: boolean): Property | { reason: string } {
  if (!isObject(schema)) {
    return { reason: NOT_AN_OBJECT }
  }

  const type = schema.type
  const allowed = type === 'string' ? ['type', 'enum'] : type === 'array' ? ['type', 'items'] : ['type']
  const unexpected = Object.keys(schema)
    .filter((key) => !allowed.includes(key))
    .sort(byCodeUnit)[0]

  if (unexpected !== undefined) {
    return { reason: `the property ${name} holds ${unexpected}` }
  }

  if (!Object.hasOwn(schema, 'type')) {
    return { reason: NOT_AN_OBJECT }
  }

  if (type === 'array') {
    const items = schema.items

    return isObject(items) && Object.keys(items).length === 1 && isType(items.type)
      ? { name, type: items.type, list: true, required, values: [] }
      : { reason: `the property ${name} lists what the list cannot show` }
  }

  if (!isType(type)) {
    return { reason: `the property ${name} is of the type ${typeof type === 'string' ? type : JSON.stringify(type)}` }
  }

  if (!Object.hasOwn(schema, 'enum')) {
    return { name, type, list: false, required, values: [] }
  }

  const values = schema.enum

  return Array.isArray(values) && values.length > 0 && values.every((value) => typeof value === 'string') && keptByOneOf(values)
    ? { name, type, list: false, required, values: [...values] }
    : { reason: `the property ${name} holds enum` }
}

/**
 * Whether `One of` holds the values as they are: it reads a value a line, trimmed, and drops an empty line and a
 * repeat, so a value with a line break, a space at either end, an empty one or a repeat would change at the first
 * keystroke. Such values are edited as JSON.
 */
function keptByOneOf(values: string[]): boolean {
  const read = valuesFrom(values.join('\n'))

  return read.length === values.length && read.every((value, at) => value === values[at])
}

/**
 * The structured answer as a list of properties, or the first reason it cannot be one. `rest` is every top-level key
 * but `type`, `properties` and `required`, as it is. A `required` that is empty is not listed: no list gives it back.
 */
export function listed(value: unknown): Listing | { reason: string } {
  if (!isObject(value) || value.type !== 'object' || !isObject(value.properties)) {
    return { reason: NOT_AN_OBJECT }
  }

  const schemas = value.properties
  const required = Object.hasOwn(value, 'required') ? value.required : null

  if (
    required !== null &&
    (!Array.isArray(required) || required.length === 0 || !required.every((name) => typeof name === 'string') || new Set(required).size !== required.length)
  ) {
    return { reason: NOT_AN_OBJECT }
  }

  const named = (required ?? []) as string[]
  const stranger = named.find((name) => !Object.hasOwn(schemas, name))

  if (stranger !== undefined) {
    return { reason: `required names ${stranger}, which is no property` }
  }

  const wanted = new Set(named)
  const rows = new Map<string, Property>()

  // Each property is read from its own entry, never looked up by its name, which may be `__proto__`.
  for (const [name, schema] of Object.entries(schemas).sort(([a], [b]) => byCodeUnit(a, b))) {
    const row = propertyOf(name, schema, wanted.has(name))

    if ('reason' in row) {
      return row
    }

    rows.set(name, row)
  }

  const properties = [...named.map((name) => rows.get(name)!), ...[...rows.values()].filter((row) => !row.required)]
  const rest = Object.fromEntries(Object.entries(value).filter(([key]) => key !== 'type' && key !== 'properties' && key !== 'required'))

  return { properties, rest }
}

function schemaOfProperty(property: Property): Record<string, unknown> {
  if (property.list) {
    return { type: 'array', items: { type: property.type } }
  }

  return property.type === 'string' && property.values.length > 0 ? { type: 'string', enum: [...property.values] } : { type: property.type }
}

/**
 * The structured answer the list stands for: nothing for no property (the key leaves the settings), else `rest` with the
 * properties, and `required` in the list's order, left out when none is required.
 */
export function schemaOf(properties: Property[], rest: Record<string, unknown>): Record<string, unknown> | undefined {
  if (properties.length === 0) {
    return undefined
  }

  const required = properties.filter((property) => property.required).map((property) => property.name)

  return Object.fromEntries([
    ...Object.entries(rest),
    ['type', 'object'],
    ['properties', Object.fromEntries(properties.map((property) => [property.name, schemaOfProperty(property)]))],
    ...(required.length > 0 ? [['required', required]] : []),
  ])
}

/** What keeps the list from being a structured answer: a property with no name, or a name two properties share. */
export function propertyProblems(properties: Property[]): string[] {
  const problems: string[] = []
  const seen = new Set<string>()
  const twice = new Set<string>()

  if (properties.some((property) => property.name === '')) {
    problems.push('A property needs a name.')
  }

  for (const { name } of properties) {
    if (name !== '' && seen.has(name) && !twice.has(name)) {
      twice.add(name)
      problems.push(`Two properties are named ${name}.`)
    }

    seen.add(name)
  }

  return problems
}

/** The number of required properties, which come first. */
const requiredCount = (properties: Property[]): number => properties.filter((property) => property.required).length

/**
 * The list with a required property moved one place up or down among the required; the same list when it cannot move
 * (an end, or a property that is not required: the others follow by name, so their order is not theirs to choose).
 */
export function moved<T extends Property>(properties: T[], index: number, by: -1 | 1): T[] {
  const target = index + by

  if (properties[index]?.required !== true || target < 0 || target >= requiredCount(properties) || properties[target]?.required !== true) {
    return properties
  }

  const next = [...properties]

  ;[next[index], next[target]] = [next[target]!, next[index]!]

  return next
}

/** A property as it is added: a required text, unnamed. */
export const newProperty = (): Property => ({ name: '', type: 'string', list: false, required: true, values: [] })

/** The list with a new property (`made`, a new required text unless given) after the last required property. */
export function added<T extends Property>(properties: T[], made: T = newProperty() as T): T[] {
  const at = requiredCount(properties)

  return [...properties.slice(0, at), made, ...properties.slice(at)]
}

/** Where a property that is not required goes among the others: by name, after those of its name or before. */
function optionalPlace(properties: Property[], name: string): number {
  const at = properties.findIndex((property) => !property.required && byCodeUnit(property.name, name) > 0)

  return at === -1 ? properties.length : at
}

/** The list with a property made required (last among the required) or not (among the others, by name). */
export function withRequired<T extends Property>(properties: T[], index: number, required: boolean): T[] {
  const property = properties[index]

  if (property === undefined || property.required === required) {
    return properties
  }

  const others = properties.filter((_, at) => at !== index)
  const changed = { ...property, required }
  const at = required ? requiredCount(others) : optionalPlace(others, property.name)

  return [...others.slice(0, at), changed, ...others.slice(at)]
}

/** The type a property is chosen as. */
export const typeChoice = (property: Property): TypeChoice => (property.list ? `${property.type}[]` : property.type)

/** A property of another type; its values go unless it stays a text that is not a list. */
export function withType<T extends Property>(property: T, choice: TypeChoice): T {
  const list = choice.endsWith('[]')
  const type = (list ? choice.slice(0, -2) : choice) as PropertyType

  return { ...property, type, list, values: type === 'string' && !list ? property.values : [] }
}

/** The values of a text from what is typed, a value a line: each trimmed, the empty ones dropped, a repeat dropped. */
export function valuesFrom(text: string): string[] {
  return [...new Set(text.split(/\r\n?|\n/).map((line) => line.trim()).filter((line) => line !== ''))]
}

/** The line of a list with no property: no structured answer when the settings hold none, else one with no property yet. */
export const noPropertyLine = (value: unknown): string => (value === undefined ? 'No structured answer: the model answers in text.' : 'No property yet.')

/** The line over a structured answer the list cannot show. */
export const notListedLine = (reason: string): string => `This structure holds what the list cannot show (${reason}), so it is edited as JSON.`

/** Words joined as a sentence says them: `a`, `a and b`, `a, b and c`. */
function joined(words: string[]): string {
  return words.length < 2 ? words.join('') : `${words.slice(0, -1).join(', ')} and ${words[words.length - 1]}`
}

/** The line under the list that names the keys it keeps without showing them, or nothing when there are none. */
export function alsoHoldsLine(rest: Record<string, unknown>): string | null {
  const keys = Object.keys(rest)

  if (keys.length === 0) {
    return null
  }

  return keys.length === 1
    ? `Also holds ${keys[0]}, kept as it is: edit as JSON to change it.`
    : `Also holds ${joined(keys)}, kept as they are: edit as JSON to change them.`
}
