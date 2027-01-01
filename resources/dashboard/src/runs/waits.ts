import { duration, figure, plural, shortDate } from '../format'
import { endedWords, failureOf, gotNoAnswer, messageOf, writeRefusal } from '../api'
import { NOTE_TOO_LONG, noteTooLong } from '../notes'
import { itemTitle } from './items'
import { RUN_STATUS } from './names'
import type { CalledRun, RunDetail, RunListWait, RunStep, RunWait, WaitListed } from '../types'
import { isObject, phpTrim } from '../plain'

/** What the server says to a no without a note (`Wait::NO_NOTE`). */
export const NO_NOTE = 'A no needs a note that says what should change.'
export { NOTE_TOO_LONG }

export type Does = 'answer' | 'stop'

/**
 * What a press came to that the page has to say: the words of it, whether the run is to be read again, and whether the
 * page then says that it shows the answer kept.
 */
export interface Refusal {
  sentence: string
  readAgain: boolean
  kept: boolean
}

export const WAIT = {
  sectionLabel: 'What was asked and what is waited for',
  person: 'Waiting for a person',
  run: 'Waiting for a run',
  runGoesOn: 'This run goes on when that run has ended.',
  openRun: (id: number) => `Open run ${id}`,
  until: (short: string, left: string | null) => (left === null ? `until ${short}` : `until ${short} (${left} left)`),
  time: (short: string) => `Waiting until ${short}.`,
  timeIn: (left: string) => `(in ${left})`,
  shown: 'What the person reads',
  note: 'Note',
  noteHelp: 'A no needs a note that says what should change. A yes may have one.',
  yes: 'Yes',
  no: 'No',
  stop: 'Stop this run',
  stopHelp: 'Stopping ends the run as failed. It asks once before it stops.',
  /** `goOn`: whether the application keeps what a stopped run goes on from. */
  stopAsk: (id: number, goOn: boolean) => `Stop run ${id}? It ends as failed${goOn ? '. You can let it go on later.' : ' and cannot go on.'}`,
  stopsToo: (id: number) => `Run ${id}, which it waits for, is stopped too.`,
  stopButton: 'Stop the run',
  keep: 'Keep waiting',
  answerKept: 'The answer that was given is kept.',
  cannot: 'You can read this, but only someone allowed to approve can answer or stop it.',
  cannotStop: 'You can read this, but only someone allowed to approve can stop it.',
  goesOn: 'The run goes on within a minute.',
  readAgain: 'This page has read itself again: it shows the answer that was kept.',
  earlier: 'Earlier rounds',
  waitingMark: 'Waiting',
  nothingYet: 'Nothing yet: it waits for an answer.',
  nothingYetUntil: (short: string) => `Nothing yet: it waits until ${short}.`,
  nothingYetRun: (run: string) => `Nothing yet: it waits ${run}.`,
  chipPerson: 'waiting for a person',
  chipTime: 'waiting for a time',
  chipRun: 'waiting for a run',
  waited: (ms: number) => `waited ${duration(ms)}`,
  played: (words: string) => `${words} played`,
  soFar: (words: string) => `${words} so far`,
  statusLine: (words: string) => `Status: ${words}`,
  clearStatus: 'Clear the status',
  closeNotice: 'Close this notice',
  flowWaiting: (n: number) => `${figure(n)} waiting`,
  chatHint: 'A flow with a chat trigger may hold no node that waits.',
  forbidden: 'You may not answer or stop this run.',
  gone: 'This wait is no longer here.',
  notSent: 'The answer could not be sent. Try again.',
  stopNotSent: 'The stop could not be sent. Try again.',
  sessionEnded: (does: Does) => endedWords(does === 'answer' ? 'answer' : 'stop the run'),
  noteNotKept: (first: string) => `${first} Your note was not kept.`,
  stopNoteNotKept: (first: string) => `${first} The run was stopped all the same. Your note was not kept.`,
  noAnswer: (does: Does) =>
    does === 'answer'
      ? 'No answer came: the answer may have been taken. This page reads it again.'
      : 'No answer came: the run may have been stopped. This page reads it again.',
} as const

/**
 * NO_NOTE for a no whose note is blank once trimmed as PHP trims; NOTE_TOO_LONG past 2000 characters, counted as the
 * server counts them; else null.
 */
export function answerProblem(yes: boolean, note: string): string | null {
  if (!yes && phpTrim(note) === '') {
    return NO_NOTE
  }

  return noteTooLong(note) ? NOTE_TOO_LONG : null
}

/** NOTE_TOO_LONG past 2000 characters; else null. */
export function stopProblem(note: string): string | null {
  return noteTooLong(note) ? NOTE_TOO_LONG : null
}

/** The body of an answer or a stop: the note only when it is not blank. */
export function noted(note: string): { note?: string } {
  return phpTrim(note) === '' ? {} : { note }
}

/** The run a wait waits for, by its number: "for run 5411". */
const forRun = (run: CalledRun | null): string => (run === null ? 'for a run' : `for run ${run.id}`)

