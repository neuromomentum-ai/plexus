import { isObject, sentence } from '../../plain'
/**
 * The fields a trigger's `input` setting names, as rows, and back. A key that is false or empty is not written, so two
 * lists that say the same are the same bytes. A group with `list` is a list of groups; neither holds a group.
 */

/** A group with `list` true is a list of groups. */
export type InputType = 'string' | 'number' | 'integer' | 'boolean' | 'group'

/** `any` is never stored in a list: it is a field of a record, an event or a flow's output whose type nobody named. */
export type FormType = InputType | 'any'

export interface InputField {
  name: string
  type: FormType
  list: boolean
  required: boolean
  /** For a text that is no list: the values it may be; none for any text. */
  values: string[]
  /** For a group and a list of groups: its own fields. */
  fields: InputField[]
  /** A chat trigger's own text, which the run is given even when it is left empty. */
  chatText?: true
  /** What the field is, said under its control. */
  what?: string
  /** Who takes the value, where it is no run. */
  taker?: 'tool'
  /** A value no form can hold, which a step before gives: no box stands for it. */
  runAlone?: true
}

const TYPES: readonly InputType[] = ['string', 'number', 'integer', 'boolean', 'group']
const SIMPLE: readonly InputType[] = ['string', 'number', 'integer', 'boolean']
const KEYS = ['name', 'type', 'list', 'required', 'one_of', 'fields']

/** The words of each type a field may be chosen as, by its choice: a type, or a list of one (`string[]`). */
export const TYPE_WORDS: Record<string, string> = {
  string: 'Text',
  number: 'Number',
  integer: 'Whole number',
  boolean: 'Yes or no',
  'string[]': 'List of texts',
  'number[]': 'List of numbers',
  'integer[]': 'List of whole numbers',
  'boolean[]': 'List of yes or no',
  group: 'Group of fields',
  'group[]': 'List of groups',
}

const NAME = /^[A-Za-z_][A-Za-z0-9_]{0,63}$/

const isType = (value: unknown): value is InputType => typeof value === 'string' && (TYPES as readonly string[]).includes(value)
const isFlag = (value: unknown): boolean => value === undefined || typeof value === 'boolean'

/** One stored field as a row, or null where a row cannot show what it holds. */
function fieldFrom(stored: unknown, inGroup: boolean): InputField | null {
  if (!isObject(stored) || Object.keys(stored).some((key) => !KEYS.includes(key))) {
    return null
  }

  const { name, type, list, required, one_of: values, fields } = stored

  if (typeof name !== 'string' || !isType(type) || !isFlag(list) || !isFlag(required) || (type === 'group' && inGroup)) {
    return null
  }

  const isList = list === true
  const read: InputField = { name, type, list: isList, required: required === true, values: [], fields: [] }

  if (values !== undefined) {
    if (!Array.isArray(values) || !values.every((value) => sentence(value) !== null) || (values.length > 0 && (type !== 'string' || isList))) {
      return null
    }

    read.values = [...(values as string[])]
  }

  if (fields !== undefined) {
    const own = type === 'group' ? levelFrom(fields, true) : null

    if (own === null) {
      return null
    }

    read.fields = own
  }

  return read
}

function levelFrom(stored: unknown, inGroup: boolean): InputField[] | null {
  if (!Array.isArray(stored)) {
    return null
  }

  const rows: InputField[] = []

  for (const field of stored) {
    const row = fieldFrom(field, inGroup)

    if (row === null) {
      return null
    }

    rows.push(row)
  }

  return rows
}

/** The rows of a stored `input` setting; none for no setting, null where the stored value is no list rows can draw. */
export function fieldsFrom(stored: unknown): InputField[] | null {
  return stored === undefined || stored === null ? [] : levelFrom(stored, false)
}

function fieldToStore(field: InputField): Record<string, unknown> {
  return Object.fromEntries([
    ['name', field.name],
    ['type', field.type],
    ...(field.list ? [['list', true]] : []),
    ...(field.required ? [['required', true]] : []),
    ...(field.values.length > 0 ? [['one_of', [...field.values]]] : []),
    ...(field.fields.length > 0 ? [['fields', field.fields.map(fieldToStore)]] : []),
  ])
}

/** The `input` setting the rows stand for; nothing for no field, so the key leaves the settings. */
export function fieldsToStore(fields: readonly InputField[]): unknown[] | undefined {
  return fields.length === 0 ? undefined : fields.map(fieldToStore)
}

/** A field as it is added: an unnamed text that is not required. */
export const newField = (): InputField => ({ name: '', type: 'string', list: false, required: false, values: [], fields: [] })

/** The choice a field's type stands at in a select. */
export const typeChoice = (field: Pick<InputField, 'type' | 'list'>): string => (field.list ? `${field.type}[]` : field.type)

