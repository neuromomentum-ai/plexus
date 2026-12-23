import type { FlowTrigger } from '../types'
import { put, type FormState } from '../runInputForm'
import { isObject, sentences } from '../plain'
import type { Picked } from './cron'
import { isSessionEnded, messageOf, problemsIn, SESSION_ENDED } from '../api'

/**
 * What the dashboard says while one who may set a flow's times writes them: the words of the form of a time, the list the
 * page saves whole, and what each answer of `PUT flows/{slug}/schedules` and `POST schedules/check` gives the form. The
 * server holds every rule of a time; the form says its sentences under the field they are of.
 */
export const TIME = {
  add: 'Add a time',
  edit: 'Edit',
  flow: 'Flow',
  notOffered: 'Choose another flow.',
  heading: (slug: string): string => `A time of ${slug}`,
  name: 'Name',
  nameHelp: 'Letters, digits, - and _. Its last run is shown by this name.',
  repeats: 'Repeats',
  every: { day: 'Every day', week: 'Every week', month: 'Every month', cron: 'As a cron expression' },
  at: 'At',
  on: 'On',
  days: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
  dayOfMonth: 'On day',
  dayOfMonthHelp: 'A month without this day is skipped.',
  cron: 'Cron expression',
  cronHelp: 'Five fields: minute, hour, day of the month, month, day of the week.',
  zone: 'By the clock of',
  keptAs: 'Kept as',
  reading: 'Reading its next times…',
  unread: 'Its next times could not be read.',
  noDay: 'Choose at least one day.',
  switch: 'This time is on',
  save: 'Save the time',
  saving: 'Saving…',
  cancel: 'Cancel',
  notAllowed: "You may not set this flow's times.",
  stale:
    'The times of this flow have been changed since the page read them. They have been read again: save again to put this time among them as they are now.',
  leaveQuestion: 'Leave without saving? Your edits to this time are not stored.',
  saved: (name: string): string => `${name} is saved.`,
  unknownZone: (zone: string): string => `${zone} (not known on this host)`,
  fieldsOf: (version: number): string => `The fields are those version ${version} names, the newest version of the flow.`,
  runsNow: (version: number): string => `Version ${version}, the active one, runs this time now.`,
} as const

/** A time as it is saved: the five keys the server keeps, in order. */
export type Entry = { name: string; cron: string; timezone: string; input: Record<string, unknown> | null; on: boolean }

/** Raised when `KeptTime` changes, so a draft of the shape before is shown and not opened. */
export const TIME_SHAPE = 1

/** The form of a time as the browser keeps it. The keys stand in one order, however it was made: forms are compared as JSON. */
export interface KeptTime {
  slug: string
  /** The name the time had; null for a new one. */
  had: string | null
  name: string
  picked: Picked
  zone: string
  /** The text of the box, where the flow names no field. */
  typed: string
  state: FormState
  /** The paths of the input's fields the person changed. */
  touched: string[]
  /** The input the time had. */
  stored: Record<string, unknown>
  /** The input a save would send, which is read again where the newest version names other fields. */
  written: Record<string, unknown>
  on: boolean
}

export function entriesOf(read: Pick<FlowTrigger, 'schedules'>): Entry[] {
  return read.schedules.map((entry) => ({ name: entry.name, cron: entry.cron, timezone: entry.timezone, input: entry.input, on: entry.on }))
}

/** The list with an entry put in: the one whose name (lowered) is `original` (lowered) is replaced where it stands; none, or no original, appends. */
export function withEntry(list: Entry[], original: string | null, entry: Entry): Entry[] {
  const at = original === null ? -1 : list.findIndex((one) => one.name.toLowerCase() === original.toLowerCase())

  return at === -1 ? [...list, entry] : list.map((one, i) => (i === at ? entry : one))
}

export function scheduleBody(list: Entry[], stamp: string): { schedules: Entry[]; stamp: string } {
  return { schedules: list, stamp }
}

export type Field = 'name' | 'cron' | 'timezone' | 'input' | 'on'

export const FIELDS: readonly Field[] = ['name', 'cron', 'timezone', 'input', 'on']

/** What the form says of a save. `stale` is the refusal of a save from a list another changed; the page reads the flow again. */
export interface SaveOutcome {
  saved: boolean
  fields: Record<Field, string[]>
  /** The sentences of the input's fields, by their paths: the form says each under the field it names. */
  inputs: Record<string, string[]>
  alert: string | null
  stale: boolean
  stamp: string | null
  /** The host's own sentences, when its check refused the times: the form says them above its fields. */
  application: string[]
  /** What a save that went through says of the entry: the active version does not take its input. */
  warnings: string[]
}

