import { describe, expect, it } from 'vitest'
import { fieldsFrom, type InputField } from '../components/fields/inputFields'
import { afterRemoved, caseFromRun, FROM_RUN, marked, noteLead, owesChoice, type RunCase, type RunFill } from './fromRun'
import { caseBody, newCase, newExample, toCase, type CaseForm } from './form'
import { writeExample } from './examples'
import { askedAt } from './testing'
import { wordsOf } from '../lineParts'

const fields = (...list: Record<string, unknown>[]): InputField[] => fieldsFrom(list)!

const run = (over: Partial<RunCase> = {}): RunCase => ({
  run: { id: 812, started_at: '2026-12-13T12:31:00Z', version: 3, status: 'done' },
  turns: [{ text: 'Hi' }],
  earlier: [],
  answer: { text: 'Hello' },
  approvals: {},
  subflows: {},
  steps: [],
  ...over,
})

const made = (read: Partial<RunCase> = {}, nodes = askedAt([]), list: InputField[] | null = null): CaseForm => caseFromRun(run(read), newCase(['g'], nodes, list))

/** The form with the three parts a choice of a side gives it. */
const turned = (form: CaseForm, to: 'good' | 'bad'): CaseForm => ({ ...form, ...marked(form, to) })

const texts = (form: CaseForm): { good: string[]; bad: string[] } => ({ good: form.good.map((one) => one.text), bad: form.bad.map((one) => one.text) })

const written = (form: CaseForm, text: string, kind: 'good' | 'bad'): CaseForm => ({ ...form, [kind]: [{ ...newExample(), text }] })

describe('the turns of a case made from a run', () => {
  // Fails without: a turn of the conversation is lost, or a stored empty object is written back as a text.
  it('are the read turns, written back as read', () => {
    const turns = [{ text: 'one' }, {}, { text: 'three', more: 1 }]
    const form = made({ turns })

    expect(form.turns.map((turn) => [turn.text, turn.rest])).toEqual([['one', {}], ['', {}], ['three', { more: 1 }]])
    expect(toCase(form).turns).toEqual(turns)
    expect(form.from!.before).toBe(2)
  })

  // Fails without: an input of an older version throws where its keys or types differ from the fields, or a key no field names is dropped.
  it('are drawn by the fields, with what they do not name beside them', () => {
    const form = made({ turns: [{ topic: { deep: true }, count: 'many', old: 1 }] }, askedAt([]), fields({ name: 'topic', type: 'string' }, { name: 'count', type: 'integer' }))

    expect(form.turns[0]!.rest).toEqual({ old: 1 })
    expect(toCase(form).turns).toEqual([{ topic: { deep: true }, count: 'many', old: 1 }])
  })
})

// Fails without: a save writes an answer or a result at a node the form never drew, or one the run gave is not shown.
it('takes answers and results only at the nodes the form draws', () => {
  const approvals = { sign: [{ answer: 'no', note: 'Too much' }], gone: [{ answer: 'yes' }] }
  const subflows = { call: ['failed'], gone: ['refused'] }
  const form = made({ approvals, subflows }, askedAt(['sign'], { call: 'Note' }))

  expect([toCase(form).approvals, toCase(form).subflows]).toEqual([{ sign: [{ answer: 'no', note: 'Too much' }] }, { call: ['failed'] }])
  expect(Object.keys(form.approvals.kept as object)).toEqual(['sign'])
  expect([form.from!.approvals, form.from!.subflows]).toEqual([true, true])

  const none = made({ approvals: { gone: [{ answer: 'yes' }] }, subflows: { gone: ['failed'] } }, askedAt(['sign'], { call: 'Note' }))

  expect(toCase(none)).not.toHaveProperty('approvals')
  expect(toCase(none)).not.toHaveProperty('subflows')
  expect([none.from!.approvals, none.from!.subflows]).toEqual([false, false])
})

// Fails without: a value of the run's answer, or an answer of an earlier turn, is not in the example it becomes.
it('holds the whole answer of a done run, with the answers of the earlier turns', () => {
  const answer = { text: 'Third', ended_at: 'done', fixed: true, order: 'A1', items: ['x', 'y'] }
  const earlier = [{ text: 'First' }, { text: 'Second' }]
  const form = made({ answer, earlier })

  const held = form.from!.answer!
  expect([held.ended_at, held.fixed, held.holds.map((one) => [one.name, one.value]), held.also]).toEqual(['done', true, [['order', 'A1']], { items: ['x', 'y'] }])
  expect(held.earlier).toHaveLength(2)
  expect(writeExample(form.from!.answer!)).toEqual({ ...answer, earlier })
  expect(owesChoice(form)).toBe(true)
  expect(writeExample(made({ answer }).from!.answer!)).toEqual(answer)
})

