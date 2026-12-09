import { APPLICATION, type Entry, TIME } from './schedules/write'

/**
 * What the dashboard says while one who may set a flow's times switches one on or off or deletes one from the box: the list
 * the page saves whole, the words of the buttons and of the question, and what each answer of `PUT flows/{slug}/schedules`
 * means for the box. The form of a time says its own answers (`saveOutcome`); this is the box's.
 */

/** The list with the entry of that exact name turned over, and nothing else of any entry moved. */
export const switched = (list: Entry[], name: string): Entry[] => list.map((entry) => (entry.name === name ? { ...entry, on: !entry.on } : entry))

/** The list without the entry of that exact name. */
export const without = (list: Entry[], name: string): Entry[] => list.filter((entry) => entry.name !== name)

/** The question before a time is deleted. */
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

/** What the page says once a write is done. */
export const saidOf = (kind: 'on' | 'off' | 'deleted', name: string): string => `${name} is ${kind}.`

const STALE = 'The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.'
const FAILED = 'The times could not be saved.'
const SESSION_ENDED = 'Your session has ended: reload the page to save.'

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** Every sentence of a 422's problems, in the order the server gave them. */
function problemLines(problems: unknown): string[] {
  if (typeof problems === 'string') {
    return problems === '' ? [] : [problems]
  }

  if (Array.isArray(problems)) {
    return problems.flatMap(problemLines)
  }

  return isObject(problems) ? Object.values(problems).flatMap(problemLines) : []
}

/** What an answer of a switch or a delete means: done, or stale (the page reads the flow again), or the sentence the box says. */
export function writeOutcome(status: number, body: unknown): { done: boolean; stamp: string | null; stale: boolean; alert: string | null } {
  const refused = (alert: string, stale = false) => ({ done: false, stamp: null, stale, alert })

  if (status === 200) {
    return { done: true, stamp: isObject(body) && typeof body.stamp === 'string' ? body.stamp : null, stale: false, alert: null }
  }

  if (status === 409) {
    return refused(STALE, true)
  }

  if (status === 422) {
    const lines = isObject(body) ? problemLines(body.problems) : []
    const message = isObject(body) && typeof body.message === 'string' && body.message !== '' ? body.message : null
    const application = isObject(body) && isObject(body.problems) ? problemLines(body.problems.application) : []

    // The host's check refused the times: its sentences after the refusal's own, as the form of a time says them.
    if (application.length > 0) {
      return refused([message ?? APPLICATION, ...application].join(' '))
    }

    return refused(lines.length > 0 ? lines.join(' ') : (message ?? FAILED))
  }

  if (status === 403) {
    return refused(TIME.notAllowed)
  }

  if (status === 401 || status === 419) {
    return refused(SESSION_ENDED)
  }

  return refused(FAILED)
}
