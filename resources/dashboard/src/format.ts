/** How the dashboard words what it reads: one place, so a number reads the same on every page. */

import { capital, sentence } from './plain'
import { RUN_STATUS, unended } from './runs/names'

export function money(usd: string | number | null): string {
  if (usd === null) {
    return 'no price'
  }

  const value = Number(usd)

  if (value === 0) {
    return '0 USD'
  }

  return `${value < 0.01 ? value.toFixed(5) : value.toFixed(2)} USD`
}

/** What an evaluation cost, with "(not whole)" where a call of it had no price. */
export function evaluationCost(usd: string | null, partial: boolean): string {
  return `${money(usd)}${partial ? ' (not whole)' : ''}`
}

/** Rounded down throughout: 59999 ms is never shown as 60.00 s. */
export function duration(ms: number | null): string {
  if (ms === null) {
    return ''
  }

  if (ms < 1000) {
    return `${Math.floor(ms)} ms`
  }

  if (ms < 60_000) {
    return `${(Math.floor(ms / 10) / 100).toFixed(2)} s`
  }

  const minutes = Math.floor(ms / 60_000)

  if (minutes < 60) {
    return `${minutes} min`
  }

  const rest = minutes % 60

  return rest === 0 ? `${Math.floor(minutes / 60)} h` : `${Math.floor(minutes / 60)} h ${rest} min`
}

/** How long something at work has run, in whole seconds: "12 s", "1 min 5 s", "1 h 2 min". A count, not a measure. */
export function elapsed(ms: number): string {
  const seconds = Math.floor(Math.max(0, ms) / 1000)

  if (seconds < 60) {
    return `${seconds} s`
  }

  const minutes = Math.floor(seconds / 60)

  if (minutes < 60) {
    return seconds % 60 === 0 ? `${minutes} min` : `${minutes} min ${seconds % 60} s`
  }

  return minutes % 60 === 0 ? `${Math.floor(minutes / 60)} h` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`
}

const two = (n: number) => String(n).padStart(2, '0')

export const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

const dayWords = (date: number, month: number, year: number): string => `${date} ${MONTHS[month]} ${year}`

const shortWords = (date: number, month: number, time: string, comma = true): string => `${date} ${MONTHS[month]}${comma ? ',' : ''} ${time}`

/** An instant in UTC whatever the browser's zone, so two readers see the same words; with `seconds`, down to the second. */
export function date(iso: string | null, seconds = false): string {
  if (iso === null) {
    return ''
  }

  const at = new Date(iso)

  if (Number.isNaN(at.getTime())) {
    return ''
  }

  return `${at.getUTCDate()} ${MONTHS[at.getUTCMonth()]} ${at.getUTCFullYear()}, ${two(at.getUTCHours())}:${two(at.getUTCMinutes())}${seconds ? `:${two(at.getUTCSeconds())}` : ''} UTC`
}

/** An instant in UTC, short, as a box and a list's line say it: "13 Dec, 14:20"; with `comma` false, after a name and its comma, "11 Dec 09:12". Empty for no instant. */
export function shortDate(iso: string | null, comma = true): string {
  const at = iso === null ? new Date(Number.NaN) : new Date(iso)

  if (Number.isNaN(at.getTime())) {
    return ''
  }

  return shortWords(at.getUTCDate(), at.getUTCMonth(), `${two(at.getUTCHours())}:${two(at.getUTCMinutes())}`, comma)
}

/** When a kept draft was written, by the browser's day and clock at `at`: `today, 14:32`, `yesterday, 16:05`, else `6 Dec, 09:12`. Empty for no instant. */
export function when(written: string, at: Date): string {
  const then = new Date(written)

  if (Number.isNaN(then.getTime())) {
    return ''
  }

  // The two calendar days are counted as days of UTC, which are all of one length.
  const daysAgo = (Date.UTC(at.getFullYear(), at.getMonth(), at.getDate()) - Date.UTC(then.getFullYear(), then.getMonth(), then.getDate())) / 86_400_000

  if (daysAgo === 0 || daysAgo === 1) {
    return `${daysAgo === 0 ? 'today' : 'yesterday'}, ${clock(then)}`
  }

  return shortWords(then.getDate(), then.getMonth(), clock(then))
}

/** The day of an instant on the browser's own calendar, as `day` writes it. */
export const localDay = (at: Date): string => dayWords(at.getDate(), at.getMonth(), at.getFullYear())

/** How long until `iso` from `now` (milliseconds), in the largest whole unit, rounded down; null once it has passed, and for no instant. */
export function timeLeft(iso: string | null, now: number): string | null {
  const left = iso === null ? Number.NaN : Date.parse(iso) - now

  if (Number.isNaN(left) || left <= 0) {
    return null
  }

  const unit = (size: number, name: string) => plural(Math.floor(left / size), name)

  if (left >= 86_400_000) {
    return unit(86_400_000, 'day')
  }

  if (left >= 3_600_000) {
    return unit(3_600_000, 'hour')
  }

  return left >= 60_000 ? unit(60_000, 'minute') : 'less than a minute'
}

/** The day of an instant in UTC, as `date` writes it without the time: where the day is all a sentence needs. */
export function day(iso: string | null): string {
  if (iso === null) {
    return ''
  }

  const at = new Date(iso)

  return Number.isNaN(at.getTime()) ? '' : dayWords(at.getUTCDate(), at.getUTCMonth(), at.getUTCFullYear())
}

/** Rounded down, so 0.899 is never shown as passing a 90% threshold. The small term absorbs 0.29 * 100 = 28.999…. */
export function rate(r: number): string {
  return `${Math.floor(r * 100 + 1e-9)}%`
}

/** A size in whole KiB, rounded up, so a text is never said to be nothing; none at all is 0 KiB. */
export function size(bytes: number): string {
  return `${figure(Math.ceil(bytes / 1024))} KiB`
}

/** A group's threshold, as the rate it needs: rounded, since it is a setting and not a measure. */
export function needs(threshold: number): string {
  return `${Math.round(threshold * 100)}%`
}

/** A number with a comma between thousands. */
export const figure = (n: number): string => n.toLocaleString('en-US')

/** The number as it is and its noun: `1 run`, `2 runs`; `many` where an s does not make it. */
export const plural = (n: number, one: string, many = `${one}s`): string => `${n} ${n === 1 ? one : many}`

/** As `plural`, the number with a comma between thousands. */
export function count(n: number, one: string, many = `${one}s`): string {
  return `${figure(n)} ${n === 1 ? one : many}`
}

/** Whole cents as an amount with two decimals: 1234 is `12.34`. */
export const centsText = (cents: number): string => `${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, '0')}`

/** The flow card's sign: how many runs a schedule, a webhook, a record, an event, a flow's end, a call from a flow or a mail asked for did not end well since the window's first day. */
export function unattendedWords(n: number, since: string): string {
  return `Since ${day(since)}, ${count(n, 'run')} asked for by a schedule, a webhook, a record, an event, a flow's end, a call from a flow or a mail did not end well.`
}

