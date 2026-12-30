import { endedWords, gotNoAnswer, isSessionEnded, type LostWords, messageOf, outcomeOfSend, post, reasonOf, writeRefusal } from '../api'
import type { AskWords } from '../components/AskFirst.vue'
import { stopLimit } from '../evaluation'
import { REASONS } from '../fences/form'
import { count, shortDate, statusWord } from '../format'
import { joinedParts, type LinePart, namesInCode } from '../lineParts'
import type { RunAnswer, RunDetail, RunSummary } from '../types'
import { CHAIN_REFUSALS, failureWords, STOPPED } from './failures'
import { itemWords, type RunItem } from './items'
import { RUN_STATUS, unended } from './names'

/** What a run that failed or was stopped offers: whether it can go on. */
export interface GoOn {
  can: boolean
  stopped: boolean
  /** Where it would go on, as its kept state says: `start`, `step`, `answer`, `wait` or `none`; null where no usable state is kept. */
  place: string | null
  /** Whether it ended at a step that failed. */
  failed_step: boolean
  /** The code of why it cannot go on; null when it can. */
  reason: string | null
}

/** The offer on a run's page. */
export interface GoOnDetail extends GoOn {
  /** Why it cannot go on, in words; null when it can. */
  sentence: string | null
  /** The step it goes on from, or the one that ended it. */
  step: string | null
  /** The item of a loop that step stands in; absent where it stands in none. */
  item?: RunItem
  /** The steps after that one, which are not played again. */
  not_again: string[]
  /** What a stopped run goes back to wait for; null of one that only failed. */
  next: GoOnNext | null
}

export interface GoOnNext {
  /** The kind of its wait: `person`, `time` or `run`. */
  kind: string
  due_at: string | null
  /** Whether `due_at` had passed when the server read it. */
  passed: boolean
  /** The id of the run it waits for; null of another kind of wait. */
  run: number | null
  /** Whether that run goes on or still plays; false when it has ended, so the wait is over at once. */
  goes_on: boolean
  /** Whether the step's type is the application's own. */
  own: boolean
}

/** The words of "Go on", said from what a run's answer and the route's answers hold. */
export const GO_ON = {
  button: 'Go on',
  ended: endedWords('let the run go on'),
  endedSeveral: endedWords('let the runs go on'),
  gone: 'This run is no longer stored.',
  failed: 'The run could not be sent on.',
  wentOn: 'went on',
  clear: 'Clear',
  cancel: 'Cancel',
  chosen: (n: number): string => `${n} chosen`,
  box: (id: number): string => `Choose run ${id}`,
}

/** The codes of why a run cannot go on, or did not: what a `reason` holds. */
const REASON = { already: 'already', queue: 'queue', host: 'host' }

/** The fences that can refuse a press, by their codes. */
const FENCES: readonly string[] = [...REASONS, ...CHAIN_REFUSALS]

/** What a count of runs that cannot go on says of each reason, of one and of more, in the order it says them. */
const CLAUSES: readonly [reason: string, one: string, more: string][] = [
  ['limit', 'reached the limit of steps', 'reached the limit of steps'],
  ['kept_none', 'failed before Plexus kept the state of a failed run', 'failed before Plexus kept the state of a failed run'],
  ['kept_none_stopped', 'was stopped before Plexus kept the state of a stopped run', 'were stopped before Plexus kept the state of a stopped run'],
  ['broke_off', 'broke off in the middle of a step', 'broke off in the middle of a step'],
  ['ended', 'was ended by a step of the flow', 'were ended by a step of the flow'],
  ['evaluation', 'was played by an evaluation', 'were played by an evaluation'],
  ['taken', 'was started by a run that already took its failure', 'were started by a run that already took its failure'],
  ['conversation', 'is a turn of a conversation that has later turns', 'are turns of a conversation that has later turns'],
]

/** What a run's page says of a press that got no answer. */
export const GO_ON_LOST: LostWords = {
  reading: 'No answer came. Reading the run again…',
  unshown: 'No answer came, and the run read again has not gone on. Try it again.',
  unread: 'No answer came: the run may have gone on. Reload the page to see it.',
}

/** What a stopped run goes back to, said of what it waited for; nothing of a type of the application's own. */
function waitingAgain(next: GoOnNext | null): string {
  if (next === null || next.own) {
    return ''
  }

  if (next.kind === 'time') {
    return next.passed ? ' Its time has passed, so it goes on at once.' : ` It waits until ${shortDate(next.due_at, false)}.`
  }

  if (next.kind === 'run') {
    return ` Run ${next.run}, which it waited for, ${next.goes_on ? 'goes on too' : 'has ended, so it goes on at once'}.`
  }

  return ' The approval is asked again.'
}

