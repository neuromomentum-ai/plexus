import { clock, date, day, wallClock } from './format'
import { sameConfig } from './graph/edit'
import { listensTo, NOT_SET } from './graph/shape'
import type { FlowListener, FlowTrigger, ListedToken, ScheduleEntry } from './types'

/** The words of the box that says how a flow is started: pure functions of what the flow's answer holds. */

const HOW = 'How this flow is started'

export const NO_TIME = 'No time is set, so nothing starts this flow by itself.'
export const NO_TOKEN = 'No token is made yet.'
/** An entry that is on and awake, with no fault, whose expression names a day that no month has (30 February): no next time, ever. */
export const NEVER_WORDS = 'This time never comes, so it never runs.'

/** What the address takes, said under it. */
export const ADDRESS_WORDS =
  'With the header Authorization: Bearer and a token, and a JSON object as the body, which the run is given. A service that may send the same notice twice names it in an Idempotency-Key header, and the second starts nothing.'

/** What the tokens' list says of making and deleting one: nothing here does either. */
export const REVOKE_WORDS = (slug: string, may = false): string =>
  may
    ? 'A token is shown once, when it is made. Deleting one shuts out whoever holds it, at once.'
    : `A token is shown once, when it is made. php artisan plexus:hook-token ${slug} <name> makes one, and with --revoke deletes it.`

/** The headings of the box's lists of what a flow holds and its active version does not start. */
export const TIMES_ASLEEP_HEADING = 'Times, asleep'
export const TOKENS_ASLEEP_HEADING = 'Tokens, asleep'

/** Under the asleep times: they are changed at once, and run once a schedule version is active; the console's form for one who may not set. */
export const TIMES_ASLEEP_WORDS = (may = false): string =>
  may
    ? 'A time is changed here at once, with no new version. It runs once a version that starts at a schedule trigger is active.'
    : 'A time is changed at once, with no new version, by php artisan plexus:settings. It runs once a version that starts at a schedule trigger is active.'

/** The box's heading; `code` is a host's own type, drawn in the mono face after the text. */
export function startedHeading(kind: string | null, active: number | null): { text: string; code: string | null } {
  if (active === null) {
    return { text: `${HOW}: not yet, as no version is active`, code: null }
  }

  if (kind === null) {
    return { text: `${HOW}: not known, as its active version cannot be read here`, code: null }
  }

  const by: Record<string, string> = {
    'trigger.schedule': 'by a schedule',
    'trigger.webhook': 'by a webhook',
    'trigger.record': "by a record's event",
    'trigger.event': 'by an event',
    'trigger.flow': "by the end of a flow's run",
    'trigger.mail': 'by a mail',
    'trigger.chat': 'by a chat',
    'trigger.manual': "by hand, from the application's code or the console",
  }

  return by[kind] === undefined ? { text: `${HOW}: at its trigger`, code: kind } : { text: `${HOW}: ${by[kind]}`, code: null }
}

/**
 * The sentence under the heading, for a schedule and a webhook; null for the others. Where the host's `queue` sentence says
 * the times or the address cannot run, or (for a webhook) `off` says no address answers, the clause that says they do is left
 * out: the sentence below says otherwise.
 */
export function leadWords(
  kind: string | null,
  active: number | null,
  queue: string | null = null,
  off: string | null = null,
  may: { run: boolean; trigger: boolean } = { run: false, trigger: false },
): string | null {
  if (active === null) {
    return null
  }

  if (kind === 'trigger.schedule') {
    const runs = queue === null ? ', so the times below run it, on the queue' : ''

    if (may.trigger) {
      const others = may.run ? '"Run now" and the application\'s own code can start it too.' : "The application's own code and the console can start it too."

      return `Version ${active} starts at a schedule trigger${runs}. A time is changed here at once, with no new version. ${others}`
    }

    return `Version ${active} starts at a schedule trigger${runs}. A time is changed at once, with no new version, by php artisan plexus:settings. The application's own code and the console can start it too.`
  }

  if (kind === 'trigger.webhook') {
    return queue === null && off === null
      ? `Version ${active} starts at a webhook trigger, so a service that holds one of the tokens below starts a run by sending JSON to this address. It is answered at once with the run's number; the run is played on the queue.`
      : `Version ${active} starts at a webhook trigger.`
  }

  return null
}

