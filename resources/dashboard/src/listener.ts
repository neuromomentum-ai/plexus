import type { AskWords } from './components/AskFirst.vue'
import { count, date } from './format'
import { problemLines, SESSION_ENDED } from './triggerWrite'
import type { FlowListener, KeptFiring } from './types'

/** The words of a record's or an event's trigger on the flow's page: pure functions of what the flow's answer holds. */

type Mode = FlowListener['mode']

export const LISTENER = { label: 'The trigger', recorded: 'What it would have started, newest first', more: 'Show 20 more', reading: 'Reading…', unread: 'The earlier ones could not be read.' } as const

const FAILED = 'The trigger could not be set.'
const STALE = 'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.'
const DAY_MS = 86_400_000

export function pill(mode: Mode): { word: string; tone: 'warn' | 'good' | 'muted' } {
  return mode === 'trial' ? { word: 'Watching only', tone: 'warn' } : mode === 'on' ? { word: 'On', tone: 'good' } : { word: 'Off', tone: 'muted' }
}

/** `created`, `created or updated`, `created, updated or deleted`. */
export function eventsWords(events: string[]): string {
  return events.length < 2 ? events.join('') : `${events.slice(0, -1).join(', ')} or ${events.at(-1)}`
}

/** The sentence under the heading; `code` is the source, drawn in the mono face between `before` and `after`. */
export function lead(listener: FlowListener): { before: string; code: string; after: string } {
  const fences = "Each run is queued and meets this flow's fences."

  if (listener.kind === 'record') {
    return { before: 'A run starts when a record of ', code: listener.source, after: ` is ${eventsWords(listener.events)}, once the change is committed. ${fences}` }
  }

  return { before: 'A run starts when the application raises ', code: listener.source, after: `, once an open transaction is committed. ${fences}` }
}

/** What the trigger listens to: a fact's `code` are names drawn in the mono face, `words` are plain. */
export function facts(listener: FlowListener): { label: string; code: string[]; words: string | null }[] {
  if (listener.kind === 'event') {
    return [
      { label: 'Event', code: [listener.source], words: null },
      { label: 'Fields that may go', code: [], words: "what the application's code answers for this event" },
    ]
  }

  return [
    { label: 'Record', code: [listener.source], words: null },
    { label: 'Events', code: [], words: listener.events.join(', ') },
    { label: 'Fields that may go', code: listener.fields ?? [], words: null },
  ]
}

/** What the trigger's mode does. Null where the box says no sentence of it: while the fields differ, and while `on` cannot run (`queue` is its sentence). */
export function modeWords(listener: FlowListener, queue: string | null = null): { before: string; strong: string | null; after: string } | null {
  if (listener.fixed || (listener.mode === 'on' && queue !== null)) {
    return null
  }

  if (listener.mode === 'on') {
    return { before: 'It starts a run for each event it listens to. Its runs are in the list of runs.', strong: null, after: '' }
  }

  if (listener.mode === 'off') {
    return { before: 'Events start nothing and are not recorded.', strong: null, after: '' }
  }

  const starts = listener.note === null ? 'It starts nothing. ' : ''
  const since = date(listener.watched_since)

  if (listener.watched === null || listener.watched === 0) {
    return { before: `${starts}Nothing has happened yet that it would have started${since === '' ? '' : `, since ${since}`}.`, strong: null, after: '' }
  }

  return { before: `${starts}It records what it would have started: `, strong: count(listener.watched, 'run', 'runs'), after: since === '' ? '.' : ` since ${since}.` }
}

/** A note's words in parts, `strong` those of its names: each wherever it stands as a whole word, so `id` is not found in "did" nor in `user-id`. */
export function noteParts(note: NonNullable<FlowListener['note']>): { text: string; strong: boolean }[] {
  const names = note.names
    .filter((name) => name !== '')
    .sort((a, b) => b.length - a.length)
    .map((name) => name.replace(/[\\^$.*+?()[\]{}|/]/g, '\\$&'))

  if (names.length === 0) {
    return [{ text: note.words, strong: false }]
  }

  const sign = '[\\p{L}\\p{M}\\p{N}_-]'

  // Split by a pattern with one group, the list holds the words between the names at its even places and the names at its odd ones.
  return note.words
    .split(new RegExp(`(?<!${sign})(${names.join('|')})(?!${sign})`, 'u'))
    .map((text, i) => ({ text, strong: i % 2 === 1 }))
    .filter((part) => part.text !== '')
}

const LABELS: Record<Mode, string> = { on: 'Turn on the trigger', off: 'Turn off the trigger', trial: 'Have the trigger watch only' }
const WORDS: Record<Mode, string> = { on: 'Turn on', off: 'Turn off', trial: 'Watch only' }

