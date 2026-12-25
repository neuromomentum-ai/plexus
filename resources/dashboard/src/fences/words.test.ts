import { describe, expect, it } from 'vitest'
import type { Change } from '../types'
import { changeRows, fenceSentences, limitTag, recentLine, tagShown } from './words'

const change = (changes: Change['changes']): Change => ({ id: 1, at: '2026-12-05T10:00:00Z', actor: 'ann', via: 'dashboard', changes })
const limit = (name: string, max = 20, per_hours = 24) => ({ name, by: 'caller', max, per_hours })

describe('fenceSentences', () => {
  it('says a limit as its count in its hours', () => {
    expect(fenceSentences({ limits: [limit('a'), limit('b', 5, 1)] }).limits).toEqual(['20 in 24 h', '5 in 1 h'])
  })

  it('says the budget', () => {
    const sentences = fenceSentences({ budget: { day: 1, month: 10, currency: 'EUR', usd_rate: 0.92 } })

    expect(sentences.budget).toBe('1.00 EUR a day and 10.00 EUR a month, by the UTC calendar, at 0.92 EUR to the dollar.')
  })

  it('says the breaker, in the singular where it is one', () => {
    expect(fenceSentences({ breaker: { failures: 5, window_minutes: 5, rest_minutes: 10 } }).breaker).toBe('5 failures of the provider within 5 minutes rest it for 10 minutes.')
    expect(fenceSentences({ breaker: { failures: 1, window_minutes: 1, rest_minutes: 1 } }).breaker).toBe('1 failure of the provider within 1 minute rest it for 1 minute.')
  })

  it('says the time a run may take', () => {
    expect(fenceSentences({ time_limit: 30 }).time).toBe('A run on a thread may take 30 seconds.')
    expect(fenceSentences({ time_limit: 1 }).time).toBe('A run on a thread may take 1 second.')
  })

  it('says each reason as its words, or that it has none', () => {
    const refused = fenceSentences({ refused: { rate: 'Too many.', budget: '' } }).refused

    expect(refused).toEqual({ rate: 'Too many.', budget: 'No words: the run answers with an empty text.', resting: 'No words: the run answers with an empty text.', unpriced: 'No words: the run answers with an empty text.' })
  })

  it('says a flow with nothing set has no fences, and a flow with any has not', () => {
    const none = 'This flow has no fences: every run asked for is played, and nothing it spends is counted against a budget.'

    expect(fenceSentences({}).none).toBe(none)
    expect(fenceSentences({ limits: [] }).none).toBe(none)
    expect(fenceSentences({ time_limit: 5 }).none).toBeNull()
    expect(fenceSentences({ limits: [limit('a')] })).toMatchObject({ budget: null, breaker: null, time: null, none: null })
  })
})

describe('limitTag and tagShown', () => {
  it('read a limit with no tag as counting every run, and a tag stored empty as a tag', () => {
    expect(limitTag({ name: 'a' })).toBeNull()
    expect(limitTag({ name: 'a', tag: null })).toBeNull()
    expect(limitTag({ name: 'a', tag: '' })).toBe('')
    expect(limitTag({ name: 'a', tag: 'chat' })).toBe('chat')
    expect(limitTag('odd')).toBeNull()
  })

  it('say an empty tag as two quotation marks, never as nothing', () => {
    expect(tagShown('')).toBe('""')
    expect(tagShown('chat')).toBe('chat')
  })
})

const rows = (changes: Change['changes'], currency?: string) => changeRows(change(changes), currency)
const budget = { day: 0.5, month: 10, currency: 'EUR', usd_rate: 0.92 }
const mode = (to: string, listens = 'a') => ({ listens: listens.repeat(64), mode: to })
const time = { name: 'monday-morning', cron: '0 8 * * 1', timezone: 'UTC', input: null, on: true }

