import { describe, expect, it } from 'vitest'
import type { CaseChange } from '../types'
import { CASE_WORDS, type TryOutcome } from './outcome'
import { alertShown, announceCases, CASES, fieldFor, forbiddenWords, hasCasePage, idRefusal, mayChange, placed, readableSet, recentParts, takeCasesSaid, triedSummary, usedBy } from './page'
import { NO_READ } from './words'

const change = (over: Partial<CaseChange> = {}): CaseChange => ({
  id: 2,
  at: '2026-12-05T10:12:00Z',
  actor: 'ada@example.com',
  via: 'dashboard',
  hash_before: 'a'.repeat(64),
  hash_after: 'b'.repeat(64),
  changes: [{ what: 'The case answering-2, its good examples', was: '1', became: '2' }],
  ...over,
})

describe('the case named new', () => {
  it('has no page, since its address is the form of a new case, and the form refuses the id', () => {
    expect(hasCasePage('new')).toBe(false)
    expect(hasCasePage('New')).toBe(true)
    expect(hasCasePage('answering-2')).toBe(true)
    expect(idRefusal('new')).toBe('"new" is the address of this form: choose another id.')
    expect(idRefusal(' new ')).toBe(CASES.newIsAddress)
    expect(idRefusal('news')).toBeNull()
  })
})

describe('usedBy', () => {
  it('counts the cases of a group', () => {
    const cases = [{ group: 'declining' }, { group: 'answering' }, { group: 'declining' }]

    expect(usedBy(cases, 'declining')).toBe(2)
    expect(usedBy(cases, 'answering')).toBe(1)
    expect(usedBy(cases, 'other')).toBe(0)
  })
})

describe('recentParts', () => {
  it('parts the box line into when and who, which are muted, and what changed', () => {
    expect(recentParts(change())).toEqual({ who: '5 Dec 2026, 10:12, ada@example.com:', said: 'changed the case answering-2: a good example added.' })
  })

  it('names the console when nobody is', () => {
    expect(recentParts(change({ actor: null, via: 'console', at: '2026-12-04T16:40:00Z', changes: [{ what: 'The whole set', was: '3 cases', became: '4 cases' }] }))).toEqual({
      who: '4 Dec 2026, 16:40, the console:',
      said: 'the whole set replaced, 4 cases.',
    })
  })
})

