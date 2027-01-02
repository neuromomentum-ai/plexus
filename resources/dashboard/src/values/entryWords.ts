/** A given value, or its stored entry, on one line: for a card of the canvas and for a call in a run. */
import { readWords } from '../components/fields/values'
import { PLACEHOLDER } from '../graph/reads'
import { isObject } from '../plain'
import { plainWords } from './cases'
import { entryForm } from './entry'
import { pathWords } from './path'

/** A stored template with each value it reads from the run said as the form says it. */
export const inPaths = (words: string): string => words.replace(PLACEHOLDER, (_, path: string) => pathWords(path))

const grouped = (group: Record<string, unknown>, one: (value: unknown) => string): string =>
  Object.entries(group).map(([name, value]) => `${name} ${one(value)}`).join(', ')

/** A list by its items, a group by its names and values, the groups of a list with a semicolon between them. */
export function valueWords(value: unknown): string {
  if (typeof value === 'boolean') {
    return plainWords(value)
  }

  if (Array.isArray(value) && value.length > 0) {
    return value.map(valueWords).join(value.some(isObject) ? '; ' : ', ')
  }

  return isObject(value) && Object.keys(value).length > 0 ? grouped(value, valueWords) : readWords(value)
}

/** A stored entry: a text with its values, a value of the run, a fixed value or a group of entries. */
export function entryWords(entry: unknown): string {
  const held = entryForm(entry)

  if (held?.form === 'path' && typeof held.held === 'string') {
    return pathWords(held.held)
  }

  if (held?.form === 'value') {
    return valueWords(held.held)
  }

  return held?.form === 'fields' && isObject(held.held) ? grouped(held.held, entryWords) : inPaths(readWords(entry))
}