// Fails without: a run that has no answer asks for one to be marked, or the form says the wrong why.
it.each([
  ['failed', 'failed'],
  ['refused', 'refused'],
  ['waiting', 'unended'],
])('has no answer to mark of a run that is %s', (status, none) => {
  const form = made({ run: { ...run().run, status }, answer: null })

  expect([form.from!.none, form.from!.answer, owesChoice(form)]).toEqual([none, null, false])
})

// Fails without: the note names a step twice, says a skipped one went on by its port, or names one under a run that ended failed.
it('says of each step the run went on from how, once, and nothing of a failed run', () => {
  const step = { node_id: 'fetch', port: 'error', failure: 'node' }
  const skipped = (number: number) => ({ ...step, node_id: 'sum', item: { loop: 'each_item', number, of: 12 }, skipped: true as const })
  const steps = [step, step, skipped(2), skipped(7), { node_id: 'ask', port: 'out', failure: null }]
  const { from } = made({ steps })

  expect(from!.handled).toEqual(['fetch'])
  expect(from!.skipped!.map(wordsOf)).toEqual(['In this run the step sum failed at items 2 and 7 of 12 and the loop each_item skipped them.'])

  const failed = made({ steps, run: { ...run().run, status: 'failed' }, answer: null }).from!

  expect(failed.handled).toEqual([])
  expect(failed).not.toHaveProperty('skipped')
})

// Fails without: the note counts the turns before wrongly, or the set's form says what a new case's says.
it.each([
  [0, false, 'Filled from run 812 of 13 Dec 12:31, version 3. Nothing is saved until you save the case.'],
  [1, false, 'Filled from run 812 of 13 Dec 12:31, version 3, and the turn before it in its conversation. Nothing is saved until you save the case.'],
  [2, false, 'Filled from run 812 of 13 Dec 12:31, version 3, and the 2 turns before it in its conversation. Nothing is saved until you save the case.'],
  [0, true, 'Its first case is filled from run 812 of 13 Dec 12:31, version 3. Nothing is saved until you save runs, groups and judge.'],
  [2, true, 'Its first case is filled from run 812 of 13 Dec 12:31, version 3, and the 2 turns before it in its conversation. Nothing is saved until you save runs, groups and judge.'],
])('leads the note with %i turns before (set form: %s)', (before, first, words) => {
  const from: RunFill = { ...made().from!, before }

  expect(noteLead(from, first)).toBe(words)
})

// Fails without: the line of a run that failed or has not ended reads otherwise than the approved words.
it('says in the approved words why such a run has no answer', () => {
  expect([FROM_RUN.none.failed(812), FROM_RUN.none.unended(812)]).toEqual([
    'Run 812 failed, so it has no answer to mark. Write both examples.',
    'Run 812 has not ended, so it has no answer to mark. Write both examples.',
  ])
})

describe('the choice of a side', () => {
  // Fails without: the blank example stays beside the answer, or a written one is overwritten.
  it('takes the place of a blank first example and stands before a written one', () => {
    expect(texts(turned(made(), 'good'))).toEqual({ good: ['Hello'], bad: [''] })

    const form = turned(written(made(), 'Mine', 'bad'), 'bad')

    expect(texts(form)).toEqual({ good: [''], bad: ['Hello', 'Mine'] })
    expect([form.from!.side, form.from!.answer, owesChoice(form)]).toEqual(['bad', null, false])
  })

  // Fails without: turning the choice back moves what was read over what the person edited, or leaves a list empty.
  it('moves the answer as it is edited by then', () => {
    const form = turned(made(), 'good')
    form.good[0]!.text = 'Edited'

    expect(texts(turned(form, 'bad'))).toEqual({ good: [''], bad: ['Edited'] })
    expect(texts(turned(form, 'good'))).toEqual({ good: ['Edited'], bad: [''] })
  })

  // Fails without: each turn of the choice adds a blank example, or a written one is lost.
  it('grows no list and loses no written example', () => {
    const start = turned(written(made(), 'Mine', 'bad'), 'good')
    const two = { ...start, good: [...start.good, newExample()] }

    expect(texts(turned(turned(two, 'bad'), 'good'))).toEqual({ good: ['Hello'], bad: ['Mine'] })
  })

  // Fails without: an answer removed by the example's own "Remove" comes back with the next choice.
  it('keeps a removed answer out', () => {
    const form = turned(made(), 'good')

    expect(afterRemoved(form, 'bad', 0)).toBe(form.from)
    expect(afterRemoved(form, 'good', 1)).toBe(form.from)

    const gone = { ...form, good: [], from: afterRemoved(form, 'good', 0) }

    expect(gone.from!.side).toBe('gone')
    expect([texts(turned(gone, 'bad')), owesChoice(gone)]).toEqual([{ good: [], bad: [''] }, false])
  })
})

// Fails without: what the form draws of the run is written into the case.
it('writes nothing of the run into the case', () => {
  expect(caseBody(made(), null).case).not.toHaveProperty('from')
})