/** The sentence of the items before the one a run goes on in, which it leaves as they are; empty at the first. */
function itemsDone(item: RunItem | undefined): string {
  const done = (item?.number ?? 1) - 1

  return done === 0 ? '' : done === 1 ? ' The 1 item already done stays.' : ` The ${done} items already done stay.`
}

/** What a press of "Go on" will do with a run that can go on. */
export function goesOnWords(run: RunDetail): LinePart[] {
  const offer = run.go_on

  if (!offer) {
    return []
  }

  const { item } = offer
  const version = `, with version ${run.version.number}.`
  const at = `${item === undefined ? '' : ` at ${itemWords(item)}`}${version}`
  const step: LinePart = { code: offer.step ?? '' }

  if (offer.stopped) {
    return joinedParts(['Go on puts this run back to wait at the step ', step, `${at}${waitingAgain(offer.next)} The steps already done are not played again.`])
  }

  if (offer.place === 'start') {
    return [`Go on plays this run from its start${version}`]
  }

  const kept: LinePart[] =
    offer.not_again.length === 0
      ? []
      : offer.not_again.length === 1
        ? [' The step ', ...namesInCode(offer.not_again), ' is not played again.']
        : [' The steps ', ...namesInCode(offer.not_again), ' are not played again.']

  return joinedParts(['Go on plays this run on from the step ', step, `${at}${itemsDone(item)}`, ...kept])
}

/** Why a run cannot go on, in the server's words, with the step's id as an id. */
export function reasonParts(run: RunDetail): LinePart[] {
  const sentence = run.go_on?.sentence ?? ''
  const step = run.go_on?.step ?? ''
  // Found by the words before it: an id can be a word of the sentence.
  const lead = 'the step '
  const at = step === '' ? -1 : sentence.indexOf(`${lead}${step} `)

  return at < 0 ? [sentence] : [sentence.slice(0, at + lead.length), { code: step }, sentence.slice(at + lead.length + step.length)]
}

/** When a run went on, as the steps are divided there. */
export const wentOnWords = (at: string): string => `Went on ${shortDate(at, false)}`

/** When a run ended and was sent on, each time, and how it ended since; empty of a run never sent on. */
export function datesLine(run: RunDetail): string {
  const word = (failure: string | null): string => (failure === STOPPED ? 'Stopped' : statusWord(RUN_STATUS.failed, failure === 'expired'))
  const halts = run.halts ?? []
  const said = halts.flatMap((halt) => [`${word(halt.failure)} ${shortDate(halt.halted_at, false)}.`, `${wentOnWords(halt.went_on_at)}.`])

  // A run past its minutes can still be stored queued: it ended when it expired.
  const ended = run.finished_at ?? (run.expired ? run.expires_at : null)

  if (halts.length > 0 && (run.expired || !unended(run.status)) && ended !== null) {
    said.push(`${run.status === RUN_STATUS.failed ? word(run.failure) : statusWord(run.status, run.expired)} ${shortDate(ended, false)}.`)
  }

  return said.join(' ')
}

/**
 * What a press that was refused, or got no answer, came to: the sentence, and whether no answer says what came of it.
 * The package alone writes a `reason`, so a body with one is said in its own words, whatever its status.
 */
export function pressFailure(status: number, body: unknown): { alert: string; lost: boolean } {
  if (reasonOf(body) !== null) {
    return { alert: messageOf(body) ?? GO_ON.failed, lost: false }
  }

  const words = { forbidden: GO_ON.failed, ended: GO_ON.ended, gone: GO_ON.gone, failed: GO_ON.failed, lost: GO_ON_LOST.unread }

  return { alert: writeRefusal(status, words), lost: gotNoAnswer(status) }
}

/** Posts that the run goes on, and says what `outcome` makes of the answer. A press with no answer is given up on. */
export async function sendOn<Said>(id: number, outcome: (status: number, body: unknown) => Said): Promise<Said> {
  const { controller, end } = stopLimit()

  try {
    return await outcomeOfSend(() => post<RunAnswer>(`runs/${id}/go-on`, {}, controller.signal), outcome)
  } finally {
    end()
  }
}

/**
 * The chosen runs that can go on: failed ones oldest first, then stopped ones newest first. A stopped called run is newer
 * than its caller, so it goes back to wait first: sent after, when the caller has taken it on, it would be refused.
 */
