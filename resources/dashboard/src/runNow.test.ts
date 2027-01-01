import { afterEach, describe, expect, it, vi } from 'vitest'
import { alreadyAfter, creditedWords, FLOW_UNREAD, introWords, newKey, notStarted, RUN_NOW, runOutcome, spentWords } from './runNow'
import type { RunNowRead } from './types'

const read = (over: Partial<RunNowRead> = {}): RunNowRead => ({
  version: 4,
  calls_model: true,
  refusal: null,
  reason: null,
  spent: { amount: '0.42', currency: 'EUR', day: '5.00' },
  ...over,
})

describe('introWords', () => {
  it('says a schedule flow that calls a model is run as a schedule would run it, and paid for', () => {
    expect(introWords(read(), 'trigger.schedule')).toBe(
      'Version 4, the active one, is run once on the queue, as a schedule would run it. It calls a model, and the call is paid for.',
    )
  })

  it('leaves out the schedule and the model for a chat flow that calls none', () => {
    expect(introWords(read({ calls_model: false }), 'trigger.chat')).toBe('Version 4, the active one, is run once on the queue.')
  })

  it('says nothing of a model when it is not known', () => {
    expect(introWords(read({ calls_model: null }), null)).toBe('Version 4, the active one, is run once on the queue.')
  })
})

describe('spentWords', () => {
  it('says the day with its budget, or the sum with no budget', () => {
    expect(spentWords({ amount: '0.42', currency: 'EUR', day: '5.00' })).toBe("0.42 of 5.00 EUR, the flow's budget for a day")
    expect(spentWords({ amount: '0.42', currency: 'USD', day: null })).toBe('0.42 USD; the flow sets no budget')
    expect(spentWords({ amount: '0.42', currency: 'EUR', day: '5.00', partial: false })).toBe("0.42 of 5.00 EUR, the flow's budget for a day")
  })

  it('says a day that holds a call with no price as at least what it is', () => {
    expect(spentWords({ amount: '0.42', currency: 'EUR', day: '5.00', partial: true })).toBe(
      "at least 0.42 of 5.00 EUR, the flow's budget for a day: some calls have no price",
    )
    expect(spentWords({ amount: '0.42', currency: 'USD', day: null, partial: true })).toBe(
      'at least 0.42 USD: some calls have no price; the flow sets no budget',
    )
  })
})

describe('creditedWords', () => {
  it('says the name, or that nobody is named', () => {
    expect(creditedWords('ada@example.com')).toBe('ada@example.com')
    expect(creditedWords(null)).toBe('Nobody: your name could not be read.')
  })
})

describe('runOutcome', () => {
  it('reads a run asked for', () => {
    expect(runOutcome(202, { run: 9001, status: 'queued' })).toEqual({ run: 9001, alert: null, refused: false, again: false })
    expect(runOutcome(200, { run: 7, status: 'queued' })).toEqual({ run: 7, alert: null, refused: false, again: true })
  })

  it('reads a refusal that takes the button away', () => {
    for (const status of [409, 429, 503]) {
      expect(runOutcome(status, { message: 'Nothing now.', reason: 'budget' })).toEqual({ run: null, alert: 'Nothing now.', refused: true, again: false })
    }
  })

  it('reads a refusal of no reason as none of the route\'s own: a proxy\'s 503 with a message is a lost answer', () => {
    const lost = { run: null, alert: RUN_NOW.noAnswer, refused: false, again: false }

    expect(runOutcome(503, { message: 'Service Unavailable' })).toEqual(lost)
    // A 4xx the route does not make says the run was not asked for, which is true of it.
    expect(runOutcome(429, { message: 'Too Many Attempts.' })).toEqual({ run: null, alert: RUN_NOW.failed, refused: false, again: false })
    expect(runOutcome(409, { message: 'Conflict' })).toEqual({ run: null, alert: RUN_NOW.failed, refused: false, again: false })
    expect(runOutcome(409, null).alert).toBe(RUN_NOW.failed)
    expect(runOutcome(413, { message: 'Too large.' }).alert).toBe(RUN_NOW.failed)
    expect(runOutcome(422, null).alert).toBe(RUN_NOW.failed)
    expect(runOutcome(503, { message: 'Nothing now.', reason: 5 })).toEqual(lost)
  })

  it('reads a fault of the input as an alert that leaves the button', () => {
    expect(runOutcome(422, { message: 'Bad.', problems: { input: ['The input is too deep.'] } })).toEqual({ run: null, alert: 'The input is too deep.', refused: false, again: false })
    expect(runOutcome(422, { message: 'Bad.' })).toEqual({ run: null, alert: 'Bad.', refused: false, again: false })
  })

  // Fails without: a 422's problems read by field, so "order is required" would stand in the alert and under no field.
  it('reads the problems of the fields of the input by their paths, and says no alert', () => {
    const body = { message: 'The input does not fit what the flow takes.', problems: { 'input.order': ['order is required'], 'input.notice.title': ['notice.title is required'] } }

    expect(runOutcome(422, body)).toEqual({ run: null, alert: null, refused: false, again: false, fields: { order: ['order is required'], 'notice.title': ['notice.title is required'] } })
  })

  // Fails without: the whole input's sentence kept in the alert beside the fields' sentences; it would be lost.
  it('says the whole input\'s sentence in the alert where the fields have sentences too', () => {
    const body = { message: 'The input does not fit what the flow takes.', problems: { input: ['The input is too deep.'], 'input.order': ['order is required'] } }

    expect(runOutcome(422, body)).toEqual({ run: null, alert: 'The input is too deep.', refused: false, again: false, fields: { order: ['order is required'] } })
  })

  it('reads the other statuses', () => {
    expect(runOutcome(403, null).alert).toBe(RUN_NOW.notAllowed)
    expect(runOutcome(401, null).alert).toBe(RUN_NOW.sessionEnded)
    expect(runOutcome(419, null).alert).toBe(RUN_NOW.sessionEnded)
    expect(runOutcome(404, null).alert).toBe('The flow is no longer here.')
  })

  it('says the route\'s own 500 as it is: the run was not asked for', () => {
    expect(runOutcome(500, { message: 'The run could not be asked for.' })).toEqual({ run: null, alert: RUN_NOW.failed, refused: false, again: false })
  })

  it('does not say a lost answer was a run not asked for: the run may have been', () => {
    const lost = { run: null, alert: RUN_NOW.noAnswer, refused: false, again: false }

    expect(RUN_NOW.noAnswer).toBe('No answer came. Pressing again asks for no second run: it is told of the first one, if it was asked for.')
    expect(runOutcome(0, null)).toEqual(lost)
    expect(runOutcome(502, '<html>Bad gateway</html>')).toEqual(lost)
    expect(runOutcome(502, null)).toEqual(lost)
    expect(runOutcome(504, null)).toEqual(lost)
    expect(runOutcome(500, null)).toEqual(lost)
    expect(runOutcome(500, { message: 'Server Error' })).toEqual(lost)
    expect(runOutcome(503, null)).toEqual(lost)
    expect(runOutcome(202, {})).toEqual(lost)
    expect(runOutcome(200, null)).toEqual(lost)
  })
})

