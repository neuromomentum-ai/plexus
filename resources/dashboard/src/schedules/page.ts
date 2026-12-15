import { wallClock } from '../format'
import { failureWords } from '../runs/failures'
import { RUN_STATUS } from '../runs/names'
import { NEVER_WORDS } from '../trigger'
import type { ScheduleEntry, ScheduleLast, SchedulesFlow, SchedulesRead } from '../types'

/** After this long without a tick the scheduler is called late. */
export const LATE_MS = 180_000

/** The page reads again this often while it is open and no form is. */
export const REREAD_MS = 60_000

const SCHEDULE_TRIGGER = 'trigger.schedule'

export type Sign =
  | { kind: 'unknown' }
  | { kind: 'never' }
  | { kind: 'late'; ago: string; at: string }
  | { kind: 'queue'; sentence: string; ago: string }
  | { kind: 'ran'; ago: string }

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

const plural = (count: number, word: string): string => `${count} ${word}${count === 1 ? '' : 's'}`

/** A span in whole units rounded down: `40 seconds`, `1 minute`, `3 hours`, `2 days`. A span below zero is none. */
export function agoWords(ms: number): string {
  const seconds = Math.floor(Math.max(0, ms) / 1000)

  if (seconds < 60) {
    return plural(seconds, 'second')
  }

  if (seconds < 3600) {
    return plural(Math.floor(seconds / 60), 'minute')
  }

  if (seconds < 86_400) {
    return plural(Math.floor(seconds / 3600), 'hour')
  }

  return plural(Math.floor(seconds / 86_400), 'day')
}

/** An instant as `12 Dec 2026 at 17:48 UTC`. */
function utcWords(instant: number): string {
  const when = new Date(instant)
  const clock = `${String(when.getUTCHours()).padStart(2, '0')}:${String(when.getUTCMinutes()).padStart(2, '0')}`

  return `${when.getUTCDate()} ${MONTHS[when.getUTCMonth()]} ${when.getUTCFullYear()} at ${clock} UTC`
}

/**
 * The scheduler's sign. Its age is the server's clock at the read less the tick, plus what passed in the browser since
 * the read; the browser's own clock is never read. A tick after the read has no age (`agoWords` says 0 seconds).
 */
export function signOf(read: Pick<SchedulesRead, 'scheduler' | 'queue'>, elapsedMs: number): Sign {
  const { known, ran_at: ranAt, now } = read.scheduler

  if (!known) {
    return { kind: 'unknown' }
  }

  if (ranAt === null) {
    return { kind: 'never' }
  }

  const ran = Date.parse(ranAt)
  const age = Date.parse(now) - ran + elapsedMs

  if (age > LATE_MS) {
    return { kind: 'late', ago: agoWords(age), at: utcWords(ran) }
  }

  return read.queue === null ? { kind: 'ran', ago: agoWords(age) } : { kind: 'queue', sentence: read.queue, ago: agoWords(age) }
}

export type Row = { flow: SchedulesFlow; entry: ScheduleEntry; state: 'on' | 'off' | 'asleep'; group: 0 | 1 | 2 | 3 }

const collator = new Intl.Collator('en')

/** The instant of a next time, or null when there is none or it cannot be read. */
function instantOf(next: string | null): number | null {
  const instant = next === null ? Number.NaN : Date.parse(next)

  return Number.isNaN(instant) ? null : instant
}

/**
 * One row for each time of each flow, in the page's order: what needs a person (a fault, a missed time), then what will
 * run by its next time, then off, then asleep; within a group by flow and time name. `plays` is whether the queue lets
 * the times run: when it is false the server gives no next time and the order is by name.
 */
export function rowsOf(flows: SchedulesFlow[], plays: boolean): Row[] {
  const rows: Row[] = flows.flatMap((flow) =>
    flow.schedules.map((entry): Row => {
      const state = flow.asleep !== null ? 'asleep' : entry.on ? 'on' : 'off'
      const needsPerson = entry.fault !== null || (entry.missed ?? null) !== null
      const group = needsPerson ? 0 : state === 'on' ? 1 : state === 'off' ? 2 : 3

      return { flow, entry, state, group }
    }),
  )

  return rows.sort((a, b) => {
    if (a.group !== b.group) {
      return a.group - b.group
    }

    if (a.group === 1 && plays) {
      const one = instantOf(a.entry.next)
      const other = instantOf(b.entry.next)

      if (one !== other) {
        return one === null ? 1 : other === null ? -1 : one - other
      }
    }

    return collator.compare(a.flow.name, b.flow.name) || collator.compare(a.entry.name, b.entry.name)
  })
}

