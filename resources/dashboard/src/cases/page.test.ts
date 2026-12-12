import { describe, expect, it } from 'vitest'
import type { CaseChange } from '../types'
import { alertShown, announceCases, CASES, fieldFor, hasCasePage, idRefusal, optionHelp, placed, recentParts, takeCasesSaid, usedBy } from './page'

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

describe('optionHelp', () => {
  it('says what a known option is given as, and JSON for any other', () => {
    expect(optionHelp('phrases')).toBe('A JSON list of phrases.')
    expect(optionHelp('node')).toBe("A node's id, as plain text.")
    expect(optionHelp('limit')).toBe('Plain text, or JSON for a list, a number or an object.')
  })
})

describe('fieldFor', () => {
  const requires = (at: number) => (at === 0 ? ['phrases'] : [])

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

  it('leads a check as a whole to its choice, an option it asks for to its field, and any other to its other options', () => {
    expect(fieldFor('checks.1', requires)).toBe('checks.1.use')
    expect(fieldFor('checks.1.use', requires)).toBe('checks.1.use')
    expect(fieldFor('checks.0.phrases', requires)).toBe('checks.0.phrases')
    expect(fieldFor('checks.0.limit', requires)).toBe('checks.0.others')
  })

  it("leads an example's failure to its text, and a key the form does not show to more of the output", () => {
    expect(fieldFor('good.1')).toBe('good.1')
    expect(fieldFor('bad.0.text')).toBe('bad.0')
    expect(fieldFor('good.0.ended_at')).toBe('good.0.ended_at')
    expect(fieldFor('good.0.fixed')).toBe('good.0.fixed')
    expect(fieldFor('bad.2.route')).toBe('bad.2.more')
    expect(fieldFor('good.0.more')).toBe('good.0.more')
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
    expect(fieldFor('judge.temperature')).toBe('judge.others')
    expect(fieldFor('judge.others')).toBe('judge.others')
  })

  it('leads a fault of the set or the stamp nowhere: it is said in the summary alone', () => {
    expect(fieldFor('set')).toBeNull()
    expect(fieldFor('stamp')).toBeNull()
    expect(fieldFor('elsewhere.0')).toBeNull()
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
  const requires = (at: number) => (at === 0 ? ['phrases'] : [])

  it("lists each fault in the form's order, linked to its field, as a sentence, and says it under the field", () => {
    const said = placed(
      {
        set: ['declining-1: check 1 uses old_check, which is not registered'],
        'checks.0.phrases': ['answering-2: check 1 phrases must be a list of strings'],
        'checks.0.limit': ['answering-2: check 1 limit must be a number'],
        id: ['answering-1: the id is used twice'],
      },
      requires,
    )

    expect(said.items).toEqual([
      { label: 'Its id', text: 'the id is used twice.', target: 'id' },
      { label: 'Check 1, limit', text: 'check 1 limit must be a number.', target: 'checks.0.others' },
      { label: 'Check 1, phrases', text: 'check 1 phrases must be a list of strings.', target: 'checks.0.phrases' },
      { label: null, text: 'declining-1: check 1 uses old_check, which is not registered.', target: null },
    ])
    expect(said.byField).toEqual({
      id: ['The id is used twice.'],
      'checks.0.others': ['Check 1 limit must be a number.'],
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
