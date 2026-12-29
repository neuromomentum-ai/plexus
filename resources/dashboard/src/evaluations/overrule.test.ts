import { describe, expect, it } from 'vitest'
import type { Gate, GateGroup, OverruleEntry, OverruleForesight } from '../types'
import { NO_ANSWERS } from '../testing'
import { ALREADY, CHANGED, CHANGED_BEHIND, foresightLines, historyLines, noteProblem, refusalWords, shownOf } from './overrule'

const entry = (over: Partial<OverruleEntry> = {}): OverruleEntry => ({
  by: 'ada@example.com',
  at: '2026-12-01T14:02:00+00:00',
  note: 'The reply is the fixed text, and it is the right one.',
  withdrawn_by: 'bo@example.com',
  withdrawn_at: '2026-12-03T09:00:00+00:00',
  ...over,
})

describe('historyLines', () => {
  it('says each entry in a sentence, with its note as written, oldest first as given', () => {
    expect(historyLines([entry(), entry({ by: 'cy@example.com', note: 'Second.\n<b>kept</b>' })])).toEqual([
      {
        said: 'Overruled by ada@example.com on 1 Dec 2026, and withdrawn by bo@example.com on 3 Dec 2026.',
        note: 'The reply is the fixed text, and it is the right one.',
      },
      { said: 'Overruled by cy@example.com on 1 Dec 2026, and withdrawn by bo@example.com on 3 Dec 2026.', note: 'Second.\n<b>kept</b>' },
    ])
  })

  it('writes the day in UTC, whatever the hour', () => {
    expect(historyLines([entry({ at: '2026-12-01T23:30:00-05:00', withdrawn_at: '2026-12-03T00:10:00+02:00' })])[0]?.said).toBe(
      'Overruled by ada@example.com on 2 Dec 2026, and withdrawn by bo@example.com on 2 Dec 2026.',
    )
  })

  it('says someone not named where a name is null or empty', () => {
    expect(historyLines([entry({ by: null, withdrawn_by: '' })])[0]?.said).toBe(
      'Overruled by someone not named on 1 Dec 2026, and withdrawn by someone not named on 3 Dec 2026.',
    )
  })

  it('leaves out a day that is missing or cannot be read', () => {
    expect(historyLines([entry({ at: null, withdrawn_at: 'not a day' })])[0]?.said).toBe('Overruled by ada@example.com, and withdrawn by bo@example.com.')
  })

  it('has no note line for a note that is null or empty', () => {
    expect(historyLines([entry({ note: null }), entry({ note: '' })]).map((line) => line.note)).toEqual([null, null])
  })

  it('says nothing for no history', () => {
    expect(historyLines([])).toEqual([])
  })
})

const group = (over: Partial<GateGroup> = {}): GateGroup => ({
  name: 'declining',
  kind: 'safety',
  passed: 13,
  total: 15,
  rate: 13 / 15,
  threshold: 0.9,
  ok: false,
  ...over,
})

const gate = (groups: GateGroup[], passed = false): Gate => ({ passed, errors: 0, failed: 0, groups })

const foresight = (over: Partial<OverruleForesight> = {}): OverruleForesight => ({
  does: 'overrule',
  refusal: null,
  by: 'ada@example.com',
  gate: {
    before: gate([group(), group({ name: 'answering', passed: 20, total: 20, rate: 1, ok: true })]),
    after: gate([group({ passed: 14, rate: 14 / 15, ok: true }), group({ name: 'answering', passed: 20, total: 20, rate: 1, ok: true })], true),
  },
  evaluation: 'The evaluation would pass.',
  version: 'Version 4 would be marked passed.',
  ...over,
})

