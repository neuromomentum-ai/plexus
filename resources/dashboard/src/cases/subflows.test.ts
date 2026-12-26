import { describe, expect, it } from 'vitest'
import { resultsRead, SUBFLOWS, subflowsForm, writeSubflows, type SubflowsForm } from './subflows'

const NOTE = { id: 'note', name: 'Customer note' }
/** A case's results at a node the version has and at two it has not. */
const read = () => ({ gone: ['failed'], note: ['refused', 'failed'], later: ['refused'] })

/** The form as a page holds it: a copy made through JSON. */
const held = (form: SubflowsForm): SubflowsForm => JSON.parse(JSON.stringify(form)) as SubflowsForm

describe('subflowsForm and writeSubflows', () => {
  // Fails without: the results of each sub-flow node drawn as rows, beside the name of the flow it calls.
  it('shows the results of each node as rows, and a node the case says nothing of with none', () => {
    expect(subflowsForm(read(), [NOTE, { id: 'stock', name: 'Restock' }]).nodes).toEqual([
      { ...NOTE, rows: [{ result: 'refused' }, { result: 'failed' }] },
      { id: 'stock', name: 'Restock', rows: [] },
    ])
  })

  // Fails without: an untouched case sending its results back as it read them, whatever their shape, so that its hash stays.
  it.each([
    ['results of nodes it has and has not', read()],
    ['a text', 'refused'],
    ['an empty object', {}],
    ['a node whose results are a text', { note: 'refused', gone: 1 }],
    ['a node with no result', { note: [] }],
    ['a result the form does not offer', { note: ['refused', 'done'] }],
    ['a result that is no text', { note: [{ result: 'refused' }] }],
  ])('gives back %s as it was read', (_, given) => {
    expect(JSON.stringify(writeSubflows(held(subflowsForm(given, [NOTE]))))).toBe(JSON.stringify(given))
    expect(JSON.stringify(writeSubflows(subflowsForm(given, [])))).toBe(JSON.stringify(given))
  })

  // Fails without: one result changed leaving every other, and their order, as read.
  it('writes a changed result in its place and leaves the rest as it was read', () => {
    const form = held(subflowsForm(read(), [NOTE]))
    form.nodes[0]!.rows[1]!.result = 'refused'

    expect(JSON.stringify(writeSubflows(form))).toBe(JSON.stringify({ ...read(), note: ['refused', 'refused'] }))
  })

  // Fails without: the key left out of a case that says no result, before one is added and after the last is removed.
  it('gives nothing for a case without results, those added, and nothing again once all are removed', () => {
    const form = subflowsForm(undefined, [NOTE])
    expect(writeSubflows(form)).toBeUndefined()

    form.nodes[0]!.rows.push({ result: 'refused' })
    expect(writeSubflows(form)).toStrictEqual({ note: ['refused'] })

    const only = subflowsForm({ note: ['failed'] }, [NOTE])
    only.nodes[0]!.rows = []
    expect(writeSubflows(only)).toBeUndefined()
  })
})

describe('the words of a result', () => {
  // Fails without: a row named by its place and its result, and its node by the flow it calls.
  it('numbers a result as the select says it, and names the called flow', () => {
    expect(SUBFLOWS.legend(1, 'refused')).toBe('1. Refused')
    expect(SUBFLOWS.legend(2, 'failed')).toBe('2. Failed')
    expect(SUBFLOWS.type('Customer note')).toBe('Sub-flow, calls Customer note')
  })
})

describe('resultsRead', () => {
  // Fails without: one who may not change the case reading every result it gives, also one in a shape the form does not draw.
  it('says the results node by node as the case gives them, and any other shape as its JSON', () => {
    expect(resultsRead({ note: ['refused', 'failed'], odd: ['done'] })).toEqual([
      { node: 'note', results: ['1. Refused', '2. Failed'], other: '' },
      { node: 'odd', results: [], other: '["done"]' },
    ])
    expect(resultsRead(['refused'])).toEqual([{ node: '', results: [], other: '["refused"]' }])
    expect(resultsRead(undefined)).toEqual([])
  })
})