/**
 * What an entry's line says around its last run's status: when it ran and which run, and its next time, or why it has none.
 * Nothing of a next time when it has a fault, or when the host cannot run the times (`awake` false); the box says so.
 */
export function entryWords(entry: ScheduleEntry, awake = true): { last: { at: string; id: number } | null; none: string | null; next: string | null } {
  let next: string | null = null

  if (entry.fault === null) {
    if (!entry.on) {
      next = 'While it is off it has no next time.'
    } else if (entry.next !== null) {
      next = `Next: ${wallClock(entry.next)}.`
    } else if (awake) {
      next = NEVER_WORDS
    }
  }

  return entry.last === null
    ? { last: null, none: 'No run yet.', next }
    : { last: { at: wallClock(entry.last.at), id: entry.last.id }, none: null, next }
}

/**
 * What an entry's line says of a time of it that came and started no run, as the server reads it from the runs (`missed`, in
 * the entry's own zone): by the entry's wall clock, as "Next:" and "Last:" are. Null when the server says none, says nothing of
 * it, or gives no date.
 */
export function missedWords(entry: Pick<ScheduleEntry, 'missed'>): string | null {
  const at = entry.missed === undefined || entry.missed === null ? '' : wallClock(entry.missed)

  return at === '' ? null : `Its time of ${at} came and started no run: the host's scheduler may not be running php artisan plexus:schedule.`
}

/** When a token was made and by whom, and when it was last used, in UTC; never the token. */
export function tokenWords(token: ListedToken): string {
  const by = token.author === null ? '' : ` by ${token.author}`
  const used = token.last_used_at === null ? 'Never used.' : `Last used ${date(token.last_used_at)}.`

  return `Made on ${day(token.created_at)}${by}. ${used}`
}

/** What the canvas, a node's panel and the list of nodes say of how the flow is started, beside a trigger node. */
export interface CanvasLine {
  /** The words that lead, in the semibold weight; null when the line leads with `code` or with `rest`. */
  strong: string | null
  /** A time the server has no words for, as the expression itself, in the mono face. */
  code: string | null
  /** The rest of the line. Its parts stand apart by a newline: the drawing sets the first after the leading words and the others beside the link; elsewhere a newline reads as a space. */
  rest: string
  /** The sentences of what is wrong, after `rest`; the drawing says them by `word` and holds them whole in a title. */
  notes: string[]
  /** The short word the drawing's second line begins with when there is a warning of a kind that has one; null otherwise. */
  word: string | null
  warn: boolean
  /** What the panel and the list say after the leading words, where it is not `rest`; given by the line of a record, an event, a flow and a mail, never by the drawing. */
  said?: string
}

/** What the line of a trigger that listens says while it only watches. */
export const WATCHING_WORDS = 'Watching only: it starts nothing until it is turned on.'
const WATCHES_FIRST = 'Not what the flow listens to now: once a version with this trigger is active, it watches until it is turned on, unless it was turned on before.'
const STARTED_AT: Record<string, string> = { 'trigger.schedule': 'a schedule trigger', 'trigger.webhook': 'a webhook trigger', 'trigger.record': "a record's event", 'trigger.event': 'an event', 'trigger.flow': "the end of a flow's run", 'trigger.mail': 'a mail' }

export const NO_TOKEN_LINE = 'No token is made, so nothing starts this flow by itself.'
const NO_ADDRESS = 'No address answers on this host.'

