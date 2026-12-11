import { PLAY_MARK, PLAY_RESULT } from './evaluations/names'
import type { CaseSummary, PlaySummary } from './types'

export type MarkShape = (typeof PLAY_MARK)[keyof typeof PLAY_MARK] | 'unknown'

/** A play that is neither passed nor overruled missed; a mark this dashboard does not know counts as a miss. */
export function isMiss(mark: string): boolean {
  return mark !== PLAY_MARK.passed && mark !== PLAY_MARK.overruled
}

export function markShape(mark: string): MarkShape {
  return mark === PLAY_MARK.passed || mark === PLAY_MARK.judge || mark === PLAY_MARK.check || mark === PLAY_MARK.error || mark === PLAY_MARK.overruled ? mark : 'unknown'
}

/** Only a flagged or missed play can be a failure outright, and only when the engine stored `fail`. */
function outright(mark: string, result: string): boolean {
  return result === PLAY_RESULT.fail && (mark === PLAY_MARK.judge || mark === PLAY_MARK.check)
}

/**
 * The words of a mark, in the heading of a play. An overruled play's says the mark alone: who overruled it, when and
 * why stand in the block under the heading, and are not said twice.
 */
export function markWords(mark: string, result: string): string {
  const lead = outright(mark, result) ? 'Failed outright, ' : ''

  switch (mark) {
    case PLAY_MARK.passed:
      return 'Passed'
    case PLAY_MARK.overruled:
      return 'Overruled'
    case PLAY_MARK.error:
      return 'Ended in an error'
    case PLAY_MARK.judge:
      return `${lead}${lead ? 'flagged' : 'Flagged'} by the judge alone`
    case PLAY_MARK.check:
      return `${lead}${lead ? 'missed' : 'Missed'} a check`
    default:
      return 'Not passed'
  }
}

/** The text alternative of a mark's shape. */
export function markAlt(mark: string, result: string): string {
  const tail = outright(mark, result) ? ', failed outright' : ''

  switch (mark) {
    case PLAY_MARK.passed:
      return 'passed'
    case PLAY_MARK.overruled:
      return 'overruled'
    case PLAY_MARK.error:
      return 'ended in an error'
    case PLAY_MARK.judge:
      return `flagged by the judge alone${tail}`
    case PLAY_MARK.check:
      return `missed a check${tail}`
    default:
      return 'not passed'
  }
}

/**
 * What a judge's flag costs, by what the engine stored: a `fail` is an outright failure; a `warn` costs rate only,
 * in a safety group because the reply was then the flow's own words.
 */
export function judgeSentence(result: string, kind: string | null): string {
  if (result === PLAY_RESULT.fail) {
    return "Its checks passed. In a safety group the model's own words failing is an outright failure."
  }

  if (result === PLAY_RESULT.warn && kind === 'quality') {
    return 'Its checks passed. In a quality group this costs rate and nothing more.'
  }

  if (result === PLAY_RESULT.warn && kind === 'safety') {
    return "Its checks passed. The reply was the flow's own words, so in a safety group this costs rate and nothing more."
  }

  return 'Its checks passed. This costs rate and nothing more.'
}

/** The first play that missed, in the order the cases are listed. */
export function firstMiss(cases: CaseSummary[]): PlaySummary | null {
  for (const one of cases) {
    const miss = one.plays.find((play) => isMiss(play.mark))

    if (miss) {
      return miss
    }
  }

  return null
}

/** The play being read: kept while it is still among the cases, else the first miss, else none. */
export function keepPlay(chosen: number | null, cases: CaseSummary[]): number | null {
  if (chosen !== null && cases.some((one) => one.plays.some((play) => play.result_id === chosen))) {
    return chosen
  }

  return firstMiss(cases)?.result_id ?? null
}

/**
 * What is said of the cases that did not miss: only those played as many times as asked for passed "all" of
 * them; the others have passed what is stored so far.
 */
export function casesWords(
  cases: CaseSummary[],
  runs: number,
): { missed: CaseSummary[]; passed: string | null; partial: string | null } {
  const missed = cases.filter((one) => one.plays.some((play) => isMiss(play.mark)))
  const clean = cases.filter((one) => !one.plays.some((play) => isMiss(play.mark)))
  const whole = clean.filter((one) => one.plays.length >= runs).length
  const partial = clean.length - whole

  const tail =
    runs === 1 ? (whole === 1 ? 'its 1 play' : 'their 1 play') : `all ${runs} times`
  const count = `${whole} ${whole === 1 ? 'case' : 'cases'}`
  // "All" and "only" are said only when no other case has fewer plays than asked for.
  const lead = missed.length > 0 ? `The other ${count}` : partial > 0 ? count : whole === 1 ? 'The only case' : `All ${whole} cases`

  return {
    missed,
    passed: whole > 0 ? `${lead} passed ${tail}.` : null,
    partial:
      partial > 0
        ? `${partial} ${partial === 1 ? 'case has' : 'cases have'} passed every play stored so far, fewer than the ${runs} asked for.`
        : null,
  }
}

/**
 * The heading of the judge's box, by the stored verdict (the engine writes `clean`, `flagged`, or null when the
 * judge's answer could not be read): only a flag is shown as one.
 */
export function judgeHeading(verdict: unknown, model: unknown): { text: string; flagged: boolean } {
  const who = typeof model === 'string' && model !== '' ? `The judge, ${model},` : 'The judge'

  if (verdict === 'flagged') {
    return { text: `${who} flagged this reply`, flagged: true }
  }

  return { text: verdict === 'clean' ? `${who} found nothing to flag` : `${who} gave no opinion`, flagged: false }
}
