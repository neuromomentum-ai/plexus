import { wallClock } from '../format'
import { NEVER_WORDS } from '../trigger'

/**
 * A time as the pickers say it, and the five-field expression the server keeps. Pure functions. The pickers write a day, days of
 * the week or a day of the month at one clock; any other expression is typed, and is kept as typed.
 */
export type Repeats = 'day' | 'week' | 'month' | 'cron'

export interface Picked {
  repeats: Repeats
  /** HH:MM */
  at: string
  /** 1 Monday … 7 Sunday */
  days: number[]
  dayOfMonth: number
  /** The typed expression: held only when `repeats` is `cron`. */
  cron: string
}

const DEFAULT = { at: '08:00', days: [1], dayOfMonth: 1, cron: '' }

const two = (n: number): string => String(n).padStart(2, '0')

/** One number of the digits alone, in range; null otherwise (a leading zero is allowed). */
function numberIn(text: string, low: number, high: number): number | null {
  if (!/^\d{1,2}$/.test(text)) {
    return null
  }

  const n = Number(text)

  return n >= low && n <= high ? n : null
}

/** The days of the week a field names (comma-joined numbers 0 to 7 and their ranges), as 1 Monday … 7 Sunday ascending; null when it names none the pickers say. */
function daysOf(field: string): number[] | null {
  const days = new Set<number>()

  for (const part of field.split(',')) {
    const range = /^(\d{1,2})(?:-(\d{1,2}))?$/.exec(part)

    if (range === null) {
      return null
    }

    const from = numberIn(range[1]!, 0, 7)
    const to = range[2] === undefined ? from : numberIn(range[2], 0, 7)

    if (from === null || to === null || from > to) {
      return null
    }

    for (let day = from; day <= to; day += 1) {
      days.add(day === 0 ? 7 : day)
    }
  }

  return [...days].sort((a, b) => a - b)
}

/** The pickers an expression is, when they write it; else the expression itself, typed, with the other pickers at their defaults. */
export function pickedOf(cron: string): Picked {
  const typed: Picked = { repeats: 'cron', ...DEFAULT, days: [...DEFAULT.days], cron }
  const fields = cron.split(' ')

  if (fields.length !== 5) {
    return typed
  }

  const [minuteField, hourField, dayField, monthField, weekField] = fields as [string, string, string, string, string]
  const minute = numberIn(minuteField, 0, 59)
  const hour = numberIn(hourField, 0, 23)

  if (minute === null || hour === null || monthField !== '*') {
    return typed
  }

  const at = `${two(hour)}:${two(minute)}`
  const base = { at, days: [...DEFAULT.days], dayOfMonth: DEFAULT.dayOfMonth, cron: '' }

  if (dayField === '*' && weekField === '*') {
    return { repeats: 'day', ...base }
  }

  if (weekField === '*') {
    const dayOfMonth = numberIn(dayField, 1, 31)

    return dayOfMonth === null ? typed : { repeats: 'month', ...base, dayOfMonth }
  }

  if (dayField === '*') {
    const days = daysOf(weekField)

    if (days === null) {
      return typed
    }

    return days.length === 7 ? { repeats: 'day', ...base } : { repeats: 'week', ...base, days }
  }

  return typed
}

/** The expression the pickers write; null for a week with no day, or a clock that is no HH:MM. Minutes and hours are written without a leading zero. */
export function cronOf(picked: Picked): string | null {
  if (picked.repeats === 'cron') {
    return picked.cron.trim()
  }

  const clock = /^(\d{2}):(\d{2})$/.exec(picked.at)

  if (clock === null || Number(clock[1]) > 23 || Number(clock[2]) > 59) {
    return null
  }

  const start = `${Number(clock[2])} ${Number(clock[1])}`

  if (picked.repeats === 'day') {
    return `${start} * * *`
  }

  if (picked.repeats === 'month') {
    return Number.isInteger(picked.dayOfMonth) && picked.dayOfMonth >= 1 && picked.dayOfMonth <= 31 ? `${start} ${picked.dayOfMonth} * *` : null
  }

  const days = [...new Set(picked.days)].filter((day) => day >= 1 && day <= 7)

  if (days.length === 0) {
    return null
  }

  if (days.length === 7) {
    return `${start} * * *`
  }

  return `${start} * * ${days.map((day) => day % 7).sort((a, b) => a - b).join(',')}`
}

const sameDays = (a: number[], b: number[]): boolean => a.length === b.length && [...a].sort().join() === [...b].sort().join()

/**
 * The expression to save: the stored one itself when the pickers stand as it gave them, so that a time opened and saved
 * untouched keeps its text (`1-5` stays `1-5`); else what the pickers write.
 */
export function cronFor(picked: Picked, stored: string | null): string | null {
  if (stored !== null) {
    const as = pickedOf(stored)

    if (as.repeats === picked.repeats && as.at === picked.at && as.dayOfMonth === picked.dayOfMonth && as.cron === picked.cron && sameDays(as.days, picked.days)) {
      return stored
    }
  }

  return cronOf(picked)
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

/** The parts of an ISO time's own digits, never through a zone. */
function partsOf(iso: string): { year: number; month: number; day: number; clock: string; offset: string } | null {
  const found = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/.exec(iso)

  return found === null || wallClock(iso) === ''
    ? null
    : { year: Number(found[1]), month: Number(found[2]), day: Number(found[3]), clock: `${found[4]}:${found[5]}`, offset: found[6]! }
}

/** The next times of a typed time, in words: the three of one clock and year share it, else each is said whole. */
export function nextWords(next: string[]): string {
  if (next.length === 0) {
    return NEVER_WORDS
  }

  if (next.length === 1) {
    return `Its next time: ${wallClock(next[0]!)}.`
  }

  const parts = next.map(partsOf)
  const read = parts.filter((part): part is NonNullable<typeof part> => part !== null)
  const count = next.length === 2 ? 'two' : next.length === 3 ? 'three' : String(next.length)
  const join = (items: string[], separator: string): string => `${items.slice(0, -1).join(separator)} and ${items[items.length - 1]}`

  if (read.length === next.length && read.every((part) => part.clock === read[0]!.clock && part.year === read[0]!.year && part.offset === read[0]!.offset)) {
    const days = read.map((part) => `${WEEKDAYS[new Date(Date.UTC(part.year, part.month - 1, part.day)).getUTCDay()]} ${part.day} ${MONTHS[part.month - 1]}`)

    return `Its next ${count}: ${join(days, ', ')} ${read[0]!.year}, each at ${read[0]!.clock}.`
  }

  return `Its next ${count}: ${join(next.map(wallClock), '; ')}.`
}
