import type { Change, Fences, FlowListener } from '../types'
import { REASONS, type Reason } from './form'
import { emptyQuoted, isObject, list, sentence, sentences, shown, uncapital, without } from '../plain'
import { chainSum, plural } from '../format'
import { lineJson } from '../json'
import { isOffer, offerRows } from '../offers'

/** What the dashboard says of a flow's fences and of the changes of its settings, in words. */

const NO_WORDS = 'No words: the run answers with an empty text.'
const NO_FENCES = 'This flow has no fences: every run asked for is played, and nothing it spends is counted against a budget.'
/** The same where the application sets a chain budget for every flow, which may refuse a run of this one. */
const NONE_OF_ITS_OWN = 'This flow has no fences of its own: the budget or the depth of the chain a run is in can still refuse it.'

/** What a refused run answers for, by reason, as the form and the page label it. */
export const REASON_LABELS: Record<Reason, string> = {
  rate: 'When a limit is reached',
  budget: 'When the budget is spent',
  resting: 'While it rests',
  unpriced: 'When a model has no price',
}

type Rest = Record<string, unknown>

const isNumber = (value: unknown): value is number => typeof value === 'number' && Number.isFinite(value)
const money = (value: number): string => value.toFixed(2)

/**
 * The tag a limit counts the runs of: null when it has none, so that it counts every run; a tag stored empty is a tag, and
 * counts only the runs tagged so.
 */
export function limitTag(limit: unknown): string | null {
  const tag = isObject(limit) ? limit.tag : undefined

  return tag === undefined || tag === null ? null : shown(tag)
}

/** A tag as the pages say it: an empty one as two quotation marks, so that it is never read as no tag. */
export const tagShown: (tag: string) => string = emptyQuoted

/** The currency a budget names, else the fallback. */
export const currencyOf = (budget: { currency?: unknown } | null | undefined, fallback: string): string => (typeof budget?.currency === 'string' ? budget.currency : fallback)

const limitSentence = (limit: Rest): string | null => (isNumber(limit.max) && isNumber(limit.per_hours) ? `${limit.max} in ${limit.per_hours} h` : null)

function budgetSentence(budget: Rest, currency = ''): string | null {
  const code = currencyOf(budget, currency)

  if (!isNumber(budget.day) || !isNumber(budget.month) || !isNumber(budget.usd_rate) || code === '') {
    return null
  }

  return `${money(budget.day)} ${code} a day and ${money(budget.month)} ${code} a month, by the UTC calendar, at ${budget.usd_rate} ${code} to the dollar.`
}

function breakerSentence(breaker: Rest): string | null {
  if (!isNumber(breaker.failures) || !isNumber(breaker.window_minutes) || !isNumber(breaker.rest_minutes)) {
    return null
  }

  return `${plural(breaker.failures, 'failure')} of the provider within ${plural(breaker.window_minutes, 'minute')} rest it for ${plural(breaker.rest_minutes, 'minute')}.`
}

/** A flow's fences in words; `chainDefault` is the chain budget that the application sets for every flow. */
export function fenceSentences(fences: Fences, chainDefault: number | null = null): {
  limits: string[]
  budget: string | null
  breaker: string | null
  time: string | null
  refused: Record<Reason, string>
  none: string | null
} {
  const limits = list(fences.limits).map((limit) => (isObject(limit) ? limitSentence(limit) : null) ?? '')
  const budget = isObject(fences.budget) ? budgetSentence(fences.budget) : null
  const breaker = isObject(fences.breaker) ? breakerSentence(fences.breaker) : null
  const time = isNumber(fences.time_limit) ? `A run on a thread may take ${plural(fences.time_limit, 'second')}.` : null
  const words = isObject(fences.refused) ? fences.refused : {}
  const refused = Object.fromEntries(REASONS.map((reason) => [reason, sentence(words[reason]) ?? NO_WORDS])) as Record<Reason, string>
  const fenced = limits.length > 0 || fences.budget !== undefined || (fences.chain_budget !== undefined && fences.chain_budget !== null) || fences.breaker !== undefined || fences.time_limit !== undefined

  return { limits, budget, breaker, time, refused, none: fenced ? null : chainDefault === null ? NO_FENCES : NONE_OF_ITS_OWN }
}

