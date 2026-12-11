import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resetConfig } from '../config'
import { CASE_WORDS, tryOutcome } from './outcome'
import { faultsTried, sendTry, triedAbove } from './try'

beforeEach(() => {
  resetConfig()
  document.body.innerHTML = `<script type="application/json" id="plexus-config">{"path":"/plexus"}</script>`
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('faultsTried', () => {
  // Fails without: the module does not exist.
  it('is null when the form has no faults of its own', () => {
    expect(faultsTried({})).toBeNull()
  })

  // Fails without: a form with faults is sent instead of being said at once.
  it('says the faults without sending, with the alert of a case with problems', () => {
    expect(faultsTried({ 'case.id': ['x'] })).toEqual({ ok: false, alert: CASE_WORDS.caseProblems, line: null, fields: { 'case.id': ['x'] }, examples: {} })
  })
})

describe('triedAbove', () => {
  // Fails without: a refused try does not move the page to its summary, or a played one does.
  it('is true for a try refused above the form and false for one played', () => {
    expect(triedAbove(tryOutcome(422, { message: 'm' }))).toBe(true)
    expect(triedAbove(tryOutcome(200, { ok: true, problems: {}, examples: [] }))).toBe(false)
  })
})

describe('sendTry', () => {
  // Fails without: the failure of a try is not read into its status and body.
  it('reads a refusal as tryOutcome reads it, and posts to the flow\'s try', async () => {
    const fetchStub = vi.fn(async () => new Response('{"message":"no"}', { status: 403 }))
    vi.stubGlobal('fetch', fetchStub)

    expect(await sendTry('decide', {})).toEqual(tryOutcome(403, { message: 'no' }))
    expect(String((fetchStub.mock.calls[0] as unknown[])[0])).toMatch(/\/api\/flows\/decide\/cases\/try$/)
  })

  // Fails without: a request that never arrives is not said as a failure.
  it('reads a request that failed as tryOutcome reads no answer', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => Promise.reject(new TypeError('Failed to fetch'))))

    expect(await sendTry('decide', {})).toEqual(tryOutcome(0, null))
  })
})
