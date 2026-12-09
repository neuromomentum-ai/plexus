import { describe, expect, it } from 'vitest'
import type { Entry } from './schedules/write'
import { deleteTimeWords, saidOf, switched, switchWords, without, writeOutcome } from './triggerWrite'

const entry = (name: string, over: Partial<Entry> = {}): Entry => ({ name, cron: '0 8 * * 1', timezone: 'Europe/Vilnius', input: { text: 'Hi' }, on: true, ...over })
const list = (): Entry[] => [entry('monday-morning'), entry('month-end', { cron: '0 9 L * *', on: false, input: null }), entry('Monday-Morning-2')]

describe('switched', () => {
  it("turns over the one entry's on by its exact name, and moves nothing else", () => {
    const before = list()
    const after = switched(before, 'month-end')

    expect(after.map((one) => one.on)).toEqual([true, true, true])
    expect(after[1]).toEqual({ ...before[1], on: true })
    expect(after[0]).toEqual(before[0])
    expect(after[2]).toEqual(before[2])
    expect(before[1]?.on).toBe(false)
    expect(switched(before, 'monday-morning').map((one) => one.on)).toEqual([false, false, true])
    expect(switched(before, 'MONTH-END')).toEqual(before)
  })
})

describe('without', () => {
  it('leaves out the entry of that exact name, the others as they were and in their order', () => {
    expect(without(list(), 'month-end').map((one) => one.name)).toEqual(['monday-morning', 'Monday-Morning-2'])
    expect(without(list(), 'nothing')).toEqual(list())
  })
})

describe('the words of a delete and a switch', () => {
  it("are the plan's, exactly", () => {
    expect(deleteTimeWords('month-end')).toEqual({
      heading: 'Delete the time month-end?',
      text: 'It runs no more. The runs it started stay on the runs page. This cannot be undone.',
      button: 'Delete the time',
      keep: 'Keep it',
    })
    expect(switchWords(entry('monday-morning'))).toEqual({ button: 'Switch off', label: 'Switch off the time monday-morning' })
    expect(switchWords(entry('monday-morning', { on: false }))).toEqual({ button: 'Switch on', label: 'Switch on the time monday-morning' })
  })

  it('say what was done', () => {
    expect(saidOf('off', 'monday-morning')).toBe('monday-morning is off.')
    expect(saidOf('on', 'monday-morning')).toBe('monday-morning is on.')
    expect(saidOf('deleted', 'monday-morning')).toBe('monday-morning is deleted.')
  })
})

describe('writeOutcome', () => {
  it('is done on a 200, with the stamp', () => {
    expect(writeOutcome(200, { stamp: 'abc' })).toEqual({ done: true, stamp: 'abc', stale: false, alert: null })
    expect(writeOutcome(200, null)).toEqual({ done: true, stamp: null, stale: false, alert: null })
  })

  it('is stale on a 409, and says nothing was changed', () => {
    expect(writeOutcome(409, {})).toEqual({
      done: false,
      stamp: null,
      stale: true,
      alert: 'The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.',
    })
  })

  it("says a 422's problems joined, else its message", () => {
    const problems = { 0: { cron: ['settings.schedules.0.cron is not a cron expression.'] }, 2: { name: ['settings.schedules.2.name is taken.'] } }

    expect(writeOutcome(422, { message: 'No.', problems }).alert).toBe('settings.schedules.0.cron is not a cron expression. settings.schedules.2.name is taken.')
    expect(writeOutcome(422, { message: 'The settings are not valid.' }).alert).toBe('The settings are not valid.')
    expect(writeOutcome(422, null).alert).toBe('The times could not be saved.')
  })

  it("says the application's refusal in its sentence before the application's own", () => {
    const body = { message: 'The application refused these times.', problems: { application: ['No times on Sunday.', 'At most two times.'] } }

    expect(writeOutcome(422, body).alert).toBe('The application refused these times. No times on Sunday. At most two times.')
    expect(writeOutcome(422, { problems: { application: ['No times on Sunday.'] } }).alert).toBe('The application refused these times. No times on Sunday.')
  })

  it('says the refusals and the failures', () => {
    expect(writeOutcome(403, null).alert).toBe("You may not set this flow's times.")
    expect(writeOutcome(401, null).alert).toBe('Your session has ended: reload the page to save.')
    expect(writeOutcome(419, null).alert).toBe('Your session has ended: reload the page to save.')
    expect(writeOutcome(500, null)).toEqual({ done: false, stamp: null, stale: false, alert: 'The times could not be saved.' })
    expect(writeOutcome(0, null).alert).toBe('The times could not be saved.')
  })
})