/** The types a field may be chosen as, with their words: inside a group neither kind of group. */
export function typeChoices(inGroup: boolean): { value: string; label: string }[] {
  const values = [...SIMPLE, ...SIMPLE.map((type) => `${type}[]`), ...(inGroup ? [] : ['group', 'group[]'])]

  return values.map((value) => ({ value, label: TYPE_WORDS[value]! }))
}

/** A field of the type a choice names; its values go unless it stays a text that is no list, its fields unless it stays a group. */
export function withTypeChoice(field: InputField, choice: string): InputField {
  const list = choice.endsWith('[]')
  const type = (list ? choice.slice(0, -2) : choice) as InputType

  return { ...field, type, list, values: type === 'string' && !list ? field.values : [], fields: type === 'group' ? field.fields : [] }
}

export function typeName(type: string, list = false): string {
  return type === 'any' ? 'Any value' : (TYPE_WORDS[list ? `${type}[]` : type] ?? type)
}

/** The type in words inside a sentence: `a whole number`, `a list of texts`, `a list` of any values, `yes or no`. */
export function typeInSentence(type: string, list = false): string {
  if (type === 'any' && list) {
    return 'a list'
  }

  const words = typeName(type, list).toLowerCase()

  return type === 'boolean' && !list ? words : `a ${words}`
}

/** The type in words, then that the field is required, then the values a text may be: `Text, one of warm, plain`. */
export function typeWords(field: Pick<InputField, 'type' | 'list' | 'required' | 'values' | 'runAlone'>): string {
  return [field.runAlone === true ? 'a value from the run' : field.type === 'any' ? 'any value' : typeName(field.type, field.list), field.required ? 'required' : null, field.values.length > 0 ? `one of ${field.values.join(', ')}` : null]
    .filter((part) => part !== null)
    .join(', ')
}

/** A field's type in a list that is read and not typed, where a field may have no type. */
export const ANY_WORDS = 'any value: its type is not named'

/** A line of what a run is given, read only: the field's path and its type in words. */
export interface TakenLine {
  path: string
  words: string
  /** What the field is, said under its line. */
  what?: string
}

export const takenWords = (field: InputField): string => (field.type === 'any' ? ANY_WORDS : typeWords(field))

/** A line a field, a group's fields under it as `{group} › {name}`. */
export function takenLines(fields: readonly InputField[]): TakenLine[] {
  return fields.flatMap((field) => [{ path: field.name, words: takenWords(field) }, ...field.fields.map((inner) => ({ path: `${field.name} › ${inner.name}`, words: takenWords(inner) }))])
}

/** The faults a row of fields may have, as a flow's input and an agent's structured answer say them. */
export const FIELD_FAULTS = {
  unnamed: 'A field needs a name.',
  twice: (name: string): string => `Two fields are named ${name}.`,
  emptyGroup: (name: string): string => `${name === '' ? 'A field' : name} is a group and needs a field.`,
}

/** What keeps the rows from being a list the server takes, in the form's manner, each sentence once. */
export function fieldProblems(fields: readonly InputField[], chat: boolean): string[] {
  const twice: string[] = []
  const grammar: string[] = []
  const empty: string[] = []
  let unnamed = false

  const level = (rows: readonly InputField[]): void => {
    const seen = new Set<string>()

    for (const row of rows) {
      if (row.name === '') {
        unnamed = true
      } else if (seen.has(row.name)) {
        twice.push(FIELD_FAULTS.twice(row.name))
      } else if (!NAME.test(row.name)) {
        grammar.push(`${row.name} is not a letter or _ and then letters, digits or _.`)
      }

      seen.add(row.name)

      if (row.type === 'group') {
        if (row.fields.length === 0) {
          empty.push(FIELD_FAULTS.emptyGroup(row.name))
        }

        level(row.fields)
      }
    }
  }

  level(fields)

  const chatText = chat && fields.some((row) => row.name === 'text') ? ['A chat trigger always has text.'] : []

  return [...new Set([...twice, ...(unnamed ? [FIELD_FAULTS.unnamed] : []), ...grammar, ...empty, ...chatText])]
}

/** The trigger whose run is given a message's text before any field its `input` names. */
export const CHAT_TRIGGER = 'trigger.chat'

/** The four triggers whose `input` setting names the fields a run is given. */
export const INPUT_TRIGGERS: readonly string[] = ['trigger.manual', CHAT_TRIGGER, 'trigger.webhook', 'trigger.schedule']

/**
 * The fields a stored trigger's `input` names, a chat trigger's text first; null for another type, for no field and
 * for a setting rows cannot draw, which is shown as stored.
 */
export function takenOf(type: string, config: Record<string, unknown>): InputField[] | null {
  const fields = INPUT_TRIGGERS.includes(type) ? fieldsFrom(config.input) : null

  if (fields === null || fields.length === 0) {
    return null
  }

  return type === CHAT_TRIGGER ? [{ ...newField(), name: 'text', required: true }, ...fields] : fields
}
