import { count, day } from '../format'
import type { EvaluationEstimate, EvaluationMonth } from '../types'

/**
 * What the dialog evaluates: a version (its id and number), or an evaluation that ended in an error, to be replayed
 * (its id, with its version's number; `settle` when it lacks no play, so that the heading says it is settled); with the
 * flow's slug either way.
 */
export type EvaluateTarget =
  | { version: { id: number; number: number }; flow: string }
  | { evaluation: { id: number }; version: { number: number }; flow: string; settle?: boolean }

/** What the dialog says when the application has no queue worker; the console's command follows it. */
export const NO_WORKER = 'This application has no queue worker to play an evaluation. Run it from the console:'

const FORMAT = 'Write the limit as a number of USD with a point, such as 2.50.'
const SESSION = 'Your session has ended: reload the page to evaluate.'
const FORBIDDEN = 'You may not evaluate.'
const UNREAD = 'The estimate could not be read.'
const FAILED = 'The evaluation could not be started.'
/** The most a limit may be, in cents: the server's 100000 USD. */
const MOST = 100_000_00
/** The server's rule for a limit as written: digits, then a point and one or two digits if any. */
const WRITTEN = /^\d+(\.\d{1,2})?$/

/**
 * Money as written with a point, in whole cents; null when it is not so written. Money is compared in cents only, as
 * the server compares it: a float would make 0.10 + 0.20 more than 0.30.
 */
function cents(text: string): number | null {
  if (!WRITTEN.test(text)) {
    return null
  }

  const [whole = '', fraction = ''] = text.split('.')

  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
}

const usd = (amount: number) => `${Math.floor(amount / 100)}.${String(amount % 100).padStart(2, '0')}`

/**
 * What is to be played: the cases times the runs. A replay plays only what is missing, fewer than they make, and says
 * how many.
 */
export function playsLine(cases: number, runs: number, plays: number): string {
  const all = cases * runs
  const made = `${count(cases, 'case', 'cases')} × ${count(runs, 'run', 'runs')} = ${count(all, 'play', 'plays')}`

  return plays === all ? `${made}.` : `${made}: ${plays.toLocaleString('en-US')} ${plays === 1 ? 'is' : 'are'} missing.`
}

/** What the evaluation should cost, from the flow's last evaluation played here; the day is UTC's. */
export function estimateLine(estimate: EvaluationEstimate['estimate']): string {
  return estimate === null
    ? 'No estimate: this flow has not been evaluated here before.'
    : `Estimated cost: about ${estimate.usd} USD, from evaluation ${estimate.evaluation} of ${day(estimate.on)}.`
}

/** What as many plays cost where the flow was played elsewhere: a hint, said under the no-estimate sentence only. */
export function elsewhereLine(elsewhere: string | null): string | null {
  return elsewhere === null ? null : `Played elsewhere, as many plays cost about ${elsewhere} USD, at prices that may not be these.`
}

/** What a replayed evaluation has spent already, since its limit counts it; null when it has spent nothing. */
export function spentLine(spent: string): string | null {
  return (cents(spent) ?? 0) > 0 ? `It has spent ${spent} USD so far; the limit is for the whole evaluation.` : null
}

/**
 * What evaluations have cost this month, at least that when one had a call with no price, then, when there is a
 * ceiling, what is left of it, at most that when the cost is at least, and what is held from it.
 */
export function monthLines(month: EvaluationMonth): string[] {
  const counted = `this month (${count(month.evaluations, 'evaluation', 'evaluations')})`
  const lines = [
    month.evaluations === 0
      ? 'No evaluation has been played this month.'
      : month.partial === true
        ? `Evaluations have cost at least ${month.usd} USD ${counted}: some calls have no price.`
        : `Evaluations have cost ${month.usd} USD ${counted}.`,
  ]

  if (month.ceiling !== null && month.left !== null) {
    const held = (cents(month.reserved) ?? 0) > 0 ? `, with ${month.reserved} USD held for evaluations being played` : ''
    const most = month.partial === true ? 'at most ' : ''
    lines.push(`The ceiling for a month is ${month.ceiling} USD: ${most}${month.left} USD is left${held}.`)
  }

  return lines
}

/** The limit as it is sent, with two decimals (`3` is sent as `3.00`); null for what the server would refuse as written. */
export function limitToSend(text: string): string | null {
  const amount = cents(text.trim())

  return amount === null || amount <= 0 || amount > MOST ? null : usd(amount)
}

