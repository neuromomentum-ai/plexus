import { describe, expect, it } from 'vitest'
import { fieldsFrom, type InputField } from '../components/fields/inputFields'
import { clone } from '../plain'
import type { FormState } from '../runInputForm'
import type { CaseData } from '../types'
import { newCase, newRule, newTurn, NO_NODES, toCase, toForm, toSetForm, toSetPayload, turnEdited, turnUnshown, type CaseForm } from './form'
import { keptCase, keptSet, resumedCase, resumedSet } from './kept'
import { askedAt } from './testing'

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
    const form = newCase(['g'], NO_NODES, list(TOPIC))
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
    const form = typed(toForm(read, NO_NODES, fields), { count: { text: '12a' } })
    form.turns.push(newTurn(fields))

    const again = back(form, toForm(read, NO_NODES, fields))

    expect(JSON.stringify(keptCase(again))).toBe(JSON.stringify(keptCase(form)))
    expect(toCase(again)).toEqual(toCase(form))
    expect(new Set([...form.turns, ...again.turns, newTurn(fields)].map((turn) => turn.key)).size).toBe(5)
  })
})

// Fails without: a field typed in and put back still counts as an edit, and its draft stays.
it('is the same once a field changed is changed back', () => {
  const form = toForm(stored({ topic: 'x' }), NO_NODES, list(TOPIC))

  const again = typed(typed(form, { topic: { text: 'y' } }), { topic: { text: 'x' } })

  expect(again.turns[0]!.touched).toEqual(['topic'])
  expect(keptCase(again)).toEqual(keptCase(form))
})

// Fails without: a turn that became what was typed in it still counted as an edit for what it was typed over, and the draft offered for good.
it.each([
  ['fields', list(TOPIC, COUNT), { topic: 'x', count: 2 }, { count: 2, topic: 'y' }, (form: CaseForm) => typed(form, { topic: { text: 'y' } })],
  ['a box', null, { text: 'x', more: 1 }, { more: 1, text: 'y' }, (form: CaseForm) => ({ ...form, turns: [{ ...form.turns[0]!, text: 'y' }] })],
])('is no edit of a case whose turn in %s became what was typed', (_, fields, before, since, type) => {
  const read = toForm(stored(since), NO_NODES, fields)

  expect(keptCase(back(type(toForm(stored(before), NO_NODES, fields)), read))).toEqual(keptCase(read))
})

// Fails without: a check, an example, an answer or a result that became what was typed still counted as an edit for what it was typed over, and the draft offered for good.
it('is no edit of a case whose checks, examples, answers and results became what was typed', () => {
  const before = stored('Hi', { checks: [{ use: 'length', most: 1 }], good: [{ text: 'a', ended_at: 'done' }], bad: [{ text: 'b', earlier: [{ text: 'c' }] }], approvals: { sign: [{ answer: 'yes' }] }, subflows: { note: ['failed'] } })
  const since = stored('Hi', { checks: [{ use: 'length', most: 2 }], good: [{ text: 'z', ended_at: 'done' }], bad: [{ text: 'b', earlier: [{ text: 'd' }] }], approvals: { sign: [{ answer: 'no' }] }, subflows: { note: ['refused'] } })
  const form = toForm(before, askedAt(['sign'], { note: 'Customer note' }))
  form.checks[0]!.options.most = 2
  form.good[0]!.text = 'z'
  ;(form.bad[0]!.earlier as { text: string }[])[0]!.text = 'd'
  form.approvals.nodes[0]!.rows[0]!.answer = 'no'
  form.subflows.nodes[0]!.rows[0]!.result = 'refused'
  const read = toForm(since, askedAt(['sign'], { note: 'Customer note' }))

  expect(keptCase(back(form, read))).toEqual(keptCase(read))
})

// Fails without: a value typed before its name, which no save sends, is dropped by "Continue".
it('keeps a value of an example that has no name yet', () => {
  const read = toForm(stored('Hi', { good: [{ text: 'a', earlier: [{ text: 'c' }] }] }))
  const form = clone(read)
  const unnamed = { key: 9, name: '', value: 'typed' }
  form.good[0]!.holds.push(unnamed)
  const inEarlier = clone(read)
  ;(inEarlier.good[0]!.earlier as { holds: object[] }[])[0]!.holds.push(unnamed)

  expect(back(form, read).good[0]!.holds).toEqual([unnamed])
  expect((back(inEarlier, read).good[0]!.earlier as { holds: object[] }[])[0]!.holds).toEqual([unnamed])
})