/** US dollars in whole millionths, as `Chain::millionths()` of the server counts a stored cost: the nearest one. */
export const millionths = (usd: string | number): number => Math.round(Number(usd) * 1_000_000)

/** A chain's budget or sum as the server's refusal writes it: two to six decimals, no trailing zero after the second. */
export const chainSum = (usd: string | number): string => Number(usd).toFixed(6).replace(/(\.\d\d\d*?)0+$/, '$1')

/** What a chain has spent, with five decimals: rounded down, so that it never reads as a budget it has not reached. */
export const spentSum = (usd: string | number): string => Number(usd).toFixed(6).slice(0, -1)

/**
 * What stands before and after a sum: with a model call that had no price, it is the least spent, and why. `first` is
 * `least` where it begins the sentence.
 */
export const leastSpent = (partial = false): { least: string; first: string; why: string } =>
  partial ? { least: 'at least ', first: 'At least ', why: ': some calls have no price' } : { least: '', first: '', why: '' }

/** The number of a price, for a column headed USD: the unit is said once, in the heading. */
export function usd(price: string | number | null): string {
  return money(price).replace(/ USD$/, '')
}

/** The word with its first letter as a capital; `Unknown` of an empty word or null. */
export const capitalOrUnknown = (word: string | null): string => (word === null || word === '' ? 'Unknown' : capital(word))

/**
 * A run's status in words: its stored word with a capital (`queued` reads Queued), so that one the dashboard does not
 * know is shown as it is, never hidden. A run that reads expired (the answer says so; the browser decides nothing of
 * time) is Expired, whatever its row says.
 */
export function statusWord(status: string, expired = false): string {
  if (expired) {
    return 'Expired'
  }

  return capitalOrUnknown(status)
}

/** What a run that has not ended says of itself: that it runs or that it waits on the queue; null of any other. */
export function unendedWords(status: string): string | null {
  if (status === RUN_STATUS.running) {
    return 'This run has not finished.'
  }

  return status === RUN_STATUS.queued ? 'This run waits on the queue.' : null
}

