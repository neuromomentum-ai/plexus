import { has, isObject, without } from '../plain'
/** A condition's cases as rows, read from and written to the shape the node stores: pure, so each is tested alone. */

/** How a case compares: `exists` is "is there", `missing` is "is not there", both stored under `exists`. */
export type Compare = 'equals' | 'in' | 'matches' | 'exists' | 'missing'
export type Kind = 'string' | 'number' | 'boolean'
export type Compared = string | number | boolean

/** The kinds of a compared or fixed value as a choice offers them. */
export const VALUE_KINDS: { value: Kind; label: string }[] = [
  { value: 'string', label: 'Text' },
  { value: 'number', label: 'Number' },
  { value: 'boolean', label: 'Yes or no' },
]

/**
 * A case as a row: the value of each way of comparing, and `more`, the stored keys the row does not show. `none`, read
 * for "is" alone, holds that "is" holds no value: such a row, and one that is one of no value, is stored with no way
 * of comparing.
 */
export interface CaseRow {
  port: string
  path: string
  compare: Compare
  value: Compared
  values: Compared[]
  pattern: string
  more: Record<string, unknown>
  none?: boolean
}

/** How each way of comparing is said. */
export const COMPARE_WORDS: Record<Compare, string> = { equals: 'is', in: 'is one of', matches: 'matches the pattern', exists: 'is there', missing: 'is not there' }

/** What a case compares the value it reads with: none for "is there", "is not there" and an "is" of no value. */
export function comparedValues(row: CaseRow): Compared[] {
  if (row.compare === 'equals') {
    return row.none === true ? [] : [row.value]
  }

  return row.compare === 'in' ? row.values : row.compare === 'matches' ? [row.pattern] : []
}

/** The ways of comparing, in the order the choice offers them. */
export const COMPARES: readonly Compare[] = ['equals', 'in', 'matches', 'exists', 'missing']

const OPERATORS = ['equals', 'in', 'matches', 'exists']

/** Whether a value is a text, a yes or no or a finite number: one that a case or a fixed value may hold. */
export const isCompared = (value: unknown): value is Compared => typeof value === 'string' || typeof value === 'boolean' || (typeof value === 'number' && Number.isFinite(value))

/** One stored case as a row; null where no row can write it back unchanged. */
export function caseFrom(stored: unknown): CaseRow | null {
  if (!isObject(stored) || typeof stored.port !== 'string' || typeof stored.path !== 'string') {
    return null
  }

  const given = OPERATORS.filter((operator) => has(stored, operator))

  if (given.length === 0) {
    const more = without(stored, ['port', 'path'])

    return { port: stored.port, path: stored.path, compare: 'equals', value: '', values: [], pattern: '', more, none: true }
  }

  if (given.length !== 1) {
    return null
  }

  const operator = given[0]!
  const held = stored[operator]
  const more = without(stored, ['port', 'path', operator])
  const row: CaseRow = { port: stored.port, path: stored.path, compare: 'equals', value: '', values: [], pattern: '', more }

  if (operator === 'equals') {
    return isCompared(held) ? { ...row, value: held } : null
  }

  if (operator === 'in') {
    return Array.isArray(held) && held.every(isCompared) ? { ...row, compare: 'in', values: [...held] } : null
  }

  if (operator === 'matches') {
    return typeof held === 'string' ? { ...row, compare: 'matches', pattern: held } : null
  }

  return typeof held === 'boolean' ? { ...row, compare: held ? 'exists' : 'missing' } : null
}

/**
 * The rows of a stored `cases`, a list or a keyed map in its order; null where rows cannot write it back unchanged,
 * a map with a key of digits alone among them, which JavaScript orders otherwise than the node reads it.
 */
export function casesFrom(stored: unknown): CaseRow[] | null {
  if (!Array.isArray(stored) && !isObject(stored)) {
    return null
  }

  if (isObject(stored) && Object.keys(stored).some((key) => /^\d+$/.test(key))) {
    return null
  }

  const rows = Object.values(stored).map(caseFrom)

  return rows.every((row) => row !== null) ? (rows as CaseRow[]) : null
}

/**
 * Each case as the node stores it: `port`, `path`, its one operator, none for a row of no value, then the keys the row
 * does not show.
 */
export function casesToStore(rows: readonly CaseRow[]): Record<string, unknown>[] {
  return rows.map((row) => {
    const operator = {
      equals: { equals: row.value },
      in: { in: [...row.values] },
      matches: { matches: row.pattern },
      exists: { exists: true },
      missing: { exists: false },
    }[row.compare]

    const valueless = (row.compare === 'equals' && row.none === true) || (row.compare === 'in' && row.values.length === 0)

    return { port: row.port, path: row.path, ...(valueless ? {} : operator), ...row.more }
  })
}

export function kindOf(value: unknown): Kind | null {
  return isCompared(value) ? (typeof value as Kind) : null
}

type Typed = { type: string; list?: boolean } | null

/** The kind a known type fixes; null where the person chooses it: for any type, one not said, a group, a list. */
export function kindFor(given: Typed): Kind | null {
  if (given === null || given.list === true) {
    return null
  }

  return ({ string: 'string', number: 'number', integer: 'number', boolean: 'boolean' } as Record<string, Kind>)[given.type] ?? null
}

/** The ways a new case may compare a value of the type: a group or a list is there or not, and equals nothing else. */
export function comparesFor(given: Typed): Compare[] {
  return given !== null && (given.list === true || given.type === 'group') ? ['exists', 'missing'] : [...COMPARES]
}

/** Whether a value of the type is never `===` to the value: one of another kind, or a fraction where it is whole. */
export function neverEqual(given: Typed, value: Compared): boolean {
  if (given === null || given.type === 'any') {
    return false
  }

  return kindFor(given) !== kindOf(value) || (given.type === 'integer' && !Number.isInteger(value))
}

/** A number as JSON writes one, so a text such as `0x10`, ` 5` or `Infinity` is none. */
const NUMBER = /^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/

/** A value in words: a yes or no as "Yes" and "No", another as it is. */
export const plainWords = (value: Compared): string =>
  typeof value === 'boolean' ? (value ? 'Yes' : 'No') : String(value)

/** A typed text in a kind: a number's text as the number, "Yes" and "No" as a yes or no; null for what is none. */
export function read(text: string, kind: Kind): Compared | null {
  if (kind === 'string') {
    return text
  }

  if (kind === 'boolean') {
    return text === 'Yes' ? true : text === 'No' ? false : null
  }

  return NUMBER.test(text) && Number.isFinite(Number(text)) ? Number(text) : null
}
