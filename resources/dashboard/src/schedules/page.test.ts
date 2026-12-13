import { describe, expect, it } from 'vitest'
import type { ScheduleEntry, ScheduleLast, SchedulesFlow } from '../types'
import { agoWords, countsWords, LATE_MS, lastAt, lastReason, noteWords, notOfferedWords, offered, REREAD_MS, rowMissedWords, rowNextWords, rowsOf, signOf, unread } from './page'

const RAN = '2026-12-12T17:48:00+00:00'
const at = (ms: number) => new Date(Date.parse(RAN) + ms).toISOString().replace('.000Z', '+00:00')
const scheduler = (over: Partial<{ known: boolean; ran_at: string | null; now: string }> = {}) => ({ known: true, ran_at: RAN, now: at(40_000), ...over })

describe('the constants', () => {
  it('are three minutes and one minute', () => {
    expect(LATE_MS).toBe(180_000)
    expect(REREAD_MS).toBe(60_000)
  })
})

describe('signOf', () => {
  it('says ran, with how long ago by the server clock', () => {
    expect(signOf({ scheduler: scheduler(), queue: null }, 0)).toEqual({ kind: 'ran', ago: '40 seconds' })
  })

  it('adds the time passed since the read', () => {
    expect(signOf({ scheduler: scheduler(), queue: null }, 20_000)).toEqual({ kind: 'ran', ago: '1 minute' })
  })

  it('says not known before anything else', () => {
    const read = { scheduler: scheduler({ known: false, ran_at: null }), queue: 'The times cannot run on this host.' }

    expect(signOf(read, 9_999_999)).toEqual({ kind: 'unknown' })
  })

  it('says never when the table holds no row', () => {
    expect(signOf({ scheduler: scheduler({ ran_at: null }), queue: 'The queue.' }, 0)).toEqual({ kind: 'never' })
  })

  it('says late with how long ago and when, in UTC', () => {
    const read = { scheduler: scheduler({ ran_at: '2026-12-12T19:48:00+02:00', now: at(720_000) }), queue: null }

    expect(signOf(read, 0)).toEqual({ kind: 'late', ago: '12 minutes', at: '12 Dec 2026 at 17:48 UTC' })
  })

  it('says late before the queue when both hold', () => {
    expect(signOf({ scheduler: scheduler({ now: at(720_000) }), queue: 'The queue.' }, 0).kind).toBe('late')
  })

  it("says the queue's sentence in place of ran, with how long ago", () => {
    expect(signOf({ scheduler: scheduler(), queue: 'The queue.' }, 0)).toEqual({ kind: 'queue', sentence: 'The queue.', ago: '40 seconds' })
  })

  it('is late after 180000 ms and not at 180000', () => {
    // Fails without: the strict comparison against LATE_MS.
    expect(signOf({ scheduler: scheduler({ now: at(180_000) }), queue: null }, 0).kind).toBe('ran')
    expect(signOf({ scheduler: scheduler({ now: at(180_001) }), queue: null }, 0).kind).toBe('late')
    expect(signOf({ scheduler: scheduler({ now: at(179_000) }), queue: null }, 1_001).kind).toBe('late')
  })

  it("never reads the browser's clock: the same read gives the same sign whatever time it is there", () => {
    // Fails without: Date.parse(now) as the server's clock in the age.
    const real = Date.now
    const read = { scheduler: scheduler(), queue: null }

    try {
      Date.now = () => Date.parse(RAN) + 600_000
      expect(signOf(read, 0)).toEqual({ kind: 'ran', ago: '40 seconds' })
      Date.now = () => Date.parse(RAN) - 600_000
      expect(signOf(read, 0)).toEqual({ kind: 'ran', ago: '40 seconds' })
    } finally {
      Date.now = real
    }
  })

  it('counts a tick that is after the read as no age at all', () => {
    expect(signOf({ scheduler: scheduler({ now: at(-5_000) }), queue: null }, 0)).toEqual({ kind: 'ran', ago: '0 seconds' })
  })
})

