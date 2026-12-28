import { describe, expect, it } from 'vitest'
import { CASE_WORDS, afterReadAgain, exampleLegend, forgetSaid, refusalList, saveOutcome, tryOutcome, untried, type TryOutcome } from './outcome'
import { THREW } from './testing'
import { DELETE_UNANSWERED, NO_ANSWERS } from '../testing'

describe('saveOutcome', () => {
  // Fails without: a stamp that is no string read as none, and an empty one kept as it came.
  it('reads the stamp of a saved body only when it is a string', () => {
    expect([{ stamp: '' }, { stamp: 3 }, {}, [], null].map((body) => saveOutcome('case', 200, body).stamp)).toEqual(['', null, null, null, null])
  })

  it('says a saved case, with the stamp the page reads from now on', () => {
    expect(saveOutcome('case', 200, { saved: true, stamp: 'abc' })).toEqual({ saved: true, stamp: 'abc', stale: false, lost: false, alert: null, fields: {} })
    expect(saveOutcome('case', 200, { saved: true }).stamp).toBeNull()
  })

  it('says a change made meanwhile, which the page reads again', () => {
    const outcome = saveOutcome('case', 409, { message: 'x' })

    expect(outcome).toMatchObject({ saved: false, stale: true, alert: 'The cases of this flow have been changed since the page read them: read them again.' })
  })

  it('says the sentences of a refusal verbatim', () => {
    expect(saveOutcome('case', 403, {}).alert).toBe('You may not change the cases of a flow.')
    expect(saveOutcome('set', 403, {}).alert).toBe('You may not change the cases of a flow.')
    expect(saveOutcome('case', 419, {}).alert).toBe('Your session has ended: reload the page to save the case.')
    expect(saveOutcome('case', 401, {}).alert).toBe('Your session has ended: reload the page to save the case.')
    expect(saveOutcome('set', 419, {}).alert).toBe('Your session has ended: reload the page to save the set.')
  })

  it('says the sentence the server gives for a 404 or a 422 without faults, and its own when it gives none', () => {
    expect(saveOutcome('case', 404, { message: "There is no case x in this flow's set." }).alert).toBe("There is no case x in this flow's set.")
    expect(saveOutcome('case', 404, {}).alert).toBe('The case is no longer here.')
    expect(saveOutcome('case', 422, { message: 'A case set needs at least one case.' })).toMatchObject({ alert: 'A case set needs at least one case.', fields: {} })
    expect(saveOutcome('case', 422, { message: 'This flow has no case set yet: give it runs and groups first.' }).alert).toBe('This flow has no case set yet: give it runs and groups first.')
    expect(saveOutcome('case', 422, { message: 'The check x could not be asked: it failed on the application\'s side.' }).alert).toBe("The check x could not be asked: it failed on the application's side.")
    expect(saveOutcome('case', 422, {}).alert).toBe('The case has problems.')
    expect(saveOutcome('set', 422, {}).alert).toBe('The set has problems.')
    expect(saveOutcome('set', 404, null).alert).toBe('The set is no longer here.')

    for (const status of [413, 429]) {
      const refused = { saved: false, stamp: null, stale: false, lost: false, fields: {} }
      expect(saveOutcome('case', status, { message: 'Not for the reader.' }), String(status)).toEqual({ ...refused, alert: 'The case could not be saved.' })
      expect(saveOutcome('case', status, null, 'delete'), String(status)).toEqual({ ...refused, alert: 'The case could not be saved.' })
      expect(saveOutcome('set', status, { message: 'Not for the reader.' }), String(status)).toEqual({ ...refused, alert: 'The set could not be saved.' })
    }
  })

  // Fails without: a save or a delete that got no answer said not to have been made.
  it.each(NO_ANSWERS)('says that a change answered with %s, %s may have been made', (status, body) => {
    const lost = { saved: false, stamp: null, stale: false, lost: true, fields: {} }

    expect(saveOutcome('case', status, body)).toEqual({ ...lost, alert: "No answer came: the case may have been saved. Look at the flow's cases before saving it again." })
    expect(saveOutcome('set', status, body)).toEqual({ ...lost, alert: "No answer came: the set may have been saved. Look at the flow's cases before saving it again." })
    expect(saveOutcome('case', status, body, 'delete')).toEqual({ ...lost, alert: DELETE_UNANSWERED })
  })

  it('says the stored set that no longer reads, with its faults under set', () => {
    const message = "The flow's stored cases no longer read here, so none can be saved from this page: register the checks they use again, or set them right with php artisan plexus:cases."
    const outcome = saveOutcome('case', 422, { message, problems: { set: ['answering-1: check 1 uses old_check, which is not registered'] } })

    expect(outcome.alert).toBe(message)
    expect(outcome.fields).toEqual({ set: ['answering-1: check 1 uses old_check, which is not registered'] })
  })

  it('keys the faults by path, whether the server gave objects or arrays', () => {
    const problems = {
      id: ['a: the id is used twice'],
      group: ['a: group x is not one of the groups'],
      turns: { 0: ['a: turn 1 must be a non-empty string or an object with a text'] },
      checks: { 1: { use: ['a: check 2 uses old_check, which is not registered'], phrases: ['a: check 2 (contains_any) needs phrases'] } },
      good: { 1: ['a: good example 2 fails: no.'] },
      bad: { 0: ['a: bad example 1 passes its checks'] },
      runs: ['runs must be an integer from 1 to 20'],
      groups: { declining: { threshold: ['x'] } },
      judge: { model: ['judge.model must be a non-empty string'] },
      set: ['other: the id is used twice'],
    }
    const asArrays = { ...problems, turns: [['t']], checks: [{ use: ['u'] }] }
    const fields = saveOutcome('case', 422, { message: 'The case has problems.', problems }).fields

    expect(Object.keys(fields)).toEqual(['id', 'group', 'turns.0', 'checks.1.use', 'checks.1.phrases', 'good.1', 'bad.0', 'runs', 'groups.declining.threshold', 'judge.model', 'set'])
    expect(saveOutcome('case', 422, { problems: asArrays }).fields['turns.0']).toEqual(['t'])
    expect(saveOutcome('case', 422, { problems: asArrays }).fields['checks.0.use']).toEqual(['u'])
  })

  it('takes a problems that is no object as no faults', () => {
    expect(saveOutcome('case', 422, { message: 'x', problems: 'nope' }).fields).toEqual({})
    expect(saveOutcome('case', 422, null).alert).toBe('The case has problems.')
  })
})

