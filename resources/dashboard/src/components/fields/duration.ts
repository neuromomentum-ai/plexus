/** A length of time as a node's config writes it, read and written by the server's rule (`Duration.php`). */
import { phpTrim } from '../../plain'

export type Unit = 'minute' | 'hour' | 'day'

export const UNITS: Unit[] = ['minute', 'hour', 'day']

// eslint-disable-next-line no-control-regex -- the set PCRE's \s matches, and only that is space here
const RULE = /^([1-9][0-9]{0,5})[ \t\n\x0B\f\r]+(minute|hour|day)s?$/

/** A whole number from 1 of at most six digits, as the rule takes it. */
export const COUNT = /^[1-9][0-9]{0,5}$/

/** The number and the unit of a stored text, or null where the server would not read it. */
export function parsed(text: unknown): { count: number; unit: Unit } | null {
  if (typeof text !== 'string') {
    return null
  }

  const match = RULE.exec(phpTrim(text))

  return match === null ? null : { count: Number(match[1]), unit: match[2] as Unit }
}

/** The text of a number and its unit: `1 hour`, `2 hours`. */
export function written(count: number, unit: Unit): string {
  return `${count} ${unit}${count === 1 ? '' : 's'}`
}

/** A unit as the form says it, after a number. */
export const unitWords = (unit: Unit): string => `${unit}s`
