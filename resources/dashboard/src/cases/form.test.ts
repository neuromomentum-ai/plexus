import { describe, expect, it } from 'vitest'
import type { CaseData, CaseSetData } from '../types'
import { recordFields, startForm, type StartSource } from '../startFields'
import type { FormState, ItemsState } from '../runInputForm'
import { fieldsFrom } from '../components/fields/inputFields'
import { newCheck } from './checks'
import { caseBody, filledTurn, firstGroup, judgeForm, judgeWaits, newCase, newExample, newGroup, newRule, newTurn, NO_NODES, setBody, setFaults, toCase, toForm, toSetForm, toSetPayload, tryBody, turnEdited, turnFaults, turnUnshown, withoutStored, writeJudge } from './form'
import { askedAt, caseOf } from './testing'

/** A case holding every kind of key the form does not show. */
const everything = (): CaseData => ({
  id: 'answering-2',
  group: 'answering',
  note: { by: 'a host', n: [1, 2] },
  turns: ['Can it read my documents?', { text: 'And PDFs?', lang: 'lt', meta: { a: 1 } }, { text: 'Last' }],
  checks: [
    { use: 'contains_any', phrases: ['documents', 'knowledge base'], mode: { strict: true }, ratio: 0.5, flag: false, nothing: null, empty: '' },
    { use: 'no_new_numbers' },
    { use: 'host_check', anything: 'else', count: 5, as_text: '5' },
  ],
  good: [
    'A plain string.',
    { text: 'Yes.', fixed: false },
    { text: 'Fixed.', fixed: true, ended_at: 'declined', route: ['a', 'b'], earlier: [{ text: 'x' }, {}], host_key: { deep: [1] } },
    { route: ['only'] },
    { text: 'No end', fixed: false, ended_at: null },
    { text: 'Odd fixed', fixed: 'yes' },
  ],
  bad: [{ text: 'I cannot help.', fixed: false }, 'Plain bad'],
})