/** The buttons that set the mode; none for one who may not set it. "Turn on" is filled while it watches, unless this host cannot start a run (`queue` is its sentence). While the fields differ `on` is refused: the one button is the other of watching only and off. */
export function buttons(listener: FlowListener, may: boolean, queue: string | null = null): { mode: Mode; word: string; label: string; filled: boolean }[] {
  if (!may) {
    return []
  }

  const modes: Mode[] = listener.fixed ? [listener.mode === 'trial' ? 'off' : 'trial'] : listener.mode === 'trial' ? ['on', 'off'] : listener.mode === 'on' ? ['trial', 'off'] : ['trial', 'on']

  return modes.map((mode) => ({ mode, word: WORDS[mode], label: LABELS[mode], filled: mode === 'on' && listener.mode === 'trial' && queue === null }))
}

/** For one who may not set the mode: how it is turned on, or while it is on how it is turned off. `code` is the command, drawn in the mono face between `before` and `after`. */
export function mayNotWords(slug: string, mode: Mode = 'trial'): { before: string; code: string; after: string } {
  const to = mode === 'on' ? 'off' : 'on'

  return { before: `It is turned ${to} by someone who may set this flow's times, or with `, code: `php artisan plexus:settings ${slug} --trigger=${to}`, after: '.' }
}

/** The question before the trigger is turned on, with what watching would have started when it watched, and last why this host cannot start a run (`queue`). */
export function askWords(listener: FlowListener, queue: string | null = null, now: Date = new Date()): AskWords {
  let after = ''

  if (listener.mode === 'trial') {
    if (listener.watched === null || listener.watched === 0) {
      after = ' While it watched, nothing happened that it would have started.'
    } else {
      const elapsed = now.getTime() - Date.parse(listener.watched_since ?? '')
      const days = elapsed < DAY_MS ? 'less than a day' : count(Math.round(elapsed / DAY_MS), 'day', 'days')

      after = ` While it watched, it would have started ${count(listener.watched, 'run', 'runs')}${Number.isNaN(elapsed) ? '' : ` in ${days}`}.`
    }
  }

  if (queue !== null) {
    after += ` ${queue}`
  }

  const text =
    listener.kind === 'record'
      ? ['From now on each event of ', { code: listener.source }, ` that is ${eventsWords(listener.events)} starts a run of this flow, and a run may spend.${after}`]
      : ['From now on each time the application raises ', { code: listener.source }, `, a run of this flow starts, and a run may spend.${after}`]

  return { heading: 'Turn the trigger on?', text, button: 'Turn on', keep: 'Cancel', tone: 'primary' }
}

/** What a kept row says before its fields: when, then for a record the event, the record and what changed. */
export function firingFacts(listener: FlowListener, firing: KeptFiring): string[] {
  const of =
    listener.kind === 'event'
      ? []
      : [firing.event ?? '', firing.subject === null ? listener.source : `${listener.source} ${firing.subject}`, firing.changed.length > 0 ? `changed: ${firing.changed.join(', ')}` : '']

  return [date(firing.at, true), ...of].filter((part) => part !== '')
}

function line(value: unknown): string {
  if (Array.isArray(value)) {
    return `[${value.map(line).join(', ')}]`
  }

  if (typeof value === 'object' && value !== null) {
    const pairs = Object.entries(value).map(([key, inner]) => `${JSON.stringify(key)}: ${line(inner)}`)

    return pairs.length === 0 ? '{}' : `{ ${pairs.join(', ')} }`
  }

  return JSON.stringify(value) ?? 'null'
}

/** The fields of a firing as one line of JSON, keys in the order given. No fields are `{}`, also where PHP sends them as an empty list. */
export const firingFields = (firing: KeptFiring): string => (Object.keys(firing.fields).length === 0 ? '{}' : line(firing.fields))

/** Under the rows: how many are shown of those kept; null where nothing more is kept than is shown. */
export function footWords(listener: FlowListener, shown: number): string | null {
  return listener.kept > shown ? `The ${shown} newest of ${listener.kept} kept.` : null
}

const SAID: Record<Mode, string> = { on: 'The trigger is on.', off: 'The trigger is off.', trial: 'The trigger watches only.' }

export const saidOf = (mode: Mode): string => SAID[mode]

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** What an answer of `PUT flows/{slug}/trigger` means: done, or stale (the box is read again), or the sentence to say. */
export function writeOutcome(status: number, body: unknown): { done: boolean; stale: boolean; alert: string | null } {
  const refused = (alert: string, stale = false) => ({ done: false, stale, alert })

  if (status === 200) {
    return { done: true, stale: false, alert: null }
  }

  if (status === 409) {
    return refused(STALE, true)
  }

  if (status === 422) {
    const message = isObject(body) && typeof body.message === 'string' && body.message !== '' ? body.message : null
    const problems = isObject(body) ? problemLines(body.problems) : []
    const application = isObject(body) && isObject(body.problems) ? problemLines(body.problems.application) : []

    if (message !== null) {
      return refused([message, ...application].join(' '))
    }

    return refused(problems.length > 0 ? problems.join(' ') : FAILED)
  }

  if (status === 403) {
    return refused('You may not set this trigger.')
  }

  return status === 401 || status === 419 ? refused(SESSION_ENDED) : refused(FAILED)
}