const FAILED = 'The time could not be saved.'
/** What a refusal by the host's own check says before its sentences, when the server's answer names no message. */
export const APPLICATION = 'The application refused these times.'

/**
 * What an answer of a save means for the entry at `place` of the list sent: a 422's sentences of that place under their
 * fields, the place taken off, those of the input's fields by their paths, every other in the alert as it stands (the
 * message when nothing is named, so none is ever silent); a 200's warnings of that place.
 */
export function saveOutcome(status: number, body: unknown, place: number): SaveOutcome {
  const fields: Record<Field, string[]> = { name: [], cron: [], timezone: [], input: [], on: [] }
  const inputs: Record<string, string[]> = {}
  const refused = (alert: string, stale = false): SaveOutcome => ({ saved: false, fields, inputs, alert, stale, stamp: null, application: [], warnings: [] })

  if (status === 200) {
    const stamp = isObject(body) && typeof body.stamp === 'string' ? body.stamp : null

    const warnings = isObject(body) && isObject(body.warnings) ? sentences(body.warnings[String(place)]) : []

    return { saved: true, fields, inputs, alert: null, stale: false, stamp, application: [], warnings }
  }

  if (status === 422) {
    const problems = problemsIn(body)
    // The host's check refused the times: its message is the alert, and its sentences stand apart, above the fields.
    const application = sentences(problems.application)

    if (application.length > 0) {
      return { saved: false, fields, inputs, alert: messageOf(body) ?? APPLICATION, stale: false, stamp: null, application, warnings: [] }
    }

    const others: string[] = []
    const prefix = `settings.schedules.${place}.`

    for (const [key, value] of Object.entries(problems)) {
      if (key === String(place) && isObject(value)) {
        for (const [field, lines] of Object.entries(value)) {
          if (field.startsWith('input.')) {
            put(inputs, field.slice('input.'.length), sentences(lines))
          } else if (FIELDS.includes(field as Field)) {
            fields[field as Field] = sentences(lines).map((line) => (line.startsWith(prefix) ? line.slice(prefix.length) : line))
          } else {
            others.push(...sentences(lines))
          }
        }
      } else if (isObject(value)) {
        for (const lines of Object.values(value)) {
          others.push(...sentences(lines))
        }
      } else {
        others.push(...sentences(value))
      }
    }

    const named = FIELDS.some((field) => fields[field].length > 0) || Object.keys(inputs).length > 0

    return { saved: false, fields, inputs, alert: others.length > 0 ? others.join(' ') : named ? null : (messageOf(body) ?? FAILED), stale: false, stamp: null, application: [], warnings: [] }
  }

  if (status === 409) {
    return refused(TIME.stale, true)
  }

  if (status === 403) {
    return refused(TIME.notAllowed)
  }

  if (isSessionEnded(status)) {
    return refused(SESSION_ENDED)
  }

  if (status === 404) {
    return refused('The flow is no longer here.')
  }

  return refused([413, 415].includes(status) ? (messageOf(body) ?? FAILED) : FAILED)
}

/** What the check of a typed time answers: its words (null when the server has none), its next times, what is wrong with it and PHP's timezones. */
export interface ScheduleCheck {
  words: string | null
  next: string[]
  problems: { cron: string[]; timezone: string[] }
  timezones: string[]
}

/** The check of a 200; null for any other answer, which the form says as `TIME.unread`. */
export function checkOutcome(status: number, body: unknown): ScheduleCheck | null {
  if (status !== 200 || !isObject(body) || !Array.isArray(body.next) || !Array.isArray(body.timezones)) {
    return null
  }

  const problems = problemsIn(body)

  return {
    words: typeof body.words === 'string' ? body.words : null,
    next: body.next.filter((at): at is string => typeof at === 'string'),
    problems: { cron: sentences(problems.cron), timezone: sentences(problems.timezone) },
    timezones: body.timezones.filter((zone): zone is string => typeof zone === 'string'),
  }
}

/** What the page says of a time saved: that it is saved, then each warning of its save. */
export function savedWords(name: string, warnings: readonly string[]): string {
  return [TIME.saved(name), ...warnings].join(' ')
}
