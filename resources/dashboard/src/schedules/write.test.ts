import { describe, expect, it } from 'vitest'
import { NO_ANSWERS } from '../testing'
import type { FlowTrigger, ScheduleEntry } from '../types'
import { checkOutcome, entriesOf, saveOutcome, savedWords, scheduleBody, TIME, withEntry, type Entry } from './write'

const NONE = { name: [], cron: [], timezone: [], input: [], on: [] }
const STALE = 'The times of this flow have been changed since the page read them. They have been read again: save again to put this time among them as they are now.'

const entry = (over: Partial<Entry> = {}): Entry => ({ name: 'monday-morning', cron: '0 8 * * 1', timezone: 'Europe/Vilnius', input: { text: 'Hi' }, on: true, ...over })

describe('the words of a time', () => {
  it("are the plan's, exactly", () => {
    expect(TIME.add).toBe('Add a time')
    expect(TIME.edit).toBe('Edit')
    expect(TIME.heading('decide')).toBe('A time of decide')
    expect(TIME.name).toBe('Name')
    expect(TIME.nameHelp).toBe('Letters, digits, - and _. Its last run is shown by this name.')
    expect(TIME.repeats).toBe('Repeats')
    expect([TIME.every.day, TIME.every.week, TIME.every.month, TIME.every.cron]).toEqual(['Every day', 'Every week', 'Every month', 'As a cron expression'])
    expect(TIME.at).toBe('At')
    expect(TIME.on).toBe('On')
    expect(TIME.days).toEqual(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'])
    expect(TIME.dayOfMonth).toBe('On day')
    expect(TIME.dayOfMonthHelp).toBe('A month without this day is skipped.')
    expect(TIME.cron).toBe('Cron expression')
    expect(TIME.cronHelp).toBe('Five fields: minute, hour, day of the month, month, day of the week.')
    expect(TIME.zone).toBe('By the clock of')
    expect(TIME.keptAs).toBe('Kept as')
    expect(TIME.reading).toBe('Reading its next times…')
    expect(TIME.unread).toBe('Its next times could not be read.')
    expect(TIME.noDay).toBe('Choose at least one day.')
    expect(TIME.switch).toBe('This time is on')
    expect(TIME.save).toBe('Save the time')
    expect(TIME.saving).toBe('Saving…')
    expect(TIME.cancel).toBe('Cancel')
    expect(TIME.notAllowed).toBe("You may not set this flow's times.")
    expect(TIME.stale).toBe(STALE)
    expect(TIME.leaveQuestion).toBe('Leave without saving? Your edits to this time are not stored.')
    expect(TIME.saved('weekly')).toBe('weekly is saved.')
    expect(TIME.unknownZone('Europe/Kiev')).toBe('Europe/Kiev (not known on this host)')
    expect(TIME.fieldsOf(5)).toBe('The fields are those version 5 names, the newest version of the flow.')
    expect(TIME.runsNow(4)).toBe('Version 4, the active one, runs this time now.')
  })
})

describe('the list of times', () => {
  const stored = (over: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
    name: 'a', cron: '0 8 * * *', words: 'Every day at 08:00', timezone: 'UTC', on: false, last: null, next: null, fault: null, input: { text: 'x' }, ...over,
  })

  it('keeps the five keys of each entry, in order, and the order of the list', () => {
    const trigger = { schedules: [stored({ name: 'b', input: {} }), stored({ name: 'a', input: null })] } as unknown as FlowTrigger
    const list = entriesOf(trigger)

    expect(list).toEqual([
      { name: 'b', cron: '0 8 * * *', timezone: 'UTC', input: {}, on: false },
      { name: 'a', cron: '0 8 * * *', timezone: 'UTC', input: null, on: false },
    ])
    expect(Object.keys(list[0]!)).toEqual(['name', 'cron', 'timezone', 'input', 'on'])
  })

  it("replaces the entry whose name, lowered, is the original's lowered, where it stands", () => {
    const list = [entry({ name: 'first' }), entry({ name: 'Monday-Morning' }), entry({ name: 'last' })]
    const moved = entry({ name: 'monday', cron: '0 9 * * 1' })

    expect(withEntry(list, 'monday-morning', moved)).toEqual([list[0], moved, list[2]])
    expect(list[1]!.name).toBe('Monday-Morning')
  })

  it('appends a new entry, and one whose original has gone', () => {
    const list = [entry({ name: 'first' })]
    const added = entry({ name: 'weekly' })

    expect(withEntry(list, null, added)).toEqual([list[0], added])
    expect(withEntry(list, 'gone', added)).toEqual([list[0], added])
    expect(list).toHaveLength(1)
  })

  it('makes the body of a save from the list and the stamp the page read', () => {
    expect(scheduleBody([entry()], 'a'.repeat(64))).toEqual({ schedules: [entry()], stamp: 'a'.repeat(64) })
  })
})

