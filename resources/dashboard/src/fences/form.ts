import type { Fences } from '../types'

/**
 * What the dashboard says while one who may change a flow's fences writes them: the form's model, the fences it reads and
 * writes, and what each answer of `PUT flows/{slug}/fences` gives the page. The server holds every rule of a fence; the form
 * judges nothing, and says the server's sentences under the field they are of.
 */

type Rest = Record<string, unknown>

/** The four reasons a refused run is answered for, in the order the form shows them. */
export const REASONS = ['rate', 'budget', 'resting', 'unpriced'] as const
export type Reason = (typeof REASONS)[number]

export interface LimitForm {
  name: string
  by: string
  tag: string
  max: string
  per_hours: string
  /**
   * Whether the limit was read with a tag stored empty: such a limit counts only the runs tagged so, not every run, and
   * its empty field is written back as that tag. A tag the user cleared is written as none.
   */
  emptyTag: boolean
  /** The keys of the limit that the form does not show, as read. */
  rest: Rest
}

export interface FencesForm {
  limits: LimitForm[]
  budget: { on: boolean; day: string; month: string; currency: string; usd_rate: string; rest: Rest }
  breaker: { on: boolean; failures: string; window_minutes: string; rest_minutes: string; rest: Rest }
  time_limit: string
  refused: Record<Reason, string>
}

export const FENCE_WORDS = {
  stale: 'The fences of this flow have been changed since the page read them: read them again.',
  problems: 'The fences have problems.',
  application: 'The application refused these fences.',
  notAllowed: 'You may not change the fences of a flow.',
  sessionEnded: 'Your session has ended: reload the page to save the fences.',
  gone: 'The flow is no longer here.',
  failed: 'The fences could not be saved.',
  rereadFailed: 'The fences could not be read again: try once more, or reload the page.',
}

const isObject = (value: unknown): value is Rest => typeof value === 'object' && value !== null && !Array.isArray(value)

/** A value as the form's field holds it: a number as its digits, text as it is, nothing as empty. */
const text = (value: unknown): string => (typeof value === 'number' || typeof value === 'string' ? String(value) : '')

const without = (object: Rest, keys: readonly string[]): Rest => Object.fromEntries(Object.entries(object).filter(([key]) => !keys.includes(key)))

const LIMIT_KEYS = ['name', 'by', 'tag', 'max', 'per_hours']
const BUDGET_KEYS = ['day', 'month', 'currency', 'usd_rate']
const BREAKER_KEYS = ['failures', 'window_minutes', 'rest_minutes']

/** The form of the fences as they were read. */
export function toForm(settings: Fences): FencesForm {
  const budget = isObject(settings.budget) ? settings.budget : null
  const breaker = isObject(settings.breaker) ? settings.breaker : null
  const refused = isObject(settings.refused) ? settings.refused : {}

  return {
    limits: (Array.isArray(settings.limits) ? settings.limits : []).map((limit) => {
      const one = isObject(limit) ? limit : {}

      return {
        name: text(one.name),
        by: text(one.by),
        tag: text(one.tag),
        max: text(one.max),
        per_hours: text(one.per_hours),
        emptyTag: one.tag === '',
        rest: without(one, LIMIT_KEYS),
      }
    }),
    budget: {
      on: budget !== null,
      day: text(budget?.day),
      month: text(budget?.month),
      currency: text(budget?.currency),
      usd_rate: text(budget?.usd_rate),
      rest: budget === null ? {} : without(budget, BUDGET_KEYS),
    },
    breaker: {
      on: breaker !== null,
      failures: text(breaker?.failures),
      window_minutes: text(breaker?.window_minutes),
      rest_minutes: text(breaker?.rest_minutes),
      rest: breaker === null ? {} : without(breaker, BREAKER_KEYS),
    },
    time_limit: text(settings.time_limit),
    refused: { rate: text(refused.rate), budget: text(refused.budget), resting: text(refused.resting), unpriced: text(refused.unpriced) },
  }
}

/** The row "Add a limit" adds: counted by caller, of every run. */
export const newLimit = (): LimitForm => ({ name: '', by: 'caller', tag: '', max: '', per_hours: '', emptyTag: false, rest: {} })

/** A number when the text is one, otherwise the text as typed, so that the server's sentence names it. */
const number = (typed: string, whole: boolean): number | string => {
  const trimmed = typed.trim()

  return (whole ? /^-?\d+$/ : /^-?\d+(\.\d+)?$/).test(trimmed) ? Number(trimmed) : typed
}

/**
 * The fences the form says, as the body of a save: every key it does not show kept as read, an empty text no key, `refused`
 * absent when all four are empty, an absent or unchecked budget or breaker no key. A tag stored empty and an empty list of
 * limits are written back as read, since neither means what no key means to a fence or to the history.
 */
