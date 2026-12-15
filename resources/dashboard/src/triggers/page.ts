import type { AskWords } from '../components/AskFirst.vue'
import { count, date } from '../format'
import { askWords, atMost, buttons, pendingWords, windowWords } from '../listener'
import { labelsOf } from '../schedules/page'
import type { FlowListener, TriggersFlow, TriggersRead } from '../types'

/** The words of the Triggers page: pure functions of what `GET api/triggers` answers. */

type Mode = FlowListener['mode']
type Part = string | { code: string }

export const TRIGGERS = {
  caption: "Triggers of every flow, by the flow's name",
  flow: 'Flow',
  listens: 'Listens to',
  mode: 'Mode',
  last: 'Last run',
  day: 'In the last 24 hours',
  actions: 'Actions',
  noRun: 'No run yet',
  none: 'None',
  open: 'Open the flow',
} as const

const number = (n: number): string => n.toLocaleString('en-US')

const capital = (words: string): string => words.charAt(0).toUpperCase() + words.slice(1)

/** The flows as this page calls them: one that shares its name with another has its slug beside it. */
export function toldApart(flows: TriggersFlow[]): TriggersFlow[] {
  const labels = labelsOf(flows)

  return flows.map((flow) => ({ ...flow, name: labels.get(flow.slug) ?? flow.name }))
}

/** What a trigger listens to: its kind, its source, a record's `: created, updated`, and its conditions and window. */
export function listensWords(listener: FlowListener): { kind: 'Record' | 'Event'; source: string; events: string; line: string | null } {
  const conditions = (listener.when ?? []).length
  const window = windowWords(listener)
  const parts = [conditions > 0 ? count(conditions, 'condition', 'conditions') : null, window === null ? null : `one run for ${window}`].filter((part) => part !== null)

  return {
    kind: listener.kind === 'record' ? 'Record' : 'Event',
    source: listener.source,
    events: listener.kind === 'record' && listener.events.length > 0 ? `: ${listener.events.join(', ')}` : '',
    line: parts.length === 0 ? null : capital(parts.join(' · ')),
  }
}

/**
 * The words under the pill. `before` is `At most ` where the count is an upper bound, as for a trigger that gathers;
 * `strong` is the count; null where nothing is said.
 */
export function underWords(listener: FlowListener): { before: string; strong: string | null; words: string; since: string | null } | null {
  if (listener.fixed) {
    return null
  }

  if (listener.mode === 'on') {
    const waiting = pendingWords(listener)

    return waiting === null ? null : { before: '', strong: null, words: waiting, since: null }
  }

  if (listener.mode !== 'trial') {
    return null
  }

  const since = date(listener.watched_since)
  const watched = listener.watched ?? 0

  if (watched === 0) {
    return { before: '', strong: null, words: 'Nothing yet that it would have started', since: since === '' ? null : `since ${since}` }
  }

  return { before: capital(atMost(listener)), strong: count(watched, 'run', 'runs'), words: ' would have started', since: since === '' ? null : `since ${since}` }
}

/** The runs of the last 24 hours; null where there are none of either, which the page writes as a muted `None`. */
export function dayWords(day: TriggersFlow['day']): string | null {
  if (day.refused === 0) {
    return day.started === 0 ? null : `${number(day.started)} started`
  }

  return `${day.started === 0 ? 'None' : number(day.started)} started, ${number(day.refused)} refused`
}

const ACTION_LABELS = (name: string): Record<Mode, string> => ({ on: `Turn on the trigger of ${name}`, off: `Turn off the trigger of ${name}`, trial: `Have the trigger of ${name} watch only` })

/**
 * The flow page's buttons with this page's names for a screen reader, none where the trigger is fixed; only Turn on
 * asks. `queue` is why this host cannot start a run.
 */
export function actionsOf(flow: TriggersFlow, may: boolean, queue: string | null): { mode: Mode; word: string; label: string; filled: boolean; asks: boolean }[] {
  const labels = ACTION_LABELS(flow.name)

  return buttons(flow.listener, may && !flow.listener.fixed, queue).map((button) => ({ ...button, label: labels[button.mode], asks: button.mode === 'on' }))
}