describe('agoWords', () => {
  it('rounds down to whole units and is singular at one', () => {
    expect(agoWords(0)).toBe('0 seconds')
    expect(agoWords(999)).toBe('0 seconds')
    expect(agoWords(1_000)).toBe('1 second')
    expect(agoWords(40_000)).toBe('40 seconds')
    expect(agoWords(60_000)).toBe('1 minute')
    expect(agoWords(119_000)).toBe('1 minute')
    expect(agoWords(120_000)).toBe('2 minutes')
    expect(agoWords(720_000)).toBe('12 minutes')
    expect(agoWords(3_600_000)).toBe('1 hour')
    expect(agoWords(3 * 3_600_000 + 59 * 60_000)).toBe('3 hours')
    expect(agoWords(86_400_000)).toBe('1 day')
    expect(agoWords(2 * 86_400_000 + 5_000)).toBe('2 days')
  })

  it('never says a negative age', () => {
    expect(agoWords(-5_000)).toBe('0 seconds')
  })
})

const entry = (name: string, over: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name,
  cron: '0 8 * * 1',
  words: 'Every Monday at 08:00',
  timezone: 'Europe/Vilnius',
  on: true,
  last: null,
  next: '2026-12-14T08:00:00+02:00',
  fault: null,
  input: {},
  ...over,
})

const flow = (slug: string, name: string, schedules: ScheduleEntry[], over: Partial<SchedulesFlow> = {}): SchedulesFlow => ({
  slug,
  name,
  active: 1,
  kind: 'trigger.schedule',
  asleep: null,
  stamp: `stamp-${slug}`,
  schedules,
  ...over,
})

// Two next times whose texts sort the other way round from their instants.
const mockup = (): SchedulesFlow[] => [
  flow('invoices', 'Invoices', [entry('weekly', { next: '2026-12-12T18:00:00+02:00' }), entry('overdue', { missed: '2026-12-12T08:00:00+02:00' })]),
  flow('digest', 'Digest', [entry('daily', { next: '2026-12-12T16:30:00+00:00' })]),
  flow('report', 'Report', [entry('quarterly', { on: false, next: null })]),
  flow('old', 'Old', [entry('legacy', { next: null })], { kind: null, asleep: 'Version 3 of this flow does not start at a schedule trigger, so this time starts nothing.' }),
]

describe('rowsOf', () => {
  it('puts what needs a person first, then by next time as instants, then off, then asleep', () => {
    // Fails without: Date.parse in the comparison of next times (the texts sort the other way).
    const rows = rowsOf(mockup(), true)

    expect(rows.map((row) => row.entry.name)).toEqual(['overdue', 'weekly', 'daily', 'quarterly', 'legacy'])
    expect(rows.map((row) => row.group)).toEqual([0, 1, 1, 2, 3])
    expect(rows.map((row) => row.state)).toEqual(['on', 'on', 'on', 'off', 'asleep'])
  })

  // Fails without: the fault asked before the state; one that is off or asleep would stand among those that are well.
  it('puts a time with a fault in the first group too, also when it is off or asleep', () => {
    const fault = 'This time cannot be read.'
    const rows = rowsOf(
      [
        flow('a', 'A', [entry('b', { fault, next: null }), entry('a'), entry('c', { fault, on: false, next: null })]),
        flow('b', 'B', [entry('d', { fault, next: null })], { kind: null, asleep: 'x' }),
      ],
      true,
    )

    expect(rows.map((row) => [row.entry.name, row.group, row.state])).toEqual([['b', 0, 'on'], ['c', 0, 'off'], ['d', 0, 'asleep'], ['a', 1, 'on']])
  })

  it('breaks a tie in next time by the flow name and then the time name', () => {
    const same = '2026-12-14T08:00:00+02:00'
    const flows = [
      flow('z', 'Zeta', [entry('b', { next: same })]),
      flow('a', 'Alpha', [entry('y', { next: same }), entry('x', { next: '2026-12-14T06:00:00+00:00' })]),
    ]

    expect(rowsOf(flows, true).map((row) => `${row.flow.name}/${row.entry.name}`)).toEqual(['Alpha/x', 'Alpha/y', 'Zeta/b'])
  })

  it('orders the rows of a group that has no next time by flow and time name', () => {
    const flows = [flow('b', 'Beta', [entry('t', { on: false, next: null })]), flow('a', 'Alpha', [entry('u', { on: false, next: null }), entry('t', { on: false, next: null })])]

    expect(rowsOf(flows, true).map((row) => `${row.flow.name}/${row.entry.name}`)).toEqual(['Alpha/t', 'Alpha/u', 'Beta/t'])
  })

  it('leaves the order of a time that is on to its names when the queue lets nothing run', () => {
    // Fails without: the use of `plays` in the ordering.
    const flows = [flow('b', 'Beta', [entry('t', { next: '2026-12-12T01:00:00+00:00' })]), flow('a', 'Alpha', [entry('t', { next: '2026-12-12T02:00:00+00:00' })])]

    expect(rowsOf(flows, true).map((row) => row.flow.name)).toEqual(['Beta', 'Alpha'])
    expect(rowsOf(flows, false).map((row) => row.flow.name)).toEqual(['Alpha', 'Beta'])
  })

  it('puts an on time with no next time after those with one', () => {
    const flows = [flow('a', 'Alpha', [entry('never', { next: null }), entry('soon')])]

    expect(rowsOf(flows, true).map((row) => row.entry.name)).toEqual(['soon', 'never'])
  })

  it('has no row for a flow with no time', () => {
    expect(rowsOf([flow('a', 'A', [])], true)).toEqual([])
  })
})

