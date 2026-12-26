/** The conditions of a record's, an event's, a flow's or a mail's trigger as rows, read from and written to the `when` the trigger stores. */
import type { Compared, Kind } from './cases'
import { isObject } from '../plain'

export type Is = 'equals' | 'not_equals' | 'in' | 'contains' | 'not_contains' | 'changed'
/** A compared value's kind, with "Nothing" for the null a condition may compare with. */
export type FieldKind = Kind | 'null'

/**
 * A condition as a row: `value` is what "is", "is not" and the text words compare with, `values` what "is one of" does.
 * `none` holds that `value` holds nothing: an "is", "is not" or text word row is then stored with no way of comparing,
 * which the server refuses.
 */
export interface ConditionRow {
  field: string
  is: Is
  value: Compared | null
  values: (Compared | null)[]
  none?: boolean
}

/** The ways of comparing, in the order the choice offers them. */
export const IS: readonly Is[] = ['equals', 'not_equals', 'in', 'contains', 'not_contains', 'changed']

/** Each way of comparing as the page words it. */
export const IS_WORDS: Record<Is, string> = { changed: 'changed', equals: 'is', not_equals: 'is not', in: 'is one of', contains: 'contains', not_contains: 'does not contain' }

/** Whether a way of comparing takes a text alone. */
export const isText = (is: Is): boolean => is === 'contains' || is === 'not_contains'

const isValue = (value: unknown): value is Compared | null =>
  value === null || typeof value === 'string' || typeof value === 'boolean' || (typeof value === 'number' && Number.isFinite(value))

function conditionFrom(stored: unknown): ConditionRow | null {
  if (!isObject(stored) || typeof stored.field !== 'string') {
    return null
  }

  const keys = Object.keys(stored).filter((key) => key !== 'field')

  if (keys.length === 0) {
    return { field: stored.field, is: 'equals', value: '', values: [], none: true }
  }

  if (keys.length !== 1 || !(IS as readonly string[]).includes(keys[0]!)) {
    return null
  }

  const is = keys[0] as Is
  const held = stored[is]
  const row: ConditionRow = { field: stored.field, is, value: null, values: [] }

  if (is === 'changed') {
    return held === true ? row : null
  }

  if (is === 'in') {
    return Array.isArray(held) && held.every(isValue) ? { ...row, values: [...held] } : null
  }

  if (isText(is) && typeof held !== 'string') {
    return null
  }

  return isValue(held) ? { ...row, value: held } : null
}

/** The rows of a stored `when`; null where rows cannot write it back unchanged. */
export function conditionsFrom(stored: unknown): ConditionRow[] | null {
  if (!Array.isArray(stored)) {
    return null
  }

  const rows = stored.map(conditionFrom)

  return rows.every((row) => row !== null) ? (rows as ConditionRow[]) : null
}

/**
 * Each condition as the trigger stores it, its field and its one operator, none where it holds no value; undefined
 * for no condition, so `when` is left out.
 */
export function conditionsToStore(rows: readonly ConditionRow[]): Record<string, unknown>[] | undefined {
  if (rows.length === 0) {
    return undefined
  }

  return rows.map((row) => (row.none === true && row.is !== 'in' && row.is !== 'changed' ? { field: row.field } : { field: row.field, [row.is]: row.is === 'changed' ? true : row.is === 'in' ? [...row.values] : row.value }))
}

/**
 * The ways a condition may compare: "changed" only for a record trigger whose events list updated, and the two text
 * words only where `kind` is a text's or null, which a list and a field of no known type have.
 */
export function compares(trigger: string, on: readonly string[], kind: Kind | null): Is[] {
  return IS.filter((is) => (is !== 'changed' || (trigger === 'trigger.record' && on.includes('updated'))) && (!isText(is) || kind === null || kind === 'string'))
}