export const menuName = (name: string): string => `Actions for the trigger of ${name}`

export const openLabel = (name: string): string => `${TRIGGERS.open} ${name}`

/** The question before a trigger is turned on: the flow page's body under this page's heading. */
export function askOf(flow: TriggersFlow, queue: string | null, now: Date = new Date()): AskWords {
  return { ...askWords(flow.listener, queue, now), heading: `Turn the trigger of ${flow.name} on?` }
}

export function saidOf(name: string, mode: Mode): string {
  return mode === 'on' ? `The trigger of ${name} is on.` : mode === 'off' ? `The trigger of ${name} is off.` : `The trigger of ${name} watches only.`
}

/** `5 triggers: 2 on, 2 watching only, 1 off.`; a part of 0 is left out. */
export function countsWords(flows: TriggersFlow[]): string {
  if (flows.length === 0) {
    return ''
  }

  const parts = ([['on', 'on'], ['trial', 'watching only'], ['off', 'off']] as const)
    .map(([mode, words]) => [flows.filter((flow) => flow.listener.mode === mode).length, words] as const)
    .filter(([n]) => n > 0)
    .map(([n, words]) => `${number(n)} ${words}`)

  return `${count(flows.length, 'trigger', 'triggers')}: ${parts.join(', ')}.`
}

export const NOTE =
  "What a trigger listens to is part of a flow's version and is set on the flow's canvas. A new trigger only watches until someone turns it on. The last run and the counts are of the runs the trigger itself asked for; a run started by hand is not among them. A refusal is kept once for a reason and a minute."

/** For one who may not set a trigger; `code` is the command, drawn in the mono face. */
export function readerWords(): { before: string; code: string; after: string } {
  return { before: "A trigger is turned on by someone who may set a flow's times, or with ", code: 'php artisan plexus:settings {flow} --trigger=on', after: '.' }
}

/** `a`, `a and b`, `a, b and c`, each a name in code. */
function namesOf(names: string[]): Part[] {
  return names.flatMap((name, i): Part[] => [i === 0 ? '' : i === names.length - 1 ? ' and ' : ', ', { code: name }]).filter((part) => part !== '')
}

/**
 * Which records and events the application registers, in parts where a part with `code` is drawn in the mono face; null
 * where it registers none.
 */
export function emptyWords(registered: TriggersRead['registered']): { parts: Part[] } | null {
  const { records, events } = registered

  if (records.length + events.length === 0) {
    return null
  }

  const kinds = [
    records.length === 0 ? [] : [records.length === 1 ? 'the record ' : 'the records ', ...namesOf(records)],
    events.length === 0 ? [] : [events.length === 1 ? 'the event ' : 'the events ', ...namesOf(events)],
  ].filter((kind) => kind.length > 0)

  return { parts: ['Your application registers ', ...kinds.flatMap((kind, i): Part[] => (i === 0 ? kind : [' and ', ...kind])), '.'].reduce<Part[]>(joined, []) }
}

/** Puts a string after a string as one. */
function joined(parts: Part[], part: Part): Part[] {
  const last = parts.at(-1)

  return typeof last === 'string' && typeof part === 'string' ? [...parts.slice(0, -1), last + part] : [...parts, part]
}

export const NOTHING = {
  strong: 'No flow starts at a record or an event yet.',
  how: 'Give a flow a version that starts at a record trigger or an event trigger on its canvas, and activate it. It appears here and only watches until someone turns it on.',
  none: { parts: ['Your application registers no record and no event. It names them in its code with ', { code: 'Plexus::record()' }, ' and ', { code: 'Plexus::event()' }, '; then a flow can start at one.'] as Part[] },
}

export const QUEUE_NEXT = 'A trigger that watches still records. Set a queue connection that a worker plays.'

export const NOT_MIGRATED = { strong: 'Triggers need tables that are not in this database yet.', before: 'Run ', code: 'php artisan migrate', after: '. Until then no record and no event starts a flow.' }