describe('a kept turn the newest version no longer fits', () => {
  // Fails without: what was typed in a field that is gone is dropped without a word.
  it('keeps what was typed in a field no longer named, says its name under the turn, and sends it', () => {
    const read = stored({ topic: 'x', count: 2 })
    const form = typed(toForm(read, NO_NODES, list(TOPIC, COUNT)), { count: { text: '7' } })

    const again = back(form, toForm(read, NO_NODES, list(TOPIC)))

    expect(turnUnshown(again.turns[0]!, again.fields)).toEqual(['count'])
    expect(toCase(again).turns).toEqual([{ topic: 'x', count: 7 }])
  })

  // Fails without: a field of a group that is gone takes what was typed in it along.
  it('does so inside a group too', () => {
    const read = stored({ order: { number: 'A', paid: true } })
    const form = typed(toForm(read, NO_NODES, list(ORDER)), { order: { group: { number: { text: 'B' }, paid: { choice: 'false' } } } })

    const again = back(form, toForm(read, NO_NODES, list({ ...ORDER, fields: [{ name: 'number', type: 'string' }] })))

    expect(turnUnshown(again.turns[0]!, again.fields)).toEqual(['order.paid'])
    expect(toCase(again).turns).toEqual([{ order: { number: 'B', paid: false } }])
  })

  // Fails without: a turn typed in a box is empty once the version names fields, or one typed in fields is lost once it names none.
  it.each([
    ['a box, now fields', null, list({ name: 'text', type: 'string' }), 'Hello'],
    ['fields, now a box', list({ name: 'text', type: 'string' }), null, 'Hello'],
  ])('carries the text from %s', (_, before, now, text) => {
    const form = toForm(stored('Hi'), NO_NODES, before)
    const changed = before === null ? { ...form, turns: [{ ...form.turns[0]!, text }] } : typed(form, { text: { text } })

    expect(toCase(back(changed, toForm(stored('Hi'), NO_NODES, now))).turns).toEqual([text])
  })

  // Fails without: the field for a turn stored as a number is drawn empty once the version names fields, while the save sends the number.
  it('shows a turn stored as a number that nobody touched in its field, and sends it as stored', () => {
    const again = back(toForm(stored(5), NO_NODES), toForm(stored(5), NO_NODES, list({ name: 'text', type: 'string' })))

    expect(again.turns[0]!.state).toEqual({ text: { text: '5' } })
    expect(toCase(again).turns).toEqual([5])
  })

  // Fails without: a field the version now gives a list to choose from is drawn with what its box held, and shows nothing chosen.
  it('carries what was typed in a field that is drawn otherwise now', () => {
    const read = stored({ topic: 'x' })
    const form = typed(toForm(read, NO_NODES, list(TOPIC)), { topic: { text: 'sport' } })

    const again = back(form, toForm(read, NO_NODES, list({ ...TOPIC, one_of: ['sport', 'x'] })))

    expect(again.turns[0]!.state).toEqual({ topic: { choice: 'sport' } })
  })

  // Fails without: an answer given at an approval the version no longer asks for is dropped.
  it('keeps the answers at an approval no longer asked, and asks at a new one', () => {
    const read = stored('Hi', { approvals: { sign: [{ answer: 'yes' }] } })
    const form = toForm(read, askedAt(['sign']))
    form.approvals.nodes[0]!.rows[0]!.answer = 'no'

    const again = back(form, toForm(read, askedAt(['other'])))

    expect(again.approvals.nodes.map((node) => node.id)).toEqual(['other'])
    expect(toCase(again).approvals).toEqual({ sign: [{ answer: 'no' }] })
  })

  // Fails without: a result added and not saved is dropped from the draft, or drawn under the name the called flow had.
  it('keeps a result added, under the name its flow has now, and one at a node no longer asked', () => {
    const read = stored('Hi')
    const form = toForm(read, askedAt([], { note: 'Customer note', gone: 'Restock' }))
    form.subflows.nodes[0]!.rows.push({ result: 'refused' })
    form.subflows.nodes[1]!.rows.push({ result: 'failed' })

    const again = back(form, toForm(read, askedAt([], { note: 'Note to a customer' })))

    expect(again.subflows.nodes).toEqual([{ id: 'note', name: 'Note to a customer', rows: [{ result: 'refused' }] }])
    expect(toCase(again).subflows).toEqual({ note: ['refused'], gone: ['failed'] })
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

  // Fails without: a set that became what was typed still counted as an edit for what it was typed over, and the draft offered for good.
  it('is no edit of a set that became what was typed', () => {
    const since = { runs: 3, groups: { g: { threshold: 0.8, kind: 'safety' } }, judge: { ...SET.judge, instructions: 'j', not_asked: { text: ['b'] } }, cases: [] }
    const typedOver = toSetForm(SET as never)
    const set = { ...typedOver, runs: '3', groups: [{ ...typedOver.groups[0]!, threshold: '0.8' }], judge: { ...typedOver.judge, instructions: 'j', rules: [{ ...newRule('text'), values: ['b'] }] } }
    const read = { set: toSetForm(since as never), first: null }

    expect(keptSet(resumedSet(clone(keptSet({ set, first: null })), read, newCase([])))).toEqual(keptSet(read))
  })

  // Fails without: what was typed in a judge that is off, which no save sends, is dropped by "Continue".
  it('keeps what was typed in a judge that is off', () => {
    const read = { set: toSetForm({ ...SET, judge: null } as never), first: null }
    const set = { ...read.set, judge: { ...read.set.judge, instructions: 'typed' } }

    expect(resumedSet(clone(keptSet({ set, first: null })), read, newCase([])).set.judge.instructions).toBe('typed')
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
  const form = toForm(stored({ key: '7', more: { key: 1 } }), NO_NODES, list({ name: 'key', type: 'string' }))

  expect(toCase(back(form, form))).toEqual(toCase(form))
  expect(keptCase(form).turns[0]!.state).toEqual({ key: { text: '7' } })
})

// Fails without: the note and the box of a run are lost with the kept edits, or one form's run appears on another's.
it('keeps what a form draws of its run, and no such key for another form', () => {
  const plain = newCase(['g'])
  const filled: CaseForm = { ...plain, from: { run: { id: 812, started_at: null, version: 3 }, before: 0, handled: [], none: null, answer: null, side: null, approvals: false, subflows: false } }

  expect(keptCase(filled).from).toEqual(filled.from)
  expect(keptCase(plain)).not.toHaveProperty('from')
  expect(back(filled, plain).from).toEqual(filled.from)
  expect(back(plain, filled).from).toBeUndefined()
})