describe('changeRows', () => {
  it("says the mockup's four rows exactly", () => {
    expect(rows([{ key: 'budget', was: budget, became: { ...budget, day: 1 } }])).toEqual([{ setting: "The day's budget", was: '0.50 EUR', became: '1.00 EUR' }])
    expect(rows([{ key: 'limits', was: [], became: [{ name: 'drafts per caller', by: 'caller', tag: 'draft', max: 5, per_hours: 24 }] }])).toEqual([
      { setting: 'Limit drafts per caller', was: 'none', became: 'by caller, tagged draft, 5 in 24 h' },
    ])
    expect(rows([{ key: 'breaker', was: null, became: { failures: 5, window_minutes: 5, rest_minutes: 10 } }])).toEqual([{ setting: 'The breaker', was: 'none', became: '5 failures in 5 min rest it 10 min' }])
    expect(rows([{ key: 'schedules', was: [time], became: [{ ...time, on: false }] }])).toEqual([{ setting: 'Time monday-morning', was: 'on', became: 'off' }])
  })

  it('says a limit with no tag without one, and a removed or changed limit by both descriptions', () => {
    const a = { name: 'a', by: 'thread', max: 3, per_hours: 24 }

    expect(rows([{ key: 'limits', was: [a], became: [] }])).toEqual([{ setting: 'Limit a', was: 'by thread, 3 in 24 h', became: 'none' }])
    expect(rows([{ key: 'limits', was: [a], became: [{ ...a, max: 4 }] }])).toEqual([{ setting: 'Limit a', was: 'by thread, 3 in 24 h', became: 'by thread, 4 in 24 h' }])
  })

  it('shows a change of by or of tag, which the count alone would hide', () => {
    const a = { name: 'a', by: 'thread', max: 3, per_hours: 24 }

    expect(rows([{ key: 'limits', was: [a], became: [{ ...a, by: 'caller' }] }])).toEqual([{ setting: 'Limit a', was: 'by thread, 3 in 24 h', became: 'by caller, 3 in 24 h' }])
    expect(rows([{ key: 'limits', was: [a], became: [{ ...a, tag: 'x' }] }])).toEqual([{ setting: 'Limit a', was: 'by thread, 3 in 24 h', became: 'by thread, tagged x, 3 in 24 h' }])
  })

  it('says a limit whose tag is stored empty as tagged ""', () => {
    const a = { name: 'a', by: 'caller', max: 3, per_hours: 24 }

    expect(rows([{ key: 'limits', was: [a], became: [{ ...a, tag: '' }] }])).toEqual([{ setting: 'Limit a', was: 'by caller, 3 in 24 h', became: 'by caller, tagged "", 3 in 24 h' }])
  })

  it("says the month's budget, the currency and the rate, one row each and only what changed", () => {
    expect(rows([{ key: 'budget', was: budget, became: { ...budget, month: 12 } }])).toEqual([{ setting: "The month's budget", was: '10.00 EUR', became: '12.00 EUR' }])
    expect(rows([{ key: 'budget', was: budget, became: { ...budget, usd_rate: 0.95 } }])).toEqual([{ setting: 'What one dollar buys', was: '0.92 EUR', became: '0.95 EUR' }])
    expect(rows([{ key: 'budget', was: budget, became: { ...budget, currency: 'USD' } }])).toEqual([{ setting: "The budget's currency", was: 'EUR', became: 'USD' }])
  })

  it('says a budget set or removed, and takes the currency from the argument when its own is missing', () => {
    expect(rows([{ key: 'budget', was: null, became: budget }])).toEqual([
      { setting: 'The budget', was: 'none', became: '0.50 EUR a day and 10.00 EUR a month, at 0.92 EUR to the dollar' },
    ])
    expect(rows([{ key: 'budget', was: budget, became: null }])[0]).toMatchObject({ became: 'none' })
    expect(rows([{ key: 'budget', was: { day: 1, month: 10, usd_rate: 1 }, became: { day: 2, month: 10, usd_rate: 1 } }], 'USD')).toEqual([{ setting: "The day's budget", was: '1.00 USD', became: '2.00 USD' }])
  })

  it('says the breaker removed and changed', () => {
    const breaker = { failures: 5, window_minutes: 5, rest_minutes: 10 }

    expect(rows([{ key: 'breaker', was: breaker, became: null }])).toEqual([{ setting: 'The breaker', was: '5 failures in 5 min rest it 10 min', became: 'none' }])
    expect(rows([{ key: 'breaker', was: breaker, became: { ...breaker, rest_minutes: 20 } }])).toEqual([
      { setting: 'The breaker', was: '5 failures in 5 min rest it 10 min', became: '5 failures in 5 min rest it 20 min' },
    ])
  })

  it('says the time a run may take', () => {
    expect(rows([{ key: 'time_limit', was: 30, became: 60 }])).toEqual([{ setting: 'The time a run may take', was: '30 s', became: '60 s' }])
    expect(rows([{ key: 'time_limit', was: null, became: 60 }])).toEqual([{ setting: 'The time a run may take', was: 'none', became: '60 s' }])
    expect(rows([{ key: 'time_limit', was: 60, became: null }])).toEqual([{ setting: 'The time a run may take', was: '60 s', became: 'none' }])
  })

  it('says each refused reason that changed, by its text or none', () => {
    expect(rows([{ key: 'refused', was: { rate: 'Too many.' }, became: { rate: 'Slow down.', budget: 'Spent.' } }])).toEqual([
      { setting: 'The words when a limit is reached', was: 'Too many.', became: 'Slow down.' },
      { setting: 'The words when the budget is spent', was: 'none', became: 'Spent.' },
    ])
  })

  it('says a time added, removed and changed', () => {
    const evening = { ...time, name: 'evening' }

    expect(rows([{ key: 'schedules', was: [time], became: [time, evening] }])).toEqual([{ setting: 'Time evening', was: 'none', became: 'on' }])
    expect(rows([{ key: 'schedules', was: [time, { ...evening, on: false }], became: [time] }])).toEqual([{ setting: 'Time evening', was: 'off', became: 'none' }])
    expect(rows([{ key: 'schedules', was: [time], became: [{ ...time, cron: '0 9 * * 1' }] }])).toEqual([
      { setting: 'Time monday-morning', was: '0 8 * * 1, UTC, on', became: '0 9 * * 1, UTC, on' },
    ])
  })

  // Fails without: the key `trigger` said as its mode, and as none where it is absent.
  it("says the trigger's mode, and none where no one had set it or a settings file left it out", () => {
    expect(rows([{ key: 'trigger', was: null, became: mode('on') }])).toEqual([{ setting: 'Trigger', was: 'none', became: 'on' }])
    expect(rows([{ key: 'trigger', was: mode('on'), became: mode('trial') }])).toEqual([{ setting: 'Trigger', was: 'on', became: 'watching only' }])
    expect(rows([{ key: 'trigger', was: mode('off'), became: null }])).toEqual([{ setting: 'Trigger', was: 'off', became: 'none' }])
  })

  // Fails without: the words for another trigger; "on" to "on" would read as no change.
  it('says that the mode it had was for another trigger', () => {
    expect(rows([{ key: 'trigger', was: mode('on', 'b'), became: mode('on') }])).toEqual([{ setting: 'Trigger', was: 'on, for another trigger', became: 'on' }])
  })

  // Fails without: the check of the value's shape before its mode is said.
  it.each([['a mode it does not know', mode('constructor')], ['one key more', { ...mode('on'), since: 1 }], ['a mark that is no text', { ...mode('on'), listens: 1 }], ['a word', 'on']])('shows a trigger with %s as its JSON', (_, became) => {
    expect(rows([{ key: 'trigger', was: null, became }])).toEqual([{ setting: 'trigger', was: 'null', became: JSON.stringify(became) }])
  })

  it('shows a key it cannot say as its JSON, before and after', () => {
    expect(rows([{ key: 'colour', was: { a: 1 }, became: null }])).toEqual([{ setting: 'colour', was: '{"a":1}', became: 'null' }])
    expect(rows([{ key: 'limits', was: 'odd', became: [] }])).toEqual([{ setting: 'limits', was: '"odd"', became: '[]' }])
  })

  it('shows as JSON a change the words cannot tell apart', () => {
    expect(rows([{ key: 'budget', was: budget, became: { ...budget, cap: 3 } }])).toEqual([{ setting: 'budget', was: JSON.stringify(budget), became: JSON.stringify({ ...budget, cap: 3 }) }])
  })

  it('shows as JSON a change of a key the words do not show, even beside one they do', () => {
    const changed = { ...budget, day: 1, cap: 3 }
    const breaker = { failures: 5, window_minutes: 5, rest_minutes: 10, note: 'a' }
    const a = { name: 'a', by: 'thread', max: 3, per_hours: 24, note: 'a' }

    expect(rows([{ key: 'budget', was: budget, became: changed }])).toEqual([{ setting: 'budget', was: JSON.stringify(budget), became: JSON.stringify(changed) }])
    expect(rows([{ key: 'breaker', was: breaker, became: { ...breaker, failures: 6, note: 'b' } }])).toEqual([
      { setting: 'breaker', was: JSON.stringify(breaker), became: JSON.stringify({ ...breaker, failures: 6, note: 'b' }) },
    ])
    expect(rows([{ key: 'limits', was: [a], became: [{ ...a, max: 4, note: 'b' }] }])).toEqual([
      { setting: 'limits', was: JSON.stringify([a]), became: JSON.stringify([{ ...a, max: 4, note: 'b' }]) },
    ])
  })

  it('reads the keys it does not show in any order', () => {
    const was = { day: 0.5, month: 10, currency: 'EUR', usd_rate: 0.92, cap: { a: 1, b: 2 } }
    const became = { cap: { b: 2, a: 1 }, usd_rate: 0.92, currency: 'EUR', month: 10, day: 1 }

    expect(rows([{ key: 'budget', was, became }])).toEqual([{ setting: "The day's budget", was: '0.50 EUR', became: '1.00 EUR' }])
  })

  it('gives a row for each key of a change, in its order', () => {
    expect(rows([{ key: 'time_limit', was: 30, became: 60 }, { key: 'breaker', was: null, became: { failures: 1, window_minutes: 1, rest_minutes: 1 } }])).toHaveLength(2)
  })
})