/**
 * What the server would say of a limit, in the order it checks: how a limit is written, then (for a replay, which has
 * spent something) that it must be more than what is spent, then the month's ceiling, against which only what the
 * evaluation may still spend counts. Null when the server would take it.
 */
export function limitProblem(text: string, spent: string, month: Pick<EvaluationMonth, 'ceiling' | 'left'>): string | null {
  const limit = limitToSend(text)

  if (limit === null) {
    return FORMAT
  }

  const amount = cents(limit) ?? 0
  const already = cents(spent) ?? 0

  if (already > 0 && amount <= already) {
    return `The limit must be more than what the evaluation has spent, ${spent} USD.`
  }

  if (month.ceiling !== null && month.left !== null && amount - already > (cents(month.left) ?? 0)) {
    return `A limit of ${limit} USD would pass the month's ceiling: ${month.left} USD is left of ${month.ceiling} USD.`
  }

  return null
}

/**
 * Why the canvas's Evaluate and Activate cannot act while edits are not saved: what would be evaluated or activated is
 * the stored version, not the edited copy. One sentence for the buttons that are drawn, said once before them; null
 * with nothing unsaved (Activate's own reason is then the version's), or with neither button drawn. Every other reason
 * Evaluate could have is the server's, said in the dialog once the estimate is read.
 */
export function editsReason(edited: boolean, evaluate: boolean, activate: boolean): string | null {
  if (!edited || (!evaluate && !activate)) {
    return null
  }

  return `Save or discard your edits to ${evaluate && activate ? 'evaluate or activate' : evaluate ? 'evaluate' : 'activate'}.`
}

/**
 * The dialog's heading: a version is evaluated; an evaluation is replayed or, when it lacks no play, settled. Before the
 * estimate is read the target says which (`settle`); once it is read the estimate does, as the dialog's lines and button do.
 */
export function dialogHeading(at: EvaluateTarget, estimate: Pick<EvaluationEstimate, 'plays'> | null): string {
  if (!('evaluation' in at)) {
    return `Evaluate version ${at.version.number}?`
  }

  const settle = estimate === null ? at.settle === true : estimate.plays === 0

  return `${settle ? 'Settle' : 'Replay'} evaluation ${at.evaluation.id}?`
}

/** The words of the dialog's button: a start, a replay of the plays that are missing, or, of none, a settling. */
export function playButton(replay: boolean, plays: number): string {
  if (replay && plays === 0) {
    return 'Settle the evaluation'
  }

  return replay ? `Replay ${count(plays, 'play', 'plays')}` : 'Play the evaluation'
}

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** Whether an answer has the estimate's shape: a 409 of a start carries one when it says why, and what is so now. */
export function isEstimate(value: unknown): value is EvaluationEstimate {
  return (
    isObject(value) &&
    isObject(value.limit) &&
    isObject(value.month) &&
    typeof value.worker === 'boolean' &&
    typeof value.command === 'string' &&
    Array.isArray(value.unpriced)
  )
}

/** What the dialog says when the estimate could not be read, and whether reading it again could help. */
export function estimateFailure(status: number): { message: string; again: boolean } {
  if (status === 401 || status === 419) {
    return { message: SESSION, again: false }
  }

  return status === 403 ? { message: FORBIDDEN, again: false } : { message: UNREAD, again: true }
}

/**
 * A start or a replay that was refused, as the dialog says it: a 422 under the field (the limit); a 409 with the
 * estimate's shape replaces what the dialog shows and says why; anything else is said as it is, with the evaluation a
 * 503 names (made, then closed, since the queue would not take it). An ended session and a refused permission are said
 * in the page's own words; a refusal with no message is never silent.
 */
export type StartRefusal =
  | { kind: 'field'; message: string }
  | { kind: 'estimate'; message: string; estimate: EvaluationEstimate }
  | { kind: 'said'; message: string; open: number | null }

export function startRefusal(status: number, body: unknown): StartRefusal {
  if (status === 401 || status === 419) {
    return { kind: 'said', message: SESSION, open: null }
  }

  if (status === 403) {
    return { kind: 'said', message: FORBIDDEN, open: null }
  }

  const found = isObject(body) ? body : {}
  const message = typeof found.message === 'string' && found.message !== '' ? found.message : FAILED

  if (status === 422) {
    return { kind: 'field', message }
  }

  if (status === 409 && isEstimate(body)) {
    return { kind: 'estimate', message, estimate: body }
  }

  const made = isObject(found.evaluation) && typeof found.evaluation.id === 'number' ? found.evaluation.id : null

  return { kind: 'said', message, open: status === 503 ? made : null }
}
