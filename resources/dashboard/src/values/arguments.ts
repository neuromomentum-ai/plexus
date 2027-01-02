/** A tool step's `arguments`, by what the tool says of them: as the entries the rows of a form draw, and back. */
import type { InputField } from '../components/fields/inputFields'
import { groupFrom, numberFrom } from '../components/fields/values'
import { sameConfig } from '../graph/edit'
import { has, isObject } from '../plain'
import { ownOf, put } from '../runInputForm'
import type { ToolArgument, ToolArgumentField, ToolDetail } from '../tools/types'
import type { Registry } from '../types'
import { entryForm } from './entry'
import { isPlainText, pieceText } from './given'
import { piecesOf } from './path'

/** What the registry says of a tool; null for one it does not hold. */
export const toolDetail = (registry: Registry | null, tool: unknown): ToolDetail | null => registry?.tool_details.find((one) => one.name === tool) ?? null

/** The arguments a registered tool names; null where it is not known, and for one that names none, which takes any. */
export function namedBy(registry: Registry | null, tool: unknown): ToolArgument[] | null {
  const named = toolDetail(registry, tool)?.arguments ?? []

  return named.length === 0 ? null : named
}

/** The arguments a tool names, or the fields of one that is a group, as the fields of a form. */
export const fieldsOfArguments = (named: readonly (ToolArgument | ToolArgumentField)[]): InputField[] =>
  named.map((one) => ({
    name: one.name,
    type: one.type,
    list: 'list' in one && one.list === true,
    required: one.required,
    values: one.one_of ?? [],
    fields: 'fields' in one ? fieldsOfArguments(one.fields ?? []) : [],
    taker: 'tool',
    ...(one.description === null ? {} : { what: one.description }),
    ...('from_run' in one && one.from_run === true ? { runAlone: true } : {}),
  }))

const YES = ['true', '1', 'yes']
const NO = ['false', '0', 'no']

/** A fixed text as the type of its field, as the server turns it; undefined for one that does not read so. */
function readAs({ type }: InputField, text: string): unknown {
  if (type === 'boolean') {
    const said = text.toLowerCase()

    return YES.includes(said) ? true : NO.includes(said) ? false : undefined
  }

  if (type !== 'number' && type !== 'integer') {
    return type === 'string' ? text : undefined
  }

  const number = numberFrom(text, false)
  // A whole number past what the page can hold would be shown as another one.
  const sound = number.ok && (type === 'number' || (/^-?\d+$/.test(text.trim()) && Number.isSafeInteger(number.value)))

  return sound ? number.value : undefined
}

/** A text of an argument that is no plain text, as an entry: a lone placeholder's path, the value it reads as, or itself. */
function entryOfText(field: InputField, stored: string): unknown {
  // The server takes a number out of the spaces around it, and any other value as it stands.
  const text = !field.list && (field.type === 'integer' || field.type === 'number') ? stored.trim() : stored
  const [piece, ...others] = piecesOf(text)

  if (piece !== undefined) {
    return others.length === 0 && piece.to - piece.from === text.length ? { path: piece.path } : stored
  }

  // A choice holds its values as texts, those of a number too.
  if (!field.list && field.type !== 'boolean' && field.values.includes(text)) {
    return { value: text }
  }

  const value = field.list ? undefined : readAs(field, stored)

  return value === undefined ? stored : { value }
}

/** One stored argument as an entry; undefined for an empty text, which gives an argument of another type nothing. */
function entryOf(field: InputField, stored: unknown): unknown {
  if (typeof stored === 'string') {
    return isPlainText(field) ? stored : stored === '' ? undefined : entryOfText(field, stored)
  }

  const held = field.type === 'group' ? entryForm(stored) : null

  return held?.form === 'fields' ? { fields: givenOfArguments(field.fields, groupFrom(held.held) ?? {}) } : stored
}

/**
 * What `arguments` holds as the entries of a form: a lone placeholder as a value of the run, a fixed text as the value
 * its type reads, and a text that reads as neither as it is stored, which the form shows so.
 */
export function givenOfArguments(fields: readonly InputField[], stored: Record<string, unknown>): Record<string, unknown> {
  const given: Record<string, unknown> = {}

  for (const [name, entry] of Object.entries(stored)) {
    const field = fields.find((one) => one.name === name)
    const read = field === undefined ? entry : entryOf(field, entry)

    if (read !== undefined) {
      put(given, name, read)
    }
  }

  return given
}

/** The text that stands for an entry of a plain type or for a value of the run; the entry itself where no text says it. */
function textOf(entry: unknown): unknown {
  const held = entryForm(entry)

  if (held?.form === 'path') {
    return typeof held.held === 'string' ? (pieceText(held.held) ?? entry) : entry
  }

  if (held?.form !== 'value' || !['string', 'number', 'boolean'].includes(typeof held.held)) {
    return entry
  }

  const text = String(held.held)

  return piecesOf(text).length > 0 ? entry : text
}

/** An argument given this entry: a group's own each by itself, any other as a text where one says it. */
function written(field: InputField, entry: unknown, stored: unknown): unknown {
  const held = field.type === 'group' && !field.list ? entryForm(entry) : null

  if (held?.form !== 'fields' || !isObject(held.held)) {
    return textOf(entry)
  }

  const before = entryForm(stored)

  return { fields: argumentsOfGiven(field.fields, held.held, before?.form === 'fields' ? (groupFrom(before.held) ?? {}) : {}) }
}

/** The entries of a form as `arguments` holds them. One that was not edited is written exactly as it was `stored`. */
export function argumentsOfGiven(fields: readonly InputField[], given: Record<string, unknown>, stored: Record<string, unknown>): Record<string, unknown> {
  const before = givenOfArguments(fields, stored)
  const made: Record<string, unknown> = {}

  for (const name of new Set([...Object.keys(stored), ...Object.keys(given)])) {
    const entry = ownOf(given, name)
    const field = fields.find((one) => one.name === name)

    if (has(stored, name) && sameConfig(entry, ownOf(before, name))) {
      put(made, name, stored[name])
    } else if (entry !== undefined) {
      put(made, name, field === undefined ? entry : written(field, entry, ownOf(stored, name)))
    }
  }

  return made
}