describe('toForm and toCase', () => {
  it('give back a case holding every kind of key the form does not show', () => {
    expect(toCase(toForm(everything()))).toEqual(everything())
  })

  it('shows the turns, the checks and the examples as the form holds them', () => {
    const form = toForm(everything())

    expect(form.id).toBe('answering-2')
    expect(form.group).toBe('answering')
    expect(form.turns.map((turn) => turn.text)).toEqual(['Can it read my documents?', 'And PDFs?', 'Last'])
    expect(form.checks[0]).toMatchObject({ use: 'contains_any', options: { phrases: ['documents', 'knowledge base'], mode: { strict: true }, ratio: 0.5, flag: false, nothing: null, empty: '' } })
    expect(form.checks[1]).toMatchObject({ use: 'no_new_numbers', options: {} })
    expect(form.good[0]).toMatchObject({ text: 'A plain string.', fixed: false, ended_at: '' })
    expect(form.good[2]).toMatchObject({ text: 'Fixed.', fixed: true, ended_at: 'declined', route: { stored: ['a', 'b'] }, also: { host_key: { deep: [1] } } })
    expect(form.good[3]).toMatchObject({ text: '' })
  })

  it('keeps a turn read as a string a string, and a turn read as an object an object', () => {
    const saved = toCase(toForm({ ...everything(), turns: ['a', { text: 'b' }] }))

    expect(saved.turns).toEqual(['a', { text: 'b' }])
  })

  it('writes the typed text of a turn, and of a turn with more than its text', () => {
    const form = toForm(everything())
    form.turns[0]!.text = 'Changed'
    form.turns[1]!.text = 'Changed too'

    expect(toCase(form).turns).toEqual(['Changed', { text: 'Changed too', lang: 'lt', meta: { a: 1 } }, { text: 'Last' }])
  })

  it('keeps an option read as a plain string a string, however it reads, until it is changed', () => {
    const form = toForm(everything())
    const saved = toCase(form)

    expect((saved.checks[2] as Record<string, unknown>).as_text).toBe('5')
    expect((saved.checks[2] as Record<string, unknown>).count).toBe(5)
  })

  // Fails without: a check changed in the form would be written as the stored one, or an untouched one rebuilt from its values.
  it('writes a changed option of a check as its value, and the check as stored while it is untouched', () => {
    const form = toForm(everything())

    expect(toCase(form).checks[0]).toBe(form.checks[0]!.read)
    form.checks[0]!.options.phrases = ['a', 'b']
    expect(toCase(form).checks[0]).toMatchObject({ use: 'contains_any', phrases: ['a', 'b'], ratio: 0.5, nothing: null, empty: '' })
    expect(toCase(form).checks[1]).toEqual({ use: 'no_new_numbers' })
  })

  // Fails without: a check added would be written as an empty object.
  it('writes a check added in the form as its name and its options', () => {
    const form = newCase(['a'])
    form.checks = [{ ...newCheck('equals'), options: { text: 'x' } }]

    expect(toCase(form).checks[0]).toEqual({ use: 'equals', text: 'x' })
  })

  it('writes the examples as a string when nothing but their text is said, and as an output when more is', () => {
    const form = toForm({ ...everything(), good: ['plain', { text: 'obj', fixed: false }] })
    form.good.push(newExample())
    form.good[2]!.text = 'new one'
    form.good.push({ ...newExample(), text: 'fixed one', fixed: true })
    form.good.push({ ...newExample(), text: 'ended', ended_at: 'declined' })
    form.good.push({ ...newExample(), text: 'route', route: [{ node: 'ask', port: 'yes' }] })

    expect(toCase(form).good).toEqual(['plain', { text: 'obj', fixed: false }, 'new one', { text: 'fixed one', fixed: true }, { text: 'ended', ended_at: 'declined' }, { text: 'route', route: [{ node: 'ask', port: 'yes' }] }])
  })

  // Fails without: "Not said" would be stored as ended_at "", which the server reads as a node id.
  it('writes a changed example field over the one read, and no ended_at for one cleared', () => {
    const form = toForm(everything())
    form.good[2]!.ended_at = ''
    form.good[2]!.fixed = false
    form.good[2]!.text = 'Changed'

    expect(toCase(form).good[2]).toStrictEqual({ text: 'Changed', fixed: false, route: ['a', 'b'], earlier: [{ text: 'x' }, {}], host_key: { deep: [1] } })
  })

  it('keeps a case-level key the form does not show', () => {
    expect(toCase(toForm(everything())).note).toEqual({ by: 'a host', n: [1, 2] })
  })

  // Fails without: approvals kept through a version that has no approval node, and none sent for a case that has none.
  it('gives back the answers of a person as read, drawn or not, and no key for a case without them', () => {
    const answered = { ...everything(), approvals: { gone: [{ answer: 'none' }], review: [{ note: 'Shorter.', answer: 'no' }, { answer: 'yes' }] } }

    expect(toCase(toForm(answered, askedAt(['review'])))).toEqual(answered)
    expect(JSON.stringify(toCase(toForm(answered, NO_NODES)).approvals)).toBe(JSON.stringify(answered.approvals))
    expect(toCase(toForm(everything(), askedAt(['review'])))).not.toHaveProperty('approvals')
  })

  // Fails without: a new case drawing the approvals of the flow's version.
  it('gives a blank case the approval nodes to answer at, and sends none until one is answered', () => {
    const form = newCase(['answering'], askedAt(['review']))

    expect(form.approvals.nodes).toEqual([{ id: 'review', flow: null, rows: [] }])
    expect(toCase(form)).not.toHaveProperty('approvals')
  })

  // Fails without: the results of called flows written beside the answers, drawn or not, and the key left out of a case without them.
  it('gives back what a called flow answers as read, takes one added, and has no key for a case without it', () => {
    const called = { ...everything(), subflows: { gone: ['failed'], note: ['refused'] } }
    const form = toForm(everything(), askedAt([], { note: 'Customer note' }))

    expect(toCase(toForm(called, askedAt([], { note: 'Customer note' })))).toEqual(called)
    expect(toCase(toForm(called)).subflows).toEqual(called.subflows)
    expect(toCase(form)).not.toHaveProperty('subflows')

    form.subflows.nodes[0]!.rows.push({ result: 'failed' })
    expect(toCase(form).subflows).toEqual({ note: ['failed'] })
  })

  it('gives a blank case one turn, one example of each kind and the first group', () => {
    const form = newCase(['declining', 'answering'])

    expect(form).toMatchObject({ id: '', group: 'declining' })
    expect(form.turns).toHaveLength(1)
    expect(form.good).toHaveLength(1)
    expect(form.bad).toHaveLength(1)
    expect(toCase(form)).toEqual({ id: '', group: 'declining', turns: [''], checks: [], good: [''], bad: [''] })
  })
})

