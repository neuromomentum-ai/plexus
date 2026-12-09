import { describe, expect, it } from 'vitest'
import { NEVER_WORDS } from '../trigger'
import { cronFor, cronOf, nextWords, pickedOf, type Picked } from './cron'

const DEFAULTS = { at: '08:00', days: [1], dayOfMonth: 1, cron: '' }
const picked = (over: Partial<Picked>): Picked => ({ repeats: 'day', ...DEFAULTS, ...over })

describe('pickedOf', () => {
  it('reads an expression the pickers write', () => {
    expect(pickedOf('0 8 * * *')).toEqual(picked({ repeats: 'day', at: '08:00' }))
    expect(pickedOf('05 08 * * *')).toEqual(picked({ repeats: 'day', at: '08:05' }))
    expect(pickedOf('0 8 * * 1')).toEqual(picked({ repeats: 'week', days: [1] }))
    expect(pickedOf('0 8 * * 1,4')).toEqual(picked({ repeats: 'week', days: [1, 4] }))
    expect(pickedOf('0 8 * * 1-5')).toEqual(picked({ repeats: 'week', days: [1, 2, 3, 4, 5] }))
    expect(pickedOf('0 8 * * 0')).toEqual(picked({ repeats: 'week', days: [7] }))
    expect(pickedOf('0 8 * * 7')).toEqual(picked({ repeats: 'week', days: [7] }))
    expect(pickedOf('0 8 * * 0-6')).toEqual(picked({ repeats: 'day' }))
    expect(pickedOf('0 7 1 * *')).toEqual(picked({ repeats: 'month', at: '07:00', dayOfMonth: 1 }))
    expect(pickedOf('0 7 31 * *')).toEqual(picked({ repeats: 'month', at: '07:00', dayOfMonth: 31 }))
  })

  it('leaves what the pickers cannot say as an expression, with the other pickers at their defaults', () => {
    for (const cron of ['*/5 * * * *', '0 9-17 * * *', '0 8 * * MON', '0 8 1 * 1', '0 8 * 1 *', '0,30 8 * * *', '0 24 * * *', '0 8 32 * *', '0 8 * * 8', '0  8 * * *']) {
      expect(pickedOf(cron), cron).toEqual(picked({ repeats: 'cron', cron }))
    }
  })
})

describe('cronOf', () => {
  it('writes each kind of picker', () => {
    expect(cronOf(picked({ repeats: 'day' }))).toBe('0 8 * * *')
    expect(cronOf(picked({ repeats: 'day', at: '09:30' }))).toBe('30 9 * * *')
    expect(cronOf(picked({ repeats: 'week', days: [1, 7] }))).toBe('0 8 * * 0,1')
    expect(cronOf(picked({ repeats: 'week', days: [1, 2, 3, 4, 5, 6, 7] }))).toBe('0 8 * * *')
    expect(cronOf(picked({ repeats: 'month', at: '07:00', dayOfMonth: 31 }))).toBe('0 7 31 * *')
    expect(cronOf(picked({ repeats: 'cron', cron: '  */5 * * * *  ' }))).toBe('*/5 * * * *')
  })

  it('is null for a week with no day and for a clock that is no HH:MM', () => {
    expect(cronOf(picked({ repeats: 'week', days: [] }))).toBeNull()
    expect(cronOf(picked({ repeats: 'day', at: '8:00' }))).toBeNull()
    expect(cronOf(picked({ repeats: 'day', at: '' }))).toBeNull()
    expect(cronOf(picked({ repeats: 'day', at: '24:00' }))).toBeNull()
    expect(cronOf(picked({ repeats: 'day', at: '08:60' }))).toBeNull()
  })

  it('round-trips every picker the table lists', () => {
    const rows = [
      picked({ repeats: 'day', at: '08:05' }),
      picked({ repeats: 'week', days: [1, 4] }),
      picked({ repeats: 'week', days: [7] }),
      picked({ repeats: 'week', days: [1, 2, 3, 4, 5, 6] }),
      picked({ repeats: 'month', at: '23:59', dayOfMonth: 31 }),
      picked({ repeats: 'cron', cron: '0 9-17 * * *' }),
    ]

    for (const row of rows) {
      expect(pickedOf(cronOf(row)!), JSON.stringify(row)).toEqual(row)
    }
  })
})

describe('cronFor', () => {
  it('keeps the stored expression when the pickers are as it gave them', () => {
    expect(cronFor(pickedOf('0 8 * * 1-5'), '0 8 * * 1-5')).toBe('0 8 * * 1-5')
    expect(cronFor(pickedOf('05 08 * * *'), '05 08 * * *')).toBe('05 08 * * *')
    expect(cronFor(pickedOf('0 9-17 * * *'), '0 9-17 * * *')).toBe('0 9-17 * * *')
  })

  it('writes the pickers once they are changed, and for a time with no stored one', () => {
    expect(cronFor(picked({ repeats: 'week', days: [1, 2, 3, 4] }), '0 8 * * 1-5')).toBe('0 8 * * 1,2,3,4')
    expect(cronFor(picked({ repeats: 'week', days: [1] }), null)).toBe('0 8 * * 1')
    expect(cronFor(picked({ repeats: 'week', days: [] }), '0 8 * * 1-5')).toBeNull()
  })
})

describe('nextWords', () => {
  it('says three times that share their clock and year with their weekdays', () => {
    expect(nextWords(['2026-12-14T08:00:00+02:00', '2026-12-21T08:00:00+02:00', '2026-12-28T08:00:00+02:00'])).toBe(
      'Its next three: Mon 14 Dec, Mon 21 Dec and Mon 28 Dec 2026, each at 08:00.',
    )
  })

  it("reckons the weekday from the date's digits, not through a zone", () => {
    expect(nextWords(['2026-12-14T00:30:00+02:00', '2026-12-21T00:30:00+02:00', '2026-12-28T00:30:00+02:00'])).toBe(
      'Its next three: Mon 14 Dec, Mon 21 Dec and Mon 28 Dec 2026, each at 00:30.',
    )
  })

  it('says each time whole when the clock, the offset or the year differs', () => {
    expect(nextWords(['2026-12-14T08:00:00+02:00', '2026-12-15T09:00:00+02:00', '2026-12-16T08:00:00+02:00'])).toBe(
      'Its next three: 14 Dec 2026, 08:00; 15 Dec 2026, 09:00 and 16 Dec 2026, 08:00.',
    )
    expect(nextWords(['2026-10-25T03:30:00+03:00', '2026-10-26T03:30:00+02:00', '2026-10-27T03:30:00+02:00'])).toBe(
      'Its next three: 25 Oct 2026, 03:30; 26 Oct 2026, 03:30 and 27 Oct 2026, 03:30.',
    )
    expect(nextWords(['2026-12-31T08:00:00+02:00', '2027-01-01T08:00:00+02:00', '2027-01-02T08:00:00+02:00'])).toBe(
      'Its next three: 31 Dec 2026, 08:00; 1 Jan 2027, 08:00 and 2 Jan 2027, 08:00.',
    )
  })

  it('says one time, and never', () => {
    expect(nextWords(['2027-01-01T07:00:00+02:00'])).toBe('Its next time: 1 Jan 2027, 07:00.')
    expect(nextWords([])).toBe(NEVER_WORDS)
  })
})
