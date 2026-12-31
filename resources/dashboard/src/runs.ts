import { date, elapsed, spoken } from './format'
import { RUN_STATUS, STARTED_BY, unended } from './runs/names'

/** How often a page of a run that waits or runs reads it again, quietly: as an evaluation's page does. */
export const POLL_MS = 10_000

/** How often a page of a run being played reads it again: its node at work is seen almost as it changes. */
export const RUNNING_POLL_MS = 2_000

/** How often a run's page reads it again: often while it is played, less while it waits or reads as abandoned. */
export function pollMs(run: { status: string; abandoned?: boolean }): number {
  return run.status === RUN_STATUS.running && run.abandoned !== true ? RUNNING_POLL_MS : POLL_MS
}

/** A run is read again while it waits (and has not run past its minutes) or runs; any other has ended or will never be played. */
export function readsAgain(run: { status: string; expired: boolean }): boolean {
  return !run.expired && unended(run.status)
}

/**
 * Who asked for a run, by what the run says of itself: its kind and the shape of its caller. A caller of another shape
 * than its kind's is not said, and neither is a manual run's, which the host names as it likes, but for a caller of the
 * dashboard's own shape (`dashboard:{who}`, as "Run now" names it).
 */
export function askedBy(triggeredBy: string, caller: string | null): string {
  if (triggeredBy === STARTED_BY.manual) {
    if (caller === 'dashboard' || caller?.startsWith('dashboard:')) {
      const who = caller.slice('dashboard:'.length)

      return who === '' ? 'from the dashboard' : `from the dashboard by ${who}`
    }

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
export function waitingWords(run: Asked & { expires_at: string | null; halts?: readonly unknown[] }): string {
  const then = (run.halts?.length ?? 0) > 0 ? 'it does not go on' : 'it is not played'
  const until = run.expires_at === null || date(run.expires_at) === '' ? '' : `If no worker takes it by ${date(run.expires_at)}, ${then}.`

  return spoken([askedLine(run), until, `This page reads itself again every ${POLL_MS / 1000} seconds.`])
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

export function playingWords(): string {
  return `This page reads itself again every ${RUNNING_POLL_MS / 1000} seconds while it runs.`
}

/** "Now running: step 4, facts, for 12 s."; without the time when the application does not say it. */
export function atWorkWords(step: { sequence: number; node_id: string }, ms: number | null): string {
  return `Now running: step ${step.sequence}, ${step.node_id}${ms === null ? '' : `, for ${elapsed(ms)}`}.`
}

/** What the page of a run that still reads as running, but started longer ago than a run is let run, says of it. */
export function abandonedWords(): string {
  return 'It started longer ago than a run is let run, so it was most likely abandoned: no worker plays it any more.'
}
