import { APPLICATION, type Entry, TIME } from './schedules/write'
import { isObject } from './plain'
import { gotNoAnswer, type LostWords, messageOf, SESSION_ENDED, stampOf, writeRefusal } from './api'

/**
 * What the dashboard says while one who may set a flow's times switches one on or off or deletes one from the box: the
 * list the page saves whole, the words, and what each answer of `PUT flows/{slug}/schedules` means for the box. The
 * form of a time says its own answers (`saveOutcome`).
 */

/** The list with the entry of that exact name turned over, and nothing else of any entry moved. */
export const switched = (list: Entry[], name: string): Entry[] => list.map((entry) => (entry.name === name ? { ...entry, on: !entry.on } : entry))

export const withoutTime = (list: Entry[], name: string): Entry[] => list.filter((entry) => entry.name !== name)

export const deleteTimeWords = (name: string): { heading: string; text: string; button: string; keep: string } => ({
  heading: `Delete the time ${name}?`,
  text: 'It runs no more. The runs it started stay on the runs page. This cannot be undone.',
  button: 'Delete the time',
  keep: 'Keep it',
})

/** The switch's button, and the label that says which time it is of. */
export function switchWords(entry: Entry): { button: string; label: string } {
  const button = entry.on ? 'Switch off' : 'Switch on'

  return { button, label: `${button} the time ${entry.name}` }
}

export const saidOf = (kind: 'on' | 'off', name: string): string => `${name} is ${kind}.`

const STALE = 'The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.'
const FAILED = 'The times could not be saved.'
/** Said after a switch or a delete that got no answer. */
export const TIMES_LOST: LostWords = {
  reading: 'No answer came. Reading the times again…',
  unshown: 'No answer came, and the times read again do not show the change. Try it again.',
  unread: 'No answer came: the times may have been changed. Reload the page to see them.',
}

/** Every sentence of a 422's problems, in the order the server gave them. */
export function problemLines(problems: unknown): string[] {
  if (typeof problems === 'string') {
    return problems === '' ? [] : [problems]
  }

  if (Array.isArray(problems)) {
    return problems.flatMap(problemLines)
  }

  return isObject(problems) ? Object.values(problems).flatMap(problemLines) : []
}

/** The sentences of an answer's problems, and those under its `application` key, which the host's own check gives. */
export function problemsWithApplication(body: unknown): { lines: string[]; application: string[] } {
  return {
    lines: isObject(body) ? problemLines(body.problems) : [],
    application: isObject(body) && isObject(body.problems) ? problemLines(body.problems.application) : [],
  }
}

/**
 * What a 422 says of settings that were not saved: the refusal's own message with the sentences of the host's check, or
 * the problems where it has none, else `failed`.
 */
export function settingsRefusal(body: unknown, failed: string): string {
  const message = messageOf(body)
  const { lines, application } = problemsWithApplication(body)

  if (message !== null) {
    return [message, ...application].join(' ')
  }

  return lines.length > 0 ? lines.join(' ') : failed
}

/** What an answer of a switch or a delete means: done, or stale or not known (the page reads the flow again after both), or the sentence the box says. */
export function timesOutcome(status: number, body: unknown): { done: boolean; stamp: string | null; stale: boolean; readAgain?: true; alert: string | null } {
  const refused = (alert: string, stale = false) => ({ done: false, stamp: null, stale, alert })

  if (status === 200) {
    return { done: true, stamp: stampOf(body), stale: false, alert: null }
  }

  if (status === 422) {
    const { lines, application } = problemsWithApplication(body)
    const message = messageOf(body)

    // The host's check refused the times: its sentences after the refusal's own, as the form of a time says them.
    if (application.length > 0) {
      return refused([message ?? APPLICATION, ...application].join(' '))
    }

    return refused(lines.length > 0 ? lines.join(' ') : (message ?? FAILED))
  }

  const outcome = refused(writeRefusal(status, { forbidden: TIME.notAllowed, ended: SESSION_ENDED, stale: STALE, failed: FAILED, lost: TIMES_LOST.unread }), status === 409)

  return gotNoAnswer(status) ? { ...outcome, readAgain: true } : outcome
}
