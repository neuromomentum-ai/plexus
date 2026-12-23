import { describe, expect, it } from 'vitest'
import { fieldsFrom, type InputField } from '../components/fields/inputFields'
import { clone } from '../plain'
import type { FormState } from '../runInputForm'
import type { CaseData } from '../types'
import { newCase, newRule, newTurn, toCase, toForm, toSetForm, toSetPayload, turnEdited, turnUnshown, type CaseForm } from './form'
import { keptCase, keptSet, resumedCase, resumedSet } from './kept'

const list = (...fields: Record<string, unknown>[]): InputField[] => fieldsFrom(fields)!
const TOPIC = { name: 'topic', type: 'string' }
const COUNT = { name: 'count', type: 'integer' }
const ORDER = { name: 'order', type: 'group', fields: [{ name: 'number', type: 'string' }, { name: 'paid', type: 'boolean' }] }

const stored = (turn: unknown, over: Partial<CaseData> = {}): CaseData => ({ id: 'one', group: 'g', turns: [turn], checks: [], good: ['a'], bad: ['b'], ...over })

/** The draft as the browser gives it back, put into the form as read with these fields. */
const back = (form: CaseForm, read: CaseForm): CaseForm => resumedCase(clone(keptCase(form)), read)

const typed = (form: CaseForm, state: FormState): CaseForm => ({ ...form, turns: [turnEdited(form.turns[0]!, { ...form.turns[0]!.state, ...state })] })

describe('a case as it is kept', () => {
  // Fails without: what the page reads from the server is written to the browser's storage, or a row's own key keeps a change typed back an edit.
  it('holds neither the fields nor the source, and is the same for a turn taken out and added again', () => {
    const form = newCase(['g'], [], list(TOPIC))
    const kept = keptCase(form)

    expect(kept).not.toHaveProperty('fields')
    expect(kept).not.toHaveProperty('source')

    form.turns = [newTurn(form.fields)]
    expect(keptCase(form)).toEqual(kept)
  })

  // Fails without: a half-made row or number of the form is not as it was left, or two turns share a key and one draws over the other.
  it('comes back as it was left, each turn with a key of its own', () => {
    const read = stored({ topic: 'x', count: 2, more: 1 })
    const fields = list(TOPIC, COUNT)
    const form = typed(toForm(read, [], fields), { count: { text: '12a' } })
    form.turns.push(newTurn(fields))

    const again = back(form, toForm(read, [], fields))

    expect(JSON.stringify(keptCase(again))).toBe(JSON.stringify(keptCase(form)))
    expect(toCase(again)).toEqual(toCase(form))
    expect(new Set([...form.turns, ...again.turns, newTurn(fields)].map((turn) => turn.key)).size).toBe(5)
  })
})

// Fails without: a field typed in and put back still counts as an edit, and its draft stays.
it('is the same once a field changed is changed back', () => {
  const form = toForm(stored({ topic: 'x' }), [], list(TOPIC))

  const again = typed(typed(form, { topic: { text: 'y' } }), { topic: { text: 'x' } })

  expect(again.turns[0]!.touched).toEqual(['topic'])
  expect(keptCase(again)).toEqual(keptCase(form))
})

// Fails without: a turn that became what was typed in it still counted as an edit for what it was typed over, and the draft offered for good.
it.each([
  ['fields', list(TOPIC, COUNT), { topic: 'x', count: 2 }, { count: 2, topic: 'y' }, (form: CaseForm) => typed(form, { topic: { text: 'y' } })],
  ['a box', null, { text: 'x', more: 1 }, { more: 1, text: 'y' }, (form: CaseForm) => ({ ...form, turns: [{ ...form.turns[0]!, text: 'y' }] })],
])('is no edit of a case whose turn in %s became what was typed', (_, fields, before, since, type) => {
  const read = toForm(stored(since), [], fields)

  expect(keptCase(back(type(toForm(stored(before), [], fields)), read))).toEqual(keptCase(read))
})

