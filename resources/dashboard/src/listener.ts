import type { AskWords } from './components/AskFirst.vue'
import { count, date } from './format'
import { LATE_MS } from './schedules/page'
import { problemLines, SESSION_ENDED } from './triggerWrite'
import type { FlowListener, KeptFiring, ListenerCondition } from './types'

/** The words of a record's or an event's trigger on the flow's page: pure functions of what the flow's answer holds. */

type Mode = FlowListener['mode']

export const LISTENER = { label: 'The trigger', recorded: 'What it would have started, newest first', more: 'Show 20 more', reading: 'Reading…', unread: 'The earlier ones could not be read.', cut: 'Values longer than 255 characters are cut here. A run gets them whole.' } as const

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

const hasConditions = (listener: FlowListener): boolean => (listener.when ?? []).length > 0

/** What a trigger gathers by and for how long; null where it has no window, and for an event that gives no subject. */
function windowOf(listener: FlowListener): { one: string; within: string } | null {
  const coalesce = listener.coalesce ?? null

  if (coalesce === null || !coalesce.subject) {
    return null
  }

  return { one: listener.kind === 'record' ? 'one record' : 'one subject', within: `within ${coalesce.seconds} ${coalesce.seconds === 1 ? 'second' : 'seconds'}` }
}

/** `the events of one record within 30 seconds`, with `met` after the record; null for a trigger that gathers nothing. */
export function windowWords(listener: FlowListener, met = ''): string | null {
  const window = windowOf(listener)

  return window === null ? null : `the events of ${window.one}${met} ${window.within}`
}

/** Before the count of a trigger that gathers: events it counted apart may make one run. */
export const atMost = (listener: FlowListener): string => (windowOf(listener) === null ? '' : 'at most ')

const OPERATOR_WORDS: Record<ListenerCondition['is'], string> = { changed: 'changed', equals: 'is', not_equals: 'is not', in: 'is one of' }

/** A condition in parts: its field, the words after it, and its values, each as JSON writes it. */
export function conditionParts({ field, is, value }: ListenerCondition): { field: string; words: string; values: string[] } {
  const values = is === 'changed' ? [] : is === 'in' && Array.isArray(value) ? value : [value]

  return { field, words: OPERATOR_WORDS[is], values: values.map(line) }
}

/** The sentence under the heading; `code` is the source, drawn in the mono face between `before` and `after`. */
export function lead(listener: FlowListener): { before: string; code: string; after: string } {
  const fences = "Each run is queued and meets this flow's fences."
  const conditions = hasConditions(listener)

  if (listener.kind === 'record') {
    return { before: 'A run starts when a record of ', code: listener.source, after: ` is ${eventsWords(listener.events)}${conditions ? ' and meets the conditions' : ''}, once the change is committed. ${fences}` }
  }

  return { before: 'A run starts when the application raises ', code: listener.source, after: `${conditions ? ' and it meets the conditions' : ''}, once an open transaction is committed. ${fences}` }
}

/** A fact of the trigger: `code` are names drawn in the mono face, `words` are plain, and each of `lines` has parts of both. */
export interface ListenerFact {
  label: string
  code: string[]
  words: string | null
  lines?: (string | { code: string })[][]
}

/** What the trigger listens to, then its conditions and its window where it has them. */
export function facts(listener: FlowListener): ListenerFact[] {
  return [...sourceFacts(listener), ...conditionFacts(listener), ...windowFacts(listener)]
}

function conditionFacts(listener: FlowListener): ListenerFact[] {
  if (!hasConditions(listener)) {
    return []
  }

  const lines = (listener.when ?? []).map((condition) => {
    const { field, words, values } = conditionParts(condition)

    return [{ code: field }, values.length === 0 ? ` ${words}` : ` ${words} `, ...values.flatMap((value, i) => (i === 0 ? [{ code: value }] : [', ', { code: value }]))]
  })

  return [{ label: 'Only when', code: [], words: null, lines }]
}

// An event that gives no subject makes no run while `fixed`, so nothing is said of how its runs are made.
function windowFacts(listener: FlowListener): ListenerFact[] {
  const coalesce = listener.coalesce ?? null

  if (coalesce === null || (listener.fixed && !coalesce.subject)) {
    return []
  }

  const words = windowWords(listener)
  const fact = { label: 'One run for', code: [], words }

  return [words === null ? { ...fact, lines: [['Each event makes a run: the application gives ', { code: listener.source }, ' no subject to gather by.']] } : fact]
}