describe('tryOutcome', () => {
  const body = (examples: unknown[], problems: unknown = {}, ok = true) => ({ ok, problems, examples })
  const good = (index: number, does: boolean, why: string | null = null) => ({ kind: 'good', index, does, why })
  const bad = (index: number, does: boolean, why: string | null = null) => ({ kind: 'bad', index, does, why })

  it('says how many examples do what they should, and each by place', () => {
    const outcome = tryOutcome(200, body([good(0, true), good(1, false, 'no_new_numbers: 50 is not in what was said.'), bad(0, true, 'contains_any: none')], {}, false))

    expect(outcome.line).toBe('Tried just now: 2 of 3 examples do what they should.')
    expect(outcome.examples['good.0']).toEqual({ does: true, legend: 'Passes its checks', why: null })
    expect(outcome.examples['good.1']).toEqual({ does: false, legend: 'Fails its checks', why: 'no_new_numbers: 50 is not in what was said.' })
    expect(outcome.examples['bad.0']).toEqual({ does: true, legend: 'Fails its checks, as it should', why: 'contains_any: none' })
    expect(outcome.ok).toBe(false)
  })

  it('says all of them in the singular and in the plural', () => {
    expect(tryOutcome(200, body([good(0, false, 'x')], {}, false)).line).toBe('Tried just now: its one example does not do what it should.')
    expect(tryOutcome(200, body([good(0, true), bad(0, true)])).line).toBe('Tried just now: all 2 examples do what they should.')
    expect(tryOutcome(200, body([good(0, true)])).line).toBe('Tried just now: its one example does what it should.')
  })

  it('says a bad example that passes proves nothing', () => {
    const outcome = tryOutcome(200, body([bad(0, false, 'Passes its checks, so it proves nothing.')], {}, false))

    expect(outcome.examples['bad.0']).toEqual({ does: false, legend: 'Passes its checks', why: 'Passes its checks, so it proves nothing.' })
  })

  it('says the faults of the case by place, and no examples when the case is not sound', () => {
    const outcome = tryOutcome(200, body([], { id: ['a: the id is used twice'] }, false))

    expect(outcome.fields).toEqual({ id: ['a: the id is used twice'] })
    expect(outcome.line).toBeNull()
    expect(outcome.alert).toBe('The case has problems.')
  })

  it('keeps the example faults of a write as the fields they are under', () => {
    expect(tryOutcome(200, body([], { good: { 0: ['a: good example 1 fails: x'] } }, false)).fields).toEqual({ 'good.0': ['a: good example 1 fails: x'] })
  })

  it('says a check that threw by the server\'s sentence, and the refusals', () => {
    expect(tryOutcome(422, { message: THREW })).toMatchObject({ ok: false, alert: THREW, line: null, examples: {} })
    expect(tryOutcome(403, {}).alert).toBe("Reading a flow's cases needs a permission you do not have.")
    expect(tryOutcome(419, {}).alert).toBe('Your session has ended: reload the page to try the checks.')
    expect(tryOutcome(500, {}).alert).toBe('The checks could not be tried.')
  })

  it("keeps a refused try's problems by place, with its message", () => {
    const outcome = tryOutcome(422, { message: 'The case has problems.', problems: { set: ['groups is not a known key when the flow has a case set'] } })

    expect(outcome).toMatchObject({ ok: false, alert: 'The case has problems.', line: null, examples: {} })
    expect(outcome.fields).toEqual({ set: ['groups is not a known key when the flow has a case set'] })
  })
})