/** What closed a wait before the press that came after it. */
function closedFirst(wait: RunWait): string {
  switch (wait.answer) {
    case 'none':
      return 'The wait had already ended with no answer.'
    case 'passed':
      return 'The wait had already ended: its time had come.'
    case 'ended':
      return 'The wait had already ended: the called run had ended.'
    default:
      return `The wait was already answered ${wait.answer ?? ''}${wait.answered_by === null || wait.answered_by === '' ? '' : ` by ${wait.answered_by}`}.`
  }
}

/**
 * What is said of an answer the server took whose note it did not keep, another person having given the same answer
 * first; null when no note was sent, or the wait holds it or was not read.
 */
export function noteNotKept(sent: string, stored: RunWait | undefined): Refusal | null {
  const note = phpTrim(sent)

  return note === '' || stored === undefined || stored.note === note ? null : { sentence: WAIT.noteNotKept(closedFirst(stored)), readAgain: true, kept: false }
}

/** The same of a stop, whose note is kept only when the stop itself closed the wait. */
export function stopNoteNotKept(sent: string, stored: RunWait | undefined): Refusal | null {
  return phpTrim(sent) === '' || stored === undefined || stored.answer === 'stopped' ? null : { sentence: WAIT.stopNoteNotKept(closedFirst(stored)), readAgain: true, kept: false }
}

/** The run's last wait while the run waits; null otherwise. */
export function latestWait(run: { status: string; waits?: RunWait[] }): RunWait | null {
  return run.status === RUN_STATUS.waiting ? (run.waits ?? []).at(-1) ?? null : null
}

/**
 * "Round 2 of 4": a person meets the node's `rounds` noes and the last round; "Round 2" when `rounds` is null; null for
 * a wait for a time or for a run.
 */
export function roundWords(wait: Pick<RunWait, 'kind' | 'round' | 'rounds'>): string | null {
  if (wait.kind === 'time' || wait.kind === 'run') {
    return null
  }

  return wait.rounds === null ? `Round ${wait.round}` : `Round ${wait.round} of ${wait.rounds + 1}`
}

/**
 * A closed wait in words: "Answered yes by gediminas, 11 Dec 09:12", "No answer by 13 Dec, 14:20", "Waited until 13
 * Dec, 14:20", "The called run ended, 13 Dec 12:31", "Stopped by …"; empty for an open one.
 */
export function closedWords(wait: RunWait): string {
  const name = wait.answered_by === null || wait.answered_by === '' ? '' : ` by ${wait.answered_by}`
  const at = shortDate(wait.answered_at, false)
  const given = at === '' ? name : `${name}${name === '' ? '' : ','} ${at}`

  switch (wait.answer) {
    case 'yes':
    case 'no':
      return `Answered ${wait.answer}${given}`
    case 'none':
      return `No answer by ${shortDate(wait.due_at)}`
    case 'passed':
      return `Waited until ${shortDate(wait.due_at)}`
    case 'ended':
      return `The called run ended${at === '' ? '' : `, ${at}`}`
    case 'stopped':
      return `Stopped${given}`
    default:
      return ''
  }
}

const noteOf = (wait: RunWait) => (wait.note === null || wait.note === '' ? null : wait.note)

/**
 * The closed waits but `shown` and a stopped one, oldest first as given: a line each and the note, for a line of its
 * own. A round counts the waits of one node, so a line of a person's wait begins with it, and with the node's id when
 * the waits are of more than one node; a wait for a time or for a run has no round. In a loop its item opens it.
 */
export function earlierRounds(waits: readonly RunWait[], shown: RunWait | null): { said: string; note: string | null }[] {
  const closed = waits.filter((wait) => wait.answer !== null && wait.answer !== 'stopped' && wait.id !== shown?.id)
  const several = new Set(closed.map((wait) => wait.node_id)).size > 1

  return closed.map((wait) => ({
    said: [wait.item ? itemTitle(wait.item) : null, several ? wait.node_id : null, roundWords({ ...wait, rounds: null }), closedWords(wait)].filter((part) => part !== null).join(' · '),
    note: noteOf(wait),
  }))
}

/**
 * The stop of the last wait, said as closedWords() says it, with its note. A run stopped after that wait's answer says
 * when the run ended (`finishedAt`). Null when there is neither.
 */
export function stoppedLine(waits: readonly RunWait[], finishedAt: string | null = null): { said: string; note: string | null } | null {
  const last = waits.at(-1)

  if (last?.answer === 'stopped') {
    return { said: closedWords(last), note: noteOf(last) }
  }

  const at = shortDate(finishedAt, false)

  return at === '' ? null : { said: `Stopped ${at}`, note: null }
}

/** The wait of a step, by its sequence; null when none. */
export function waitOfStep(waits: readonly RunWait[], sequence: number): RunWait | null {
  return waits.find((wait) => wait.step === sequence) ?? null
}

/** How long a closed wait waited: answered_at less waiting_since; null when either is missing. */
export function waitedMs(wait: RunWait): number | null {
  if (wait.answered_at === null || wait.waiting_since === null) {
    return null
  }

  const ms = Date.parse(wait.answered_at) - Date.parse(wait.waiting_since)

  return Number.isNaN(ms) ? null : ms
}