/**
 * What a row says of its next time: the time by the clock of its own zone, or why there is none. `None` alone where the
 * fault beside it says why, or the scheduler's sign does: `said`, of a queue that plays no time.
 */
export function rowNextWords({ entry, state }: Row, plays: boolean, said: boolean): { words: string; tone: 'plain' | 'muted' | 'warn' } {
  if (state !== 'on') {
    return { words: `None while it is ${state}`, tone: 'muted' }
  }

  if (entry.fault !== null) {
    return { words: 'None', tone: 'muted' }
  }

  if (entry.next !== null) {
    return { words: wallClock(entry.next), tone: 'plain' }
  }

  if (plays) {
    return { words: NEVER_WORDS, tone: 'warn' }
  }

  return said ? { words: 'None', tone: 'muted' } : { words: 'None while the times cannot run', tone: 'muted' }
}

/** What a row says of a time that came and started no run; no cause, as the sign above may say the scheduler runs. */
export function rowMissedWords({ missed }: Pick<ScheduleEntry, 'missed'>): string | null {
  const at = wallClock(missed ?? null)

  return at === '' ? null : `A time came and started no run: ${at}.`
}

/**
 * When a last run was asked for, without the year: `12 Dec, 07:00`. By the clock its read gives: on the Schedules page
 * the time's own zone, on the Triggers page UTC.
 */
export const lastAt = (at: string | null): string => wallClock(at).replace(/ \d{4},/, ',')

/** Why a last run failed or was refused; nothing of any other, nor of one that reads expired, whose status says it. */
export function lastReason({ status, failure, expired }: ScheduleLast): string {
  return !expired && (status === RUN_STATUS.failed || status === RUN_STATUS.refused) ? failureWords(failure) : ''
}

/** `5 times in 4 flows: 3 on, 1 off, 1 asleep.`; a part with no count is left out. */
export function countsWords(rows: Row[]): string {
  if (rows.length === 0) {
    return ''
  }

  const parts = (['on', 'off', 'asleep'] as const)
    .map((state) => [state, rows.filter((row) => row.state === state).length] as const)
    .filter(([, count]) => count > 0)
    .map(([state, count]) => `${count} ${state}`)

  return `${plural(rows.length, 'time')} in ${plural(new Set(rows.map((row) => row.flow.slug)).size, 'flow')}: ${parts.join(', ')}.`
}

/** The line under the counts: the order of the list, and to one who `may` set times what a change made here does. */
export function noteWords(may: boolean): string {
  const order = 'Times that need you stand first, then the soonest.'

  return may ? `${order} A change made here works at once, with no new version.` : order
}

/** What each flow is called, by its slug: its name, and its slug too when another of these flows has the same name. */
export function labelsOf(flows: Pick<SchedulesFlow, 'slug' | 'name'>[]): Map<string, string> {
  const names = [...new Map(flows.map((flow) => [flow.slug, flow.name])).entries()]

  return new Map(names.map(([slug, name]) => [slug, names.filter(([, other]) => other === name).length > 1 ? `${name} (${slug})` : name]))
}

/** Whether the server could read a flow's times. If not, it gives none and an empty stamp, which no save takes. */
export const wasRead = (flow: SchedulesFlow): boolean => flow.stamp !== ''

/** The flows a time can be added to: the active version starts at a schedule trigger, and the times were read. */
export const offered = (flows: SchedulesFlow[]): SchedulesFlow[] => flows.filter((flow) => flow.kind === SCHEDULE_TRIGGER && wasRead(flow))

/** The flows whose times could not be read. */
export const unread = (flows: SchedulesFlow[]): SchedulesFlow[] => flows.filter((flow) => !wasRead(flow))

const NAMED = 5

/**
 * The note of the form's flow field, which says which flows are left out of it. One that starts at a schedule trigger
 * is never named, nor one whose times could not be read: the page names that one itself.
 */
export function notOfferedWords(flows: SchedulesFlow[]): string {
  const first = 'The flows whose active version starts at a schedule trigger.'
  const labels = labelsOf(flows)
  const left = flows.filter((flow) => flow.kind !== SCHEDULE_TRIGGER && wasRead(flow)).map((flow) => labels.get(flow.slug))

  if (left.length === 0) {
    return first
  }

  const named = left.slice(0, NAMED)
  const more = left.length - named.length
  const tail = more > 0 ? `${named.join(', ')} and ${more} more` : named.length === 1 ? named[0] : `${named.slice(0, -1).join(', ')} and ${named[named.length - 1]}`

  return `${first} ${left.length === 1 ? 'One flow is' : `${left.length} flows are`} not listed: ${tail}.`
}
