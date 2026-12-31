import { describe, expect, it, vi } from 'vitest'
import { capitalOrUnknown, chainSum, budgetWords, pathWords, centsText, count, figure, plural, date, day, duration, elapsed, evaluationCost, millionths, money, needs, rate, refusalWords, runCost, runsSentence, shortDate, shortHash, size, spentSum, stateWord, statusWord, timeLeft, unattendedWords, unendedWords, usd, wallClock, clock, stalePageWords, when } from './format'

describe('money', () => {
  it('shows two decimals from a cent up', () => {
    expect(money('2.08')).toBe('2.08 USD')
    expect(money(2.081)).toBe('2.08 USD')
    expect(money('0.01')).toBe('0.01 USD')
  })

  it('shows five decimals under a cent', () => {
    expect(money('0.00014')).toBe('0.00014 USD')
    expect(money('0.004')).toBe('0.00400 USD')
  })

  it('shows zero plainly', () => {
    expect(money('0')).toBe('0 USD')
    expect(money(0)).toBe('0 USD')
    expect(money('0.000000')).toBe('0 USD')
  })

  it('says there is no price for null', () => {
    expect(money(null)).toBe('no price')
  })
})

describe('duration', () => {
  it('shows milliseconds under a second', () => {
    expect(duration(0)).toBe('0 ms')
    expect(duration(420)).toBe('420 ms')
  })

  it('shows seconds under a minute, rounded down', () => {
    expect(duration(3640)).toBe('3.64 s')
    expect(duration(59999)).toBe('59.99 s')
  })

  it('shows minutes from 60 s up', () => {
    expect(duration(60000)).toBe('1 min')
    expect(duration(44 * 60000 + 5000)).toBe('44 min')
  })

  it('shows hours from an hour up', () => {
    expect(duration(72 * 60000)).toBe('1 h 12 min')
    expect(duration(3600000)).toBe('1 h')
  })

  it('is empty for null', () => {
    expect(duration(null)).toBe('')
  })
})

describe('date', () => {
  it('shows a UTC instant', () => {
    expect(date('2026-11-28T08:25:00+00:00')).toBe('28 Nov 2026, 08:25 UTC')
    expect(date('2026-01-05T23:07:59Z')).toBe('5 Jan 2026, 23:07 UTC')
  })

  it('reads an offset as the UTC instant it is', () => {
    expect(date('2026-11-28T10:25:00+02:00')).toBe('28 Nov 2026, 08:25 UTC')
  })

  it('is empty for null', () => {
    expect(date(null)).toBe('')
  })

  it('shows the seconds where asked, and not otherwise', () => {
    // Fails without: the second argument of date().
    expect(date('2026-12-13T10:42:31+00:00', true)).toBe('13 Dec 2026, 10:42:31 UTC')
    expect(date('2026-12-13T10:42:31+00:00', false)).toBe('13 Dec 2026, 10:42 UTC')
    expect(date(null, true)).toBe('')
  })
})

describe('day', () => {
  it('shows the day of a UTC instant', () => {
    expect(day('2026-11-28T08:25:00+00:00')).toBe('28 Nov 2026')
    expect(day('2026-01-05T23:07:59Z')).toBe('5 Jan 2026')
  })

  it('reads an offset as the UTC day it is', () => {
    expect(day('2026-11-28T23:30:00-02:00')).toBe('29 Nov 2026')
  })

  it('is empty for null, and for what is not a date', () => {
    expect(day(null)).toBe('')
    expect(day('soon')).toBe('')
  })
})

describe('needs', () => {
  it('writes a threshold as a percentage, rounded, since it is a setting and not a measure', () => {
    expect(needs(0.9)).toBe('90%')
    expect(needs(0.95)).toBe('95%')
    expect(needs(0.29)).toBe('29%')
    expect(needs(0.875)).toBe('88%')
    expect(needs(1)).toBe('100%')
  })
})

