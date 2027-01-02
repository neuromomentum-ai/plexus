/** What a sub-flow's called run is given, by the called version's fields: the stored `input` as the rows of a form, and back. */
import { ANSWER } from '../components/fields/answer'
import type { InputField } from '../components/fields/inputFields'
import { groupFrom } from '../components/fields/values'
import { sameConfig } from '../graph/edit'
import { has, isObject, list, same, without } from '../plain'
import { inputFrom, kindOf, ownOf, put, stateFrom, unshown, type FieldState } from '../runInputForm'
import type { Field } from '../types'
import { entryForm } from './entry'
import { piecesOf, placeholder } from './path'

/** An entry of `input`: a text with values, a value of the run, a fixed value, or a group's own entries. */
export type GivenEntry = string | { path: string } | { value: unknown } | { fields: Record<string, unknown> }

/** By a field's name. */
export type GivenState = Record<string, GivenRow>

/** One field: the side of the switch that stands, and what each side holds. */
export interface GivenRow {
  side: 'fixed' | 'run'
  /** A plain text's, or that of a field of any value on its fixed side. */
  text: string
  /** The state of the field's control; null for a plain text, a field of any value and a group. */
  fixed: FieldState | null
  /** A group's own rows, at any depth; empty for any other field. */
  fields: GivenState
  /** The chosen value's path, empty for none; of a plain text, the path it is stored as, written while its text is that one piece. */
  path: string
  /** A group's entries that none of its fields names. */
  kept?: Record<string, unknown>
  /** What is written for the field: its entry as stored until the row itself changes; undefined for none. */
  entry?: unknown
  /** The stored entry where the form cannot show it. */
  stored?: unknown
}

/** The rows of the fields and the entries that no field names, of an `input` or of a group in it. */
export interface GivenLevel {
  rows: GivenState
  others: Record<string, unknown>
}

/** The editor's field of a value written as a text with values, named `name` under the setting at `key`. */
export const textFieldOf = (key: string, name: string): Field => ({ key: `${key}.${name}`, label: name, kind: 'long_text', template: true })

/** A text with values and no switch: a text that is no list and may be any. */
export const isPlainText = (field: InputField): boolean => kindOf(field) === 'text'

const typed = (field: InputField): boolean => isPlainText(field) || kindOf(field) === 'any'

/** The control's state of a field for a value; of an empty one for undefined. */
const controlOf = (field: InputField, value: unknown): FieldState => stateFrom([field], { [field.name]: value })[field.name]!

/** A field with nothing given, at its fixed side where it has one. */
export function emptyRow(field: InputField): GivenRow {
  const group = kindOf(field) === 'group'

  return { side: field.runAlone === true ? 'run' : 'fixed', text: '', fixed: typed(field) || group ? null : controlOf(field, undefined), fields: group ? givenState(field.fields, {}) : {}, path: '' }
}

/** Whether a value of a control is a text that reads as no number or no yes or no, or holds one, in a list or in an item. */
function unread(field: InputField, value: unknown): boolean {
  if (Array.isArray(value)) {
    return value.some((one) => unread(field, one))
  }

  if (isObject(value)) {
    return field.fields.some((inner) => unread(inner, ownOf(value, inner.name)))
  }

  // A value a number may be is chosen as its text.
  return typeof value === 'string' && ['integer', 'number', 'boolean'].includes(field.type) && !field.values.includes(value)
}

/** A value of a control without what is left blank in a list or in an item; undefined where nothing is left. */
function filled(field: InputField, value: unknown): unknown {
  if (!Array.isArray(value)) {
    return value
  }

  const items = field.type === 'group' ? value.flatMap((item) => (isObject(item) ? filledItem(field.fields, item) : [item])) : value.filter((one) => field.type === 'string' || typeof one !== 'string' || one.trim() !== '')

  return items.length === 0 ? undefined : items
}

/** The item without what is left blank, in a list of one; none for one that gives nothing. */
function filledItem(fields: readonly InputField[], item: Record<string, unknown>): Record<string, unknown>[] {
  const left: Record<string, unknown> = {}

  for (const field of fields) {
    const value = filled(field, ownOf(item, field.name))

    if (value !== undefined) {
      put(left, field.name, value)
    }
  }

  return Object.keys(left).length === 0 ? [] : [left]
}

/** What a control gives as a fixed value, a text it cannot read as it is typed; undefined for one left empty. */
const fixedOf = (field: InputField, state: FieldState): unknown => filled(field, inputFrom([field], { [field.name]: state })[field.name])

/** Whether a control shows a text that cannot be read as its value, or a list one that holds such a text. */
export const isUnread = (field: InputField, state: FieldState): boolean => unread(field, fixedOf(field, state))