/** Why the node's line says the flow does not start there: there is no active version, it cannot be read, or it starts elsewhere. */
function asleepWords(kind: string | null, active: number | null, type: string): string {
  if (active === null) {
    return 'Asleep: the flow has no active version.'
  }

  if (kind === null) {
    return 'Asleep: its active version cannot be read here.'
  }

  return `Asleep: the active version does not start at ${STARTED_AT[type]}.`
}

/** What the box says under its heading when it was read at `at` and reading it again failed. */
export function staleWords(at: Date): string {
  return `What this box says was read at ${clock(at)}. Reading it again failed, so it may be out of date.`
}

const runs = (entry: Pick<ScheduleEntry, 'on' | 'fault'>): boolean => entry.on && entry.fault === null

/** The longest delay a timer takes: 2^31 - 1 milliseconds; a longer one fires at once. */
const LONGEST_DELAY_MS = 2 ** 31 - 1
/** How long after a next time the box is read again, so the run has been recorded, and the least wait, so a time that has passed cannot loop. */
const GRACE_MS = 90_000
const LEAST_DELAY_MS = 60_000

/** The earliest next time, in milliseconds, among the entries that run; null when none runs or none has a next time (a next time that is no date counts as none). */
export function earliestNext(entries: Pick<ScheduleEntry, 'on' | 'fault' | 'next'>[]): number | null {
  const times = entries
    .filter(runs)
    .map((entry) => (entry.next === null ? Number.NaN : new Date(entry.next).getTime()))
    .filter((time) => !Number.isNaN(time))

  return times.length === 0 ? null : Math.min(...times)
}

/**
 * How many milliseconds from `now` until the box should be read again: 90 seconds after the earliest next time among the
 * entries that run, never less than 60 seconds and never more than a timer can wait. Null when no entry runs or none has a
 * next time (a next time that is no date counts as none).
 */
export function rereadDelay(entries: Pick<ScheduleEntry, 'on' | 'fault' | 'next'>[], now: Date | number = new Date()): number | null {
  const earliest = earliestNext(entries)

  if (earliest === null) {
    return null
  }

  const wait = earliest + GRACE_MS - new Date(now).getTime()

  return Math.min(LONGEST_DELAY_MS, Math.max(LEAST_DELAY_MS, wait))
}

function others(rest: ScheduleEntry[]): string | null {
  if (rest.length === 0) {
    return null
  }

  const off = rest.filter((entry) => !runs(entry)).length

  if (rest.length === 1) {
    return `and 1 more time, ${off === 1 ? 'off' : 'on'}.`
  }

  return `and ${rest.length} more times, ${off === 0 ? 'all on' : off === rest.length ? 'all off' : `${off} of them off`}.`
}

/** Whether the flow listens with the trigger these settings make; by its source and events alone where the read gives no settings. */
function listensWith(listener: FlowListener, type: string, config: Record<string, unknown>): boolean {
  if (listener.config !== undefined) {
    return sameConfig(listener.config, config)
  }

  const { source, events } = listensTo(type, config) ?? { source: null, events: [] }

  return listener.source === source && listener.events.length === events.length && listener.events.every((name) => events.includes(name))
}

/**
 * The line beside a trigger that listens: the node's own source and events or endings, and the mode of the
 * flow's listener where the node is the trigger it listens with. Where it is another one the node only watches first, as
 * another version that names the same does while the fields of the active one differ.
 */
