import { date, elapsed, spoken, unendedWords } from './format'
import { RUN_STATUS, STARTED_BY, unended } from './runs/names'
import { latestWait, nowWaitingWords, openWaitOf } from './runs/waits'
import type { RunDetail, RunStep, RunWait } from './types'

/** How often a page of a run that waits or runs reads it again, quietly: as an evaluation's page does. */
export const POLL_MS = 10_000

/** How often a page of a run being played reads it again: its node at work is seen almost as it changes. */
export const RUNNING_POLL_MS = 2_000

export const FAST_POLL_MS = 1_000

/** How long a run is read every second: from the page's opening, and anew from each press that starts something on it. */
export const FAST_FOR_MS = 60_000

/** What the pace of reading a run goes by. */
type Paced = { status: string; abandoned?: boolean; expired?: boolean; waits?: RunWait[] }

const isPlayed = (run: Paced): boolean => run.status === RUN_STATUS.running && run.abandoned !== true

/** Whether a worker plays the run or is about to take it up, as it is of a run whose wait was answered. */
function isMoving(run: Paced): boolean {
  switch (run.status) {
    case RUN_STATUS.queued:
      return run.expired !== true
    case RUN_STATUS.waiting:
      return (latestWait(run)?.answer ?? null) !== null
    default:
      return isPlayed(run)
  }
}

/** `fast`: the first minute still runs. `chain`: the status of the chain's run that has not ended, or null. */
export function pollMs(run: Paced, fast = false, chain: string | null = null): number {
  const ended = run.expired === true || !unended(run.status)
  const chainMoves = chain === RUN_STATUS.queued || chain === RUN_STATUS.running

  if (fast && (isMoving(run) || ((ended || run.status === RUN_STATUS.waiting) && chainMoves))) {
    return FAST_POLL_MS
  }

  return isPlayed(run) ? RUNNING_POLL_MS : POLL_MS
}

/** What follows "every" where a page says how often it reads itself again. */
const pace = (ms: number): string => (ms === FAST_POLL_MS ? 'second' : `${ms / 1000} seconds`)

/** A run is read again while it waits (and has not run past its minutes) or runs; any other has ended or will never be played. */
export function readsAgain(run: { status: string; expired: boolean }): boolean {
  return !run.expired && unended(run.status)
}

/** The kinds a person asks for on the dashboard: what begins the caller of each, and how it is said. */
const PEOPLE: Record<string, { prefix: string; words: string }> = {
  [STARTED_BY.manual]: { prefix: 'dashboard', words: 'from the dashboard' },
  [STARTED_BY.draft]: { prefix: 'editor', words: 'from the editor' },
}

/**
 * Who asked for a run, by what the run says of itself: its kind and the shape of its caller. A caller of another shape
 * than its kind's is not said, and neither is a manual run's, which the host names as it likes, but for a caller of the
 * dashboard's own shape (`dashboard:{who}`, as "Run now" names it; `editor:{who}` of a draft's run).
 */
export function askedBy(triggeredBy: string, caller: string | null): string {
  const person = PEOPLE[triggeredBy]
  if (person !== undefined && (caller === person.prefix || caller?.startsWith(`${person.prefix}:`))) {
    const who = caller.slice(person.prefix.length + 1)

    return who === '' ? person.words : `${person.words} by ${who}`
  }

  if (triggeredBy === STARTED_BY.manual) {
    return "by the application's code or the console"
  }

  const name = caller === null ? '' : caller.slice(caller.indexOf(':') + 1)
  const prefixes: Record<string, string> = { [STARTED_BY.schedule]: 'schedule:', [STARTED_BY.webhook]: 'hook:', [STARTED_BY.record]: 'record:', [STARTED_BY.event]: 'event:', [STARTED_BY.flow]: 'flow:', [STARTED_BY.subflow]: 'flow:', [STARTED_BY.mail]: 'mailbox:', [STARTED_BY.mcp]: 'agent:' }
  const prefix = prefixes[triggeredBy]

  if (prefix === undefined || caller === null || !caller.startsWith(prefix) || name === '') {
    return ''
  }

  const sentences: Record<string, string> = {
    [STARTED_BY.schedule]: `by the schedule ${name}`,
    [STARTED_BY.webhook]: `by a call with the token ${name}`,
    [STARTED_BY.record]: `by an event of the record ${name}`,
    [STARTED_BY.event]: `by the event ${name}`,
    [STARTED_BY.flow]: `by the end of a run of the flow ${name}`,
    [STARTED_BY.subflow]: `by a call from the flow ${name}`,
    [STARTED_BY.mail]: `by a mail for the mailbox ${name}`,
    [STARTED_BY.mcp]: `by an outside agent with the token ${name}`,
  }

  return sentences[triggeredBy]!
}