describe('FLOW_UNREAD', () => {
  it('is the sentence the box says when the flow could not be read again', () => {
    // Fails without: FLOW_UNREAD in runNow.ts.
    expect(FLOW_UNREAD).toBe('The flow could not be read again: try once more, or reload the page.')
  })
})

describe('the key of one opening', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('ends the sentence of a run already asked for after its link, and says a held run that did not start', () => {
    expect(RUN_NOW.alreadyBefore).toBe('This run was already asked for: ')
    expect(alreadyAfter(false)).toBe('.')
    expect(alreadyAfter(true)).toBe(', which did not start. Open the dialog again to ask anew.')
  })

  it('tells a held run that did not start by its status, in a 200 only', () => {
    expect(notStarted(200, { run: 7, status: 'failed' })).toBe(true)
    expect(notStarted(200, { run: 7, status: 'expired' })).toBe(true)
    expect(notStarted(200, { run: 7, status: 'queued' })).toBe(false)
    expect(notStarted(200, { run: 7, status: 'running' })).toBe(false)
    expect(notStarted(200, { run: 7 })).toBe(false)
    expect(notStarted(202, { run: 7, status: 'failed' })).toBe(false)
  })

  it('is a random UUID of the page\'s crypto, one each time', () => {
    const a = newKey()
    const b = newKey()

    expect(a).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
    expect(b).not.toBe(a)
  })

  it('is made of getRandomValues where randomUUID is missing, in the same shape, and never of Math.random', () => {
    const random = vi.spyOn(Math, 'random')
    let fill = 0
    vi.stubGlobal('crypto', {
      getRandomValues: (bytes: Uint8Array) => {
        bytes.forEach((_, at) => {
          bytes[at] = (at * 17 + fill) % 256
        })
        fill += 1

        return bytes
      },
    })

    const a = newKey()
    const b = newKey()

    expect(a).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
    expect(b).not.toBe(a)
    expect(a).toMatch(/^[\x21-\x7e]{1,128}$/)
    expect(random).not.toHaveBeenCalled()
    random.mockRestore()
  })
})

describe('the window of a version that is not the active one', () => {
  // Fails without: the heading and the first sentence of a draft's run, and the built ones of the active version untouched.
  it('says a draft is run, and that it has passed no evaluation', () => {
    const run = read({ version: 7 })

    expect(RUN_NOW.versionHeading('weekly-report', 7)).toBe('Run version 7 of weekly-report')
    expect(introWords(run, 'trigger.schedule', { state: 'draft' })).toBe('Version 7, a draft, is run once on the queue. It has passed no evaluation. It calls a model, and the call is paid for.')
    expect(introWords({ ...run, calls_model: false }, null, { state: 'draft' })).toBe('Version 7, a draft, is run once on the queue. It has passed no evaluation.')
    expect(introWords({ ...run, calls_model: false }, null, { state: 'passed' })).toBe('Version 7, which is not the active one, is run once on the queue.')
    expect(introWords(run, 'trigger.schedule')).toBe('Version 7, the active one, is run once on the queue, as a schedule would run it. It calls a model, and the call is paid for.')
    expect(RUN_NOW.heading('weekly-report')).toBe('Run weekly-report now')
  })
})
