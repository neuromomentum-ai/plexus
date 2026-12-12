import { describe, expect, it } from 'vitest'
import type { CaseData, CaseSetData } from '../types'
import { caseBody, checkOptions, firstGroup, formFaults, newCase, newExample, newGroup, newTurn, setBody, setFaults, setCheck, toCase, toForm, toSetForm, toSetPayload, tryBody, turnAsJson, turnAsText } from './form'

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

const registry = { contains_any: ['phrases'], no_new_numbers: [], equals: ['value'] }

describe('toForm and toCase', () => {
  it('give back a case holding every kind of key the form does not show', () => {
    expect(toCase(toForm(everything()))).toEqual(everything())
    expect(toCase(toForm(everything(), registry))).toEqual(everything())
  })

  it('shows the turns, the checks and the examples as the form holds them', () => {
    const form = toForm(everything(), registry)

    expect(form.id).toBe('answering-2')
    expect(form.group).toBe('answering')
    expect(form.turns.map((turn) => turn.text)).toEqual(['Can it read my documents?', 'And PDFs?', 'Last'])
    expect(form.checks[0]).toMatchObject({ use: 'contains_any', fields: { phrases: '["documents","knowledge base"]' } })
    expect(JSON.parse(form.checks[0]!.others)).toEqual({ mode: { strict: true }, ratio: 0.5, flag: false, nothing: null, empty: '' })
    expect(form.checks[1]).toMatchObject({ use: 'no_new_numbers', fields: {}, others: '' })
    expect(form.good[0]).toMatchObject({ text: 'A plain string.', fixed: false, ended_at: '', more: '' })
    expect(form.good[2]).toMatchObject({ text: 'Fixed.', fixed: true, ended_at: 'declined' })
    expect(JSON.parse(form.good[2]!.more)).toEqual({ route: ['a', 'b'], earlier: [{ text: 'x' }, {}], host_key: { deep: [1] } })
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
    const form = toForm(everything(), registry)
    const saved = toCase(form)

    expect((saved.checks[2] as Record<string, unknown>).as_text).toBe('5')
    expect((saved.checks[2] as Record<string, unknown>).count).toBe(5)
  })

  it('sends an option that is not a plain string as JSON, and one that is no JSON as typed', () => {
    const form = toForm(everything(), registry)
    form.checks[0]!.fields.phrases = '["a", "b"]'
    expect(toCase(form).checks[0]).toMatchObject({ phrases: ['a', 'b'] })

    form.checks[0]!.fields.phrases = '[not json'
    expect(toCase(form).checks[0]).toMatchObject({ phrases: '[not json' })

    form.checks[0]!.fields.phrases = '12'
    expect(toCase(form).checks[0]).toMatchObject({ phrases: 12 })

    form.checks[0]!.fields.phrases = 'just text'
    expect(toCase(form).checks[0]).toMatchObject({ phrases: 'just text' })
  })

  it('sends a typed value over an option read as a string as the text typed', () => {
    const form = toForm({ ...everything(), checks: [{ use: 'equals', value: 'abc' }] }, registry)
    form.checks[0]!.fields.value = '123'

    expect(toCase(form).checks[0]).toEqual({ use: 'equals', value: '123' })
  })

  it('sends a new option typed as JSON as the JSON it is', () => {
    const form = newCase(['a'])
    form.checks = [{ use: 'equals', fields: { value: '5' }, others: '', read: {} }]

    expect(toCase(form).checks[0]).toEqual({ use: 'equals', value: 5 })
  })

  it('writes no option for a field left empty that was not read empty', () => {
    const form = newCase(['a'])
    form.checks = [{ use: 'equals', fields: { value: '' }, others: '', read: {} }]

    expect(toCase(form).checks[0]).toEqual({ use: 'equals' })
  })

  it('reads the other options as one JSON object, and writes them back', () => {
    const form = toForm(everything(), registry)
    form.checks[0]!.others = '{"extra":[1]}'

    expect(toCase(form).checks[0]).toEqual({ use: 'contains_any', phrases: ['documents', 'knowledge base'], extra: [1] })
  })

  it('moves the options between its fields and the other options as the check changes', () => {
    const form = toForm(everything(), registry)
    const check = setCheck(form.checks[2]!, 'equals', registry.equals)

    expect(check.use).toBe('equals')
    expect(check.fields).toEqual({ value: '' })
    expect(checkOptions(check)).toEqual({ anything: 'else', count: 5, as_text: '5' })

    const back = setCheck(setCheck(form.checks[0]!, 'no_new_numbers', []), 'contains_any', ['phrases'])

    expect(back.fields.phrases).toBe('["documents","knowledge base"]')
    expect(toCase({ ...form, checks: [back] }).checks[0]).toEqual(everything().checks[0])
  })

  it('writes the examples as a string when nothing but their text is said, and as an output when more is', () => {
    const form = toForm({ ...everything(), good: ['plain', { text: 'obj', fixed: false }] })
    form.good.push(newExample())
    form.good[2]!.text = 'new one'
    form.good.push({ ...newExample(), text: 'fixed one', fixed: true })
    form.good.push({ ...newExample(), text: 'ended', ended_at: 'declined' })
    form.good.push({ ...newExample(), text: 'more', more: '{"route":["a"]}' })

    expect(toCase(form).good).toEqual(['plain', { text: 'obj', fixed: false }, 'new one', { text: 'fixed one', fixed: true }, { text: 'ended', ended_at: 'declined' }, { text: 'more', route: ['a'] }])
  })

  it('writes a changed example field over the one read, and none for a cleared ended_at', () => {
    const form = toForm(everything())
    form.good[2]!.ended_at = ''
    form.good[2]!.fixed = false
    form.good[2]!.text = 'Changed'

    expect(toCase(form).good[2]).toEqual({ text: 'Changed', fixed: false, route: ['a', 'b'], earlier: [{ text: 'x' }, {}], host_key: { deep: [1] } })
  })

  it('keeps a case-level key the form does not show', () => {
    expect(toCase(toForm(everything())).note).toEqual({ by: 'a host', n: [1, 2] })
  })

  // Fails without: approvals kept through a version that has no approval node, and none sent for a case that has none.
  it('gives back the answers of a person as read, drawn or not, and no key for a case without them', () => {
    const answered = { ...everything(), approvals: { gone: [{ answer: 'none' }], review: [{ note: 'Shorter.', answer: 'no' }, { answer: 'yes' }] } }

    expect(toCase(toForm(answered, {}, ['review']))).toEqual(answered)
    expect(JSON.stringify(toCase(toForm(answered, {}, [])).approvals)).toBe(JSON.stringify(answered.approvals))
    expect(toCase(toForm(everything(), {}, ['review']))).not.toHaveProperty('approvals')
  })

  // Fails without: a new case drawing the approvals of the flow's version.
  it('gives a blank case the approval nodes to answer at, and sends none until one is answered', () => {
    const form = newCase(['answering'], ['review'])

    expect(form.approvals.nodes).toEqual([{ id: 'review', rows: [] }])
    expect(toCase(form)).not.toHaveProperty('approvals')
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

describe('a turn as JSON', () => {
  it('switches to the whole turn as JSON, and sends it as an object', () => {
    const form = toForm(everything())
    const turn = turnAsJson(form.turns[1]!)

    expect(turn.asJson).toBe(true)
    expect(JSON.parse(turn.json)).toEqual({ text: 'And PDFs?', lang: 'lt', meta: { a: 1 } })

    turn.json = '{"text":"Edited","lang":"en"}'
    expect(toCase({ ...form, turns: [turn] }).turns).toEqual([{ text: 'Edited', lang: 'en' }])
  })

  it('sends JSON that is no JSON as typed, and says so', () => {
    const turn = turnAsJson(newTurn())
    turn.json = '{"text": '
    const form = { ...newCase(['a']), turns: [turn] }

    expect(toCase(form).turns).toEqual(['{"text": '])
    expect(formFaults(form)['turns.0']).toEqual(['This is not JSON.'])
  })

  it('switches back to text from JSON that is an object with a text', () => {
    const turn = turnAsJson(toForm(everything()).turns[1]!)
    turn.json = '{"text":"Edited","lang":"en"}'
    const back = turnAsText(turn)

    expect(back).toMatchObject({ asJson: false, text: 'Edited', object: true, rest: { lang: 'en' } })
  })
})

describe('formFaults', () => {
  it('names the JSON fields that are not JSON objects, by place', () => {
    const form = toForm(everything(), registry)
    form.checks[0]!.others = '[1]'
    form.good[2]!.more = '{oops'
    form.bad[0]!.more = '"a string"'

    expect(formFaults(form)).toEqual({
      'checks.0.others': ['This must be a JSON object.'],
      'good.2.more': ['This is not JSON.'],
      'bad.0.more': ['This must be a JSON object.'],
    })
  })

  it('has none for a form read as it is', () => {
    expect(formFaults(toForm(everything(), registry))).toEqual({})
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
    expect(form.judge).toMatchObject({ on: true, model: 'claude-sonnet-5-5', instructions: 'Judge it.', asked: 'nodes.a.prompt' })
    expect(JSON.parse(form.judge.not_asked)).toEqual({ ended_at: ['declined'] })
    expect(JSON.parse(form.judge.others)).toEqual({ temperature: 0, extra: { x: [1] } })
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
    form.judge.not_asked = ''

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

  it('names the JSON fields that are not JSON, and a group named twice, by place', () => {
    const form = toSetForm(stored())
    form.judge.not_asked = '{no'
    form.judge.others = '[]'
    form.groups.push({ ...newGroup(), name: 'declining', kind: 'quality', threshold: '1' })

    expect(setFaults(form)).toEqual({
      'judge.not_asked': ['This is not JSON.'],
      'judge.others': ['This must be a JSON object.'],
      'groups.declining.name': ['This name is used twice.'],
    })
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