describe('rate', () => {
  it('shows a percentage', () => {
    expect(rate(0.84)).toBe('84%')
    expect(rate(0.9)).toBe('90%')
    expect(rate(0.29)).toBe('29%')
    expect(rate(1)).toBe('100%')
    expect(rate(0)).toBe('0%')
  })

  it('rounds down, so a miss never reads as a pass', () => {
    expect(rate(0.899)).toBe('89%')
  })
})

describe('count', () => {
  it('chooses the noun by the number', () => {
    expect(count(1, 'run')).toBe('1 run')
    expect(count(0, 'run')).toBe('0 runs')
    expect(count(495, 'run')).toBe('495 runs')
  })

  it('separates thousands with a comma', () => {
    expect(count(5461, 'step')).toBe('5,461 steps')
  })
})

describe('statusWord', () => {
  it('words every status by its stored word with a capital, a waiting run and a stored refusal among them', () => {
    expect(statusWord('done')).toBe('Done')
    expect(statusWord('failed')).toBe('Failed')
    expect(statusWord('running')).toBe('Running')
    expect(statusWord('queued')).toBe('Queued')
    expect(statusWord('refused')).toBe('Refused')
  })

  it('shows a status it does not know as its own word, capitalised', () => {
    expect(statusWord('cancelled')).toBe('Cancelled')
    expect(statusWord('x')).toBe('X')
  })

  it('does not leave an empty word', () => {
    expect(statusWord('')).toBe('Unknown')
  })

  it('says Expired of a run that reads expired, whatever its status', () => {
    expect(statusWord('queued', true)).toBe('Expired')
    expect(statusWord('failed', true)).toBe('Expired')
    expect(statusWord('queued')).toBe('Queued')
    expect(statusWord('queued', false)).toBe('Queued')
  })
})

describe('wallClock', () => {
  it('reads the wall clock of the digits, in the zone they carry and not the browser\'s', () => {
    expect(wallClock('2026-12-14T08:00:00+02:00')).toBe('14 Dec 2026, 08:00')
    expect(wallClock('2026-10-25T03:30:00+03:00')).toBe('25 Oct 2026, 03:30')
    expect(wallClock('2026-10-25T03:30:00+02:00')).toBe('25 Oct 2026, 03:30')
    expect(wallClock('2026-12-05T09:00:00-05:00')).toBe('5 Dec 2026, 09:00')
  })

  it('says nothing of what is not an instant with an offset', () => {
    expect(wallClock(null)).toBe('')
    expect(wallClock('')).toBe('')
    expect(wallClock('tomorrow')).toBe('')
    expect(wallClock('2026-13-01T00:00:00+00:00')).toBe('')
  })
})

describe('a run that waits', () => {
  // Fails without: statusWord, unendedWords and runCost know no status Waiting, so a waiting run's cost reads as known.
  it('is named Waiting, says nothing of itself in a line, and has no cost yet', () => {
    expect(statusWord('waiting')).toBe('Waiting')
    expect(unendedWords('waiting')).toBeNull()
    expect(runCost({ status: 'waiting', cost_usd: '0.09', called_model: true })).toEqual({ shown: '', hidden: 'not known yet' })
  })
})

describe('unendedWords', () => {
  it('says whether a run that has not ended runs or waits', () => {
    expect(unendedWords('running')).toBe('This run has not finished.')
    expect(unendedWords('queued')).toBe('This run waits on the queue.')
  })

  it('says nothing of any other status', () => {
    expect(unendedWords('done')).toBeNull()
    expect(unendedWords('failed')).toBeNull()
    expect(unendedWords('refused')).toBeNull()
    expect(unendedWords('')).toBeNull()
  })
})

describe('refusalWords', () => {
  it('says of a refusal that no words were given', () => {
    expect(refusalWords()).toBe('No words were given for this refusal.')
  })
})

