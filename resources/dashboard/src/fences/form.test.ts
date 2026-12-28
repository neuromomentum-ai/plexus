import { describe, expect, it } from 'vitest'
import type { Fences } from '../types'
import { afterReadAgain, fencesOutcome, newLimit, toForm, toSettings } from './form'
import { NO_ANSWERS } from '../testing'

const read = (): Fences => ({
  limits: [
    { name: 'hourly', by: 'caller', tag: 'chat', max: 20, per_hours: 24, note: 'kept' },
    { name: 'per-thread', by: 'thread', max: 5, per_hours: 1 },
  ],
  budget: { day: 1, month: 10.5, currency: 'EUR', usd_rate: 0.92, cap: 'kept' },
  breaker: { failures: 5, window_minutes: 5, rest_minutes: 10, extra: [1] },
  time_limit: 30,
  refused: { rate: 'Too many.', budget: 'Spent.' },
})

describe('toForm and toSettings', () => {
  it('give back what they read, a key the form does not show included', () => {
    expect(toSettings(toForm(read()), read())).toEqual(read())
  })

  it('shows numbers as text and each refused reason in its own field', () => {
    const form = toForm(read())

    expect(form.limits[0]).toMatchObject({ name: 'hourly', by: 'caller', tag: 'chat', max: '20', per_hours: '24' })
    expect(form.budget).toMatchObject({ on: true, day: '1', month: '10.5', currency: 'EUR', usd_rate: '0.92' })
    expect(form.breaker).toMatchObject({ on: true, failures: '5', window_minutes: '5', rest_minutes: '10' })
    expect(form.time_limit).toBe('30')
    expect(form.refused).toEqual({ rate: 'Too many.', budget: 'Spent.', resting: '', unpriced: '' })
  })

  it('reads settings with nothing set as an empty form', () => {
    const form = toForm({})

    expect(form.limits).toEqual([])
    expect(form.budget.on).toBe(false)
    expect(form.breaker.on).toBe(false)
    expect(form.time_limit).toBe('')
    expect(toSettings(form, {})).toEqual({})
  })

  it('keeps the unknown keys of a limit that moves with its row', () => {
    const form = toForm(read())
    form.limits.reverse()
    const saved = toSettings(form, read())

    expect(saved.limits?.map((limit) => limit.name)).toEqual(['per-thread', 'hourly'])
    expect(saved.limits?.[1]).toMatchObject({ note: 'kept' })
    expect(saved.limits?.[0]).not.toHaveProperty('note')
  })

  it('writes no key for an empty tag, an empty time limit or an unchecked budget or breaker', () => {
    const form = toForm(read())
    form.limits[0]!.tag = ''
    form.time_limit = '  '
    form.budget.on = false
    form.breaker.on = false
    const saved = toSettings(form, read())

    expect(saved.limits?.[0]).not.toHaveProperty('tag')
    expect(saved).not.toHaveProperty('time_limit')
    expect(saved).not.toHaveProperty('budget')
    expect(saved).not.toHaveProperty('breaker')
  })

  it('writes no refused key for an empty text, and no refused at all when all four are empty', () => {
    const form = toForm(read())
    form.refused.budget = ''

    expect(toSettings(form, read()).refused).toEqual({ rate: 'Too many.' })

    form.refused.rate = ''

    expect(toSettings(form, read())).not.toHaveProperty('refused')
  })

  it('keeps a tag stored empty, which counts only the runs tagged so, and drops a tag the user cleared', () => {
    const stored: Fences = {
      limits: [
        { name: 'empty', by: 'caller', tag: '', max: 1, per_hours: 1 },
        { name: 'chat', by: 'caller', tag: 'chat', max: 1, per_hours: 1 },
      ],
    }
    const form = toForm(stored)

    expect(toSettings(form, stored)).toEqual(stored)

    form.limits[1]!.tag = ''
    const saved = toSettings(form, stored)

    expect(saved.limits?.[0]).toHaveProperty('tag', '')
    expect(saved.limits?.[1]).not.toHaveProperty('tag')
  })

  it('writes no tag for a limit added in the form and left without one', () => {
    const form = toForm({})
    form.limits.push({ ...newLimit(), name: 'new', max: '2', per_hours: '3' })

    expect(toSettings(form, {})).toEqual({ limits: [{ name: 'new', by: 'caller', max: 2, per_hours: 3 }] })
  })

  it('keeps an empty list of limits that was read as one and left empty', () => {
    expect(toSettings(toForm({ limits: [] }), { limits: [] })).toEqual({ limits: [] })
    expect(toSettings(toForm({ limits: [], time_limit: 5 }), { limits: [], time_limit: 5 })).toEqual({ limits: [], time_limit: 5 })
  })

  it('writes an empty list of limits as no key', () => {
    const form = toForm(read())
    form.limits = []

    expect(toSettings(form, read())).not.toHaveProperty('limits')
  })

  it('sends numbers as numbers, the budget as floats and the rest as integers', () => {
    const form = toForm(read())
    form.limits[0]!.max = '30'
    form.budget.day = '2.5'
    form.budget.usd_rate = '1'
    form.breaker.failures = '3'
    form.time_limit = '45'
    const saved = toSettings(form, read())

    expect(saved.limits?.[0]).toMatchObject({ max: 30, per_hours: 24 })
    expect(saved.budget).toMatchObject({ day: 2.5, usd_rate: 1 })
    expect(saved.breaker).toMatchObject({ failures: 3 })
    expect(saved.time_limit).toBe(45)
  })

  it('sends what is not a number as typed, so the server names it', () => {
    const form = toForm(read())
    form.limits[0]!.max = '1.5'
    form.limits[1]!.per_hours = 'many'
    form.budget.month = 'ten'
    form.breaker.rest_minutes = ''
    form.time_limit = '2e'
    const saved = toSettings(form, read())

    expect(saved.limits?.[0]).toMatchObject({ max: '1.5' })
    expect(saved.limits?.[1]).toMatchObject({ per_hours: 'many' })
    expect(saved.budget).toMatchObject({ month: 'ten' })
    expect(saved.breaker).toMatchObject({ rest_minutes: '' })
    expect(saved.time_limit).toBe('2e')
  })

  it('keeps the budget keys it does not show when the box is ticked again', () => {
    const form = toForm({})
    form.budget = { ...form.budget, on: true, day: '1', month: '2', currency: 'USD', usd_rate: '1' }

    expect(toSettings(form, { budget: { day: 1, month: 2, currency: 'USD', usd_rate: 1, cap: 'kept' } }).budget).toEqual({
      day: 1,
      month: 2,
      currency: 'USD',
      usd_rate: 1,
      cap: 'kept',
    })
  })

  it('does not touch what it was given', () => {
    const before = read()
    const form = toForm(before)
    form.limits[0]!.max = '99'
    toSettings(form, before)

    expect(before).toEqual(read())
  })
})