describe('countsWords', () => {
  it("says the mockup's counts", () => {
    expect(countsWords(rowsOf(mockup(), true))).toBe('5 times in 4 flows: 3 on, 1 off, 1 asleep.')
  })

  it('says one time in one flow', () => {
    expect(countsWords(rowsOf([flow('a', 'A', [entry('t')])], true))).toBe('1 time in 1 flow: 1 on.')
  })

  it('leaves out a part whose count is zero', () => {
    const flows = [flow('a', 'A', [entry('t'), entry('u', { on: false, next: null })])]

    expect(countsWords(rowsOf(flows, true))).toBe('2 times in 1 flow: 1 on, 1 off.')
  })

  it('says nothing of no rows', () => {
    expect(countsWords([])).toBe('')
  })
})

describe('offered and unread', () => {
  const lines = (): SchedulesFlow[] => [
    flow('a', 'Old report', [entry('t')], { kind: null, asleep: 'x' }),
    flow('b', 'Invoices', [], { kind: 'trigger.schedule' }),
    flow('c', 'Digest', [entry('t')], { kind: 'trigger.webhook', asleep: 'x' }),
    flow('d', 'Broken', [], { kind: 'trigger.schedule', stamp: '' }),
  ]

  it('offers the flows that start at a schedule trigger and whose times could be read', () => {
    // Fails without: the empty-stamp test in offered().
    expect(offered(lines()).map((one) => one.slug)).toEqual(['b'])
  })

  it('names the flows whose times could not be read', () => {
    expect(unread(lines()).map((one) => one.slug)).toEqual(['d'])
  })

  it('says only the first sentence when every flow is offered', () => {
    expect(notOfferedWords([lines()[1] as SchedulesFlow])).toBe('The flows whose active version starts at a schedule trigger.')
  })

  it('names one flow that is not listed', () => {
    expect(notOfferedWords([lines()[0] as SchedulesFlow])).toBe('The flows whose active version starts at a schedule trigger. One flow is not listed: Old report.')
  })

  it('names two with and, leaving out a flow that starts at a schedule trigger but could not be read', () => {
    expect(notOfferedWords(lines())).toBe('The flows whose active version starts at a schedule trigger. 2 flows are not listed: Old report and Digest.')
  })

  it('leaves out a flow whose times could not be read, wherever it starts: the page names it under the list', () => {
    // Fails without: the empty-stamp test in notOfferedWords().
    const broken = flow('e', 'Broken', [], { kind: 'trigger.manual', stamp: '' })

    expect(notOfferedWords([broken])).toBe('The flows whose active version starts at a schedule trigger.')
    expect(notOfferedWords([lines()[0] as SchedulesFlow, broken])).toBe('The flows whose active version starts at a schedule trigger. One flow is not listed: Old report.')
  })

  // Fails without: the slug beside a name that another of the page's flows has, whether that one is left out or not.
  it('adds the slug to a name that two flows share', () => {
    const asleep = (slug: string, name: string) => flow(slug, name, [entry('t')], { kind: null, asleep: 'x' })

    expect(notOfferedWords([flow('news', 'News', []), asleep('news-2', 'News'), asleep('digest', 'Digest')])).toBe(
      'The flows whose active version starts at a schedule trigger. 2 flows are not listed: News (news-2) and Digest.',
    )
  })

  it('names three or more with commas, and at most five, then how many more', () => {
    const many = (count: number) => Array.from({ length: count }, (_, index) => flow(`s${index}`, `F${index}`, [entry('t')], { kind: null, asleep: 'x' }))
    const first = 'The flows whose active version starts at a schedule trigger. '

    expect(notOfferedWords(many(3))).toBe(`${first}3 flows are not listed: F0, F1 and F2.`)
    expect(notOfferedWords(many(5))).toBe(`${first}5 flows are not listed: F0, F1, F2, F3 and F4.`)
    expect(notOfferedWords(many(9))).toBe(`${first}9 flows are not listed: F0, F1, F2, F3, F4 and 4 more.`)
  })
})

