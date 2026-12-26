import { describe, expect, it } from 'vitest'
import { answersRead, approvalNodes, APPROVALS, approvalsForm, writeApprovals, type ApprovalsForm } from './approvals'
import { askedAt } from './testing'

/** A case's answers at a node the version has and at two it has not, with a note written before its answer. */
const read = () => ({ gone: [{ answer: 'yes' }], review: [{ note: 'Shorter.', answer: 'no' }, { answer: 'yes' }], later: [{ answer: 'none' }] })

/** The form as a page holds it: a copy made through JSON. */
const held = (form: ApprovalsForm): ApprovalsForm => JSON.parse(JSON.stringify(form)) as ApprovalsForm

describe('approvalNodes', () => {
  // Fails without: the part drawn for each node that asks a person, in the order the graph holds them.
  it("gives the graph's approval nodes in the graph's order, and none without a graph", () => {
    const nodes = [
      { id: 'start', type: 'trigger.manual' },
      { id: 'review', type: 'approval' },
      { id: 'draft', type: 'tool' },
      { id: 'second', type: 'approval' },
    ]

    expect(approvalNodes({ nodes })).toEqual(['review', 'second'])
    expect(approvalNodes(null)).toEqual([])
  })
})

describe('approvalsForm and writeApprovals', () => {
  // Fails without: the answers of each approval node drawn as rows.
  it('shows the answers of each node as rows, and a node the case says nothing of with none', () => {
    const form = approvalsForm(read(), askedAt(['review', 'second']).approvals)

    expect(form.nodes.map((node) => [node.id, node.rows.map((row) => [row.answer, row.note])])).toEqual([
      ['review', [['no', 'Shorter.'], ['yes', '']]],
      ['second', []],
    ])
  })

  // Fails without: an untouched case sending its approvals back as it read them, whatever their shape, so that its hash stays.
  it.each([
    ['answers of nodes it has and has not', read()],
    ['a text', 'yes'],
    ['a list', [{ answer: 'yes' }]],
    ['an empty list', []],
    ['an empty object', {}],
    ['null', null],
    ['a node whose answers are a text', { review: 'yes', gone: 1 }],
    ['a node with no answer', { review: [] }],
    ['an answer with another key', { review: [{ answer: 'yes', by: 'ada' }] }],
    ['an answer the form does not offer', { review: [{ answer: 'maybe' }] }],
    ['an empty note', { review: [{ answer: 'yes', note: '' }] }],
  ])('gives back %s as it was read', (_, given) => {
    expect(JSON.stringify(writeApprovals(held(approvalsForm(given, askedAt(['review']).approvals))))).toBe(JSON.stringify(given))
    expect(JSON.stringify(writeApprovals(approvalsForm(given, [])))).toBe(JSON.stringify(given))
  })

  // Fails without: one answer changed leaving every other, and their order, as read.
  it('writes a changed row in its place and leaves the rest as it was read', () => {
    const form = held(approvalsForm(read(), askedAt(['review']).approvals))
    Object.assign(form.nodes[0]!.rows[1]!, { answer: 'none' })

    expect(JSON.stringify(writeApprovals(form))).toBe(JSON.stringify({ ...read(), review: [{ note: 'Shorter.', answer: 'no' }, { answer: 'none' }] }))
  })

  // Fails without: a blank note left out, and a note of a yes kept.
  it('writes a note only when it says something', () => {
    const form = approvalsForm({ review: [{ answer: 'no', note: 'Shorter.' }, { answer: 'yes' }] }, askedAt(['review']).approvals)
    Object.assign(form.nodes[0]!.rows[0]!, { answer: 'yes' })
    Object.assign(form.nodes[0]!.rows[1]!, { note: ' ' })

    expect(writeApprovals(form)).toStrictEqual({ review: [{ answer: 'yes', note: 'Shorter.' }, { answer: 'yes' }] })
  })

  // Fails without: the key left out of a case that says no answer, and answers added to a case that had none.
  it('gives nothing for a case without answers, the ones added after those read, and nothing again once all are removed', () => {
    const none = approvalsForm(undefined, askedAt(['review']).approvals)
    expect(writeApprovals(none)).toBeUndefined()

    none.nodes[0]!.rows.push({ answer: 'yes', note: '', read: null })
    expect(writeApprovals(none)).toStrictEqual({ review: [{ answer: 'yes' }] })

    const some = approvalsForm({ gone: [{ answer: 'yes' }] }, askedAt(['review']).approvals)
    some.nodes[0]!.rows.push({ answer: 'no', note: 'Why.', read: null })
    expect(JSON.stringify(writeApprovals(some))).toBe('{"gone":[{"answer":"yes"}],"review":[{"answer":"no","note":"Why."}]}')

    const only = approvalsForm({ review: [{ answer: 'yes' }] }, askedAt(['review']).approvals)
    only.nodes[0]!.rows = []
    expect(writeApprovals(only)).toBeUndefined()
  })
})

describe('the words of an answer', () => {
  // Fails without: what an approval with no answer does, said for one of the flow's own and for one of a called flow.
  it.each([
    [
      'of the flow alone',
      [{ id: 'review', flow: null }],
      'An evaluation has nobody to ask, so the case says what the person answers at each approval, in order. An approval the case gives no answer for is an error.',
    ],
    [
      'of a called flow too',
      [{ id: 'review', flow: null }, { id: 'sign', flow: 'Customer note' }],
      'An evaluation has nobody to ask, so the case says what the person answers at each approval, in order. An approval of this flow the case gives no answer for is an error. One of a called flow fails that call, and the node that calls leaves by failed.',
    ],
  ])('says what an approval with no answer does, for nodes %s', (_, nodes, intro) => {
    expect(APPROVALS.intro(nodes)).toBe(intro)
  })

  // Fails without: an approval of a called version told from one of the flow's own.
  it('names the flow an approval stands in where it is a called one', () => {
    expect(approvalsForm(undefined, [{ id: 'review', flow: null }, { id: 'sign', flow: 'Customer note' }]).nodes.map((node) => APPROVALS.type(node.flow))).toEqual(['Approval', 'Approval in Customer note'])
  })

  // Fails without: a row named by its place and its answer, as its select says it.
  it('numbers an answer and says it as the select does', () => {
    expect(APPROVALS.legend(1, 'none')).toBe('1. No answer')
    expect(APPROVALS.legend(2, 'yes')).toBe('2. Yes')
  })
})

describe('answersRead', () => {
  // Fails without: one who may not change the case reading every answer it gives, also one in a shape the form does not draw.
  it('says the answers node by node as the case gives them, and any other shape as its JSON', () => {
    expect(answersRead({ review: [{ answer: 'no', note: 'Shorter.' }, { answer: 'yes' }], odd: 'yes' })).toEqual([
      { node: 'review', answers: [{ legend: '1. No', note: 'Shorter.' }, { legend: '2. Yes', note: '' }], other: '' },
      { node: 'odd', answers: [], other: '"yes"' },
    ])
    expect(answersRead(['yes'])).toEqual([{ node: '', answers: [], other: '["yes"]' }])
    expect(answersRead(undefined)).toEqual([])
  })
})