describe('recentLine', () => {
  it("says the mockup's three lines exactly", () => {
    expect(recentLine(change([{ key: 'budget', was: budget, became: { ...budget, day: 1 } }]))).toBe("the day's budget, 0.50 → 1.00 EUR.")
    expect(recentLine(change([{ key: 'limits', was: [], became: [{ name: 'drafts per caller', by: 'caller', tag: 'draft', max: 5, per_hours: 24 }] }]))).toBe('added the limit drafts per caller.')
    expect(recentLine(change([{ key: 'schedules', was: [time], became: [{ ...time, on: false }] }]))).toBe('the times, monday-morning switched off.')
  })

  it('says removed and changed limits, the budget and the breaker', () => {
    const a = { name: 'a', by: 'thread', max: 3, per_hours: 24 }

    expect(recentLine(change([{ key: 'limits', was: [a], became: [] }]))).toBe('removed the limit a.')
    expect(recentLine(change([{ key: 'limits', was: [a], became: [{ ...a, max: 4 }] }]))).toBe('changed the limit a.')
    expect(recentLine(change([{ key: 'budget', was: null, became: budget }]))).toBe('set the budget.')
    expect(recentLine(change([{ key: 'breaker', was: { failures: 1, window_minutes: 1, rest_minutes: 1 }, became: null }]))).toBe('removed the breaker.')
    expect(recentLine(change([{ key: 'time_limit', was: 30, became: 60 }]))).toBe('the time a run may take, 30 s → 60 s.')
  })

  // Fails without: the trigger's phrases; an absent mode is watching only.
  it.each([
    ['the trigger, turned on.', mode('on')],
    ['the trigger, turned off.', mode('off')],
    ['the trigger, set to watch only.', mode('trial')],
    ['the trigger, set to watch only.', null],
  ])('says "%s" of %j', (line, became) => {
    expect(recentLine(change([{ key: 'trigger', was: mode('on', 'b'), became }]))).toBe(line)
  })

  it('joins the phrases of several changes by "; "', () => {
    const line = recentLine(change([{ key: 'budget', was: budget, became: { ...budget, day: 1 } }, { key: 'time_limit', was: null, became: 60 }]))

    expect(line).toBe("the day's budget, 0.50 → 1.00 EUR; the time a run may take, none → 60 s.")
  })

  it('names a key it cannot say', () => {
    expect(recentLine(change([{ key: 'colour', was: 1, became: 2 }]))).toBe('colour changed.')
  })
})