describe('fencesOutcome', () => {
  // Fails without: a stamp that is no string read as none, and an empty one kept as it came.
  it('reads the stamp of a saved body only when it is a string', () => {
    expect([{ stamp: '' }, { stamp: 3 }, {}, [], null].map((body) => fencesOutcome(200, body).stamp)).toEqual(['', null, null, null, null])
  })

  it('says a 200 saved, with the new stamp', () => {
    expect(fencesOutcome(200, { saved: true, stamp: 'abc' })).toEqual({ saved: true, stamp: 'abc', stale: false, lost: false, alert: null, application: [], fields: {} })
  })

  it('says a 409 stale, in the plan sentence', () => {
    const outcome = fencesOutcome(409, { message: 'x' })

    expect(outcome).toMatchObject({ saved: false, stale: true, alert: 'The fences of this flow have been changed since the page read them: read them again.' })
  })

  it('says a 422 by field, whole sentences, whether limits arrive as an array or as an object', () => {
    const sentence = 'settings.limits.1.max must be an integer of at least 1'
    const asArray = fencesOutcome(422, { message: 'm', problems: { limits: [{ name: ['settings.limits.0.name must be a non-empty string'] }, { max: [sentence] }], budget: { day: ['settings.budget.day must be a number above 0'] } } })
    const asObject = fencesOutcome(422, { message: 'm', problems: { limits: { 1: { max: [sentence] } }, refused: { rate: ['settings.refused.rate must be a string'] }, time_limit: ['settings.time_limit must be an integer from 1 to 600'], breaker: { failures: ['f'] }, fences: ['settings.limits must be a list'] } })

    expect(asArray).toMatchObject({ saved: false, stale: false, alert: 'The fences have problems.', application: [] })
    expect(asArray.fields).toEqual({
      'limits.0.name': ['settings.limits.0.name must be a non-empty string'],
      'limits.1.max': [sentence],
      'budget.day': ['settings.budget.day must be a number above 0'],
    })
    expect(asObject.fields).toEqual({
      'limits.1.max': [sentence],
      'refused.rate': ['settings.refused.rate must be a string'],
      time_limit: ['settings.time_limit must be an integer from 1 to 600'],
      'breaker.failures': ['f'],
      fences: ['settings.limits must be a list'],
    })
  })

  it("says the host's refusal with its sentences", () => {
    const outcome = fencesOutcome(422, { message: 'm', problems: { application: ['No budget above 5.', 'Limit names are lower case.'] } })

    expect(outcome).toMatchObject({ saved: false, alert: 'The application refused these fences.', application: ['No budget above 5.', 'Limit names are lower case.'], fields: {} })
  })

  it('says the times that no longer validate by the server message, under settings', () => {
    const outcome = fencesOutcome(422, { message: 'The flow has other problems.', problems: { settings: ['settings.schedules must be a list'] } })

    expect(outcome).toMatchObject({ alert: 'The flow has other problems.', fields: { settings: ['settings.schedules must be a list'] } })
  })

  it('says a 422 with no problems named as the fences having problems', () => {
    expect(fencesOutcome(422, null)).toMatchObject({ saved: false, alert: 'The fences have problems.' })
  })

  it('says a 403, a 419 and a 401 in the plan sentences', () => {
    expect(fencesOutcome(403, null)).toMatchObject({ saved: false, stale: false, alert: 'You may not change the fences of a flow.' })
    expect(fencesOutcome(419, null).alert).toBe('Your session has ended: reload the page to save the fences.')
    expect(fencesOutcome(401, null).alert).toBe('Your session has ended: reload the page to save the fences.')
  })

  it('says a 404, a 413 and a 429 in a sentence, never silent', () => {
    expect(fencesOutcome(404, null).alert).toBe('The flow is no longer here.')

    for (const status of [413, 429]) {
      expect(fencesOutcome(status, { message: 'Not for the reader.' }), String(status)).toEqual({ saved: false, stamp: null, stale: false, lost: false, alert: 'The fences could not be saved.', application: [], fields: {} })
    }
  })

  // Fails without: a save that got no answer said not to have been made.
  it.each(NO_ANSWERS)('says that a save answered with %s, %s may have been made', (status, body) => {
    expect(fencesOutcome(status, body)).toEqual({ saved: false, stamp: null, stale: false, lost: true, alert: "No answer came: the fences may have been saved. Look at the flow's page before saving them again.", application: [], fields: {} })
  })
})