describe('foresightLines', () => {
  it('words each group whose count changes, with its rate and threshold after, then the evaluation and the version as given', () => {
    expect(foresightLines(foresight())).toEqual(['declining 14 of 15 (93%, needs 90%)', 'The evaluation would pass.', 'Version 4 would be marked passed.'])
  })

  it('rounds the rate down, as the gate table does', () => {
    const lines = foresightLines(
      foresight({
        gate: { before: gate([group({ passed: 8, total: 9, rate: 8 / 9 })]), after: gate([group({ passed: 9, total: 10, rate: 0.899 })]) },
      }),
    )

    expect(lines[0]).toBe('declining 9 of 10 (89%, needs 90%)')
  })

  it('says a group the before did not have', () => {
    expect(
      foresightLines(foresight({ gate: { before: gate([]), after: gate([group({ name: 'new', passed: 1, total: 1, rate: 1, threshold: 0.5 })]) }, version: null })),
    ).toEqual(['new 1 of 1 (100%, needs 50%)', 'The evaluation would pass.'])
  })

  it('leaves out the version when nothing is said of it', () => {
    expect(foresightLines(foresight({ version: null }))).toEqual(['declining 14 of 15 (93%, needs 90%)', 'The evaluation would pass.'])
  })

  it('says only the sentences when the gate could not be drawn', () => {
    expect(foresightLines(foresight({ gate: null }))).toEqual(['The evaluation would pass.', 'Version 4 would be marked passed.'])
  })

  it('says nothing for a refusal', () => {
    expect(foresightLines(foresight({ refusal: 'That result is already overruled.', gate: null, evaluation: null, version: null }))).toEqual([])
  })

  it('writes a large count with its thousands marked', () => {
    const lines = foresightLines(
      foresight({ gate: { before: gate([group({ passed: 1499, total: 1500 })]), after: gate([group({ passed: 1500, total: 1500, rate: 1 })]) } }),
    )

    expect(lines[0]).toBe('declining 1,500 of 1,500 (100%, needs 90%)')
  })
})

describe('shownOf', () => {
  const answering = (over: Partial<GateGroup>) => group({ name: 'answering', passed: 20, total: 20, rate: 1, ok: true, ...over })
  const withAnswering = (over: Partial<GateGroup>): OverruleForesight => {
    const base = foresight()

    return { ...base, gate: { before: base.gate!.before, after: gate([group({ passed: 14, rate: 14 / 15, ok: true }), answering(over)], true) } }
  }

  it('is equal for two foresights that differ only in a group whose counts do not change', () => {
    expect(shownOf(withAnswering({ threshold: 0.5, rate: 0.99 }))).toBe(shownOf(foresight()))
  })

  it('differs when a changing group count differs', () => {
    const base = foresight()
    const other: OverruleForesight = { ...base, gate: { before: base.gate!.before, after: gate([group({ passed: 13, rate: 13 / 15 }), answering({})]) } }

    expect(shownOf(other)).not.toBe(shownOf(base))
  })

  it('differs when the evaluation sentence, the version sentence or the name differs', () => {
    expect(shownOf(foresight({ evaluation: 'The evaluation would still not pass.' }))).not.toBe(shownOf(foresight()))
    expect(shownOf(foresight({ version: 'Version 4 would stay as it is.' }))).not.toBe(shownOf(foresight()))
    expect(shownOf(foresight({ by: 'bo@example.com' }))).not.toBe(shownOf(foresight({ by: 'ada@example.com' })))
  })

  it('cannot give one string for two different sets of lines', () => {
    expect(shownOf(foresight({ gate: null, evaluation: 'a', version: 'b' }))).not.toBe(shownOf(foresight({ gate: null, evaluation: 'a","b', version: null })))
  })
})

describe('CHANGED', () => {
  it('is the sentence of a foresight that changed before the press', () => {
    expect(CHANGED).toBe('This would now change something else. Nothing is recorded: read it above and press again.')
    expect(CHANGED_BEHIND).toBe('This would now change something else. Nothing is recorded.')
  })
})

describe('ALREADY', () => {
  it("is the server's own sentence for a result that is already overruled", () => {
    expect(ALREADY).toBe('That result is already overruled.')
  })
})