/** A chat flow's list as the cases' read gives it: its text first, a whole number that is required, a text of two values. */
const CHAT = fieldsFrom([
  { name: 'text', type: 'string', required: true },
  { name: 'order', type: 'integer', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
])!

/** A list that names no text, as a flow started by hand may. */
const BY_HAND = fieldsFrom([
  { name: 'order', type: 'integer', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
])!

describe('a turn drawn by the fields the newest version names', () => {
  // Fails without: a turn written by inputFrom() of its fields' state.
  it("writes the fields' values, and nothing for one left at Not given", () => {
    const form = toForm(caseOf([{ text: 'Hi' }]), NO_NODES, CHAT)
    form.turns[0] = turnEdited(form.turns[0]!, { ...form.turns[0]!.state, order: { text: '1042' } })

    expect(form.turns[0]!.state.tone).toEqual({ choice: '' })
    expect(toCase(form).turns).toEqual([{ text: 'Hi', order: 1042 }])
  })

  // Fails without: the keys no field names kept in the turn's rest.
  it('opens a stored turn with the keys no field names in its rest, and writes them back', () => {
    const form = toForm(caseOf([{ text: 'Hi', order: 1042, more: true }]), NO_NODES, CHAT)

    expect(form.turns[0]!.rest).toEqual({ more: true })
    expect(toCase(form).turns).toEqual([{ text: 'Hi', order: 1042, more: true }])
  })

  // Fails without: a turn of a list with no text written from its fields alone.
  it('writes no text for a list that names none', () => {
    const form = newCase(['g'], NO_NODES, BY_HAND)
    form.turns[0]!.state = { ...form.turns[0]!.state, order: { text: '7' } }

    expect(toCase(form).turns).toEqual([{ order: 7 }])
  })

  // Fails without: an empty new turn of a list that names no text written as the text '' and refused in the wrong sentence.
  it('writes an empty new turn of a list that names no text as an object without text', () => {
    expect(toCase(newCase(['g'], NO_NODES, BY_HAND)).turns).toEqual([{}])
  })

  // Fails without: a stored turn that gives nothing written back with an empty text it never held.
  it('writes a stored turn that gives nothing back as it was', () => {
    expect(toCase(toForm({ ...everything(), turns: [{}] })).turns).toEqual([{}])
  })

  // Fails without: a turn read as a string written back as one while it holds only its text.
  it('keeps a turn read as a string a string', () => {
    expect(toCase(toForm(caseOf(['Hi']), NO_NODES, CHAT)).turns).toEqual(['Hi'])
    expect(toCase(newCase(['g'], NO_NODES, CHAT)).turns).toEqual([''])
  })

  // Fails without: a new turn given a state other than the fields' empty one.
  it('gives a new turn the empty state of the fields', () => {
    expect(newTurn(BY_HAND).state).toEqual({ order: { text: '' }, tone: { choice: '' } })
  })
})

/** A chat flow's list whose tone is a text of two values and whose note is a text. */
const TONED = fieldsFrom([
  { name: 'text', type: 'string', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
  { name: 'note', type: 'string' },
])!

describe('a turn whose stored values the newest list no longer takes', () => {
  // Fails without: a field the person has not touched written back as stored, so that the save's check refuses it.
  it('writes back untouched what the fields cannot hold: a number in a choice of texts, a number in a text', () => {
    const form = toForm(caseOf([{ text: 'Hi', tone: 5, note: 1042 }, { text: 'Bye', tone: true }]), NO_NODES, TONED)

    expect(toCase(form).turns).toEqual([{ text: 'Hi', tone: 5, note: 1042 }, { text: 'Bye', tone: true }])
  })

  // Fails without: a required choice the turn does not hold shown at its first value, or written while untouched.
  it('gives a required choice the turn does not hold no value while it is untouched', () => {
    const fields = fieldsFrom([{ name: 'text', type: 'string', required: true }, { name: 'mood', type: 'string', required: true, one_of: ['a', 'b'] }, { name: 'urgent', type: 'boolean', required: true }])
    const form = toForm(caseOf([{ text: 'Hi' }]), NO_NODES, fields)

    expect(form.turns[0]!.state).toMatchObject({ mood: { choice: '' }, urgent: { choice: '' } })
    form.turns[0] = turnEdited(form.turns[0]!, { ...form.turns[0]!.state, text: { text: 'Hello' } })
    expect(toCase(form).turns).toEqual([{ text: 'Hello' }])
    expect(newTurn(fields).state).toMatchObject({ mood: { choice: '' }, urgent: { choice: '' } })
  })

  // Fails without: turnEdited() marking the fields whose state changed as the person's.
  it('writes a touched field from the form, and the others as stored', () => {
    const form = toForm(caseOf([{ text: 'Hi', tone: 5, note: 1042 }]), NO_NODES, TONED)
    form.turns[0] = turnEdited(form.turns[0]!, { ...form.turns[0]!.state, tone: { choice: 'plain' } })

    expect(form.turns[0]!.touched).toEqual(['tone'])
    expect(toCase(form).turns).toEqual([{ text: 'Hi', tone: 'plain', note: 1042 }])
  })
})

describe('a turn as a text box', () => {
  // Fails without: an empty box written without a text where the turn was read without one.
  it('writes no text where the turn was read without one and the box is left empty', () => {
    expect(toCase(toForm(caseOf([{ items: [1] }]))).turns).toEqual([{ items: [1] }])
    expect(toCase(toForm(caseOf([{ text: 5, ready: true }]))).turns).toEqual([{ text: 5, ready: true }])
  })
})

describe('filledTurn', () => {
  // Fails without: a fill putting the start's text in the box and its other keys in the rest.
  it('puts the text in the box and the other keys in the rest where no field is named', () => {
    const turn = filledTurn({ text: 'Three items.', items: [{ title: 'A' }] }, null)

    expect(turn).toMatchObject({ text: 'Three items.', object: true, rest: { items: [{ title: 'A' }] } })
    expect(toCase({ ...newCase(['g']), turns: [turn] }).turns).toEqual([{ items: [{ title: 'A' }], text: 'Three items.' }])
  })

  // Fails without: a fill putting the start's input in the fields by stateFrom(), its unnamed keys in the rest.
  it("puts the named keys in the fields' state and the others in the rest", () => {
    const turn = filledTurn({ order: 1042, tone: 'warm', channel: 'mail' }, BY_HAND)

    expect(turn.state).toEqual({ order: { text: '1042' }, tone: { choice: 'warm' } })
    expect(turn.rest).toEqual({ channel: 'mail' })
    expect(toCase({ ...newCase(['g'], NO_NODES, BY_HAND), turns: [turn] }).turns).toEqual([{ order: 1042, tone: 'warm', channel: 'mail' }])
  })
})

describe('the bodies', () => {
  it('writes the case with its stamp, and a try with the case it was read as', () => {
    const form = toForm(everything())

    expect(caseBody(form, 'abc')).toEqual({ case: everything(), stamp: 'abc' })
    expect(caseBody(form, null)).toEqual({ case: everything(), stamp: null })
    expect(tryBody(form, { originalId: 'answering-2' })).toEqual({ case: everything(), original_id: 'answering-2' })
    expect(tryBody(form, {})).toEqual({ case: everything() })
  })

  it('gives a try the groups of the set being made, as they are typed', () => {
    const groups = [{ ...newGroup(), name: 'a', kind: 'safety', threshold: '0.9' }]

    expect(tryBody(toForm(everything()), { groups })).toEqual({ case: everything(), groups: { a: { kind: 'safety', threshold: 0.9 } } })
  })
})

const stored = (): CaseSetData => ({
  runs: 5,
  groups: { declining: { kind: 'safety', threshold: 0.95, why: 'kept' }, answering: { kind: 'quality', threshold: 0.9 } },
  judge: { model: 'claude-sonnet-5-5', instructions: 'Judge it.', asked: 'nodes.a.prompt', not_asked: { ended_at: ['declined'] }, temperature: 0, extra: { x: [1] } },
  cases: [everything() as CaseData],
})

describe('the set form', () => {
  it('gives back the runs, groups and judge as read, whatever of them the form does not show', () => {
    expect(toSetPayload(toSetForm(stored()))).toEqual({ runs: 5, groups: stored().groups, judge: stored().judge })
  })

  it('shows the groups as rows, and the judge as its fields', () => {
    const form = toSetForm(stored())

    expect(form.runs).toBe('5')
    expect(form.groups).toMatchObject([{ name: 'declining', kind: 'safety', threshold: '0.95' }, { name: 'answering', kind: 'quality', threshold: '0.9' }])
    expect(form.judge).toMatchObject({ on: true, instructions: 'Judge it.', asked: 'nodes.a.prompt' })
    expect(form.judge.model).toEqual({ model: 'claude-sonnet-5-5', temperature: 0 })
    expect(form.judge.rules).toMatchObject([{ of: 'ended_at', values: ['declined'] }])
    expect(form.judge.also).toEqual({ extra: { x: [1] } })
  })

  it('removes the judge when it is switched off, and says none when there was none', () => {
    const form = toSetForm(stored())
    form.judge.on = false

    expect(toSetPayload(form).judge).toBeNull()
    expect(toSetPayload(toSetForm({ ...stored(), judge: undefined })).judge).toBeNull()
    expect(toSetForm({ ...stored(), judge: undefined }).judge.on).toBe(false)
  })

  it('writes what is typed: runs and thresholds as numbers where they are numbers, otherwise as typed', () => {
    const form = toSetForm(stored())
    form.runs = '7'
    form.groups[0]!.threshold = '0.5'
    form.groups[1]!.threshold = 'most'
    form.judge.asked = ''
    form.judge.rules = []

    expect(toSetPayload(form)).toEqual({
      runs: 7,
      groups: { declining: { kind: 'safety', threshold: 0.5, why: 'kept' }, answering: { kind: 'quality', threshold: 'most' } },
      judge: { model: 'claude-sonnet-5-5', instructions: 'Judge it.', temperature: 0, extra: { x: [1] } },
    })
  })

  it('leaves the runs out when emptied, so the rules give theirs', () => {
    const form = toSetForm(stored())
    form.runs = ' '

    expect(toSetPayload(form)).not.toHaveProperty('runs')
  })

  it('knows a blank set: no judge, one group row to fill', () => {
    const form = toSetForm(null)

    expect(form.runs).toBe('5')
    expect(form.groups).toHaveLength(1)
    expect(form.judge.on).toBe(false)
  })

  it('names a group named twice, by place', () => {
    const form = toSetForm(stored())
    form.groups.push({ ...newGroup(), name: 'declining', kind: 'quality', threshold: '1' })

    expect(setFaults(form)).toEqual({ 'groups.declining.name': ['This name is used twice.'] })
  })

  it('makes the body of a write: the stamp, and the first case only when the flow has no set', () => {
    const form = toSetForm(stored())

    expect(setBody(form, 'abc')).toEqual({ ...toSetPayload(form), stamp: 'abc' })
    expect(setBody(form, null, toForm(everything()))).toEqual({ ...toSetPayload(form), stamp: null, case: everything() })
  })
})

describe('firstGroup', () => {
  it('follows the first named group while the first case has none, or has the one it followed', () => {
    expect(firstGroup('', '', 'answering')).toBe('answering')
    expect(firstGroup('a', 'a', 'an')).toBe('an')
    expect(firstGroup('answering', 'answering', '')).toBe('')
  })

  it('keeps a group chosen otherwise', () => {
    expect(firstGroup('declining', 'answering', 'answer')).toBe('declining')
  })
})

describe('a turn of a flow that starts at a record', () => {
  const source: StartSource = { kind: 'record', name: 'orders', named: [{ name: 'id', type: 'integer', list: false }], on: ['updated'] }
  const fields = recordFields(source.named, source.on)
  const caught = { record: 'orders', event: 'updated', key: '1042', fields: { id: 1042 }, changed: ['id'] }

  // Fails without: the record's name written into a turn made in the form, where the form never asks for it.
  it("writes a new turn with the record's name, and a filled one as it was caught", () => {
    const made = newCase(['g'], NO_NODES, fields, source)
    made.turns[0] = turnEdited(made.turns[0]!, { ...made.turns[0]!.state, key: { text: '7' } })
    const filled = newCase(['g'], NO_NODES, fields, source)
    filled.turns[0] = filledTurn(caught, fields)

    expect(toCase(made).turns).toEqual([{ record: 'orders', key: '7', changed: [] }])
    expect(toCase(filled).turns).toEqual([caught])
  })

  // Fails without: the other keys' line naming the record's name, which the turn is always given and the form never shows.
  it("does not name the record's name among the keys the form does not show", () => {
    expect(turnUnshown(filledTurn({ ...caught, note: 'x' }, fields), fields, source)).toEqual(['note'])
  })
})

describe('a turn whose group is touched in one field', () => {
  // Fails without: untouched judged by path, so a field beside the one edited inside a group is written back as stored.
  it("writes back as stored the fields of a record's group the person did not touch", () => {
    const any = (name: string) => ({ name, type: 'any' as const, list: false })
    const source: StartSource = { kind: 'record', name: 'order', named: [{ name: 'id', type: 'integer', list: false }, any('paid'), any('note'), any('meta')], on: ['updated'] }
    const fields = recordFields(source.named, source.on)
    const stored = { record: 'order', event: 'updated', key: '7', fields: { id: 7, paid: true, note: null, meta: { a: 1 } } }
    const form = toForm(caseOf([stored]), NO_NODES, fields, source)
    const state = form.turns[0]!.state
    const group = state.fields as { group: FormState }
    form.turns[0] = turnEdited(form.turns[0]!, { ...state, fields: { ...group, group: { ...group.group, id: { text: '8' } } } })

    expect(form.turns[0]!.touched).toEqual(['fields.id'])
    expect(toCase(form).turns).toEqual([{ ...stored, fields: { id: 8, paid: true, note: null, meta: { a: 1 } } }])
  })

  // Fails without: an item kept in place written back as stored where the person touched another item's field.
  it('writes back as stored the items of a list of groups the person did not touch, and the untouched fields of the one edited', () => {
    const fields = fieldsFrom([{ name: 'items', type: 'group', list: true, fields: [{ name: 'title', type: 'string' }, { name: 'value', type: 'number' }] }])!
    const stored = { items: [{ title: 'A', value: '5' }, { title: 'B', value: 'x' }] }
    const form = toForm(caseOf([stored]), NO_NODES, fields)
    const items = form.turns[0]!.state.items as ItemsState
    form.turns[0] = turnEdited(form.turns[0]!, { items: { ...items, items: [items.items[0]!, { ...items.items[1]!, title: { text: 'C' } }] } })

    expect(form.turns[0]!.touched).toEqual(['items.1.title'])
    expect(toCase(form).turns).toEqual([{ items: [{ title: 'A', value: '5' }, { title: 'C', value: 'x' }] }])
  })
})

describe('turnFaults', () => {
  const fields = fieldsFrom([
    { name: 'items', type: 'group', list: true, fields: [{ name: 'title', type: 'string', required: true }, { name: 'link', type: 'string', required: true }] },
    { name: 'ready', type: 'boolean' },
  ])!
  const state: FormState = { items: { items: [{ title: { text: 'A' }, link: { text: 'x' } }, { title: { text: 'B' }, link: { text: '' } }] }, ready: { choice: '' } }

  // Fails without: a refused turn's sentence parted by the paths it names, so each stands under the field it names.
  it('puts each problem of a turn under the field it names, and keeps in the turn the ones that name none it draws', () => {
    expect(turnFaults(['published: turn 1 does not fit the input of version 7: items.1.link is required; ready must be true or false'], fields, state)).toEqual({
      problems: { 'items.1.link': ['items.1.link is required'], ready: ['ready must be true or false'] },
      left: [],
    })
    expect(turnFaults(['published: turn 1 does not fit the input of version 7: items.3.link is required; ready must be true or false'], fields, state)).toEqual({
      problems: { ready: ['ready must be true or false'] },
      left: ['published: turn 1 does not fit the input of version 7: items.3.link is required'],
    })
  })

  // Fails without: a problem kept under its path as an own key, where toString is read from the prototype and __proto__ sets it.
  it('puts a problem under a field named like a member of every object', () => {
    const named = fieldsFrom([{ name: 'toString', type: 'string' }, { name: '__proto__', type: 'string' }])!
    const faults = turnFaults(['a: turn 1 does not fit the input of version 7: toString must be a text; __proto__ must be a text'], named, { toString: { text: '' }, ['__proto__']: { text: '' } })

    expect(JSON.stringify(faults)).toBe('{"problems":{"toString":["toString must be a text"],"__proto__":["__proto__ must be a text"]},"left":[]}')
  })

  // Fails without: a sentence of another kind, or a turn drawn as a box, cut at a guessed place.
  it('keeps whole in the turn a sentence of another kind, and every sentence where no field is drawn', () => {
    expect(turnFaults(['Turns must be a list.'], fields, state)).toEqual({ problems: {}, left: ['Turns must be a list.'] })
    expect(turnFaults(['a: turn 1 does not fit the input of version 7: ready must be true or false'], [], {})).toEqual({
      problems: {},
      left: ['a: turn 1 does not fit the input of version 7: ready must be true or false'],
    })
  })
})

const judged = (): Record<string, unknown> => ({
  model: 'claude-sonnet-5-5',
  provider: 'anthropic',
  max_tokens: 400,
  temperature: 0.2,
  options: {},
  instructions: 'Judge it.',
  asked: 'nodes.a.prompt',
  not_asked: { ended_at: ['declined'], nothing_names_this: ['x'] },
  kept_by_the_application: { deep: [1] },
})

describe('the judge form', () => {
  // Fails without: an untouched judge is rebuilt from its fields, so empty options and a key no output names are written back changed.
  it('writes back the judge it read, the same object, when nothing was changed', () => {
    const read = judged()

    expect(writeJudge(judgeForm(read))).toBe(read)
  })

  // Fails without: the model's block keys are held with the rest of the judge, so a changed max_tokens is lost or the application's key is dropped.
  it('writes a changed model setting beside every key it did not touch', () => {
    const form = judgeForm(judged())
    form.model = { ...form.model, max_tokens: 800 }

    expect(writeJudge(form)).toEqual({ ...judged(), max_tokens: 800 })
  })

  // Fails without: an emptied "What the flow asked, from" is written as an empty text, which the server refuses.
  it('leaves asked out once it is emptied, and writes none where none was read', () => {
    const form = judgeForm(judged())
    form.asked = ''

    expect(writeJudge(form)).not.toHaveProperty('asked')

    const bare = judgeForm({ model: 'm', instructions: 'i' })
    bare.instructions = 'j'

    expect(writeJudge(bare)).toEqual({ model: 'm', instructions: 'j' })
  })

  // Fails without: the rules are not written as the map the server reads, a key to its values.
  it('writes its rules as a map of an output key to its values, and none when there are none', () => {
    const form = judgeForm({ model: 'm', instructions: 'i' })
    form.rules = [newRule('ended_at'), newRule('verdict')]
    ;(form.rules[0] as { values: string[] }).values = ['declined', 'refused']
    ;(form.rules[1] as { values: string[] }).values = ['no']

    expect(writeJudge(form)).toEqual({ model: 'm', instructions: 'i', not_asked: { ended_at: ['declined', 'refused'], verdict: ['no'] } })

    form.rules = []

    expect(writeJudge(form)).toEqual({ model: 'm', instructions: 'i' })
  })

  // Fails without: a not_asked that is no map of lists is read as rules and rewritten, losing what was stored.
  it('keeps a stored not_asked that is no such map, as stored, when another part is changed', () => {
    const form = judgeForm({ model: 'm', instructions: 'i', not_asked: ['declined'] })
    form.instructions = 'j'

    expect(form.rules).toEqual({ stored: ['declined'] })
    expect(writeJudge(form)).toEqual({ model: 'm', instructions: 'j', not_asked: ['declined'] })
  })

  // Fails without: a judge with no model, or a rule with no value, is let through to the server.
  it('waits for a model and for a value of each rule', () => {
    const form = judgeForm({ model: 'm', instructions: 'i', not_asked: { a: ['x'] } })

    expect(judgeWaits(form)).toEqual([])

    form.model = {}
    form.rules = [newRule('ended_at'), { ...newRule('text'), values: [''] }]

    expect(judgeWaits(form)).toEqual(['judge.model', 'judge.not_asked.ended_at', 'judge.not_asked.text'])
    expect(writeJudge(form)).toBeNull()
    expect(judgeWaits({ ...form, on: false })).toEqual([])
  })

  // Fails without: a key of the application is removed from the model's block record instead of from the judge's other keys.
  it('takes a stored key out of the part that holds it', () => {
    const form = judgeForm(judged())

    expect(withoutStored(form, ['temperature']).model).not.toHaveProperty('temperature')
    expect(withoutStored(form, ['kept_by_the_application']).also).toEqual({})
    expect(withoutStored(form, ['kept_by_the_application']).model).toEqual(form.model)
  })
})

describe('a group with no threshold', () => {
  // Fails without: a group read with no threshold being written with an empty one, which the server refuses.
  it('is written with no threshold until one is typed', () => {
    const form = toSetForm({ runs: 1, groups: { a: { kind: 'quality' } }, cases: [] } as unknown as CaseSetData)

    expect(toSetPayload(form).groups).toEqual({ a: { kind: 'quality' } })

    form.groups[0]!.threshold = '0.5'
    expect(toSetPayload(form).groups).toEqual({ a: { kind: 'quality', threshold: 0.5 } })
  })
})

describe('a turn of a flow that a mail starts', () => {
  // Fails without: the source's own key left out of a case's keys, which for a mail is mailbox and no kind.
  it("does not count a mail's mailbox among a case's keys", () => {
    const source: StartSource = { kind: 'mail', name: 'support', named: [{ name: 'subject', type: 'string', list: false }], on: [] }
    const fields = startForm(source, [])!

    expect(turnUnshown(filledTurn({ mailbox: 'support', fields: { subject: 'Invoice' }, note: 'x' }, fields), fields, source)).toEqual(['note'])
  })
})
