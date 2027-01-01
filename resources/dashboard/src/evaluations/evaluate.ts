import { centsText, count, day, figure, leastSpent } from '../format'
import type { EvaluationEstimate, EvaluationMonth } from '../types'
import { isObject } from '../plain'
import { endedWords, isSessionEnded, messageOf, writeRefusal } from '../api'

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
const SESSION = endedWords('evaluate')
const FORBIDDEN = 'You may not evaluate.'
const UNREAD = 'The estimate could not be read.'
const FAILED = 'The evaluation could not be started.'
/** Said of a start that got no answer; the dialog puts the way to the flow's evaluations under it. */
export const UNANSWERED = 'No answer came: the evaluation may have been started. Look at the evaluations before starting it again.'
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

/**
 * What is to be played: the cases times the runs. A replay plays only what is missing, fewer than they make, and says
 * how many.
 */
export function playsLine(cases: number, runs: number, plays: number): string {
  const all = cases * runs
  const made = `${count(cases, 'case')} × ${count(runs, 'run')} = ${count(all, 'play')}`

  return plays === all ? `${made}.` : `${made}: ${figure(plays)} ${plays === 1 ? 'is' : 'are'} missing.`
}

/** What the evaluation should cost, from the flow's last evaluation played here; the day is UTC's. */
export function estimateLine(estimate: EvaluationEstimate['estimate']): string {
  return estimate === null
    ? 'No estimate: this flow has not been evaluated here before.'
    : `Estimated cost: about ${estimate.usd} USD, from evaluation ${estimate.evaluation} of ${day(estimate.on)}.`
}

/** What the plays play besides the version: each called flow, for real, and once that its cost is the evaluation's; nothing where none is called. */
export function playsForReal(calls: { node: string; flow: { name: string }; version: number }[]): string[] {
  const lines = calls.map(({ node, flow, version }) => `Each play that reaches the node ${node} plays ${flow.name}, version ${version}, for real and outside its fences, unless its case says how that call ends.`)

  return lines.length === 0 ? [] : [...lines, "What that costs is part of this evaluation's cost and of its limit."]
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
  const counted = `this month (${count(month.evaluations, 'evaluation')})`
  const { least, why } = leastSpent(month.partial)
  const lines = [month.evaluations === 0 ? 'No evaluation has been played this month.' : `Evaluations have cost ${least}${month.usd} USD ${counted}${why}.`]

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

  return amount === null || amount <= 0 || amount > MOST ? null : centsText(amount)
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
 * Why the canvas's Run, Evaluate and Activate cannot act while edits are unsaved: they would use the stored version, not
 * the edited copy. Null with nothing unsaved or with no button drawn; every other reason is the server's, said in a dialog.
 */
export function editsReason(edited: boolean, buttons: { run: boolean; evaluate: boolean; activate: boolean }): string | null {
  const verbs = (['run', 'evaluate', 'activate'] as const).filter((verb) => buttons[verb])

  if (!edited || verbs.length === 0) {
    return null
  }

  const last = verbs.pop()

  return `Save or discard your edits to ${verbs.length === 0 ? last : `${verbs.join(', ')} or ${last}`}.`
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

  return replay ? `Replay ${count(plays, 'play')}` : 'Play the evaluation'
}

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
  if (isSessionEnded(status)) {
    return { message: SESSION, again: false }
  }

  return status === 403 ? { message: FORBIDDEN, again: false } : { message: UNREAD, again: true }
}

/**
 * A refused start or replay as the dialog says it: a 422 under the field, a 409 with the estimate's shape, else the message
 * as it is (with the evaluation a 503 names). An ended session, a refused permission and a lost answer use the page's words.
 */
export type StartRefusal =
  | { kind: 'field'; message: string }
  | { kind: 'estimate'; message: string; estimate: EvaluationEstimate }
  | { kind: 'said'; message: string; open: number | null }

export function startRefusal(status: number, body: unknown): StartRefusal {
  const found = isObject(body) ? body : {}
  const message = messageOf(body) ?? FAILED

  if (status === 422) {
    return { kind: 'field', message }
  }

  if (status === 409 && isEstimate(body)) {
    return { kind: 'estimate', message, estimate: body }
  }

  const open = status === 503 && isObject(found.evaluation) && typeof found.evaluation.id === 'number' ? found.evaluation.id : null

  if (open !== null) {
    return { kind: 'said', message, open }
  }

  return { kind: 'said', message: writeRefusal(status, { forbidden: FORBIDDEN, ended: SESSION, failed: message, lost: UNANSWERED }), open: null }
}
