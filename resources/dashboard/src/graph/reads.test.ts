import { describe, expect, it } from 'vitest'
import type { GraphNode } from '../types'
import { nodeRead, readersOf, readings } from './reads'

const node = (id: string, more: Partial<GraphNode> = {}): GraphNode => ({
  id,
  type: 'agent',
  known: true,
  trigger: false,
  calls_model: false,
  ports: ['out'],
  config: {},
  ...more,
})

describe('nodeRead', () => {
  it('is the id of the node a path reads, as the engine reads a path', () => {
    expect(nodeRead('nodes.ask.prompt')).toBe('ask')
    expect(nodeRead('nodes.state')).toBe('state')
    expect(nodeRead('nodes.a_b-9.structured.kind')).toBe('a_b-9')
  })

  it('is null for a path that reads no node', () => {
    expect(nodeRead('input.text')).toBeNull()
    expect(nodeRead('last.text')).toBeNull()
    expect(nodeRead('nodes')).toBeNull()
    expect(nodeRead('nodes.')).toBeNull()
    expect(nodeRead('nodes..text')).toBeNull()
    expect(nodeRead('my.nodes.ask')).toBeNull()
  })
})

describe('readings', () => {
  it('has a row for each path, in the order read, with the node it reads and whether the graph has it', () => {
    const ask = node('ask', { reads: ['nodes.classify.language', 'input.text', 'nodes.gone.text'], config: { prompt: '{{ nodes.classify.language }} {{ input.text }} {{ nodes.gone.text }}' } })

    expect(readings(ask, new Set(['ask', 'classify']))).toEqual([
      { path: 'nodes.classify.language', node: 'classify', held: true, coded: false },
      { path: 'input.text', node: null, held: true, coded: false },
      { path: 'nodes.gone.text', node: 'gone', held: false, coded: false },
    ])
  })

  it('says a reading of a node is in the code of the type when no setting of the node holds the path', () => {
    const ask = node('ask', { type: 'acme.ask', reads: ['nodes.classify.language', 'nodes.state'], config: {} })

    expect(readings(ask, new Set(['ask', 'state']))).toEqual([
      { path: 'nodes.classify.language', node: 'classify', held: false, coded: true },
      { path: 'nodes.state', node: 'state', held: true, coded: true },
    ])
  })

  it('finds the path in a setting however deep: a case of a condition, a line of a list', () => {
    const route = node('route', {
      type: 'condition',
      reads: ['nodes.answer.structured.kind', 'nodes.b.text', 'nodes.c.text'],
      config: { cases: [{ port: 'x', path: 'nodes.answer.structured.kind', equals: 'no' }], more: { deep: ['say {{ nodes.b.text }}'] }, n: 5, off: null },
    })

    expect(readings(route, new Set(['answer', 'b', 'c'])).map((row) => row.coded)).toEqual([false, false, true])
  })

  it('finds a path only as a whole placeholder or as the whole of a setting: a longer path, or a mention in prose, is not it', () => {
    const coded = (path: string, config: Record<string, unknown>) => readings(node('a', { reads: [path], config }), new Set())[0]!.coded

    expect(coded('nodes.state', { prompt: '{{ nodes.state_2.text }}' })).toBe(true)
    expect(coded('nodes.a.text', { prompt: '{{ nodes.a.textual }}' })).toBe(true)
    expect(coded('nodes.a.text', { instructions: 'The reply is at nodes.a.text, use it.' })).toBe(true)
    expect(coded('nodes.a.text', { path: ' nodes.a.text' })).toBe(true)
    expect(coded('nodes.a.text', { prompt: 'x {{nodes.a.text}} y' })).toBe(false)
    expect(coded('nodes.a.text', { prompt: '{{   nodes.a.text\n}}' })).toBe(false)
    expect(coded('nodes.a.text', { path: 'nodes.a.text' })).toBe(false)
  })

  it('never says that of a path that reads no node: a default of the type reads the input', () => {
    expect(readings(node('answer', { reads: ['input.text'] }), new Set(['answer']))).toEqual([{ path: 'input.text', node: null, held: true, coded: false }])
  })

  it('is empty for a node that reads nothing, and for one the API said nothing of', () => {
    expect(readings(node('a', { reads: [] }), new Set())).toEqual([])
    expect(readings(node('a'), new Set())).toEqual([])
  })

  it.each(['__proto__', 'constructor', 'toString'])('finds a node named %s', (id) => {
    expect(readings(node('a', { reads: [`nodes.${id}.text`] }), new Set([id]))[0]).toMatchObject({ node: id, held: true })
    expect(readings(node('a', { reads: [`nodes.${id}.text`] }), new Set())[0]).toMatchObject({ node: id, held: false })
  })
})

describe('readersOf', () => {
  const nodes = [
    node('z', { reads: ['nodes.state.turn'] }),
    node('ask', { reads: ['nodes.classify.language', 'nodes.state'] }),
    node('state', { reads: ['nodes.state.before', 'input.text'] }),
    node('b10', { reads: ['nodes.state', 'nodes.state.turn'] }),
    node('b9', { reads: ['nodes.stateful.x'] }),
    node('plain'),
  ]

  it('is the other nodes that read the node, each once, by id', () => {
    expect(readersOf(nodes, 'state')).toEqual(['ask', 'b10', 'z'])
  })

  it('does not count the node itself, nor a node of a longer id', () => {
    expect(readersOf(nodes, 'classify')).toEqual(['ask'])
    expect(readersOf(nodes, 'stateful')).toEqual(['b9'])
  })

  it('is empty when nothing reads it', () => {
    expect(readersOf(nodes, 'plain')).toEqual([])
    expect(readersOf([], 'plain')).toEqual([])
  })
})
