import { under } from './runInputForm'
import { RUN_STATUS } from './runs/names'
import type { RunNowRead } from './types'

/** The words of "Run now": pure functions of what the flow's answer and the route's answers hold. */
export const RUN_NOW = {
  button: 'Run now',
  heading: (slug: string): string => `Run ${slug} now`,
  cancel: 'Cancel',
  asking: 'Asking…',
  spentTerm: 'Spent today (UTC)',
  creditedTerm: 'Credited to',
  notAllowed: 'You may not run this flow from here.',
  sessionEnded: 'Your session has ended: reload the page to run it.',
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

/** What is run, said under the heading; a schedule's flow is said to be run as its times run it, and a model's call to be paid for. */
export function introWords(read: RunNowRead, kind: string | null): string {
  const how = kind === 'trigger.schedule' ? ', as a schedule would run it' : ''
  const paid = read.calls_model === true ? ' It calls a model, and the call is paid for.' : ''

  return `Version ${read.version}, the active one, is run once on the queue${how}.${paid}`
}

/** The UTC day's spend, against the flow's budget for a day when it sets one; at least that when a call had no price. */
export function spentWords(spent: RunNowRead['spent']): string {
  const least = spent.partial === true ? 'at least ' : ''
  const why = spent.partial === true ? ': some calls have no price' : ''

  return spent.day === null
    ? `${least}${spent.amount} ${spent.currency}${why}; the flow sets no budget`
    : `${least}${spent.amount} of ${spent.day} ${spent.currency}, the flow's budget for a day${why}`
}

export function creditedWords(actor: string | null): string {
  return actor ?? 'Nobody: your name could not be read.'
}

const messageOf = (body: unknown): string | null => {
  const message = (body as { message?: unknown } | null)?.message

  return typeof message === 'string' && message !== '' ? message : null
}

/** What a press came to; `fields` holds a 422's problems of the input's fields, by their paths, where it names any. */
export interface RunOutcome {
  run: number | null
  alert: string | null
  refused: boolean
  again: boolean
  fields?: Record<string, string[]>
}

/** The lists of sentences of a problems object, by key; what is no list of texts is left out. */
function sentencesByKey(problems: unknown): Record<string, string[]> {
  if (typeof problems !== 'object' || problems === null || Array.isArray(problems)) {
    return {}
  }

  return Object.fromEntries(
    Object.entries(problems).flatMap(([key, lines]) => {
      const kept = Array.isArray(lines) ? lines.filter((line): line is string => typeof line === 'string' && line !== '') : []

      return kept.length > 0 ? [[key, kept]] : []
    }),
  )
}

/** What the route's answer means: the run's number, and whether a 200 says it was asked for by an earlier press; or a sentence, and whether the refusal takes the button away. */
export function runOutcome(status: number, body: unknown): RunOutcome {
  const failed = { run: null, alert: RUN_NOW.failed, refused: false, again: false }
  const message = messageOf(body)

  if (status === 200 || status === 202) {
    const run = (body as { run?: unknown } | null)?.run

    return typeof run === 'number' ? { run, alert: null, refused: false, again: status === 200 } : failed
  }

  // The route's own refusals all carry a reason; a message without one is a proxy's or the framework's, not the route's.
  const reasoned = typeof (body as { reason?: unknown } | null)?.reason === 'string'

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

  if (status === 403) {
    return { run: null, alert: RUN_NOW.notAllowed, refused: false, again: false }
  }

  if (status === 401 || status === 419) {
    return { run: null, alert: RUN_NOW.sessionEnded, refused: false, again: false }
  }

  if (status === 404) {
    return { run: null, alert: 'The flow is no longer here.', refused: false, again: false }
  }

  // The route's own 500 is true: the run was closed failed before the answer. Any other fault of the server, and no answer at
  // all, leave it unknown whether a run was queued, so it is not said that none was.
  if (status === 0 || status >= 500) {
    return status === 500 && message === RUN_NOW.failed ? failed : { run: null, alert: RUN_NOW.noAnswer, refused: false, again: false }
  }

  return failed
}