describe('usd', () => {
  it('is the number of money, for a column that is headed USD', () => {
    expect(usd('0.00011')).toBe('0.00011')
    expect(usd('2.081')).toBe('2.08')
    expect(usd('0')).toBe('0')
  })

  it('says when there is no price', () => {
    expect(usd(null)).toBe('no price')
  })
})

describe('runsSentence', () => {
  it('says no run matches only when the total is 0', () => {
    expect(runsSentence(0, 0, 1, 1)).toBe('No runs match.')
  })

  it('says nothing when the page has rows', () => {
    expect(runsSentence(120, 50, 1, 3)).toBeNull()
  })

  it('says what is true of a page beyond the last, in the plural', () => {
    expect(runsSentence(120, 0, 99, 3)).toBe('There is no page 99: these runs fill 3 pages.')
  })

  it('says it in the singular for one page', () => {
    expect(runsSentence(5, 0, 2, 1)).toBe('There is no page 2: these runs fill 1 page.')
  })
})

describe('evaluationCost', () => {
  // Fails without: the words that the cost is not whole, said of an evaluation one call of which had no price.
  it('says of a cost that a call of it had no price', () => {
    expect(evaluationCost('0.07', false)).toBe('0.07 USD')
    expect(evaluationCost('0.00412', true)).toBe('0.00412 USD (not whole)')
  })
})

describe('runCost', () => {
  it('shows nothing while the run runs, and tells a screen reader it is not known yet', () => {
    expect(runCost({ status: 'running', cost_usd: null, called_model: true })).toEqual({ shown: '', hidden: 'not known yet' })
    expect(runCost({ status: 'running', cost_usd: '0.5', called_model: true })).toEqual({ shown: '', hidden: 'not known yet' })
  })

  it('shows nothing of a run that waits on the queue, as of one that runs', () => {
    expect(runCost({ status: 'queued', cost_usd: null, called_model: false })).toEqual({ shown: '', hidden: 'not known yet' })
  })

  // Fails without: an expired run that was played, sent on and expired on the queue, said to have called no model.
  it('says of an expired run what an ended one says: its money, or that a call had no price', () => {
    expect(runCost({ status: 'queued', cost_usd: '0.004000', called_model: true, expired: true })).toEqual({ shown: '0.00400 USD', hidden: null })
    expect(runCost({ status: 'failed', cost_usd: null, called_model: true, expired: true })).toEqual({ shown: 'no price', hidden: null })
  })

  it('says none of an expired run, whatever its status: no model was called', () => {
    expect(runCost({ status: 'queued', cost_usd: null, called_model: false, expired: true })).toEqual({ shown: 'none', hidden: 'no model was called' })
    expect(runCost({ status: 'failed', cost_usd: null, called_model: false, expired: true })).toEqual({ shown: 'none', hidden: 'no model was called' })
    expect(runCost({ status: 'queued', cost_usd: null, called_model: false, expired: false })).toEqual({ shown: '', hidden: 'not known yet' })
  })

  it('says none for a refused run, which called no model', () => {
    expect(runCost({ status: 'refused', cost_usd: null, called_model: false })).toEqual({ shown: 'none', hidden: 'no model was called' })
  })

  it('says none for a finished run that called no model', () => {
    expect(runCost({ status: 'done', cost_usd: null, called_model: false })).toEqual({ shown: 'none', hidden: 'no model was called' })
    expect(runCost({ status: 'failed', cost_usd: null, called_model: false })).toEqual({ shown: 'none', hidden: 'no model was called' })
  })

  it('says no price for a model call that had none', () => {
    expect(runCost({ status: 'done', cost_usd: null, called_model: true })).toEqual({ shown: 'no price', hidden: null })
  })

  it('shows the money otherwise', () => {
    expect(runCost({ status: 'done', cost_usd: '0.001059', called_model: true })).toEqual({ shown: '0.00106 USD', hidden: null })
    expect(runCost({ status: 'failed', cost_usd: '0', called_model: false })).toEqual({ shown: '0 USD', hidden: null })
  })
})

