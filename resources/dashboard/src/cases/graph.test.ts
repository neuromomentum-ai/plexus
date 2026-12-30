import { describe, expect, it } from 'vitest'
import type { Graph } from '../graph/edit'
import type { GraphNode } from '../types'
import { dataNames, nodesOf, portsOf, textsGiven, versionLine } from './graph'

const node = (id: string, type: string, extra: Partial<GraphNode> = {}): GraphNode =>
  ({ id, type, known: true, trigger: null, calls_model: null, ports: [], config: {}, ...extra }) as GraphNode

const graph: Graph = {
  nodes: [
    node('start', 'trigger.manual', { trigger: true, gives: [{ path: 'text', type: 'string' }] }),
    node('sort', 'classify', { ports: ['urgent', 'other'], gives: [{ path: 'label', type: 'string' }, { path: 'score', type: 'number' }, { path: 'tags', type: 'group', list: true }, { path: 'tags.name', type: 'string' }] }),
    node('plain', 'agent'),
    node('quiet', 'delay', { gives: [] }),
    node('done', 'output', { config: { data: { reason: 'x', score: 'y' } } }),
    node('other_done', 'output', { config: { data: { reason: 'x', stamp: 'z' } } }),
  ],
  edges: [],
}

describe('the nodes and ports of a graph', () => {
  // Fails without: nodesOf separating the output nodes from the others, each sorted by id.
  it('splits its nodes into outputs and others, sorted by id', () => {
    expect(nodesOf(graph)).toEqual({ outputs: ['done', 'other_done'], others: ['plain', 'quiet', 'sort', 'start'] })
    expect(nodesOf(null)).toEqual({ outputs: [], others: [] })
  })

  // Fails without: portsOf giving a node's own ports.
  it('gives the ports of a node and none for an output or an unknown node', () => {
    expect(portsOf(graph, 'sort')).toEqual(['urgent', 'other'])
    expect(portsOf(graph, 'done')).toEqual([])
    expect(portsOf(graph, 'nowhere')).toEqual([])
    expect(portsOf(null, 'sort')).toEqual([])
  })

  // Fails without: `error` among the ports of a step whose loop skips a failed item, once, and of no other step.
  it.each<[string, Partial<GraphNode>, Record<string, unknown>, string[]]>([
    ['whose loop skips a failed item', { loop: 'each_item', ports: ['out'] }, { item_fails: 'skip' }, ['out', 'error']],
    ['with a port error of its own', { loop: 'each_item', ports: ['out', 'error'] }, { item_fails: 'skip' }, ['out', 'error']],
    ['that ends the run and has no port', { loop: 'each_item', ports: [] }, { item_fails: 'skip' }, []],
    ['whose loop ends the run', { loop: 'each_item', ports: ['out'] }, {}, ['out']],
    ['of no loop', { ports: ['out'] }, { item_fails: 'skip' }, ['out']],
  ])('gives the ports of a step %s', (_, step, config, ports) => {
    const nodes = [node('each_item', 'foreach', { ports: ['each', 'done'], config }), node('summarize', 'agent', step)]

    expect(portsOf({ nodes, edges: [] }, 'summarize')).toEqual(ports)
  })

  // Fails without: dataNames reading the data of the output node it ended at, and of every output otherwise.
  it('names the data of the output it ended at, or of every output, each name once', () => {
    expect(dataNames(graph, 'done')).toEqual(['reason', 'score'])
    expect(dataNames(graph, 'sort')).toEqual(['reason', 'score', 'stamp'])
    expect(dataNames(graph, null)).toEqual(['reason', 'score', 'stamp'])
    expect(dataNames(null, 'done')).toEqual([])
  })

  // Fails without: textsGiven leaving out numbers, lists and groups, and asking for the key of a node that says nothing.
  it('offers what the nodes give as texts, and a key by hand where a node says nothing', () => {
    const sources = textsGiven(graph)

    expect(sources.map((source) => source.key)).toEqual(['start', 'sort', 'plain', 'done', 'other_done'])
    expect(sources.find((source) => source.key === 'sort')!.rows.map((row) => row.path)).toEqual(['nodes.sort.label'])
    expect(sources.find((source) => source.key === 'plain')).toMatchObject({ rows: [], byHand: { prefix: 'nodes.plain.' } })
    expect(sources.find((source) => source.key === 'start')!.rows.map((row) => row.path)).toEqual(['nodes.start.text'])
    expect(textsGiven(null)).toEqual([])
  })

  // Fails without: versionLine naming the version, or saying there is none.
  it('says which version, or that there is none', () => {
    expect(versionLine(4)).toBe('The nodes and ports are those of version 4, the newest version of the flow.')
    expect(versionLine(null)).toBe('This flow has no version yet.')
  })
})