describe('fieldFor', () => {
  const drawn = (at: number) => (at === 0 ? ['phrases', 'limit'] : [])

  it('leads a fault of the case to its field', () => {
    expect(fieldFor('id')).toBe('id')
    expect(fieldFor('group')).toBe('group')
    expect(fieldFor('turns.1')).toBe('turns.1')
  })

  // Fails without: the server's faults of the answers reaching the row, or the part, they are of.
  it("leads a fault of an answer to its row, and the answers' own to their part", () => {
    expect(fieldFor('approvals')).toBe('approvals')
    expect(fieldFor('approvals.*')).toBe('approvals')
    expect(fieldFor('approvals.review.0')).toBe('approvals.review.0')
    expect(fieldFor('approvals.review.0.note')).toBe('approvals.review.0')
  })

  // Fails without: the server's faults of the results reaching the row, or the part, they are of.
  it("leads a fault of a called flow's result to its row, and the results' own to their part", () => {
    expect(fieldFor('subflows.*')).toBe('subflows')
    expect(fieldFor('subflows.note.1')).toBe('subflows.note.1')
  })

  // Fails without: an option the form does not draw would lead to a field of its own that no longer exists.
  it('leads a check as a whole and an option the form does not draw to its choice, and a drawn option to its place', () => {
    expect(fieldFor('checks.1', drawn)).toBe('checks.1.use')
    expect(fieldFor('checks.1.use', drawn)).toBe('checks.1.use')
    expect(fieldFor('checks.0.phrases', drawn)).toBe('checks.0.phrases')
    expect(fieldFor('checks.0.limit', drawn)).toBe('checks.0.limit')
    expect(fieldFor('checks.1.limit', drawn)).toBe('checks.1.use')
    expect(fieldFor('checks.0.phrases')).toBe('checks.0.use')
  })

  // Fails without: a fault of a part of an example would lead to a box that no longer exists.
  it("leads every failure of an example to the example", () => {
    expect(fieldFor('good.1')).toBe('good.1')
    expect(fieldFor('bad.0.text')).toBe('bad.0')
    expect(fieldFor('bad.2.route')).toBe('bad.2')
    expect(fieldFor('good.0.ended_at')).toBe('good.0')
    expect(fieldFor('good.0.fixed')).toBe('good.0')
  })

  it("leads the set's own faults to runs, a group's field and the judge's", () => {
    expect(fieldFor('runs')).toBe('runs')
    expect(fieldFor('groups.declining.threshold')).toBe('groups.declining.threshold')
    expect(fieldFor('groups.declining.kind')).toBe('groups.declining.kind')
    expect(fieldFor('groups.declining')).toBe('groups.declining.name')
    expect(fieldFor('groups.a.b.kind')).toBe('groups.a.b.kind')
    expect(fieldFor('judge')).toBe('judge.model')
    expect(fieldFor('judge.instructions')).toBe('judge.instructions')
    expect(fieldFor('judge.not_asked')).toBe('judge.not_asked')
    expect(fieldFor('judge.temperature')).toBe('judge.temperature')
    expect(fieldFor('judge.max_tokens')).toBe('judge.max_tokens')
    expect(fieldFor('judge.others')).toBeNull()
  })

  it('leads a fault of the set or the stamp nowhere: it is said in the summary alone', () => {
    expect(fieldFor('set')).toBeNull()
    expect(fieldFor('stamp')).toBeNull()
    expect(fieldFor('elsewhere.0')).toBeNull()
  })
})

describe('triedSummary', () => {
  // Fails without: the one box a try's problem is drawn in, with the heading that says whether anything was played.
  it('names a try that played nothing and one that played, and says nothing without an alert', () => {
    const tried = (line: string | null, alert: string | null): TryOutcome => ({ ok: false, alert, line, fields: {}, examples: {} })

    expect(triedSummary(tried(null, 'The case has problems.'), 0)).toEqual({ heading: CASES.notTried, intro: null, alert: 'The case has problems.', stale: false })
    expect(triedSummary(tried('1 of 2 examples do what they should.', 'The case has problems.'), 2)).toEqual({ heading: CASES.hasProblems, intro: null, alert: null, stale: false })
    expect(triedSummary(tried(null, null), 0)).toBeNull()
    expect(triedSummary(null, 0)).toBeNull()
  })
})

describe('alertShown', () => {
  it('leaves out that the case or the set has problems while the list says which', () => {
    expect(alertShown('The case has problems.', 2)).toBeNull()
    expect(alertShown('The set has problems.', 1)).toBeNull()
    expect(alertShown('The case has problems.', 0)).toBe('The case has problems.')
  })

  it('keeps any other sentence', () => {
    expect(alertShown(CASES.unreadable, 3)).toBe(CASES.unreadable)
    expect(alertShown('A case set needs at least one case.', 0)).toBe('A case set needs at least one case.')
    expect(alertShown(null, 0)).toBeNull()
  })
})

describe('what a save says on the cases page', () => {
  it('is said once, for the flow it was made on', () => {
    announceCases('cased', 'The case answering-2 is saved.')
    expect(takeCasesSaid('other')).toBeNull()
    expect(takeCasesSaid('cased')).toBeNull()

    announceCases('cased', 'The case answering-2 is saved.')
    expect(takeCasesSaid('cased')).toBe('The case answering-2 is saved.')
    expect(takeCasesSaid('cased')).toBeNull()
  })
})