describe('rowNextWords', () => {
  const said = (change: Partial<ScheduleEntry>, over: Partial<SchedulesFlow> = {}, plays = true, said = false) => rowNextWords(rowsOf([flow('f', 'F', [entry('t', change)], over)], plays)[0]!, plays, said)

  it("says the next time by the clock of the time's own zone", () => {
    expect(said({ next: '2026-12-13T07:00:00+02:00' })).toEqual({ words: '13 Dec 2026, 07:00', tone: 'plain' })
  })

  it('says why there is none, asleep first and then off, and no reason of a time that cannot be read: the fault beside it is one', () => {
    const asleep = { kind: null, asleep: 'x' }

    expect(said({ next: null }, asleep)).toEqual({ words: 'None while it is asleep', tone: 'muted' })
    expect(said({ next: null, on: false }, asleep).words).toBe('None while it is asleep')
    expect(said({ next: null, on: false, fault: 'x' })).toEqual({ words: 'None while it is off', tone: 'muted' })
    expect(said({ next: null, fault: 'x' })).toEqual({ words: 'None', tone: 'muted' })
  })

  // Fails without: `plays`, by which a time that never comes is told from one the queue keeps from running.
  it("says a time that never comes in the flow page's words, and not while the queue lets nothing run", () => {
    expect(said({ next: null })).toEqual({ words: 'This time never comes, so it never runs.', tone: 'warn' })
    expect(said({ next: null }, {}, false)).toEqual({ words: 'None while the times cannot run', tone: 'muted' })
  })

  // Fails without: the reason left to the sign only while the sign gives it; "None" alone would stand under a sign that says something else.
  it('says that the times cannot run unless the sign above says it', () => {
    expect(said({ next: null }, {}, false, true)).toEqual({ words: 'None', tone: 'muted' })
    expect(said({ next: null, on: false }, {}, false, true).words).toBe('None while it is off')
  })
})

describe('rowMissedWords', () => {
  // Fails without: the sentence ended before a cause; the sign above may say that the scheduler runs.
  it('says a time that came and started no run by the clock of its own zone, and names no cause', () => {
    expect(rowMissedWords(entry('t', { missed: '2026-12-12T20:30:00+02:00' }))).toBe('A time came and started no run: 12 Dec 2026, 20:30.')
  })

  it('says nothing when the server names none, or no time', () => {
    for (const missed of [null, undefined, 'soon']) {
      expect(rowMissedWords(entry('t', { missed }))).toBeNull()
    }
  })
})

describe('lastAt', () => {
  it("says the day and the time by the digits of the time's own zone, without the year", () => {
    expect(lastAt('2026-12-12T07:00:00+02:00')).toBe('12 Dec, 07:00')
    expect(lastAt(null)).toBe('')
  })
})

describe('lastReason', () => {
  const said = (change: Partial<ScheduleLast>) => lastReason({ id: 1, status: 'done', failure: null, expired: false, at: null, cost_usd: null, called_model: false, ...change })

  it('says why a run failed or was refused, and nothing of any other', () => {
    expect(said({ status: 'refused', failure: 'budget' })).toBe('its budget was spent')
    expect(said({ status: 'failed', failure: 'provider' })).toBe("the model's provider")
    expect(said({ status: 'failed' })).toBe('')
    expect(said({})).toBe('')
  })

  // Fails without: an expired run told apart; its status says Expired, and the reason would say it twice.
  it('says none of a run that reads expired', () => {
    expect(said({ status: 'failed', failure: 'expired', expired: true })).toBe('')
  })
})

describe('noteWords', () => {
  it('says the order of the list, and to one who may set times that a change works at once', () => {
    expect(noteWords(false)).toBe('Times that need you stand first, then the soonest.')
    expect(noteWords(true)).toBe('Times that need you stand first, then the soonest. A change made here works at once, with no new version.')
  })
})