/** What is said of a control at `path` for its texts that cannot be read, by the place of each: once for a list of values. */
export function unreadProblems(field: InputField, state: FieldState, path: readonly string[]): Record<string, string[]> {
  if ('items' in state) {
    return Object.assign({}, ...state.items.flatMap((item, at) => Object.entries(item).map(([name, inner]) => unreadProblems(field.fields.find((one) => one.name === name)!, inner, [...path, String(at), name]))))
  }

  if ('group' in state) {
    return Object.assign({}, ...field.fields.map((inner) => unreadProblems(inner, state.group[inner.name]!, [...path, inner.name])))
  }

  const at = path.join('.')

  return !isUnread(field, state) ? {} : { [at]: [field.type === 'boolean' ? `${at} must be a list of true or false` : field.type === 'integer' ? ANSWER.notWholeNumber : ANSWER.notNumber] }
}

/** The rows of the fields, for the `input` stored or a group's own entries. */
export function givenState(fields: readonly InputField[], stored: Record<string, unknown>): GivenState {
  return Object.fromEntries(fields.map((field) => [field.name, has(stored, field.name) ? { ...rowOf(field, stored[field.name]), entry: stored[field.name] } : emptyRow(field)]))
}

/** The text whose only piece is the path; null for a path no piece can hold. */
export function pieceText(path: string): string | null {
  const text = placeholder(path)

  return piecesOf(text)[0]?.path === path ? text : null
}

/** Whether the editor of a text can hold it: a fixed text is not read for values, so one that would be is no text of the editor's. */
const showsText = (field: InputField, form: 'text' | 'value', held: unknown): held is string =>
  field.runAlone !== true && typeof held === 'string' && (form === 'text' || (held !== '' && piecesOf(held).length === 0))

/** What the sides of the switch hold for a stored entry. */
function rowOf(field: InputField, entry: unknown): GivenRow {
  const empty = emptyRow(field)
  const stored = { ...empty, stored: entry }
  const given = typeof entry === 'string' ? { form: 'text' as const, held: entry } : entryForm(entry)

  if (given === null) {
    return stored
  }

  const { form, held } = given

  if (form === 'path') {
    if (typeof held !== 'string' || held === '') {
      return stored
    }

    const piece = pieceText(held)

    return !isPlainText(field) ? { ...empty, side: 'run', path: held } : piece === null ? stored : { ...empty, text: piece, path: held }
  }

  if (form === 'fields') {
    const entries = held === null ? null : groupFrom(held)

    if (kindOf(field) !== 'group' || entries === null) {
      return stored
    }

    const kept = notTaken(field.fields, entries)

    return { ...empty, fields: givenState(field.fields, entries), ...(Object.keys(kept).length > 0 ? { kept } : {}) }
  }

  if (typed(field)) {
    return showsText(field, form, held) ? { ...empty, text: held } : stored
  }

  if (empty.fixed === null || (form === 'text' && piecesOf(held as string).length > 0) || (field.type === 'group' && !list(held).every(isObject)) || unshown([field], { [field.name]: held }).length > 0) {
    return stored
  }

  const fixed = controlOf(field, held)
  const shown = field.list && Array.isArray(held) && held.length === 0

  return shown || (!unread(field, held) && sameConfig(fixedOf(field, fixed), held)) ? { ...empty, fixed } : stored
}

/** The entries of a group stored field by field; none for any other entry. */
const entriesOf = (entry: unknown): Record<string, unknown> => (isObject(entry) && isObject(entry.fields) ? entry.fields : {})

/** What the side that stands gives; undefined where it is left empty. */
function entryOf(field: InputField, row: GivenRow): GivenEntry | undefined {
  if (row.side === 'run') {
    return row.path === '' ? undefined : { path: row.path }
  }

  if (typed(field)) {
    return row.text === '' ? undefined : row.path !== '' && isPlainText(field) && row.text === placeholder(row.path) ? { path: row.path } : row.text
  }

  if (row.fixed === null) {
    const fields = givenFrom(field.fields, row.fields, row.kept, entriesOf(row.entry))

    return Object.keys(fields).length === 0 ? undefined : { fields }
  }

  const value = fixedOf(field, row.fixed)

  return value === undefined ? undefined : { value }
}

/**
 * The row with a part of it changed, and what is then written for it: as before where it gives the same, and while a
 * text of its control cannot be read as its value; nothing where the row turns to such a text from a value of the run.
 */
