import { describe, expect, it } from 'vitest'
import type { Graph } from '../graph/edit'
import type { CheckDetail, GraphNode } from '../types'
import { checkForm, checkPlaces, checkWaits, drawnBy, newCheck, setCheck, writeCheck } from './checks'

const checks: Record<string, unknown>[] = [
  { use: 'contains_any', phrases: ['documents', 'knowledge base'], mode: { strict: true }, ratio: 0.5, flag: false, nothing: null, empty: '' },
  { use: 'no_new_numbers' },
  { use: 'host_check', anything: 'else', count: 5, as_text: '5' },
]

const node = (id: string, ports: string[]): GraphNode => ({ id, type: 'ask', known: true, trigger: null, calls_model: null, ports, config: {} }) as GraphNode
const graph = { nodes: [node('ask', ['yes', 'no']), node('plain', [])], edges: [] } as unknown as Graph
const registered: CheckDetail = {
  name: 'left_by',
  requires: ['node', 'port'],
  validates: false,
  fields: [
    { key: 'node', label: 'Node', kind: 'node' },
    { key: 'port', label: 'Port', kind: 'port', of: 'node' },
  ],
}

describe('writeCheck', () => {
  // Fails without: an untouched check would be written as a rebuilt copy, not the object read.
  it.each(checks)('writes an untouched check back as the object read', (read) => {
    expect(writeCheck(checkForm(read))).toBe(read)
  })

  // Fails without: a changed option is written as the value the form holds, not the one read.
  it('writes a changed option as its value and the others as read', () => {
    const form = checkForm(checks[0]!)
    const written = writeCheck({ ...form, options: { ...form.options, ratio: 0.9 } })

    expect(written).toEqual({ ...checks[0], ratio: 0.9 })
    expect(written).not.toBe(checks[0])
  })

  // Fails without: an option emptied by the form would be written as undefined instead of left out.
  it('leaves out an option the form has emptied', () => {
    const form = checkForm(checks[2]!)

    expect(writeCheck({ ...form, options: { ...form.options, count: undefined } })).toStrictEqual({ use: 'host_check', anything: 'else', as_text: '5' })
  })
})

describe('setCheck', () => {
  // Fails without: choosing another check would drop the options the person had filled in.
  it('keeps the options by their names', () => {
    const next = setCheck(checkForm({ use: 'a', phrases: ['x'], ratio: 1 }), 'b')

    expect(next.use).toBe('b')
    expect(next.options).toEqual({ phrases: ['x'], ratio: 1 })
    expect(writeCheck(next)).toEqual({ use: 'b', phrases: ['x'], ratio: 1 })
  })
})

describe('checkWaits', () => {
  const form = (options: Record<string, unknown>) => checkForm({ use: 'left_by', ...options })

  // Fails without: a check whose node has ports and none chosen would count as complete.
  it('waits when the node has ports and none is chosen', () => {
    expect(checkWaits(form({ node: 'ask' }), registered, graph)).toBe(true)
    expect(checkWaits(form({ node: 'ask', port: '' }), registered, graph)).toBe(true)
  })

  // Fails without: a check with a port chosen, a node without ports, no node or no registered check would be held back from saving.
  it('does not wait with a port chosen, a node without ports, no node or no registered check', () => {
    expect(checkWaits(form({ node: 'ask', port: 'yes' }), registered, graph)).toBe(false)
    expect(checkWaits(form({ node: 'plain' }), registered, graph)).toBe(false)
    expect(checkWaits(form({}), registered, graph)).toBe(false)
    expect(checkWaits(form({ node: 'ask' }), null, graph)).toBe(false)
    expect(checkWaits(form({ node: 'ask' }), registered, null)).toBe(false)
  })
})

describe('newCheck', () => {
  // Fails without: a check added would be written with a `use` of its own that was never chosen.
  it('holds no options and writes as the check chosen', () => {
    expect(writeCheck(newCheck())).toEqual({})
    expect(writeCheck(newCheck('equals'))).toEqual({ use: 'equals' })
  })
})

describe('drawnBy', () => {
  const none: CheckDetail = { name: 'host', requires: ['limit'], validates: true, fields: [] }

  // Fails without: a fault of an option drawn by a field would stand under the check's name instead.
  it('names the keys of the fields and the required options of a check that says fields', () => {
    expect(drawnBy(checkForm({ use: 'left_by', node: 'ask', extra: 1 }), registered)).toEqual(['node', 'port'])
    expect(drawnBy(checkForm({ use: 'x' }), { ...registered, requires: ['node', 'port', 'more'] })).toEqual(['node', 'port', 'more'])
  })

  // Fails without: an option drawn as a row would be told under the check's name.
  it('names every stored option of a check that says none, and of one not registered, with the required ones', () => {
    expect(drawnBy(checkForm({ use: 'host', limit: 1, other: 'x' }), none)).toEqual(['limit', 'other'])
    expect(drawnBy(checkForm({ use: 'host' }), none)).toEqual(['limit'])
    expect(drawnBy(checkForm({ use: 'gone', a: 1 }), null)).toEqual(['a'])
  })
})

describe('checkPlaces', () => {
  const places = checkPlaces(() => [checkForm({ use: 'left_by', node: 'ask' })], () => [registered])

  // Fails without: a fault at a place with no check would be told at a check that is not there.
  it('draws nothing for a place with no check', () => {
    expect(places.drawn(3)).toEqual([])
    expect(places.drawn(0)).toEqual(['node', 'port'])
  })

  // Fails without: a fault of an option would be told under its key instead of the label its field says.
  it('says the label of a field the check says and null for a key it does not say', () => {
    expect(places.optionLabel(0, 'port')).toBe('Port')
    expect(places.optionLabel(0, 'other')).toBeNull()
    expect(places.optionLabel(2, 'port')).toBeNull()
  })
})