/** Whether two values are alike when one that is undefined counts as null. */
const sameUndefinedAsNull = (a: unknown, b: unknown): boolean => lineJson(a) === lineJson(b)
/** A value with the keys of every object in order, so that the same value stored in another order is the same. */
const sorted = (value: unknown): unknown =>
  Array.isArray(value) ? value.map(sorted) : isObject(value) ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, sorted(value[key])])) : value
/** Whether two objects differ in a key the words do not say: such a change is shown as the JSON of the whole. */
const unsaidDiffer = (was: Rest, became: Rest, said: readonly string[]): boolean => {
  const unsaid = (one: Rest) => sorted(without(one, said))

  return !sameUndefinedAsNull(unsaid(was), unsaid(became))
}

/** One thing a change changed: the setting's name, and what it was and became in words. `short` is its phrase for the box's last changes. */
export interface ChangeRow {
  setting: string
  was: string
  became: string
}

/** A row with its phrase; an empty one is not said. */
export type Said = ChangeRow & { short: string }

const NONE = 'none'

/** A limit as the history says it: by whom it counts, its tag when it has one, and its count in its hours. */
const limitWords = (limit: Rest): string | null => {
  const count = limitSentence(limit)

  const tag = limitTag(limit)

  return count === null || typeof limit.by !== 'string' ? null : `by ${limit.by}, ${tag !== null ? `tagged ${tagShown(tag)}, ` : ''}${count}`
}

/** A list of named things by name; null when it is not a list of objects with one distinct name each and words. */
function byName(value: unknown, wordsOf: (one: Rest) => string | null): Map<string, { one: Rest; words: string }> | null {
  if (value === null || value === undefined) {
    return new Map()
  }

  if (!Array.isArray(value)) {
    return null
  }

  const map = new Map<string, { one: Rest; words: string }>()

  for (const one of value) {
    const words = isObject(one) && typeof one.name === 'string' ? wordsOf(one) : null

    if (words === null || map.has((one as Rest).name as string)) {
      return null
    }

    map.set((one as Rest).name as string, { one: one as Rest, words })
  }

  return map
}

function limitRows(was: unknown, became: unknown): Said[] | null {
  const before = byName(was, limitWords)
  const after = byName(became, limitWords)

  if (before === null || after === null) {
    return null
  }

  const rows: Said[] = []

  for (const [name, limit] of before) {
    const now = after.get(name)

    if (now === undefined) {
      rows.push({ setting: `Limit ${name}`, was: limit.words, became: NONE, short: `removed the limit ${name}` })
    } else if (unsaidDiffer(limit.one, now.one, ['name', 'by', 'tag', 'max', 'per_hours'])) {
      return null
    } else if (limit.words !== now.words) {
      rows.push({ setting: `Limit ${name}`, was: limit.words, became: now.words, short: `changed the limit ${name}` })
    } else if (!sameUndefinedAsNull(sorted(limit.one), sorted(now.one))) {
      return null
    }
  }

  for (const [name, limit] of after) {
    if (!before.has(name)) {
      rows.push({ setting: `Limit ${name}`, was: NONE, became: limit.words, short: `added the limit ${name}` })
    }
  }

  return rows
}

const budgetWords = (budget: Rest, currency: string): string | null => {
  const code = currencyOf(budget, currency)

  return isNumber(budget.day) && isNumber(budget.month) && isNumber(budget.usd_rate) && code !== ''
    ? `${money(budget.day)} ${code} a day and ${money(budget.month)} ${code} a month, at ${budget.usd_rate} ${code} to the dollar`
    : null
}

/** The rows of a changed value: null where a side is neither nothing nor of the kind `is` tells, else what `rows` makes of the two. */
function changedRows<Kind>(was: unknown, became: unknown, is: (value: unknown) => value is Kind, rows: (was: Kind | null, became: Kind | null) => Said[] | null): Said[] | null {
  if ((was !== null && !is(was)) || (became !== null && !is(became))) {
    return null
  }

  return rows(was, became)
}