describe('untried', () => {
  const played = () => tryOutcome(200, { ok: true, problems: {}, examples: [{ kind: 'good', index: 0, does: true, why: null }, { kind: 'bad', index: 0, does: true, why: 'is_fixed: no' }] })

  it("drops the line and every example's mark once a turn, a check or an example is edited, and keeps what was said by field", () => {
    for (const path of ['turns.0', 'checks', 'checks.1', 'checks.0.phrases', 'good', 'good.0', 'bad.1.fixed', 'bad.0.more']) {
      expect(untried({ ...played(), fields: { id: ['x'] } }, path)).toEqual({ ok: false, alert: null, line: null, fields: { id: ['x'] }, examples: {} })
    }
  })

  it('keeps them for an edit of the id or the group, and keeps no try as none', () => {
    expect(untried(played(), 'id')).toEqual(played())
    expect(untried(played(), 'group')).toEqual(played())
    expect(untried(played(), 'groups.0.name')).toEqual(played())
    expect(untried(null, 'good.0')).toBeNull()
  })
})

describe('exampleLegend', () => {
  it('words what an example did by its kind', () => {
    expect(exampleLegend('good', true)).toBe('Passes its checks')
    expect(exampleLegend('good', false)).toBe('Fails its checks')
    expect(exampleLegend('bad', true)).toBe('Fails its checks, as it should')
    expect(exampleLegend('bad', false)).toBe('Passes its checks')
  })
})

describe('refusalList', () => {
  it('lists the faults as G4 words them, each by the field it is of, in the order of the form', () => {
    const fields = {
      runs: ['runs must be an integer from 1 to 20'],
      'checks.0.phrases': ['a: check 1 (contains_any) needs phrases'],
      'good.1': ['answering-2: good example 2 fails: no_new_numbers: 50 is not in what was said.'],
      'bad.0': ['answering-2: bad example 1 passes its checks'],
      id: ['cases.0: the id is used twice'],
      group: ['answering-2: group x is not one of the groups'],
      'turns.0': ['answering-2: turn 1 must be a non-empty string or an object with a text'],
      'checks.1.use': ['answering-2: check 2 uses old_check, which is not registered'],
      'groups.declining.threshold': ['groups.declining: threshold must be a number'],
      'judge.model': ['judge.model must be a non-empty string'],
      set: ['b: the id is used twice'],
    }

    expect(refusalList(fields)).toEqual([
      { path: 'id', label: 'Its id', text: 'the id is used twice' },
      { path: 'group', label: 'Its group', text: 'group x is not one of the groups' },
      { path: 'turns.0', label: 'Turn 1', text: 'turn 1 must be a non-empty string or an object with a text' },
      { path: 'checks.0.phrases', label: 'Check 1, phrases', text: 'check 1 (contains_any) needs phrases' },
      { path: 'checks.1.use', label: 'Check 2', text: 'check 2 uses old_check, which is not registered' },
      { path: 'good.1', label: 'Good example 2', text: 'fails its checks: no_new_numbers: 50 is not in what was said.' },
      { path: 'bad.0', label: 'Bad example 1', text: 'passes its checks, so it proves nothing.' },
      { path: 'runs', label: 'Runs', text: 'runs must be an integer from 1 to 20' },
      { path: 'groups.declining.threshold', label: 'Group declining, threshold', text: 'threshold must be a number' },
      { path: 'judge.model', label: 'The judge, model', text: 'judge.model must be a non-empty string' },
      { path: 'set', label: 'The set', text: 'b: the id is used twice' },
    ])
  })

  // Fails without: the answers' faults named as the form names them, after what is said and before the checks.
  it('lists the faults of what the person answers between the turns and the checks, each by its answer', () => {
    const fields = {
      'checks.0.use': ['a: check 1 uses old_check, which is not registered'],
      'approvals.review.1': ['a: answer 2 for review must be yes, no or none, with a note at most'],
      'approvals.review.0': ['a: answer 1 for review is a no, which needs a note'],
      'approvals.*': ['a: approvals must name at least one node, each with its answers'],
      'turns.0': ['a: turn 1 must be a non-empty string or an object with a text'],
    }

    expect(refusalList(fields).map((item) => [item.label, item.text])).toEqual([
      ['Turn 1', 'turn 1 must be a non-empty string or an object with a text'],
      ['What the person answers', 'approvals must name at least one node, each with its answers'],
      ['Answer 1 for review', 'answer 1 for review is a no, which needs a note'],
      ['Answer 2 for review', 'answer 2 for review must be yes, no or none, with a note at most'],
      ['Check 1', 'check 1 uses old_check, which is not registered'],
    ])
  })

  // Fails without: the results' faults named as the form names them, after what the person answers and before the checks.
  it('lists the faults of what a called flow answers after the answers and before the checks, each by its result', () => {
    const fields = {
      'checks.0.use': ['a: check 1 uses old_check, which is not registered'],
      'subflows.note.1': ['a: result 2 for note must be refused or failed'],
      'subflows.*': ['a: subflows names note.2, which is not a node id'],
      'approvals.review.0': ['a: answer 1 for review is a no, which needs a note'],
    }

    expect(refusalList(fields).map((item) => [item.label, item.text])).toEqual([
      ['Answer 1 for review', 'answer 1 for review is a no, which needs a note'],
      ['What a called flow answers', 'subflows names note.2, which is not a node id'],
      ['Result 2 for note', 'result 2 for note must be refused or failed'],
      ['Check 1', 'check 1 uses old_check, which is not registered'],
    ])
  })
})