export function toSettings(form: FencesForm, read: Fences): Fences {
  const settings: Fences = {}

  if (form.limits.length > 0) {
    settings.limits = form.limits.map((limit) => ({
      ...limit.rest,
      name: limit.name,
      by: limit.by,
      ...(limit.tag !== '' || limit.emptyTag ? { tag: limit.tag } : {}),
      max: number(limit.max, true),
      per_hours: number(limit.per_hours, true),
    }))
  } else if (Array.isArray(read.limits) && read.limits.length === 0) {
    settings.limits = []
  }

  if (form.budget.on) {
    const kept = isObject(read.budget) && Object.keys(form.budget.rest).length === 0 ? without(read.budget, BUDGET_KEYS) : form.budget.rest

    settings.budget = {
      ...kept,
      day: number(form.budget.day, false),
      month: number(form.budget.month, false),
      currency: form.budget.currency,
      usd_rate: number(form.budget.usd_rate, false),
    }
  }

  if (form.breaker.on) {
    const kept = isObject(read.breaker) && Object.keys(form.breaker.rest).length === 0 ? without(read.breaker, BREAKER_KEYS) : form.breaker.rest

    settings.breaker = {
      ...kept,
      failures: number(form.breaker.failures, true),
      window_minutes: number(form.breaker.window_minutes, true),
      rest_minutes: number(form.breaker.rest_minutes, true),
    }
  }

  if (form.time_limit.trim() !== '') {
    settings.time_limit = number(form.time_limit, true)
  }

  const refused = Object.fromEntries(REASONS.filter((reason) => form.refused[reason] !== '').map((reason) => [reason, form.refused[reason]]))

  if (Object.keys(refused).length > 0) {
    settings.refused = refused as Record<string, string>
  }

  return settings
}

/** What the form says of a save. `stale` is the refusal of a save from fences another changed; the page reads the flow again. */
export interface FencesOutcome {
  saved: boolean
  stamp: string | null
  stale: boolean
  alert: string | null
  /** The host's own sentences, when it refused the fences. */
  application: string[]
  /** The server's sentences, whole, by place: `limits.1.max`, `budget.day`, `breaker.failures`, `time_limit`, `refused.rate`, `fences`, `settings`. */
  fields: Record<string, string[]>
}

const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

/** Every list of sentences in a 422's problems by its path: a list of rows arrives as an array or as an object of indexes, and both are walked the same. */
function collect(value: unknown, path: string, into: Record<string, string[]>): void {
  if (Array.isArray(value) && value.every((item) => typeof item === 'string')) {
    const lines = sentences(value)

    if (lines.length > 0) {
      into[path] = [...(into[path] ?? []), ...lines]
    }

    return
  }

  const entries: [string, unknown][] = Array.isArray(value) ? value.map((item, index) => [String(index), item]) : isObject(value) ? Object.entries(value) : []

  for (const [key, item] of entries) {
    collect(item, path === '' ? key : `${path}.${key}`, into)
  }
}

/** What an answer of a save means: saved with its new stamp, stale, or the sentence the page says and the fields it says them under. */
export function fencesOutcome(status: number, body: unknown): FencesOutcome {
  const refused = (alert: string, extra: Partial<FencesOutcome> = {}): FencesOutcome => ({ saved: false, stamp: null, stale: false, alert, application: [], fields: {}, ...extra })

  if (status === 200) {
    return { saved: true, stamp: isObject(body) && typeof body.stamp === 'string' ? body.stamp : null, stale: false, alert: null, application: [], fields: {} }
  }

  if (status === 409) {
    return refused(FENCE_WORDS.stale, { stale: true })
  }

  if (status === 422) {
    const fields: Record<string, string[]> = {}
    collect(isObject(body) ? body.problems : null, '', fields)
    const application = fields.application ?? []
    delete fields.application
    const message = isObject(body) && typeof body.message === 'string' && body.message !== '' ? body.message : null

    if (application.length > 0) {
      return refused(FENCE_WORDS.application, { application, fields })
    }

    return refused(fields.settings !== undefined && message !== null ? message : FENCE_WORDS.problems, { fields })
  }

  if (status === 403) {
    return refused(FENCE_WORDS.notAllowed)
  }

  if (status === 401 || status === 419) {
    return refused(FENCE_WORDS.sessionEnded)
  }

  if (status === 404) {
    return refused(FENCE_WORDS.gone)
  }

  return refused(FENCE_WORDS.failed)
}

/**
 * What the form says after "Read them again": nothing once the fences are read anew, since the form starts again from
 * them and their stamp; a read that failed says so and keeps the refusal, its button and the stamp it was made from.
 */
export function afterReadAgain(outcome: FencesOutcome, read: boolean): FencesOutcome | null {
  return read ? null : { ...outcome, alert: FENCE_WORDS.rereadFailed }
}