describe('placed', () => {
  const requires = (at: number) => (at === 0 ? ['phrases', 'limit'] : [])
  const labels = (_at: number, key: string) => (key === 'phrases' ? 'Phrases' : null)

  // Fails without: a fault of an option stays under its check's name and its link says the key, not the field's label.
  it("lists each fault in the form's order, linked to its field, as a sentence, and says it under the field", () => {
    const said = placed(
      {
        set: ['declining-1: check 1 uses old_check, which is not registered'],
        'checks.0.phrases': ['answering-2: check 1 phrases must be a list of strings'],
        'checks.0.limit': ['answering-2: check 1 limit must be a number'],
        id: ['answering-1: the id is used twice'],
      },
      requires,
      labels,
    )

    expect(said.items).toEqual([
      { label: 'Its id', text: 'the id is used twice.', target: 'id' },
      { label: 'Check 1, limit', text: 'check 1 limit must be a number.', target: 'checks.0.limit' },
      { label: 'Check 1, Phrases', text: 'check 1 phrases must be a list of strings.', target: 'checks.0.phrases' },
      { label: null, text: 'declining-1: check 1 uses old_check, which is not registered.', target: null },
    ])
    expect(said.byField).toEqual({
      id: ['The id is used twice.'],
      'checks.0.limit': ['Check 1 limit must be a number.'],
      'checks.0.phrases': ['Check 1 phrases must be a list of strings.'],
    })
  })

  it('says a fault under a list with no index without a field: it names no example to lead to', () => {
    const said = placed({ good: ['answering-2: good example 2 fails: no_new_numbers: the text holds numbers no turn does: 50'] }, requires)

    expect(said.items).toEqual([{ label: null, text: 'fails its checks: no_new_numbers: the text holds numbers no turn does: 50.', target: null }])
    expect(said.byField).toEqual({})
  })

  it("leads an example's failure to its text, and says it in the page's words", () => {
    const said = placed({ 'good.1': ['answering-2: good example 2 fails: no_new_numbers: the text holds numbers no turn does: 50'] }, requires)

    expect(said.items).toEqual([{ label: 'Good example 2', text: 'fails its checks: no_new_numbers: the text holds numbers no turn does: 50.', target: 'good.1' }])
    expect(said.byField).toEqual({ 'good.1': ['Fails its checks: no_new_numbers: the text holds numbers no turn does: 50.'] })
  })

  it('says a fault of no field without a label, and under no field', () => {
    const said = placed({ set: ['declining-1: check 1 uses old_check, which is not registered'], stamp: ['stamp must be the stamp the page read'] }, requires)

    expect(said.items).toEqual([
      { label: null, text: 'declining-1: check 1 uses old_check, which is not registered.', target: null },
      { label: null, text: 'stamp must be the stamp the page read.', target: null },
    ])
    expect(said.byField).toEqual({})
  })

  it('keeps a sentence that ends already as it ends', () => {
    expect(placed({ id: [CASES.newIsAddress] }, requires).items).toEqual([{ label: 'Its id', text: CASES.newIsAddress, target: 'id' }])
  })
})

describe('what the cases as read allow', () => {
  const answer = (over: { problems?: string[]; can_change?: boolean } = {}) => ({ problems: [], can_change: true, ...over })

  // Fails without: a set with a problem is offered for a change, or one who may not change it is.
  it('is readable while the set has no problem, and changeable only by one who may change a readable set', () => {
    expect([readableSet(answer()), mayChange(answer())]).toEqual([true, true])
    expect([readableSet(answer({ problems: ['groups.x is not an object'] })), mayChange(answer({ problems: ['groups.x is not an object'] }))]).toEqual([false, false])
    expect(mayChange(answer({ can_change: false }))).toBe(false)
    expect([readableSet(null), mayChange(null)]).toEqual([true, false])
  })

  // Fails without: one who may read the cases but not change them is told he may not read them.
  it('says why the form is not shown: no reading without an answer, no change with one', () => {
    expect(forbiddenWords(null)).toBe(NO_READ)
    expect(forbiddenWords(answer({ can_change: false }))).toBe(CASE_WORDS.notAllowed)
  })
})