export const sendable = (chosen: readonly RunSummary[]): RunSummary[] => {
  const able = chosen.filter((run) => run.go_on?.can)
  const failed = able.filter((run) => !run.go_on?.stopped).sort((a, b) => a.id - b.id)
  const stopped = able.filter((run) => run.go_on?.stopped).sort((a, b) => b.id - a.id)

  return [...failed, ...stopped]
}

/** The count of the chosen runs that cannot go on, reason by reason. */
function reasonsCounted(chosen: readonly RunSummary[]): string {
  return CLAUSES.flatMap(([reason, one, more]) => {
    const n = chosen.filter((run) => !run.go_on?.can && run.go_on?.reason === reason).length

    return n === 0 ? [] : [`${n} ${n === 1 ? one : more}`]
  }).join(', ')
}

/** What the runs that will be sent do, by the kinds among them. */
function eachRun(able: readonly RunSummary[]): string {
  if (able.every((run) => run.go_on?.failed_step)) {
    return 'Each run plays on from the step that failed, with the version it started with.'
  }

  return [
    'Each run goes on from where it ended, with the version it started with.',
    ...(able.some((run) => run.go_on?.place === 'start') ? ['A run that never began is played from its start.'] : []),
    ...(able.some((run) => run.go_on?.stopped) ? ['A stopped run goes back to wait.'] : []),
  ].join(' ')
}

/** The question before the chosen runs that can go on are sent, at least one. */
export function question(chosen: readonly RunSummary[]): AskWords {
  const able = sendable(chosen)
  const rest = chosen.length - able.length
  const runs = count(able.length, 'run')

  return {
    heading: rest === 0 ? `Go on with ${runs}?` : `Go on with ${able.length} of ${chosen.length} runs?`,
    text: rest === 0 ? eachRun(able) : `${eachRun(able)} ${rest} of the chosen runs cannot go on: ${reasonsCounted(chosen)}.`,
    button: `Go on with ${runs}`,
    keep: GO_ON.cancel,
    tone: 'primary',
  }
}

/** Why the bar's button is off for the chosen runs, or null where it is on. */
export function barOff(chosen: readonly RunSummary[]): string | null {
  const host = chosen.find((run) => run.go_on?.reason === REASON.queue || run.go_on?.reason === REASON.host)

  if (host !== undefined) {
    return host.go_on?.sentence ?? null
  }

  return sendable(chosen).length > 0 ? null : `None of the chosen runs can go on: ${reasonsCounted(chosen)}.`
}

/** What one post of several came to: it goes on, it did not start and why, nothing says, or the session has ended. */
export type Sent = { kind: 'on' | 'lost' | 'ended' } | { kind: 'not'; why: string }

export function sentAs(status: number, body: unknown): Sent {
  if (status === 200) {
    return { kind: 'on' }
  }

  if (pressFailure(status, body).lost) {
    return { kind: 'lost' }
  }

  if (isSessionEnded(status)) {
    return { kind: 'ended' }
  }

  const reason = reasonOf(body)
  const why =
    reason !== null && FENCES.includes(reason)
      ? failureWords(reason)
      : status === 409 && reason !== null
        ? reason === REASON.already
          ? 'another press was first'
          : 'it can no longer go on'
        : status === 404
          ? 'it is no longer stored'
          : 'it could not be sent on'

  return { kind: 'not', why }
}

/** The notice after the posts: what went on and what did not, and apart from it that the session has ended. */
export function noticeWords(sent: readonly Sent[]): { said: string; wentOn: boolean; ended: string | null } {
  const on = sent.filter((one) => one.kind === 'on').length
  const lost = sent.filter((one) => one.kind === 'lost').length
  const whys = sent.flatMap((one) => (one.kind === 'not' ? [one.why] : []))
  const said: string[] = []

  if (on > 0) {
    said.push(`${count(on, 'run')} ${on === 1 ? 'goes' : 'go'} on.`)
  } else if (lost === 0 && whys.length > 0) {
    said.push('No run went on.')
  }

  if (whys.length > 0) {
    const kinds = [...new Set(whys)]
    const reasons = kinds.length === 1 ? kinds[0] : kinds.map((kind) => `${whys.filter((why) => why === kind).length} ${kind}`).join(', ')
    said.push(`${whys.length} did not start: ${reasons}.`)
  }

  if (lost > 0) {
    said.push(`${lost} got no answer.`)
  }

  return { said: said.join(' '), wentOn: on > 0, ended: sent.some((one) => one.kind === 'ended') ? GO_ON.endedSeveral : null }
}