function budgetRows(was: unknown, became: unknown, currency: string): Said[] | null {
  return changedRows(was, became, isObject, (was, became) => {
    const before = was === null ? NONE : budgetWords(was, currency)
    const after = became === null ? NONE : budgetWords(became, currency)

    if (before === null || after === null) {
      return null
    }

    if (was === null || became === null) {
      return [{ setting: 'The budget', was: before, became: after, short: was === null ? 'set the budget' : 'removed the budget' }]
    }

    if (unsaidDiffer(was, became, ['day', 'month', 'usd_rate', 'currency'])) {
      return null
    }

    const code = currencyOf(became, currency)
    const wasCode = currencyOf(was, currency)
    const rows: Said[] = []
    const amount = (key: 'day' | 'month', setting: string): void => {
      if (was[key] !== became[key]) {
        const row = { setting, was: `${money(was[key] as number)} ${wasCode}`, became: `${money(became[key] as number)} ${code}` }
        rows.push({ ...row, short: `${setting.toLowerCase()}, ${money(was[key] as number)} → ${money(became[key] as number)} ${code}` })
      }
    }
    amount('day', "The day's budget")
    amount('month', "The month's budget")

    if (was.usd_rate !== became.usd_rate) {
      const short = `what one dollar buys, ${was.usd_rate} → ${became.usd_rate} ${code}`
      rows.push({ setting: 'What one dollar buys', was: `${was.usd_rate} ${wasCode}`, became: `${became.usd_rate} ${code}`, short })
    }

    if (wasCode !== code) {
      rows.push({ setting: "The budget's currency", was: wasCode, became: code, short: `the budget's currency, ${wasCode} → ${code}` })
    }

    // A change that is in no field the words say (a key the form does not show) is shown as it is.
    return rows.length === 0 ? null : rows
  })
}

const breakerWords = (breaker: Rest): string | null =>
  isNumber(breaker.failures) && isNumber(breaker.window_minutes) && isNumber(breaker.rest_minutes)
    ? `${breaker.failures} failures in ${breaker.window_minutes} min rest it ${breaker.rest_minutes} min`
    : null

function breakerRows(was: unknown, became: unknown): Said[] | null {
  return changedRows(was, became, isObject, (was, became) => {
    const before = was === null ? NONE : breakerWords(was)
    const after = became === null ? NONE : breakerWords(became)

    if (before === null || after === null || before === after || (was !== null && became !== null && unsaidDiffer(was, became, ['failures', 'window_minutes', 'rest_minutes']))) {
      return null
    }

    return [{ setting: 'The breaker', was: before, became: after, short: was === null ? 'set the breaker' : became === null ? 'removed the breaker' : 'changed the breaker' }]
  })
}

/** The row of a setting that is a number or nothing; `short` words the change, `said` being how a value reads in the row. */
function numberRows(
  was: unknown,
  became: unknown,
  setting: string,
  words: (n: number) => string,
  short: (was: number | null, became: number | null, said: (n: number | null) => string) => string,
): Said[] | null {
  return changedRows(was, became, isNumber, (was, became) => {
    if (was === became) {
      return null
    }

    const said = (value: number | null): string => (value === null ? NONE : words(value))

    return [{ setting, was: said(was), became: said(became), short: short(was, became, said) }]
  })
}

function timeLimitRows(was: unknown, became: unknown): Said[] | null {
  return numberRows(was, became, 'The time a run may take', (n) => `${n} s`, (from, to, said) => `the time a run may take, ${said(from)} → ${said(to)}`)
}

function chainBudgetRows(was: unknown, became: unknown): Said[] | null {
  return numberRows(was, became, 'Chain budget', (n) => `${chainSum(n)} USD`, (from, to, said) =>
    from === null ? 'set the chain budget' : to === null ? 'removed the chain budget' : `the chain budget, ${chainSum(from)} → ${said(to)}`,
  )
}

function refusedRows(was: unknown, became: unknown): Said[] | null {
  return changedRows(was, became, isObject, (was, became) => {
    const before = was ?? {}
    const after = became ?? {}

    if ([...Object.keys(before), ...Object.keys(after)].some((key) => !(REASONS as readonly string[]).includes(key))) {
      return null
    }

    const said = (value: unknown): string => sentence(value) ?? NONE
    const rows = REASONS.filter((reason) => said(before[reason]) !== said(after[reason])).map((reason) => {
      const label = uncapital(REASON_LABELS[reason])

      return { setting: `The words ${label}`, was: said(before[reason]), became: said(after[reason]), short: `the words ${label} changed` }
    })

    return rows.length === 0 ? null : rows
  })
}