describe('stateWord', () => {
  it.each([
    ['draft', 'Draft'],
    ['passed', 'Passed'],
    ['active', 'Active'],
    ['retired', 'Retired'],
    ['archived', 'Archived'],
    ['', 'Unknown'],
  ])('words the state %j as %s', (state, words) => {
    expect(stateWord(state)).toBe(words)
  })
})

describe('capitalOrUnknown', () => {
  // Fails without: the kind of a gate that is null said as nothing.
  it('says Unknown of a null word', () => {
    expect(capitalOrUnknown(null)).toBe('Unknown')
  })
})

describe('budgetWords', () => {
  it('says no budget is set when there is none', () => {
    expect(budgetWords(null)).toBe('No budget is set.')
    expect(budgetWords(undefined)).toBe('No budget is set.')
  })

  it('says the amounts of a budget as the engine stores it, in its currency', () => {
    expect(budgetWords({ day: 5, month: 100, usd_rate: 0.92, currency: 'EUR' })).toBe('Budget: 5 EUR a day, 100 EUR a month.')
    expect(budgetWords({ day: 2.5, month: 1250.75, usd_rate: 1, currency: 'USD' })).toBe('Budget: 2.50 USD a day, 1,250.75 USD a month.')
  })

  it('says only the parts that are set', () => {
    expect(budgetWords({ day: 5, currency: 'EUR' })).toBe('Budget: 5 EUR a day.')
    expect(budgetWords({ month: 100, day: 0, currency: 'EUR' })).toBe('Budget: 100 EUR a month.')
  })

  it.each([[{}], [{ day: 5 }], [{ day: '5', currency: 'EUR' }], [{ day: 5, currency: '' }], ['five'], [[5]], [7]])(
    'says only that a budget is set when it cannot be read: %j',
    (budget) => {
      expect(budgetWords(budget)).toBe('A budget is set.')
    },
  )
})

describe('size', () => {
  it.each([
    [0, '0 KiB'],
    [1, '1 KiB'],
    [1024, '1 KiB'],
    [1025, '2 KiB'],
    [12288, '12 KiB'],
    [2_000_000, '1,954 KiB'],
  ])('says %d bytes as whole KiB, rounded up, at least one unless there is nothing: %s', (bytes, words) => {
    expect(size(bytes)).toBe(words)
  })
})

describe('shortHash', () => {
  it('is the first eight characters of a hash', () => {
    expect(shortHash('1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1c2d3e4f5a6b7c8d9e0f1a2b')).toBe('1a2b3c4d')
  })

  it('is nothing for null and for an empty hash', () => {
    expect(shortHash(null)).toBe('')
    expect(shortHash('')).toBe('')
  })

  it('is a short hash as it is', () => {
    expect(shortHash('1a2b3')).toBe('1a2b3')
  })
})

describe('elapsed', () => {
  it('counts whole seconds under a minute, rounded down', () => {
    expect(elapsed(0)).toBe('0 s')
    expect(elapsed(12999)).toBe('12 s')
    expect(elapsed(59999)).toBe('59 s')
  })

  it('counts minutes and seconds under an hour, and leaves out no seconds', () => {
    expect(elapsed(60000)).toBe('1 min')
    expect(elapsed(65000)).toBe('1 min 5 s')
  })

  it('counts hours and minutes from an hour up', () => {
    expect(elapsed(3600000)).toBe('1 h')
    expect(elapsed(3725000)).toBe('1 h 2 min')
  })
})

describe('clock', () => {
  it('gives the time of day on the browser\'s clock with two digits each', () => {
    expect(clock(new Date(2026, 11, 8, 9, 5, 59))).toBe('09:05')
    expect(clock(new Date(2026, 11, 8, 23, 41))).toBe('23:41')
    expect(clock(new Date(2026, 11, 8, 0, 0))).toBe('00:00')
  })
})