describe('saveOutcome', () => {
  // Fails without: a stamp that is no string read as none, and an empty one kept as it came.
  it('reads the stamp of a saved body only when it is a string', () => {
    expect([{ stamp: '' }, { stamp: 3 }, {}, [], null].map((body) => saveOutcome(200, body, 0).stamp)).toEqual(['', null, null, null, null])
  })

  it('is saved on a 200, with its stamp', () => {
    expect(saveOutcome(200, { saved: true, stamp: 'b'.repeat(64) }, 0)).toEqual({ saved: true, fields: NONE, inputs: {}, alert: null, stale: false, stamp: 'b'.repeat(64), application: [], warnings: [] })
  })

  it("says a 422's problems of the place asked under their fields, the place taken off", () => {
    const body = {
      message: 'The times have problems.',
      problems: {
        1: { name: ['settings.schedules.1.name must be letters, digits, - and _'], cron: ['settings.schedules.1.cron must be five fields'] },
      },
    }
    const outcome = saveOutcome(422, body, 1)

    expect(outcome.saved).toBe(false)
    expect(outcome.fields).toEqual({ ...NONE, name: ['name must be letters, digits, - and _'], cron: ['cron must be five fields'] })
    expect(outcome.alert).toBeNull()
    expect(outcome.stale).toBe(false)
    expect(outcome.stamp).toBeNull()
  })

  it("says the problems of another place in the alert, as they stand, with the asked place's fields empty", () => {
    const body = { message: 'The times have problems.', problems: { 1: { name: ['settings.schedules.1.name is taken'], entry: ['settings.schedules.1 must be an object'] } } }
    const outcome = saveOutcome(422, body, 0)

    expect(outcome.fields).toEqual(NONE)
    expect(outcome.alert).toBe('settings.schedules.1.name is taken settings.schedules.1 must be an object')
  })

  // Fails without: the input's sentences read by the field's path; they would stand in the alert, under no field of the form.
  it("says a 422's problems of the input's fields by their paths, and the input's own under the input", () => {
    const body = { message: 'The times have problems.', problems: { 1: { 'input.order': ['order is required'], 'input.notice.title': ['notice.title is required'], input: ['settings.schedules.1.input must be an object'] } } }
    const outcome = saveOutcome(422, body, 1)

    expect(outcome.inputs).toEqual({ order: ['order is required'], 'notice.title': ['notice.title is required'] })
    expect(outcome.fields).toEqual({ ...NONE, input: ['input must be an object'] })
    expect(outcome.alert).toBeNull()
  })

  // Fails without: an input field's sentences kept under its path as an own key, where an assignment to __proto__ sets the prototype.
  it("says a 422's problems of an input field named __proto__ under that name", () => {
    const body = { message: 'The times have problems.', problems: JSON.parse('{"0":{"input.__proto__":["__proto__ must be a text"]}}') as unknown }
    const outcome = saveOutcome(422, body, 0)

    expect(JSON.stringify(outcome.inputs)).toBe('{"__proto__":["__proto__ must be a text"]}')
  })

  // Fails without: the warnings of a 200 read, so a time the active version refuses would be saved without a word.
  it("gives a 200's warnings of the place asked", () => {
    const warning = "Version 2, which runs now, does not take this: order is required. This time's runs are refused until version 3 is activated."

    expect(saveOutcome(200, { saved: true, stamp: 'z', warnings: { 1: [warning] } }, 1).warnings).toEqual([warning])
    expect(saveOutcome(200, { saved: true, stamp: 'z', warnings: { 1: [warning] } }, 0).warnings).toEqual([])
  })

  it("says a problem of the entry itself, which is of no field, in the alert", () => {
    const outcome = saveOutcome(422, { problems: { 0: { entry: ['settings.schedules.0 must be an object'], on: ['settings.schedules.0.on must be true or false'] } } }, 0)

    expect(outcome.fields).toEqual({ ...NONE, on: ['on must be true or false'] })
    expect(outcome.alert).toBe('settings.schedules.0 must be an object')
  })

  it('says the list-level, stamp and settings sentences in the alert as they stand', () => {
    expect(saveOutcome(422, { problems: { schedules: ['settings.schedules must hold at most 50 entries'] } }, 0).alert).toBe('settings.schedules must hold at most 50 entries')
    expect(saveOutcome(422, { problems: { stamp: ['stamp must be the stamp the page read'] } }, 0).alert).toBe('stamp must be the stamp the page read')
    expect(saveOutcome(422, { message: 'The flow\'s other settings have problems.', problems: { settings: ['settings.limits.depth must be a number'] } }, 0).alert).toBe(
      'settings.limits.depth must be a number',
    )
  })

  it("says the application's refusal by its message, and its sentences apart, to stand above the fields", () => {
    const body = { message: 'The application refused these times.', problems: { application: ['assistant needs monday-morning on.', 'Ask the site first.'] } }
    const outcome = saveOutcome(422, body, 0)

    expect(outcome.saved).toBe(false)
    expect(outcome.alert).toBe('The application refused these times.')
    expect(outcome.application).toEqual(['assistant needs monday-morning on.', 'Ask the site first.'])
    expect(outcome.fields).toEqual(NONE)
    expect(outcome.stale).toBe(false)
  })

  it("says the application's refusal in its own words when the answer has no message", () => {
    expect(saveOutcome(422, { problems: { application: ['No.'] } }, 0)).toMatchObject({ alert: 'The application refused these times.', application: ['No.'] })
  })

  it('has no sentence of the application on any other answer', () => {
    expect(saveOutcome(422, { problems: { 0: { name: ['settings.schedules.0.name is taken'] } } }, 0).application).toEqual([])
    expect(saveOutcome(403, null, 0).application).toEqual([])
  })

  it('says the message when nothing is named, and a sentence of its own when there is none', () => {
    expect(saveOutcome(422, { message: 'The body must be a JSON object.' }, 0).alert).toBe('The body must be a JSON object.')
    expect(saveOutcome(422, null, 0).alert).toBe('The time could not be saved.')
  })

  it('is stale on a 409, which says the times were read again', () => {
    expect(saveOutcome(409, { message: 'The times of this flow have been changed since the page read them: read them again.' }, 0)).toEqual({
      saved: false, fields: NONE, inputs: {}, alert: STALE, stale: true, stamp: null, application: [], warnings: [],
    })
  })

  it('says a refusal of the ability, of a session that has ended, and of a flow that is gone', () => {
    expect(saveOutcome(403, null, 0).alert).toBe("You may not set this flow's times.")
    expect(saveOutcome(401, null, 0).alert).toBe('Your session has ended: reload the page to save.')
    expect(saveOutcome(419, null, 0).alert).toBe('Your session has ended: reload the page to save.')
    expect(saveOutcome(404, { message: 'Not found.' }, 0).alert).toBe('The flow is no longer here.')
  })

  it("says the server's sentence of a 413 and a 415, and its own of any other answer", () => {
    expect(saveOutcome(413, { message: 'The body is larger than 262144 bytes.' }, 0).alert).toBe('The body is larger than 262144 bytes.')
    expect(saveOutcome(415, { message: 'The body must be JSON.' }, 0).alert).toBe('The body must be JSON.')
    expect(saveOutcome(413, null, 0).alert).toBe('The time could not be saved.')
    expect(saveOutcome(429, { message: 'Too Many Attempts.' }, 0).alert).toBe('The time could not be saved.')
  })

  // Fails without: a save that got no answer said as one that may have been made.
  it('says of a save with no answer that it may have been made', () => {
    for (const [status, body] of NO_ANSWERS) {
      expect(saveOutcome(status, body, 0), `${status}`).toEqual({
        saved: false, fields: NONE, inputs: {}, alert: "No answer came: the time may have been saved. Look at the flow's times before saving it again.", stale: false, stamp: null, application: [], warnings: [],
      })
    }
  })
})

