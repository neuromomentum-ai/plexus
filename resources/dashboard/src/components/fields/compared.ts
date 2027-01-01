import { kindFor, kindOf, neverEqual, type Compared } from '../../values/cases'
import { problemsOf, rowSaid, type NumberedKind } from './faults'
import { typeInSentence } from './inputFields'

/** The server's sentences of the row at `index`. */
export const rowLines = (problems: readonly string[], kind: NumberedKind, index: number): string[] =>
  problems.filter((problem) => rowSaid(kind, problem) === index + 1)

/** The server's sentences of a stored value rows cannot draw: those of its setting, and those of its rows. */
export const storedLines = (problems: readonly string[], key: string, kind: NumberedKind): string[] =>
  problems.filter((problem) => rowSaid(kind, problem) !== null || problemsOf([problem], key, true).length > 0)

/** A value the type can never equal, in words: its kind, or the value itself, a fraction where the type is whole. */
const neverWords = (given: { type: string }, value: Compared): string => (kindOf(value) === kindFor(given) ? String(value) : typeInSentence(kindOf(value)!))

/** How a note about `name` begins: the field and its type. */
const typed = (name: string, given: { type: string; list?: boolean }): string => `${name} is ${typeInSentence(given.type, given.list)}`

/** The note of a text word on a field whose known type is no text, which no value of it meets; [] for a text and a single value of any type. */
export function noTextLines(name: string, given: { type: string; list?: boolean }): string[] {
  const mayBeText = given.list !== true && (given.type === 'string' || given.type === 'any')

  return mayBeText ? [] : [`${typed(name, given)}, so this condition never holds.`]
}

/** A note for each value held that `name`, of the type given, can never equal, once each; a value of no kind has none. */
export function neverEqualLines(name: string, given: { type: string; list?: boolean }, held: readonly unknown[]): string[] {
  const lines = held
    .filter((value): value is Compared => kindOf(value) !== null && neverEqual(given, value as Compared))
    .map((value) => `${typed(name, given)}, and is never equal to ${neverWords(given, value)}.`)

  return [...new Set(lines)]
}