function timeRows(was: unknown, became: unknown): Said[] | null {
  const words = (time: Rest): string | null => (typeof time.cron === 'string' && typeof time.timezone === 'string' ? `${time.cron}, ${time.timezone}, ${time.on === false ? 'off' : 'on'}` : null)
  const before = byName(was, words)
  const after = byName(became, words)

  if (before === null || after === null) {
    return null
  }

  const state = (time: Rest): string => (time.on === false ? 'off' : 'on')
  const rows: Said[] = []

  for (const [name, time] of before) {
    const now = after.get(name)

    if (now === undefined) {
      rows.push({ setting: `Time ${name}`, was: state(time.one), became: NONE, short: `${name} removed` })
    } else if (!sameUndefinedAsNull(time.one, now.one)) {
      const switched = time.one.on !== now.one.on && sameUndefinedAsNull({ ...time.one, on: null }, { ...now.one, on: null })

      rows.push(
        switched
          ? { setting: `Time ${name}`, was: state(time.one), became: state(now.one), short: `${name} switched ${state(now.one)}` }
          : { setting: `Time ${name}`, was: time.words, became: now.words, short: `${name} changed` },
      )
    }
  }

  for (const [name, time] of after) {
    if (!before.has(name)) {
      rows.push({ setting: `Time ${name}`, was: NONE, became: state(time.one), short: `${name} added` })
    }
  }

  return rows
}

type Mode = FlowListener['mode']

/** Each mode of a trigger: as it is, and as what was done. */
const MODES: Record<Mode, { state: string; done: string }> = {
  on: { state: 'on', done: 'turned on' },
  off: { state: 'off', done: 'turned off' },
  trial: { state: 'watching only', done: 'set to watch only' },
}

/** The setting of a trigger's mode: `listens` is the mark of the trigger it was given to. */
const isTrigger = (value: unknown): value is { listens: string; mode: Mode } =>
  isObject(value) && Object.keys(value).length === 2 && typeof value.listens === 'string' && typeof value.mode === 'string' && Object.keys(MODES).includes(value.mode)

function triggerRows(was: unknown, became: unknown): Said[] | null {
  return changedRows(was, became, isTrigger, (was, became) => {
    const said = (trigger: { mode: Mode } | null): string => (trigger === null ? NONE : MODES[trigger.mode].state)
    const another = was !== null && became !== null && was.listens !== became.listens ? ', for another trigger' : ''

    // With no mode given the trigger watches only.
    return [{ setting: 'Trigger', was: `${said(was)}${another}`, became: said(became), short: `the trigger, ${MODES[became?.mode ?? 'trial'].done}` }]
  })
}

function rowsOf({ key, was, became }: Change['changes'][number], currency: string): Said[] {
  const said =
    key === 'limits'
      ? limitRows(was, became)
      : key === 'budget'
        ? budgetRows(was, became, currency)
        : key === 'chain_budget'
          ? chainBudgetRows(was, became)
          : key === 'breaker'
            ? breakerRows(was, became)
            : key === 'time_limit'
              ? timeLimitRows(was, became)
              : key === 'refused'
                ? refusedRows(was, became)
                : key === 'schedules'
                  ? timeRows(was, became)
                  : key === 'trigger'
                    ? triggerRows(was, became)
                    : key === 'tool'
                      ? changedRows(was, became, isOffer, offerRows)
                      : null

  return said !== null && said.length > 0 ? said : [{ setting: key, was: lineJson(was), became: lineJson(became), short: `${key} changed` }]
}

/**
 * The change as a table of what each setting was and became, a row for each thing changed. What the words cannot tell
 * (a key they do not name, or a value not of the shape they are of) is a row of its JSON, before and after.
 */
export function changeRows(change: Change, currency = ''): ChangeRow[] {
  return change.changes.flatMap((one) => rowsOf(one, currency)).map(({ setting, was, became }) => ({ setting, was, became }))
}

/** The change as one short line for the box of a flow's last changes: a phrase for each row, joined by "; ", and the times' phrases under "the times,". */
export function recentLine(change: Change, currency = ''): string {
  const phrases = change.changes.flatMap((one) => {
    const rows = rowsOf(one, currency)

    return one.key === 'schedules' && rows.every((row) => row.setting.startsWith('Time ')) ? [`the times, ${rows.map((row) => row.short).join(', ')}`] : sentences(rows.map((row) => row.short))
  })

  return `${phrases.join('; ')}.`
}