function sourceFacts(listener: FlowListener): ListenerFact[] {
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

function onWords(listener: FlowListener): string {
  const conditions = hasConditions(listener)
  const window = windowWords(listener, conditions ? ' that meet its conditions' : '')

  if (window !== null) {
    return `It starts one run for ${window}, within a minute after them. Its runs are in the list of runs.`
  }

  return conditions
    ? 'It starts a run for each event that meets its conditions. Its runs are in the list of runs.'
    : 'It starts a run for each event it listens to. Its runs are in the list of runs.'
}

/** What the trigger's mode does. Null where the box says no sentence of it: while the fields differ, and while `on` cannot run (`queue` is its sentence). */
export function modeWords(listener: FlowListener, queue: string | null = null): { before: string; strong: string | null; after: string } | null {
  if (listener.fixed || (listener.mode === 'on' && queue !== null)) {
    return null
  }

  if (listener.mode === 'on') {
    return { before: onWords(listener), strong: null, after: '' }
  }

  if (listener.mode === 'off') {
    return { before: 'Events start nothing and are not recorded.', strong: null, after: '' }
  }

  const starts = listener.note === null ? 'It starts nothing. ' : ''
  const since = date(listener.watched_since)

  if (listener.watched === null || listener.watched === 0) {
    return { before: `${starts}Nothing has happened yet that it would have started${since === '' ? '' : `, since ${since}`}.`, strong: null, after: '' }
  }

  return { before: `${starts}It records what it would have started: ${atMost(listener)}`, strong: count(listener.watched, 'run', 'runs'), after: since === '' ? '.' : ` since ${since}.` }
}

/** How many runs wait for their window to end, while the trigger is on; null where none does. */
export function pendingWords(listener: FlowListener): string | null {
  const pending = listener.pending ?? 0

  if (listener.mode !== 'on' || pending === 0) {
    return null
  }

  return `${count(pending, 'run waits for its', 'runs wait for their')} time.`
}

/** Why no run is asked for of a trigger that gathers: plexus:schedule never ran here, or is late. Null where it runs, where nothing is known of it, and for a trigger that gathers nothing. */
export function schedulerWords(listener: FlowListener): string | null {
  const scheduler = listener.scheduler ?? null

  if (windowOf(listener) === null || scheduler === null || !scheduler.known) {
    return null
  }

  if (scheduler.ran_at === null) {
    return 'Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet.'
  }

  // By the server's clock alone, as the Schedules page tells a late one.
  const late = Date.parse(scheduler.now) - Date.parse(scheduler.ran_at) > LATE_MS

  return late ? `Nothing asks for these runs now: php artisan plexus:schedule last ran on ${date(scheduler.ran_at)}.` : null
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

/** The question before the trigger is turned on, with its window, what watching would have started when it watched, and last why this host cannot start a run (`queue`), or else why nothing asks for one. */
export function askWords(listener: FlowListener, queue: string | null = null, now: Date = new Date()): AskWords {
  const conditions = hasConditions(listener)
  const window = windowOf(listener)
  let after = window === null ? '' : ` Events of ${window.one} ${window.within} make one run.`

  if (listener.mode === 'trial') {
    if (listener.watched === null || listener.watched === 0) {
      after += ' While it watched, nothing happened that it would have started.'
    } else {
      const elapsed = now.getTime() - Date.parse(listener.watched_since ?? '')
      const days = elapsed < DAY_MS ? 'less than a day' : count(Math.round(elapsed / DAY_MS), 'day', 'days')

      after += ` While it watched, it would have started ${atMost(listener)}${count(listener.watched, 'run', 'runs')}${Number.isNaN(elapsed) ? '' : ` in ${days}`}.`
    }
  }

  const hindrance = queue ?? schedulerWords(listener)

  if (hindrance !== null) {
    after += ` ${hindrance}`
  }

  const text =
    listener.kind === 'record'
      ? ['From now on each event of ', { code: listener.source }, ` that is ${eventsWords(listener.events)}${conditions ? ' and meets the conditions' : ''} starts a run of this flow, and a run may spend.${after}`]
      : ['From now on each time the application raises ', { code: listener.source }, `${conditions ? ' and it meets the conditions' : ''}, a run of this flow starts, and a run may spend.${after}`]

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