function listenerLine(trigger: FlowTrigger, type: string, active: number | null, config: Record<string, unknown>, drawnIsActive: boolean, onAtOnce: string | null, offAtOnce: string | null): CanvasLine {
  const { source, events } = listensTo(type, config) ?? { source: null, events: [] }
  const own = events.length === 0 ? '' : `: ${events.join(', ')}`
  const line: CanvasLine = { strong: source ?? NOT_SET, code: null, rest: own, notes: [], word: null, warn: false, said: `${own}.` }

  if (onAtOnce !== null) {
    line.notes.push(onAtOnce)
    line.word = 'On at once.'
    line.warn = true

    return line
  }

  if (trigger.kind !== type) {
    line.notes.push(asleepWords(trigger.kind, active, type))
    line.word = 'Asleep.'
    line.warn = true

    return line
  }

  const listener = trigger.listener ?? null

  if (listener !== null && (!listensWith(listener, type, config) || (listener.fixed && !drawnIsActive))) {
    line.notes.push(offAtOnce ?? WATCHES_FIRST)
    line.word = offAtOnce === null ? 'Watches first.' : 'Off at once.'

    return line
  }

  if (listener?.mode === 'trial') {
    // While the fields differ the version cannot be turned on: the note says why it watches instead.
    line.notes.push(listener.fixed && listener.note !== null ? listener.note.words : WATCHING_WORDS)
    line.word = 'Watching only.'
    line.warn = true
  } else if (listener !== null) {
    line.rest = `${own}, ${listener.mode}`
    line.said = `${own}. ${listener.mode === 'on' ? 'On.' : 'Off.'}`
  }

  // A trigger that watches records there all the same, so it keeps its word.
  if (trigger.queue !== null) {
    line.notes.push(trigger.queue)
    line.word ??= 'Not run here.'
    line.warn = true
  }

  return line
}

/**
 * The line beside a schedule or webhook trigger node or one that listens; null for any other. `active` is the number of
 * the flow's active version, null with none. The last four are for a trigger that listens: the node's `config`,
 * whether the version drawn is active, and the sentences of one whose activation turns it on and of one that leaves it off.
 */
export function canvasLine(
  trigger: FlowTrigger,
  type: string,
  active: number | null,
  config: Record<string, unknown> = {},
  drawnIsActive = true,
  onAtOnce: string | null = null,
  offAtOnce: string | null = null,
): CanvasLine | null {
  if (listensTo(type, config) !== null) {
    return listenerLine(trigger, type, active, config, drawnIsActive, onAtOnce, offAtOnce)
  }

  if (type !== 'trigger.schedule' && type !== 'trigger.webhook') {
    return null
  }

  let line: CanvasLine

  if (type === 'trigger.schedule') {
    const first = trigger.schedules.find(runs) ?? trigger.schedules[0]

    if (first === undefined) {
      line = { strong: null, code: null, rest: NO_TIME, notes: [], word: null, warn: true }
    } else {
      const counted = others(trigger.schedules.filter((entry) => entry !== first))

      line = {
        strong: first.words,
        code: first.words === null ? first.cron : null,
        rest: `, ${first.timezone}, ${first.fault !== null ? 'cannot be read' : first.on ? 'on' : 'off'}${counted === null ? '' : `\n${counted}`}`,
        notes: [],
        word: null,
        warn: false,
      }
    }
  } else {
    const tokens = trigger.hooks.tokens
    const used = tokens.map((token) => token.last_used_at).filter((at): at is string => at !== null && !Number.isNaN(new Date(at).getTime()))
    const latest = used.sort((a, b) => new Date(b).getTime() - new Date(a).getTime())[0]

    line =
      tokens.length === 0
        ? { strong: null, code: null, rest: NO_TOKEN_LINE, notes: [], word: null, warn: true }
        : {
            strong: tokens.length === 1 ? '1 token' : `${tokens.length} tokens`,
            code: null,
            rest: latest === undefined ? ', never used yet' : `, last used ${date(latest)}`,
            notes: [],
            word: null,
            warn: false,
          }

    if (trigger.hooks.address === null) {
      line.notes.push(NO_ADDRESS)
      line.word = 'No address.'
      line.warn = true
    }
  }

  // What the word stands for comes first among the notes, so the drawing can say the others after it.
  if (trigger.kind === type && trigger.queue !== null) {
    line.notes.unshift(trigger.queue)
    line.word = 'Not run here.'
    line.warn = true
  }

  if (trigger.kind !== type) {
    line.notes.unshift(asleepWords(trigger.kind, active, type))
    line.word = 'Asleep.'
    line.warn = true
  }

  return line
}