describe('the chain budget in words', () => {
  // Fails without: a flow whose one fence is a chain budget said to have no fences.
  it('is a fence, and a stored null is none', () => {
    expect(fenceSentences({ chain_budget: 0.5 }).none).toBeNull()
    expect(fenceSentences({ chain_budget: null }).none).not.toBeNull()
  })

  // Fails without: a flow with no fences of its own told that every run asked for is played, where the application's default may refuse one.
  it('does not promise every run where the application sets a chain budget for every flow', () => {
    expect(fenceSentences({}, 2).none).toBe('This flow has no fences of its own: the budget or the depth of the chain a run is in can still refuse it.')
    expect(fenceSentences({}, null).none).toBe('This flow has no fences: every run asked for is played, and nothing it spends is counted against a budget.')
    expect(fenceSentences({ time_limit: 5 }, 2).none).toBeNull()
  })

  // Fails without: the history showing the setting's key and its JSON.
  it.each<[string, number | null, number | null, string, string, string]>([
    ['set', null, 0.5, 'none', '0.50 USD', 'set the chain budget.'],
    ['removed', 0.125, null, '0.125 USD', 'none', 'removed the chain budget.'],
    ['changed', 0.5, 2, '0.50 USD', '2.00 USD', 'the chain budget, 0.50 → 2.00 USD.'],
  ])('says a bound %s', (_, was, became, wasSaid, becameSaid, short) => {
    const one = change([{ key: 'chain_budget', was, became }])

    expect(changeRows(one)).toEqual([{ setting: 'Chain budget', was: wasSaid, became: becameSaid }])
    expect(recentLine(one)).toBe(short)
  })

  // Fails without: a stored value that is no number said as a sum.
  it('shows what it cannot say as its JSON', () => {
    expect(rows([{ key: 'chain_budget', was: '9', became: 1 }])).toEqual([{ setting: 'chain_budget', was: '"9"', became: '1' }])
  })
})
