/** A Transform's stored `values` as rows and back: what an action is, says and offers. */
import { pathWords } from '../format'
import { has, isObject } from '../plain'
import { isCompared } from './cases'
import { entryForm } from './entry'
import type { Offered } from './offered'
import { unlisted } from './path'

export type Action = { take: string } | { first: number } | { join: string } | { count: true }

const KINDS = ['take', 'first', 'join', 'count'] as const

export type ActionKind = (typeof KINDS)[number]

/** What each kind of action is called. */
export const ACTION_WORDS: Record<ActionKind, string> = {
  take: 'Take one field of each item',
  first: 'Keep the first',
  join: 'Join into one text',
  count: 'Count the items',
}

/** One named value as stored; a path may be empty, a value not chosen yet. */
export interface ShapedRow {
  name: string
  from: string | { path: string } | { value: string | number | boolean }
  then?: Action[] | null
}

/** The fields of one item that can be taken, `'none'` where the list says none, null where there is no list. */
export type Fields = { path: string; words: string }[] | 'none' | null

/** The texts a join is offered with, beside one of your own. */
export const JOINS: readonly { text: string; words: string }[] = [
  { text: '\n', words: 'a new line' },
  { text: ', ', words: 'a comma' },
  { text: ' ', words: 'a space' },
]

/** Null for a text of your own. */
export const joinWords = (text: string): string | null => JOINS.find((join) => join.text === text)?.words ?? null

/** The kind of an action that is one of the four; null for anything else. */
function kindOf(action: unknown): ActionKind | null {
  const [kind, ...others] = isObject(action) ? Object.keys(action) : []

  if (others.length > 0 || kind === undefined) {
    return null
  }

  const held = (action as Record<string, unknown>)[kind]
  const sound: Record<ActionKind, boolean> = {
    take: typeof held === 'string' && held !== '',
    first: Number.isSafeInteger(held) && (held as number) >= 1,
    join: typeof held === 'string',
    count: held === true,
  }

  return has(sound, kind) && sound[kind as ActionKind] ? (kind as ActionKind) : null
}

/** Whether the actions can be drawn: each one of the four, a field taken once, nothing after a join or a count. */
function chain(then: unknown): boolean {
  if (!Array.isArray(then)) {
    return false
  }

  const kinds = then.map(kindOf)

  return (
    kinds.every((kind) => kind !== null) &&
    kinds.filter((kind) => kind === 'take').length <= 1 &&
    kinds.slice(0, -1).every((kind) => kind !== 'join' && kind !== 'count')
  )
}

/** Whether a row is one the form can draw. */
function isShapedRow(row: unknown): row is ShapedRow {
  if (!isObject(row) || typeof row.name !== 'string') {
    return false
  }

  const { from } = row
  const then = row.then ?? []
  const entry = entryForm(from)
  const path = entry?.form === 'path' && typeof entry.held === 'string'
  const fixed = entry?.form === 'value' && isCompared(entry.held)

  if (typeof from !== 'string' && !path && !fixed) {
    return false
  }

  return chain(then) && (path || (then as unknown[]).length === 0)
}

/** The rows of a stored value, none for an absent one; null where the form cannot draw it. */
export function shapedRows(value: unknown): ShapedRow[] | null {
  if (value === undefined || value === null) {
    return []
  }

  return Array.isArray(value) && value.every(isShapedRow) ? value : null
}

export function actionWords(action: Action): { words: string; own: string | null } {
  if ('take' in action) {
    return { words: `${ACTION_WORDS.take}: ${pathWords(action.take.split('.'))}`, own: null }
  }

  if ('first' in action) {
    return { words: `${ACTION_WORDS.first}: ${action.first}`, own: null }
  }

  if ('join' in action) {
    const words = joinWords(action.join)
    const head = `${ACTION_WORDS.join}:`

    return words === null ? { words: head, own: action.join } : { words: `${head} ${words}`, own: null }
  }

  return { words: ACTION_WORDS.count, own: null }
}

/** The fields of one item of what a source offers, by its row; no list among them, and nothing under one. */
export function fieldsOffered(row: Pick<Offered, 'type' | 'list' | 'fields'> | null): Fields {
  if (row === null || !row.list) {
    return null
  }

  const fields = unlisted(row.type === 'group' ? (row.fields ?? []) : []).filter((field) => field.list !== true)

  if (fields.length === 0) {
    return 'none'
  }

  return fields.map((field) => ({ path: field.path, words: pathWords(field.path.split('.')) }))
}

/** What the choice at a place of the chain offers; the place after the last is one for a new action. */
export function actionsOffered(then: Action[], at: number): ActionKind[] {
  const taken = then.some((action, index) => index !== at && 'take' in action)
  const last = at >= then.length - 1

  return KINDS.filter((kind) => (kind === 'take' ? !taken : kind === 'first' || last))
}

export const mayAdd = (then: Action[]): boolean => !then.some((action) => 'join' in action || 'count' in action)

/** What an action holds once its choice is turned; a take only where a field is offered, else the first ten. */
export function actionOf(kind: ActionKind, fields: Fields): Action {
  if (kind === 'take' && Array.isArray(fields)) {
    return { take: fields[0]!.path }
  }

  if (kind === 'join') {
    return { join: '\n' }
  }

  return kind === 'count' ? { count: true } : { first: 10 }
}

/** The action `Add an action` adds: a take where one is offered and a field is known. */
export const newAction = (offered: readonly string[], fields: Fields): Action =>
  actionOf(offered.includes('take') ? 'take' : 'first', fields)

/** The names of the rows that have one, in order, also of a value the form cannot draw. */
export function shapedNames(value: unknown): string[] {
  const rows: unknown[] = Array.isArray(value) ? value : []

  return rows.flatMap((row) => (isObject(row) && typeof row.name === 'string' && row.name !== '' ? [row.name] : []))
}

/** The value with each row's `from` as `moved` gives it and nothing else touched; the very value where none changes. */
export function shapedMoved(value: unknown, moved: (entry: unknown) => unknown): unknown {
  if (!Array.isArray(value)) {
    return value
  }

  const next = value.map((row) => {
    if (!isObject(row) || !has(row, 'from')) {
      return row
    }

    const from = moved(row.from)

    return from === row.from ? row : { ...row, from }
  })

  return next.every((row, at) => row === value[at]) ? value : next
}
