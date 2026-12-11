/** The words of "Against another evaluation" and of a version's evaluations, apart from the pages so each is tested alone. */
import type { EvaluationComparison } from '../types'
import { EVALUATION_STATUS } from './names'

const figure = (n: number) => n.toLocaleString('en-US')

/** Only an evaluation that ended as passed or failed is compared, or offered to compare with. */
export function comparable(status: string): boolean {
  return status === EVALUATION_STATUS.passed || status === EVALUATION_STATUS.failed
}

/** A status in words, inside a sentence. A status not known here reads as not passed. */
export function statusWords(status: string): string {
  switch (status) {
    case EVALUATION_STATUS.passed:
      return 'passed'
    case EVALUATION_STATUS.error:
      return 'ended in an error'
    case EVALUATION_STATUS.running:
      return 'being played'
    default:
      return 'not passed'
  }
}

/**
 * The line over a comparison: which evaluation this one is set beside. Of the same version, it is said to have been
 * played before only when the API says so (`before`: it finished before this one began, or in that same second and
 * began first); when not, or when that is not known, the line claims only the version.
 */
export function againstHeading(comparison: Pick<EvaluationComparison, 'with' | 'same_version' | 'before'>): string {
  const { id, version } = comparison.with

  if (!comparison.same_version) {
    return `Against evaluation ${id} of version ${version.number}`
  }

  return comparison.before === true ? `Against evaluation ${id}, the same version played before` : `Against evaluation ${id}, also of version ${version.number}`
}

/** How a line of the lists reads: the other evaluation's share of passes, then this one's. */
export function legendOf(comparison: Pick<EvaluationComparison, 'with'>): string {
  return `Each line reads: evaluation ${comparison.with.id}, then this one.`
}

/** What the reader must know before reading the lists, in the words "Against the active version" uses for it. */
export function againstNotes(comparison: Pick<EvaluationComparison, 'same_cases'>): string[] {
  return comparison.same_cases === false ? ['It was played with a different case set, so this compares different questions.'] : []
}

/**
 * Above a comparison's lists, which count an overruled play as passed: a line for each evaluation compared that has
 * overrules in its numbers, in the order given (the other, then this one). None for an evaluation with none.
 */
export function countedOverruled(evaluations: readonly { id: number; overruled: number }[]): string[] {
  return evaluations
    .filter((one) => one.overruled > 0)
    .map((one) => `Evaluation ${one.id} counts ${figure(one.overruled)} ${one.overruled === 1 ? 'play' : 'plays'} overruled as passed.`)
}

/** An evaluation in the chooser. */
export function optionWords(other: { id: number; version: { number: number }; status: string }): string {
  return `Evaluation ${other.id}, version ${other.version.number}, ${statusWords(other.status)}`
}

/**
 * A version's evaluations in words, oldest first; null for none or one, which the verdict line says. Only the latest
 * are given when there are many: the sentence says so.
 */
export function history(evaluations: readonly { id: number; status: string }[], count: number, abandoned: number | null = null): string | null {
  const total = Math.max(count, evaluations.length)

  if (total < 2 || evaluations.length === 0) {
    return null
  }

  const words = evaluations
    .map((one) => (one.id === abandoned && one.status === EVALUATION_STATUS.running ? 'abandoned' : statusWords(one.status)))
    .join(', then ')

  return total > evaluations.length
    ? `Evaluated ${figure(total)} times: … ${words} (the latest ${figure(evaluations.length)} of ${figure(total)}).`
    : `Evaluated ${figure(total)} times: ${words}.`
}

/** The evaluation the address asks to compare with (`?with=`), as given: the last one, or null when there is none. */
export function withOf(query: Record<string, unknown>): string | null {
  const value = query.with
  const last = Array.isArray(value) ? value[value.length - 1] : value

  return typeof last === 'string' && last !== '' ? last : null
}