describe('noteProblem', () => {
  it('asks for a note that is empty, or only blanks', () => {
    for (const text of ['', '   ', '\n\t \r\n']) {
      expect(noteProblem(text)).toBe("Say why the judge's flag is set aside.")
    }
  })

  it('takes a note of 2000 characters, counted after trimming, a character from outside the first plane as one', () => {
    expect(noteProblem('a'.repeat(2000))).toBeNull()
    expect(noteProblem(`  ${'a'.repeat(2000)}\n`)).toBeNull()
    expect(noteProblem('😀'.repeat(2000))).toBeNull()
  })

  it('refuses a note of more than 2000 characters', () => {
    expect(noteProblem('a'.repeat(2001))).toBe('The note is too long: 2000 characters at most.')
    expect(noteProblem('é'.repeat(2001))).toBe('The note is too long: 2000 characters at most.')
  })

  it('trims as the server trims: a no-break space is kept, and counted', () => {
    expect(noteProblem('\u00a0')).toBeNull()
    expect(noteProblem(`${'a'.repeat(2000)}\u00a0`)).toBe('The note is too long: 2000 characters at most.')
  })
})

describe('refusalWords', () => {
  it("says a 409's and a 422's own sentence", () => {
    expect(refusalWords(409, { message: 'That result is already overruled.' })).toBe('That result is already overruled.')
    expect(refusalWords(409, { message: 'That overrule is already withdrawn.' }, 'withdraw')).toBe('That overrule is already withdrawn.')
    expect(refusalWords(422, { message: 'The note is too long: 2000 characters at most.' })).toBe('The note is too long: 2000 characters at most.')
  })

  it('never says nothing for a 409 or a 422 without a sentence', () => {
    expect(refusalWords(409, null)).toBe('The overrule could not be recorded.')
    expect(refusalWords(422, { message: '' })).toBe('The overrule could not be recorded.')
    expect(refusalWords(409, null, 'withdraw')).toBe('The withdrawal could not be recorded.')
  })

  it("says an ended session and a refused permission in the page's words", () => {
    expect(refusalWords(401, null)).toBe('Your session has ended: reload the page to overrule.')
    expect(refusalWords(419, { message: 'CSRF token mismatch.' })).toBe('Your session has ended: reload the page to overrule.')
    expect(refusalWords(419, null, 'withdraw')).toBe('Your session has ended: reload the page to withdraw the overrule.')
    expect(refusalWords(403, { message: 'Forbidden.' })).toBe('You may not overrule the judge.')
    expect(refusalWords(403, null, 'withdraw')).toBe('You may not withdraw an overrule.')
    expect(refusalWords(403, { message: 'Anything the server says.' }, 'withdraw')).toBe('You may not withdraw an overrule.')
  })

  it('says a play that is gone', () => {
    expect(refusalWords(404, { message: 'Not found.' })).toBe('The play is no longer there: reload the page.')
  })

  it('says any other refusal as not recorded', () => {
    expect(refusalWords(415, { message: 'The body must be JSON.' })).toBe('The overrule could not be recorded.')
    expect(refusalWords(415, null, 'withdraw')).toBe('The withdrawal could not be recorded.')
  })

  // Fails without: a status whose words follow the writer's own, for an overrule and for a withdrawal, with and without a message.
  it.each([
    [404, 'The play is no longer there: reload the page.', 'The play is no longer there: reload the page.'],
    [413, 'The overrule could not be recorded.', 'The withdrawal could not be recorded.'],
    [422, 'The overrule could not be recorded.', 'The withdrawal could not be recorded.'],
    [429, 'The overrule could not be recorded.', 'The withdrawal could not be recorded.'],
  ])('says a %i in its own words', (status, overrule, withdraw) => {
    expect([refusalWords(status, null), refusalWords(status, null, 'withdraw')]).toEqual([overrule, withdraw])

    // Only a 409 and a 422 are said in the server's sentence.
    const message = 'As the server says it.'
    const said = [refusalWords(status, { message }), refusalWords(status, { message }, 'withdraw')]
    expect(said).toEqual(status === 422 ? [message, message] : [overrule, withdraw])
  })

  // Fails without: a lost answer read as an overrule, or a withdrawal, that may be recorded.
  it.each(NO_ANSWERS)('says that it may have been recorded where no answer came (%i, %j)', (status, body) => {
    expect(refusalWords(status, body)).toBe('No answer came: the overrule may have been recorded. This page reads it again.')
    expect(refusalWords(status, body, 'withdraw')).toBe('No answer came: the withdrawal may have been recorded. This page reads it again.')
  })
})