/** What a run's page says of a refusal that was given no words, the same for every reason; the reason itself is said in the page's heading, by the failure map. */
export function refusalWords(): string {
  return 'No words were given for this refusal.'
}

/** A version's state in words; one the dashboard does not know is shown as it is stored, never hidden. */
export function stateWord(state: string): string {
  return capitalOrUnknown(state)
}

/**
 * A flow's budget as the engine stores it: a day's and a month's limit in the budget's currency. The parts that are
 * set are said with their amounts; a budget of a shape this cannot read is said to be set, and no more.
 */
export function budgetWords(budget: unknown): string {
  if (budget === null || budget === undefined) {
    return 'No budget is set.'
  }

  if (typeof budget !== 'object' || Array.isArray(budget)) {
    return 'A budget is set.'
  }

  const { day, month, currency } = budget as Record<string, unknown>
  const amount = (value: unknown) =>
    typeof value === 'number' && Number.isFinite(value) && value > 0
      ? `${value.toLocaleString('en-US', Number.isInteger(value) ? {} : { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currency}`
      : null
  const parts = [
    amount(day) === null ? null : `${amount(day)} a day`,
    amount(month) === null ? null : `${amount(month)} a month`,
  ].filter((part) => part !== null)

  if (sentence(currency) === null || parts.length === 0) {
    return 'A budget is set.'
  }

  return `Budget: ${parts.join(', ')}.`
}

/** What a page of runs without rows says: no run matches only when none does, else the page is past the last one. */
export function runsSentence(total: number, rows: number, page: number, pages: number): string | null {
  if (total === 0) {
    return 'No runs match.'
  }

  return rows > 0 ? null : `There is no page ${page}: these runs fill ${plural(pages, 'page')}.`
}

/**
 * A run's cost by what is known: none for an expired run, which was never played; nothing while it runs or waits; none when it called no model; no price when a model call had
 * none; else the money. `hidden` is said to a screen reader only, beside what is shown. `none` is the word for none, where no heading says it is of a cost.
 */
export function runCost(run: { status: string; cost_usd: string | null; called_model: boolean; expired?: boolean }, none = 'none'): { shown: string; hidden: string | null } {
  if (run.expired === true) {
    return { shown: none, hidden: 'no model was called' }
  }

  if (unended(run.status)) {
    return { shown: '', hidden: 'not known yet' }
  }

  if (run.cost_usd === null && !run.called_model) {
    return { shown: none, hidden: 'no model was called' }
  }

  return { shown: money(run.cost_usd), hidden: null }
}

/**
 * The wall clock an ISO 8601 string with an offset holds, read from its digits and not through `Date`: no zone of the
 * browser's, and not UTC, so an entry's time reads as its own zone says it. Empty for anything else.
 */
export function wallClock(iso: string | null): string {
  const found = iso === null ? null : /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/.exec(iso)

  if (found === null) {
    return ''
  }

  const [year, month, dayOfMonth, hour, minute] = found.slice(1).map(Number) as [number, number, number, number, number]

  if (month < 1 || month > 12 || dayOfMonth < 1 || dayOfMonth > new Date(Date.UTC(year, month, 0)).getUTCDate() || hour > 23 || minute > 59) {
    return ''
  }

  return `${dayOfMonth} ${MONTHS[month - 1]} ${year}, ${two(hour)}:${two(minute)}`
}

/** The time of day of an instant on the browser's own clock, as two digits and two: where the page says when it read something. */
export function clock(at: Date): string {
  return `${two(at.getHours())}:${two(at.getMinutes())}`
}

/** What a page says, above what it shows, when it was read at `at` and reading it again failed. */
export function stalePageWords(at: Date): string {
  return `What this page shows was read at ${clock(at)}. Reading it again failed, so it may be out of date.`
}

/** The first eight characters of a version's hash, beside its number; nothing when it has none. */
export function shortHash(hash: string | null): string {
  return hash === null ? '' : hash.slice(0, 8)
}

/** The keys down to a value as one name; a key that holds a dot stays one segment. */
export const pathWords = (path: readonly string[]): string => path.join(' › ')

/** "a", "a and b", "a, b and c"; empty for none. */
export const andList = (parts: readonly string[]): string => (parts.length < 2 ? (parts[0] ?? '') : `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`)

/** The sentences that are not empty, one after another with a space between. */
export const spoken = (parts: readonly string[]): string => parts.filter((part) => part !== '').join(' ')