describe('a kept turn the newest version no longer fits', () => {
  // Fails without: what was typed in a field that is gone is dropped without a word.
  it('keeps what was typed in a field no longer named, says its name under the turn, and sends it', () => {
    const read = stored({ topic: 'x', count: 2 })
    const form = typed(toForm(read, [], list(TOPIC, COUNT)), { count: { text: '7' } })

    const again = back(form, toForm(read, [], list(TOPIC)))

    expect(turnUnshown(again.turns[0]!, again.fields)).toEqual(['count'])
    expect(toCase(again).turns).toEqual([{ topic: 'x', count: 7 }])
  })

  // Fails without: a field of a group that is gone takes what was typed in it along.
  it('does so inside a group too', () => {
    const read = stored({ order: { number: 'A', paid: true } })
    const form = typed(toForm(read, [], list(ORDER)), { order: { group: { number: { text: 'B' }, paid: { choice: 'false' } } } })

    const again = back(form, toForm(read, [], list({ ...ORDER, fields: [{ name: 'number', type: 'string' }] })))

    expect(turnUnshown(again.turns[0]!, again.fields)).toEqual(['order.paid'])
    expect(toCase(again).turns).toEqual([{ order: { number: 'B', paid: false } }])
  })

  // Fails without: a turn typed in a box is empty once the version names fields, or one typed in fields is lost once it names none.
  it.each([
    ['a box, now fields', null, list({ name: 'text', type: 'string' }), 'Hello'],
    ['fields, now a box', list({ name: 'text', type: 'string' }), null, 'Hello'],
  ])('carries the text from %s', (_, before, now, text) => {
    const form = toForm(stored('Hi'), [], before)
    const changed = before === null ? { ...form, turns: [{ ...form.turns[0]!, text }] } : typed(form, { text: { text } })

    expect(toCase(back(changed, toForm(stored('Hi'), [], now))).turns).toEqual([text])
  })

  // Fails without: a field the version now gives a list to choose from is drawn with what its box held, and shows nothing chosen.
  it('carries what was typed in a field that is drawn otherwise now', () => {
    const read = stored({ topic: 'x' })
    const form = typed(toForm(read, [], list(TOPIC)), { topic: { text: 'sport' } })

    const again = back(form, toForm(read, [], list({ ...TOPIC, one_of: ['sport', 'x'] })))

    expect(again.turns[0]!.state).toEqual({ topic: { choice: 'sport' } })
  })

  // Fails without: an answer given at an approval the version no longer asks for is dropped.
  it('keeps the answers at an approval no longer asked, and asks at a new one', () => {
    const read = stored('Hi', { approvals: { sign: [{ answer: 'yes' }] } })
    const form = toForm(read, ['sign'])
    form.approvals.nodes[0]!.rows[0]!.answer = 'no'

    const again = back(form, toForm(read, ['other']))

    expect(again.approvals.nodes.map((node) => node.id)).toEqual(['other'])
    expect(toCase(again).approvals).toEqual({ sign: [{ answer: 'no' }] })
  })
})

describe('a set as it is kept', () => {
  const SET = { runs: 2, groups: { g: { kind: 'safety', threshold: 0.9 } }, judge: { model: 'm', instructions: 'i', not_asked: { text: ['a'] } }, cases: [] }

  // Fails without: a rule comes back with the key of another, so typing in one changes both.
  it('comes back as it was left, each rule with a key of its own', () => {
    const set = toSetForm(SET as never)
    ;(set.judge.rules as ReturnType<typeof newRule>[]).push(newRule('ended_at'))
    const read = { set: toSetForm(SET as never), first: null }

    const again = resumedSet(clone(keptSet({ set, first: null })), read, newCase([]))
    const rules = again.set.judge.rules as { key: number }[]

    expect(JSON.stringify(keptSet(again))).toBe(JSON.stringify(keptSet({ set, first: null })))
    expect(toSetPayload(again.set)).toEqual(toSetPayload(set))
    expect(new Set([...rules, ...(set.judge.rules as { key: number }[])].map((rule) => rule.key)).size).toBe(4)
  })

  // Fails without: the first case typed for a flow with no set is dropped once somebody else has stored a set, or a flow whose set is gone asks for no case.
  it('keeps its first case though a set is stored now, and takes the one read where it has none', () => {
    const blank = { set: toSetForm(null), first: newCase(['']) }
    const typedFirst = { ...blank, first: { ...blank.first, id: 'mine' } }

    expect(resumedSet(clone(keptSet(typedFirst)), { set: toSetForm(SET as never), first: null }, blank.first).first?.id).toBe('mine')
    expect(resumedSet(clone(keptSet({ set: blank.set, first: null })), blank, blank.first).first).toEqual(blank.first)
  })
})

// Fails without: a field called `key` in a turn's input is taken for the turn's own key and is not kept.
it('keeps a field of the input that is called key', () => {
  const form = toForm(stored({ key: '7', more: { key: 1 } }), [], list({ name: 'key', type: 'string' }))

  expect(toCase(back(form, form))).toEqual(toCase(form))
  expect(keptCase(form).turns[0]!.state).toEqual({ key: { text: '7' } })
})