describe('afterReadAgain', () => {
  const stale = fencesOutcome(409, null)

  it('says nothing once the fences are read anew: the form starts again from them', () => {
    expect(afterReadAgain(stale, true)).toBeNull()
  })

  it('says a read that failed, and keeps Read them again', () => {
    expect(afterReadAgain(stale, false)).toEqual({ ...stale, alert: 'The fences could not be read again: try once more, or reload the page.' })
  })
})

describe('the chain budget', () => {
  // Fails without: the field, or a stored number that is not written back.
  it('shows the stored number as text and sends it as a number', () => {
    const stored: Fences = { chain_budget: 0.5 }

    expect(toForm(stored).chain_budget).toBe('0.5')
    expect(toSettings(toForm(stored), stored)).toEqual(stored)
  })

  // Fails without: an emptied field sends no key, and the server keeps the bound that was taken away.
  it('sends null for an emptied field where a bound was read', () => {
    const form = toForm({ chain_budget: 0.5 })
    form.chain_budget = '  '

    expect(toSettings(form, { chain_budget: 0.5 })).toEqual({ chain_budget: null })
  })

  // Fails without: a flow that never had a bound, or stores a null, is sent one.
  it.each<[string, Fences]>([
    ['no bound', {}],
    ['a stored null', { chain_budget: null }],
  ])('sends no key for an empty field where %s was read', (_, stored) => {
    expect(toSettings(toForm(stored), stored)).toEqual({})
  })

  // Fails without: what is no number is dropped or coerced, and the server cannot name it.
  it('sends what is not a number as typed', () => {
    const form = toForm({})
    form.chain_budget = 'much'

    expect(toSettings(form, {})).toEqual({ chain_budget: 'much' })
  })

  // Fails without: a sum of 309 digits becoming Infinity, which JSON writes as null: the bound would be taken away unasked.
  it('sends a sum too large to hold as typed', () => {
    const form = toForm({ chain_budget: 0.5 })
    form.chain_budget = '9'.repeat(309)

    expect(JSON.parse(JSON.stringify(toSettings(form, { chain_budget: 0.5 })))).toEqual({ chain_budget: '9'.repeat(309) })
  })

  // Fails without: plain digits in the field: its own 1e-7 would go back as text, and every later save be refused.
  it.each([0.0000001, 1e21])('sends the stored %d back as the number it is', (sum) => {
    expect(toSettings(toForm({ chain_budget: sum }), { chain_budget: sum })).toEqual({ chain_budget: sum })
  })
})
