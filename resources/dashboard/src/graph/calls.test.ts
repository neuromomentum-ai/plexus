import { describe, expect, it } from 'vitest'
import { wordsOf } from '../lineParts'
import type { NodeCall, VersionDetail } from '../types'
import { callLine, calledVersionWords, callOf, PORTS_OF_A_CALL_PARTS, PORTS_OF_A_CALL, withCalls } from './calls'
import { stepNode } from './testing'

const call = (more: Partial<NodeCall> = {}): NodeCall => ({
  node: 'note',
  flow: { slug: 'customer-note', name: 'Customer note' },
  version: { number: 4, hash: '9c1e77a0ffffffff' },
  active: { number: 4, hash: '9c1e77a0ffffffff' },
  behind: false,
  ...more,
})
const behind = call({ active: { number: 5, hash: '41d0b6e2ffffffff' }, behind: true })
const noVersion = call({ version: null, behind: true })
const said = (read: { parts: Parameters<typeof wordsOf>[0]; warns: boolean }): [string, boolean] => [wordsOf(read.parts), read.warns]
const lineOf = (flow: string | null, held?: NodeCall) => said(callLine({ ...stepNode('subflow', flow === null ? {} : { flow }), call: held })!)
const link = { text: 'Customer note', to: { name: 'versions', params: { slug: 'customer-note' } } }

describe("a card's line of a call", () => {
  // Fails without: one of the four forms of the line, or the warning's ink on a call that is current.
  it('says the flow and the version, a later active one in warning, no flow as not set, and the slug alone with no version', () => {
    expect(lineOf('customer-note', call())).toEqual(['customer-note, version 4', false])
    expect(lineOf('customer-note', behind)).toEqual(['customer-note, version 4 (5 is active)', true])
    expect(lineOf(null)).toEqual(['Not set', false])
    expect(lineOf('customer-note', noVersion)).toEqual(['customer-note', false])
  })

  // Fails without: the old flow's version said of the flow just chosen, until the next check answers.
  it('says no version that another flow’s call holds', () => {
    expect(lineOf('restock', call())).toEqual(['restock', false])
    expect(callOf({ config: { flow: 'restock' }, call: call() })).toBeUndefined()
    expect(callOf({ config: { flow: 'customer-note' }, call: call() })).toEqual(call())
    expect(callLine(stepNode('agent', { flow: 'restock' }))).toBeNull()
  })
})

describe('the line of the version a node calls', () => {
  // Fails without: the sentence of a stored version that is current, its hash's first eight characters in code, or the flow's name a link.
  it('says of a stored version which one was active when it was made', () => {
    const read = calledVersionWords(call(), false)!

    expect(said(read)).toEqual(['Version 4 9c1e77a0, the version of Customer note that was active when this version was made. It goes on calling version 4, whatever is activated there later.', false])
    expect(read.parts).toContainEqual({ code: '9c1e77a0' })
    expect(read.parts).toContainEqual(link)
  })

  // Fails without: the sentence of a stored version whose called flow has moved on, in warning and with no link.
  it('says that a later version is active there', () => {
    const read = calledVersionWords(behind, false)!

    expect(said(read)).toEqual(['Version 4 9c1e77a0. Version 5 of Customer note is active now. This version goes on calling version 4; a new draft calls version 5.', true])
    expect(read.parts.filter((part) => typeof part !== 'string')).toEqual([{ code: '9c1e77a0' }])
  })

  // Fails without: an edited canvas saying a version was made, where none is yet.
  it('says on an edited canvas what a save would call', () => {
    const read = calledVersionWords(call(), true)!

    expect(said(read)).toEqual(['Saved now, this version will call version 4 9c1e77a0 of Customer note, the one active there.', false])
    expect(read.parts).toContainEqual(link)
  })

  // Fails without: a line that says "version null" where no version can be named.
  it('says nothing where no version can be named', () => {
    expect(calledVersionWords(noVersion, false)).toBeNull()
  })
})

describe('the sentence under the ports', () => {
  // Fails without: the three ports' names drawn as plain words, or the parts saying something else than the sentence.
  it('has the three ports in code', () => {
    expect(wordsOf(PORTS_OF_A_CALL_PARTS)).toBe(PORTS_OF_A_CALL)
    expect(PORTS_OF_A_CALL_PARTS.filter((part) => typeof part !== 'string')).toEqual([{ code: 'out' }, { code: 'failed' }, { code: 'refused' }])
  })
})

describe('withCalls', () => {
  const graph: VersionDetail['graph'] = { nodes: [stepNode('subflow', { flow: 'customer-note' })], edges: [] }
  // Fails without: the call found for a node left off it.
  it('lays the call found for a node on it', () => {
    expect(withCalls(graph, () => call()).nodes[0]!.call).toEqual(call())
  })

  // Fails without: a new graph object for a graph that calls nothing, so every reader of it works again for nothing.
  it('gives the same graph back where no node is called', () => {
    expect(withCalls(graph, () => undefined)).toBe(graph)
  })
})
