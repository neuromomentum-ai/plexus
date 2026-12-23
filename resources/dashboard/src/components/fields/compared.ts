import { kindFor, kindOf, neverEqual, type Compared } from '../../values/cases'
import { typeInSentence } from './inputFields'

/** The server's sentences of row n, those that begin with `word` and its number followed by a space or a colon. */
export function rowLines(problems: readonly string[], word: string, index: number): string[] {
  const row = `${word} ${index + 1}`

  return problems.filter((problem) => problem.startsWith(row) && [' ', ':'].includes(problem.charAt(row.length)))
}

/** A value the type can never equal, in words: its kind, or the value itself, a fraction where the type is whole. */
const neverWords = (given: { type: string }, value: Compared): string => (kindOf(value) === kindFor(given) ? String(value) : typeInSentence(kindOf(value)!))

/** A note for each value held that `name`, of the type given, can never equal, once each; a value of no kind has none. */
export function neverEqualLines(name: string, given: { type: string; list?: boolean }, held: readonly unknown[]): string[] {
  const lines = held
    .filter((value): value is Compared => kindOf(value) !== null && neverEqual(given, value as Compared))
    .map((value) => `${name} is ${typeInSentence(given.type, given.list)}, and is never equal to ${neverWords(given, value)}.`)

  return [...new Set(lines)]
}