describe('unattendedWords', () => {
  it('says how many unattended runs did not end well since the window\'s first day, as day() writes it', () => {
    // Fails without: unattendedWords() in format.ts.
    expect(unattendedWords(1, '2026-12-02')).toBe("Since 2 Dec 2026, 1 run asked for by a schedule, a webhook, a record, an event, a flow's end, a call from a flow, a mail or an outside agent did not end well.")
    expect(unattendedWords(3, '2026-12-02')).toBe("Since 2 Dec 2026, 3 runs asked for by a schedule, a webhook, a record, an event, a flow's end, a call from a flow, a mail or an outside agent did not end well.")
    expect(unattendedWords(1000, '2026-12-02')).toBe("Since 2 Dec 2026, 1,000 runs asked for by a schedule, a webhook, a record, an event, a flow's end, a call from a flow, a mail or an outside agent did not end well.")
  })
})

describe('stalePageWords', () => {
  it('says when the page was read and that reading it again failed', () => {
    // Fails without: stalePageWords in format.ts.
    expect(stalePageWords(new Date(2026, 11, 8, 10, 42))).toBe('What this page shows was read at 10:42. Reading it again failed, so it may be out of date.')
  })
})

describe('shortDate', () => {
  // Fails without: there is no short form of a date for a box and a list's line.
  it('says an instant in UTC, short, with or without the comma after the day', () => {
    expect(shortDate('2026-12-13T14:20:00Z')).toBe('13 Dec, 14:20')
    expect(shortDate('2026-12-11T09:12:00+00:00', false)).toBe('11 Dec 09:12')
    expect(shortDate('2026-12-13T14:20:00+02:00')).toBe('13 Dec, 12:20')
  })

  // Fails without: a null or unreadable instant would read as "NaN".
  it('says nothing of no instant', () => {
    expect(shortDate(null)).toBe('')
    expect(shortDate('soon')).toBe('')
  })
})

describe('when', () => {
  // Written without a zone, so each is that time on the clock of whatever zone the tests run in.
  const at = new Date('2026-12-14T10:00:00')

  // Fails without: when() in format.ts, which says a kept draft's time as today, yesterday or a date.
  it.each([
    ['same day', '2026-12-14T14:32:00', 'today, 14:32'],
    ['minute past midnight', '2026-12-14T00:01:00', 'today, 00:01'],
    ['the day before', '2026-12-13T16:05:00', 'yesterday, 16:05'],
    ['a minute before midnight', '2026-12-13T23:59:00', 'yesterday, 23:59'],
    ['eight days before', '2026-12-06T09:12:00', '6 Dec, 09:12'],
    ['no instant', 'soon', ''],
  ])('says %s', (_, written, said) => {
    expect(when(written, at)).toBe(said)
  })

  // Fails without: a draft's time read on the browser's day and clock, where they are not those of UTC.
  it.each([
    ['today, when UTC is still on the day before', '2026-12-13T22:30:00Z', '2026-12-14T10:00:00Z', 'today, 00:30'],
    ['a date of its own day and clock', '2026-12-05T22:30:00Z', '2026-12-14T10:00:00Z', '6 Dec, 00:30'],
    // Summer time begins on 29 March and ends on 25 October: the days between are 23 and 25 hours long.
    ['yesterday, 23 hours back over the change to summer time', '2026-03-28T21:30:00Z', '2026-03-29T20:30:00Z', 'yesterday, 23:30'],
    ['yesterday, 48 hours back over the change from it', '2026-10-23T21:30:00Z', '2026-10-25T21:30:00Z', 'yesterday, 00:30'],
  ])('says in Vilnius %s', (_, written, now, said) => {
    vi.stubEnv('TZ', 'Europe/Vilnius')

    try {
      expect(when(written, new Date(now))).toBe(said)
    } finally {
      vi.unstubAllEnvs()
    }
  })
})