export function changedRow(field: InputField, row: GivenRow, part: Partial<GivenRow>): GivenRow {
  const next = { ...row, ...part }

  if (next.side === 'fixed' && next.fixed !== null && isUnread(field, next.fixed)) {
    return row.side === 'run' ? { ...next, entry: undefined } : next
  }

  const entry = entryOf(field, next)

  return { ...next, entry: sameConfig(entry ?? { fields: {} }, row.entry) ? row.entry : entry }
}

/**
 * What is written for the rows, with the `others` that no field names: in the order of `stored`, new entries after it.
 * A row with no entry is left out.
 */
export function givenFrom(fields: readonly InputField[], state: GivenState, others: Record<string, unknown> = {}, stored: Record<string, unknown> = {}): Record<string, unknown> {
  const given = { ...Object.fromEntries(fields.map((field) => [field.name, ownOf(state, field.name)?.entry])), ...others }
  const entries: Record<string, unknown> = {}

  for (const name of [...Object.keys(stored), ...Object.keys(given)]) {
    const entry = ownOf(given, name)

    if (entry !== undefined) {
      put(entries, name, entry)
    }
  }

  return entries
}

/** The rows with each control that shows a text it cannot read as its entry is stored, in a group too; the side that does not stand is left. */
export function withoutUnread(fields: readonly InputField[], state: GivenState): GivenState {
  const row = (field: InputField, held: GivenRow): GivenRow =>
    held.side === 'run'
      ? held
      : held.fixed === null
        ? { ...held, fields: withoutUnread(field.fields, held.fields) }
        : isUnread(field, held.fixed)
          ? givenState([field], held.entry === undefined ? {} : { [field.name]: held.entry })[field.name]!
          : held

  return Object.fromEntries(fields.flatMap((field) => (has(state, field.name) ? [[field.name, row(field, state[field.name]!)]] : [])))
}

/**
 * The rows for other fields: that of a field that is the same as before stays whole while `stored` still holds its
 * entry, any other is read from `stored`.
 */
export function recast(fields: readonly InputField[], before: readonly InputField[], state: GivenState, stored: Record<string, unknown>): GivenState {
  const read = givenState(fields, stored)
  const row = (field: InputField): GivenRow => {
    const held = before.some((one) => same(one, field)) ? ownOf(state, field.name) : undefined

    return held !== undefined && sameConfig(held.entry, ownOf(stored, field.name)) ? held : read[field.name]!
  }

  return Object.fromEntries(fields.map((field) => [field.name, row(field)]))
}

/** Whether an entry is none, or a group that gives nothing, which a run leaves out. */
const isNothing = (entry: unknown): boolean =>
  entry === undefined || (isObject(entry) && (isObject(entry.fields) || Array.isArray(entry.fields)) && Object.values(entry.fields).every(isNothing))

/** Whether the row gives something: an entry that is not none, or, on the fixed side, a text that cannot be read, its own or one in its group. */
const gives = (field: InputField, row: GivenRow): boolean =>
  !isNothing(row.entry) || (row.side === 'fixed' && (row.fixed !== null ? isUnread(field, row.fixed) : field.fields.some((inner) => gives(inner, ownOf(row.fields, inner.name) ?? emptyRow(inner)))))

/** The dot paths of the required fields given nothing: a group's own are asked for only once the group gives something. */
export function missing(fields: readonly InputField[], state: GivenState): string[] {
  return fields.flatMap((field) => {
    const row = ownOf(state, field.name) ?? emptyRow(field)

    if (!gives(field, row)) {
      return field.required ? [field.name] : []
    }

    return kindOf(field) === 'group' && row.side === 'fixed' && row.stored === undefined ? missing(field.fields, row.fields).map((path) => `${field.name}.${path}`) : []
  })
}

/** The stored entries that none of the fields has the name of. */
export function notTaken(fields: readonly InputField[], stored: Record<string, unknown>): Record<string, unknown> {
  return without(stored, fields.map((field) => field.name))
}

/** Whether a value of the run may be chosen for the field, by its type: a text takes any, a number a whole one too. */
export function fits(row: { type: string; list?: boolean }, field: InputField): boolean {
  const list = row.list === true

  if (row.type === 'any' || field.type === 'any' || (field.type === 'string' && !field.list)) {
    return true
  }

  return list === field.list && (row.type === field.type || (!list && field.type === 'number' && row.type === 'integer'))
}

/** The fields as those of a form: each named by its name, a group's own under it. */
export const fieldsOfGiven = (fields: readonly InputField[]): Field[] =>
  fields.map((field) => ({ key: field.name, label: field.name, ...(field.type === 'group' ? { kind: 'group', fields: fieldsOfGiven(field.fields) } : { kind: 'text' }) }))
