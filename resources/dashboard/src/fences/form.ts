import type { Fences } from '../types'
import { isObject, list, plainDigits, typedNumber, without } from '../plain'
import { endedWords, faultsOf, FLOW_GONE, gotNoAnswer, messageOf, stampOf, writeRefusal } from '../api'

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
  /** The keys the form does not show, kept as read and written back. */
  rest: Rest
}

/** Raised when `FencesForm` changes, so a draft of the shape before is shown and not opened. */
export const FENCES_SHAPE = 2

export interface FencesForm {
  limits: LimitForm[]
  budget: { on: boolean; day: string; month: string; currency: string; usd_rate: string; rest: Rest }
  chain_budget: string
  breaker: { on: boolean; failures: string; window_minutes: string; rest_minutes: string; rest: Rest }
  time_limit: string
  refused: Record<Reason, string>
}

export const FENCE_WORDS = {
  stale: 'The fences of this flow have been changed since the page read them: read them again.',
  problems: 'The fences have problems.',
  application: 'The application refused these fences.',
  notAllowed: 'You may not change the fences of a flow.',
  sessionEnded: endedWords('save the fences'),
  gone: FLOW_GONE,
  failed: 'The fences could not be saved.',
  lost: "No answer came: the fences may have been saved. Look at the flow's page before saving them again.",
  rereadFailed: 'The fences could not be read again: try once more, or reload the page.',
}

/** A value as the form's field holds it: a number in plain digits, text as it is, nothing as empty. */
const text = (value: unknown): string => (typeof value === 'number' ? plainDigits(value) : typeof value === 'string' ? value : '')

const LIMIT_KEYS = ['name', 'by', 'tag', 'max', 'per_hours']
const BUDGET_KEYS = ['day', 'month', 'currency', 'usd_rate']
const BREAKER_KEYS = ['failures', 'window_minutes', 'rest_minutes']

export function toForm(settings: Fences): FencesForm {
  const budget = isObject(settings.budget) ? settings.budget : null
  const breaker = isObject(settings.breaker) ? settings.breaker : null
  const refused = isObject(settings.refused) ? settings.refused : {}

  return {
    limits: list(settings.limits).map((limit) => {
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
    chain_budget: text(settings.chain_budget),
    time_limit: text(settings.time_limit),
    refused: { rate: text(refused.rate), budget: text(refused.budget), resting: text(refused.resting), unpriced: text(refused.unpriced) },
  }
}

/** The row "Add a limit" adds: counted by caller, of every run. */
export const newLimit = (): LimitForm => ({ name: '', by: 'caller', tag: '', max: '', per_hours: '', emptyTag: false, rest: {} })

/**
 * The fences the form says, as the body of a save: every key it does not show kept as read, an empty text no key (an emptied
 * chain budget null, which alone takes it away), `refused` absent when all four are empty, an unchecked budget or breaker
 * no key. A tag stored empty and an empty list of limits are written back as read, since no key would mean another thing.
 */
export function toSettings(form: FencesForm, read: Fences): Fences {
  const settings: Fences = {}

  if (form.limits.length > 0) {
    settings.limits = form.limits.map((limit) => ({
      ...limit.rest,
      name: limit.name,
      by: limit.by,
      ...(limit.tag !== '' || limit.emptyTag ? { tag: limit.tag } : {}),
      max: typedNumber(limit.max, true),
      per_hours: typedNumber(limit.per_hours, true),
    }))
  } else if (Array.isArray(read.limits) && read.limits.length === 0) {
    settings.limits = []
  }

  if (form.budget.on) {
    const kept = isObject(read.budget) && Object.keys(form.budget.rest).length === 0 ? without(read.budget, BUDGET_KEYS) : form.budget.rest

    settings.budget = {
      ...kept,
      day: typedNumber(form.budget.day, false),
      month: typedNumber(form.budget.month, false),
      currency: form.budget.currency,
      usd_rate: typedNumber(form.budget.usd_rate, false),
    }
  }

  // An emptied field takes a bound that was read away; where none was, no key is sent.
  if (form.chain_budget.trim() !== '') {
    settings.chain_budget = typedNumber(form.chain_budget, false)
  } else if (read.chain_budget !== undefined && read.chain_budget !== null) {
    settings.chain_budget = null
  }

  if (form.breaker.on) {
    const kept = isObject(read.breaker) && Object.keys(form.breaker.rest).length === 0 ? without(read.breaker, BREAKER_KEYS) : form.breaker.rest

    settings.breaker = {
      ...kept,
      failures: typedNumber(form.breaker.failures, true),
      window_minutes: typedNumber(form.breaker.window_minutes, true),
      rest_minutes: typedNumber(form.breaker.rest_minutes, true),
    }
  }

  if (form.time_limit.trim() !== '') {
    settings.time_limit = typedNumber(form.time_limit, true)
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
  /** No answer came: the save may have been made. */
  lost: boolean
  alert: string | null
  application: string[]
  /** The server's sentences, whole, by place: `limits.1.max`, `budget.day`, `chain_budget`, `breaker.failures`, `time_limit`, `refused.rate`, `fences`, `settings`. */
  fields: Record<string, string[]>
}

/** What an answer of a save means: saved with its new stamp, stale, or the sentence the page says and the fields it says them under. */
export function fencesOutcome(status: number, body: unknown): FencesOutcome {
  const refused = (alert: string, extra: Partial<FencesOutcome> = {}): FencesOutcome => ({ saved: false, stamp: null, stale: false, lost: false, alert, application: [], fields: {}, ...extra })

  if (status === 200) {
    return { saved: true, stamp: stampOf(body), stale: false, lost: false, alert: null, application: [], fields: {} }
  }

  if (status === 422) {
    const fields = faultsOf(body)
    const application = fields.application ?? []
    delete fields.application
    const message = messageOf(body)

    if (application.length > 0) {
      return refused(FENCE_WORDS.application, { application, fields })
    }

    return refused(fields.settings !== undefined && message !== null ? message : FENCE_WORDS.problems, { fields })
  }

  const { notAllowed, sessionEnded, gone, stale, failed, lost } = FENCE_WORDS

  return refused(writeRefusal(status, { forbidden: notAllowed, ended: sessionEnded, gone, stale, failed, lost }), { stale: status === 409, lost: gotNoAnswer(status) })
}

/**
 * What the form says after "Read them again": nothing once the fences are read anew, since the form starts again from
 * them and their stamp; a read that failed says so and keeps the refusal, its button and the stamp it was made from.
 */
export function afterReadAgain(outcome: FencesOutcome, read: boolean): FencesOutcome | null {
  return read ? null : { ...outcome, alert: FENCE_WORDS.rereadFailed }
}