describe('afterReadAgain', () => {
  it('has nothing to say once the cases are read anew, and says so when they could not be', () => {
    const refused = saveOutcome('case', 409, {})

    expect(afterReadAgain(refused, true)).toBeNull()
    expect(afterReadAgain(refused, false)).toMatchObject({ stale: true, alert: CASE_WORDS.rereadFailed })
    expect(CASE_WORDS.rereadFailed).toBe('The cases could not be read again: try once more, or reload the page.')
  })
})

describe('forgetSaid', () => {
  const said = () => ({ value: { kind: 'save', fields: { id: ['taken'], 'checks.0.port': ['unknown'], 'checks.1': ['empty'], checks: ['short'] } } as { kind: string; fields: Record<string, string[]> } | null })
  const tried = (): { value: TryOutcome | null } => ({ value: tryOutcome(200, { ok: true, problems: { 'checks.0': ['x'], id: ['y'] }, examples: [{ kind: 'good', index: 0, does: true, why: null }] }) })
  const of = (outcome: ReturnType<typeof said>, last: ReturnType<typeof tried>) =>
    forgetSaid(outcome, last, (one) => one.fields, (one, fields) => ({ ...one, fields }))

  // Fails without: what was said of a field typed in again stays in the outcome or the try.
  it('forgets in the outcome and the try what keep does not keep, and keeps the rest of both', () => {
    const outcome = said()
    const last = tried()
    of(outcome, last).forget((path) => path !== 'id')

    expect(outcome.value).toEqual({ kind: 'save', fields: { 'checks.0.port': ['unknown'], 'checks.1': ['empty'], checks: ['short'] } })
    expect(last.value?.fields).toEqual({ 'checks.0': ['x'] })
    expect(last.value?.line).not.toBeNull()
  })

  // Fails without: a removed row keeps what was said of the rows after it, by their place, or the try's marks stay on the rows that moved.
  it('forgets on a move all said of the rows under the prefix, and the marks of the try they were tried with', () => {
    const outcome = said()
    const last = tried()
    of(outcome, last).moved('checks')

    expect(outcome.value?.fields).toEqual({ id: ['taken'] })
    expect(last.value).toMatchObject({ fields: { id: ['y'] }, line: null, examples: {} })
  })

  // Fails without: a form with nothing said throws on a field typed in.
  it('leaves an outcome and a try that are none as none', () => {
    const outcome = { value: null }
    const last = { value: null }
    of(outcome, last).moved('checks')

    expect([outcome.value, last.value]).toEqual([null, null])
  })
})