describe('checkOutcome', () => {
  it("is the check of a 200, with the problems of each field and PHP's zones", () => {
    const body = { words: 'Every Monday at 08:00.', next: ['2026-12-14T08:00:00+02:00'], problems: {}, timezones: ['UTC', 'Europe/Vilnius'] }

    expect(checkOutcome(200, body)).toEqual({ words: 'Every Monday at 08:00.', next: ['2026-12-14T08:00:00+02:00'], problems: { cron: [], timezone: [] }, timezones: ['UTC', 'Europe/Vilnius'] })
    expect(checkOutcome(200, { ...body, words: null, problems: { cron: ['cron must be five fields'] } })?.problems).toEqual({ cron: ['cron must be five fields'], timezone: [] })
  })

  it('is null for any other answer, and for a body that is none', () => {
    expect(checkOutcome(500, null)).toBeNull()
    expect(checkOutcome(415, { message: 'The body must be JSON.' })).toBeNull()
    expect(checkOutcome(500, { words: null, next: [], problems: {}, timezones: ['UTC'] })).toBeNull()
    expect(checkOutcome(200, null)).toBeNull()
    expect(checkOutcome(200, { words: null })).toBeNull()
  })
})

describe('savedWords', () => {
  // Fails without: the warnings said with the save; the person would not learn that the time's runs are refused.
  it('says the time is saved, then each warning of its save', () => {
    expect(savedWords('weekly', [])).toBe('weekly is saved.')
    expect(savedWords('weekly', ['Version 2, which runs now, does not take this: order is required.'])).toBe('weekly is saved. Version 2, which runs now, does not take this: order is required.')
  })
})