/** A step's time: how long it waited when it did, since its own time is then only the time played. */
export function timeOfStep(step: Pick<RunStep, 'sequence' | 'duration_ms'>, waits: readonly RunWait[]): { ms: number; waited: true } | { ms: number | null; waited: false } {
  const wait = waitOfStep(waits, step.sequence)
  const ms = wait === null ? null : waitedMs(wait)

  return ms === null ? { ms: step.duration_ms, waited: false } : { ms, waited: true }
}

/** "Now waiting: step 6, review, for a person.", "Now waiting: step 3, wait, until 13 Dec, 14:20." or "Now waiting: step 2, check, for run 5411." */
export function nowWaitingWords(wait: RunWait, step: { sequence: number; node_id: string }): string {
  const for_ = wait.kind === 'time' ? `until ${shortDate(wait.due_at)}` : wait.kind === 'run' ? forRun(wait.run) : 'for a person'

  return `Now waiting: step ${step.sequence}, ${step.node_id}, ${for_}.`
}

/** What stands for the output of the step that waits. */
export function nothingYetWords(wait: RunWait): string {
  if (wait.kind === 'run') {
    return WAIT.nothingYetRun(forRun(wait.run))
  }

  return wait.kind === 'time' ? WAIT.nothingYetUntil(shortDate(wait.due_at)) : WAIT.nothingYet
}

/** The run's wait while nobody has answered it; an answered one still holds its run until a worker takes the run on. */
export function openWaitOf(run: RunDetail | null): RunWait | null {
  const wait = run === null ? null : latestWait(run)

  return wait?.answer === null ? wait : null
}

/** The map's chip: chipPerson, chipTime or chipRun. */
export function chipWords(wait: RunWait): string {
  return wait.kind === 'time' ? WAIT.chipTime : wait.kind === 'run' ? WAIT.chipRun : WAIT.chipPerson
}

/** A listed waiting run's grey line: "for a person · round 2 of 4 · until 13 Dec, 14:20", "until 12 Dec, 08:00" or "for run 5411". */
export function listLine(wait: RunListWait): string {
  if (wait.kind === 'run') {
    return forRun(wait.run)
  }

  const until = wait.due_at === null || shortDate(wait.due_at) === '' ? null : `until ${shortDate(wait.due_at)}`

  if (wait.kind === 'time') {
    return until ?? ''
  }

  return ['for a person', roundWords(wait)?.toLowerCase() ?? null, until].filter((part) => part !== null).join(' · ')
}

/** "late: should have gone on 7 minutes ago" ("1 minute" for one). */
export function lateListWords(minutes: number): string {
  return `late: should have gone on ${plural(minutes, 'minute')} ago`
}

/** The head's count for a screen reader: "2 runs wait for a person", "1 run waits for a person". */
export function countLabel(n: number): string {
  return n === 1 ? '1 run waits for a person' : `${figure(n)} runs wait for a person`
}

/**
 * What the card in the corner says of the waits that are new, newest first: one by its own words, several by their
 * number and the newest.
 */
export function noticeWords(waits: readonly [WaitListed, ...WaitListed[]]): { heading: string; asked: string | null; under: string; link: string } {
  const [newest] = waits
  const question = newest.question?.trim() || null

  if (waits.length > 1) {
    const which = newest.flow?.name ?? `run ${newest.run_id}`

    return {
      heading: `${figure(waits.length)} runs wait for an answer`,
      asked: question === null ? `The newest is ${which}.` : `The newest is ${which}: ${question}`,
      under: 'Since you last looked',
      link: 'See what waits',
    }
  }

  const until = shortDate(newest.due_at)

  return {
    heading: `${newest.flow?.name ?? 'A run'} waits for an answer`,
    asked: question,
    under: [roundWords(newest), until === '' ? null : `until ${until} UTC`].filter((part) => part !== null).join(', '),
    link: WAIT.openRun(newest.run_id),
  }
}

/**
 * What a refused answer or stop says. The press may have been taken when no answer came, when it could not be read, and
 * when the server failed (a 5xx), which can come after the write: the run is then read again. Only a refusal that never
 * reached the write says that the press was not sent.
 */
export function refusalOf(error: unknown, does: Does): Refusal {
  const failed = does === 'answer' ? WAIT.notSent : WAIT.stopNotSent
  const { status, body } = failureOf(error)
  const message = messageOf(body)

  if (status === 422) {
    return { sentence: message ?? failed, readAgain: false, kept: false }
  }

  const answer = isObject(body) ? body.answer : null
  const words = {
    forbidden: WAIT.forbidden,
    ended: WAIT.sessionEnded(does),
    gone: WAIT.gone,
    stale: message ?? failed,
    failed,
    lost: WAIT.noAnswer(does),
  }

  return {
    sentence: writeRefusal(status, words),
    readAgain: [403, 404, 409].includes(status) || gotNoAnswer(status),
    kept: status === 409 && (answer === 'yes' || answer === 'no'),
  }
}