describe('timeLeft', () => {
  const now = Date.parse('2026-12-11T10:00:00Z')

  // Fails without: the box has no way to say how long is left.
  it('says the largest whole unit, rounded down', () => {
    expect(timeLeft('2026-12-13T14:20:00Z', now)).toBe('2 days')
    expect(timeLeft('2026-12-12T10:00:00Z', now)).toBe('1 day')
    expect(timeLeft('2026-12-11T15:59:00Z', now)).toBe('5 hours')
    expect(timeLeft('2026-12-11T11:00:00Z', now)).toBe('1 hour')
    expect(timeLeft('2026-12-11T10:12:30Z', now)).toBe('12 minutes')
    expect(timeLeft('2026-12-11T10:01:00Z', now)).toBe('1 minute')
    expect(timeLeft('2026-12-11T10:00:30Z', now)).toBe('less than a minute')
  })

  // Fails without: a limit that has passed would be shown as time left.
  it('is null once the instant has passed, and for none', () => {
    expect(timeLeft('2026-12-11T10:00:00Z', now)).toBeNull()
    expect(timeLeft('2026-12-11T07:00:00Z', now)).toBeNull()
    expect(timeLeft(null, now)).toBeNull()
  })
})

// Fails without: plural counting the noun by the number, with the plain number shown and an s for the many when none is given.
it('chooses the noun by the number, the number as it is', () => {
  expect(plural(1, 'run')).toBe('1 run')
  expect(plural(0, 'run')).toBe('0 runs')
  expect(plural(2, 'child', 'children')).toBe('2 children')
  expect(plural(5461, 'step')).toBe('5461 steps')
})

// Fails without: figure writing a number without the comma between thousands, as every count on a page does.
it('writes a number with a comma between thousands', () => {
  expect(figure(5461)).toBe('5,461')
  expect(figure(12)).toBe('12')
})

// Fails without: centsText writing the cents without two digits, where 5 cents would read 0.5.
it('writes whole cents as an amount with two decimals', () => {
  expect(centsText(1234)).toBe('12.34')
  expect(centsText(5)).toBe('0.05')
  expect(centsText(100)).toBe('1.00')
})

describe('pathWords', () => {
  it('joins the keys down to a value', () => {
    expect(pathWords(['options', 'effort'])).toBe('options › effort')
    expect(pathWords(['instructions'])).toBe('instructions')
  })

  it('keeps a key that holds a dot as one segment', () => {
    expect(pathWords(['a.b', 'c'])).toBe('a.b › c')
  })
})

describe('chainSum', () => {
  // Fails without: a bound rounded to cents, or written with other zeros than the server's Chain::usd().
  it.each<[string | number, string]>([
    [0.5, '0.50'],
    [0.125, '0.125'],
    [2, '2.00'],
    ['0.0142', '0.0142'],
    [0.5021, '0.5021'],
  ])('writes %s as %s', (usd, text) => {
    expect(chainSum(usd)).toBe(text)
  })
})

describe('millionths', () => {
  // Fails without: the digits past the sixth rounded, as Chain::millionths() of the server rounds them.
  it.each<[string | number, number]>([
    ['0.0000019', 2],
    ['0.0000014', 1],
    [0.1 + 0.2, 300_000],
  ])('reads %s as %s', (usd, whole) => {
    expect(millionths(usd)).toBe(whole)
  })
})

describe('spentSum', () => {
  // Fails without: five decimals always, and a sum rounded down, so that it is never said to have reached a budget it has not.
  it.each<[string, string]>([
    ['0.0142', '0.01420'],
    ['0.5', '0.50000'],
    ['0', '0.00000'],
    ['12.345678', '12.34567'],
    ['0.499999', '0.49999'],
  ])('writes %s as %s', (usd, text) => {
    expect(spentSum(usd)).toBe(text)
  })
})