type Asked = { queued_at: string | null; triggered_by: string; caller: string | null }

/** "Asked for on 7 Dec 2026, 08:00 UTC by the schedule monday-morning."; nothing when the run was given no time. */
function askedLine(run: Asked): string {
  if (run.queued_at === null || date(run.queued_at) === '') {
    return ''
  }

  const by = askedBy(run.triggered_by, run.caller)

  return `Asked for on ${date(run.queued_at)}${by === '' ? '' : ` ${by}`}.`
}

/** What a run that waits on the queue says: since when, until when, and that its page reads itself again. */
export function waitingWords(run: Asked & { expires_at: string | null; halts?: readonly unknown[] }, fast = false): string {
  const then = (run.halts?.length ?? 0) > 0 ? 'it does not go on' : 'it is not played'
  const until = run.expires_at === null || date(run.expires_at) === '' ? '' : `If no worker takes it by ${date(run.expires_at)}, ${then}.`

  return spoken([askedLine(run), until, `This page reads itself again every ${pace(fast ? FAST_POLL_MS : POLL_MS)}.`])
}

/** What a run that waited past its minutes says, under the sentence of why it was not played. */
export function expiredWords(run: Asked & { called_model: boolean }): string {
  return spoken([askedLine(run), run.called_model ? 'No worker took it in time.' : 'No worker took it in time, so no model was called.'])
}

/** What a refused run says of its asking, under the words of its refusal; nothing when it was not given a time. */
export function refusedAskedWords(run: Asked): string {
  const line = askedLine(run)

  return line === '' ? '' : `${line} No model was called and nothing was paid.`
}

export function playingWords(fast = false): string {
  return `This page reads itself again every ${pace(fast ? FAST_POLL_MS : RUNNING_POLL_MS)} while it runs.`
}

/** "Now running: step 4, facts, for 12 s."; without the time when the application does not say it. */
export function atWorkWords(step: { sequence: number; node_id: string }, ms: number | null): string {
  return `Now running: step ${step.sequence}, ${step.node_id}${ms === null ? '' : `, for ${elapsed(ms)}`}.`
}

/** What the page of a run that still reads as running, but started longer ago than a run is let run, says of it. */
export function abandonedWords(): string {
  return 'It started longer ago than a run is let run, so it was most likely abandoned: no worker plays it any more.'
}

/** "Run 412 of version 1." */
export function runOfWords(run: { id: number; version: { number: number } }): string {
  return `Run ${run.id} of version ${run.version.number}.`
}

/** What a run that has not ended does now, in the words of its page; nothing of a run that has ended, as its status says that. */
export function nowWords(run: RunDetail, at: { working: RunStep | null; workingMs: number | null; waitingStep: RunStep | null }): string {
  if (at.waitingStep !== null) {
    const wait = openWaitOf(run)

    return wait === null ? '' : nowWaitingWords(wait, at.waitingStep)
  }

  if (run.status === RUN_STATUS.running && run.abandoned === true) {
    return abandonedWords()
  }

  if (at.working !== null) {
    return atWorkWords(at.working, at.workingMs)
  }

  return run.expired ? '' : (unendedWords(run.status) ?? '')
}

/** A sentence that names a node, in three parts, so that its id is drawn as one. */
export function aroundId(words: string, id: string): { before: string; id: string; after: string } {
  const at = words.indexOf(`, ${id}`) + 2

  return { before: words.slice(0, at), id, after: words.slice(at + id.length) }
}
