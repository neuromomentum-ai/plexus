import { leastSpent } from './format'
import { VERSION_STATE } from './evaluations/names'
import { RUN_STATUS } from './runs/names'
import type { RunNowRead } from './types'
import { endedWords, FLOW_GONE, messageOf, reasonOf, under, writeRefusal } from './api'
import { sentencesByKey } from './plain'

/** The words of "Run now": pure functions of what the flow's answer and the route's answers hold. */
export const RUN_NOW = {
  button: 'Run now',
  heading: (slug: string): string => `Run ${slug} now`,
  versionHeading: (slug: string, version: number): string => `Run version ${version} of ${slug}`,
  cancel: 'Cancel',
  asking: 'Asking…',
  spentTerm: 'Spent today (UTC)',
  creditedTerm: 'Credited to',
  notAllowed: 'You may not run this flow from here.',
  sessionEnded: endedWords('run it'),
  failed: 'The run could not be asked for.',
  noAnswer: 'No answer came. Pressing again asks for no second run: it is told of the first one, if it was asked for.',
  /** The answer to a press whose key already holds a run: it was asked for before, and is not asked for again. */
  alreadyBefore: 'This run was already asked for: ',
  close: 'Close',
}

/** What the box says, as its alert, when the flow could not be read again before the dialog: nothing opens. */
export const FLOW_UNREAD = 'The flow could not be read again: try once more, or reload the page.'

/** What ends the sentence after the link to a held run: a full stop, or that the run did not start and what to do. */
export function alreadyAfter(stopped: boolean): string {
  return stopped ? ', which did not start. Open the dialog again to ask anew.' : '.'
}

/** Whether a 200 told of a held run that is closed without having started: failed or expired. */
export function notStarted(status: number, body: unknown): boolean {
  const held = (body as { status?: unknown } | null)?.status

  return status === 200 && (held === RUN_STATUS.failed || held === 'expired')
}

/**
 * The key of one opening of the dialog, sent with each press of it as `Idempotency-Key`: a random UUID. Where the page has no
 * `crypto.randomUUID` (one that is not a secure context), the same shape is made of `crypto.getRandomValues`; never of
 * `Math.random`, whose values can be guessed.
 */
export function newKey(): string {
  if (typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }

  const bytes = crypto.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6]! & 0x0f) | 0x40
  bytes[8] = (bytes[8]! & 0x3f) | 0x80
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')

  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

/** What is run, said under the heading: the active version, as a schedule runs it where one does, or the version `draft` names. */
export function introWords(read: RunNowRead, kind: string | null, draft: { state: string } | null = null): string {
  const how = kind === 'trigger.schedule' ? ', as a schedule would run it' : ''
  const paid = read.calls_model === true ? ' It calls a model, and the call is paid for.' : ''

  if (draft === null) {
    return `Version ${read.version}, the active one, is run once on the queue${how}.${paid}`
  }

  const which = draft.state === VERSION_STATE.draft
    ? `Version ${read.version}, a draft, is run once on the queue. It has passed no evaluation.`
    : `Version ${read.version}, which is not the active one, is run once on the queue.`

  return `${which}${paid}`
}

/** The UTC day's spend, against the flow's budget for a day when it sets one; at least that when a call had no price. */
export function spentWords(spent: RunNowRead['spent']): string {
  const { least, why } = leastSpent(spent.partial)

  return spent.day === null
    ? `${least}${spent.amount} ${spent.currency}${why}; the flow sets no budget`
    : `${least}${spent.amount} of ${spent.day} ${spent.currency}, the flow's budget for a day${why}`
}

export function creditedWords(actor: string | null): string {
  return actor ?? 'Nobody: your name could not be read.'
}

/** What a press came to; `fields` holds a 422's problems of the input's fields, by their paths, where it names any. */
export interface RunOutcome {
  run: number | null
  alert: string | null
  refused: boolean
  again: boolean
  fields?: Record<string, string[]>
}

/** What the route's answer means: the run's number, and whether a 200 says it was asked for by an earlier press; or a sentence, and whether the refusal takes the button away. */
export function runOutcome(status: number, body: unknown): RunOutcome {
  const failed = { run: null, alert: RUN_NOW.failed, refused: false, again: false }
  const message = messageOf(body)

  const run = (body as { run?: unknown } | null)?.run

  if ((status === 200 || status === 202) && typeof run === 'number') {
    return { run, alert: null, refused: false, again: status === 200 }
  }

  // The route's own refusals all carry a reason; a message without one is a proxy's or the framework's, not the route's.
  const reasoned = reasonOf(body) !== null

  if ((status === 409 || status === 429 || status === 503) && message !== null && reasoned) {
    return { run: null, alert: message, refused: true, again: false }
  }

  if (status === 422) {
    const problems = (body as { problems?: unknown } | null)?.problems
    const fields = under(sentencesByKey(problems), 'input.')
    const problem = (problems as { input?: unknown } | null | undefined)?.input
    const sentence = Array.isArray(problem) ? problem.find((one): one is string => typeof one === 'string') : typeof problem === 'string' ? problem : undefined

    if (Object.keys(fields).length > 0) {
      return { run: null, alert: sentence ?? null, refused: false, again: false, fields }
    }

    return sentence !== undefined || message !== null ? { run: null, alert: sentence ?? message, refused: false, again: false } : failed
  }

  // The route's own 500 is true: the run was closed failed before the answer. Any other fault of the server, and no answer at
  // all, leave it unknown whether a run was queued, so it is not said that none was.
  if (status === 500 && message === RUN_NOW.failed) {
    return failed
  }

  const words = { forbidden: RUN_NOW.notAllowed, ended: RUN_NOW.sessionEnded, gone: FLOW_GONE, failed: RUN_NOW.failed, lost: RUN_NOW.noAnswer }

  return { run: null, alert: writeRefusal(status, words), refused: false, again: false }
}
