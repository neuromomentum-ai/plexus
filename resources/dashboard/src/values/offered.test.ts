import { describe, expect, it } from 'vitest'
import { typeName } from '../components/fields/inputFields'
import type { Graph } from '../graph/edit'
import type { Given, GraphNode } from '../types'
import { offeredByPath, onEveryWay, ranBefore, sourcesFor, stepBefore, type Source } from './offered'
import { givingNode, link } from '../graph/testing'
import { AGENT } from './testing'

const manual = (gives: Given[] | null = [{ path: 'order', type: 'string' }]): GraphNode => givingNode('start', 'trigger.manual', gives, true)

const source = (sources: Source[], key: string): Source => sources.find((found) => found.key === key)!

/** A line of trigger, agent `sort` and agent `write`. */
const line: Graph = {
  nodes: [manual(), givingNode('sort', 'agent', AGENT), givingNode('write', 'agent', AGENT)],
  edges: [link('start', 'sort'), link('sort', 'write')],
}

/** A condition after `sort` leads to `a` or to `b`, and both lead to `end`. */
const branch: Graph = {
  nodes: [
    manual(),
    givingNode('sort', 'agent', AGENT),
    givingNode('route', 'condition', []),
    givingNode('a', 'agent', [
      { path: 'text', type: 'string' },
      { path: 'score', type: 'integer' },
      { path: 'note', type: 'string' },
    ]),
    givingNode('b', 'agent', [
      { path: 'text', type: 'string' },
      { path: 'score', type: 'number' },
    ]),
    givingNode('end', 'output', []),
  ],
  edges: [link('start', 'sort'), link('sort', 'route'), link('route', 'a', 'yes'), link('route', 'b', 'else'), link('a', 'end'), link('b', 'end')],
}

/** `write`, then a judge `check` whose `fail` leads back to `write`. */
const loop: Graph = {
  nodes: [
    manual(),
    givingNode('write', 'agent', AGENT),
    givingNode('check', 'judge', [{ path: 'verdict', type: 'string' }]),
    givingNode('done', 'output', []),
  ],
  edges: [link('start', 'write'), link('write', 'check'), link('check', 'done', 'pass'), link('check', 'write', 'fail')],
}

describe('sourcesFor', () => {
  // Fails without: the order of input, each node that ran before, then last.
  it('offers what the run is given, each node before and the step before, in that order', () => {
    const sources = sourcesFor(line, 'write')

    expect(sources.map((found) => [found.key, found.heading])).toEqual([
      ['input', 'What this run is given'],
      ['sort', 'sort, an agent'],
      ['last', 'The step before'],
    ])
    expect(source(sources, 'input').rows).toEqual([{ path: 'input.order', words: 'order', type: 'string', list: false }])
    expect(source(sources, 'sort')).toMatchObject({ mayNotRun: false, byHand: null })
    expect(source(sources, 'sort').rows.map((row) => [row.path, row.words])).toEqual([
      ['nodes.sort.text', 'text'],
      ['nodes.sort.structured', 'structured'],
      ['nodes.sort.structured.tags', 'structured › tags'],
    ])
    expect(source(sources, 'last').rows.map((row) => row.path)).toEqual(['last.text', 'last.structured', 'last.structured.tags'])
    expect(source(sources, 'last').byHand).toBeNull()
  })

  // Fails without: a row past a list of groups being left out.
  it('offers a list of groups as one row and none of its items fields', () => {
    const trigger = manual([
      { path: 'items', type: 'group', list: true },
      { path: 'items.title', type: 'string' },
    ])
    const rows = source(sourcesFor({ nodes: [trigger, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write'), 'input').rows

    expect(rows.map((row) => [row.words, typeName(row.type, row.list)])).toEqual([['items', 'List of groups']])
  })

  // Fails without: a source's row carrying the fields its list says.
  it('offers a list of groups with the fields of one item', () => {
    const fields: Given[] = [{ path: 'title', type: 'string' }]
    const trigger = manual([{ path: 'items', type: 'group', list: true, fields }])
    const rows = source(sourcesFor({ nodes: [trigger, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write'), 'input').rows

    expect(rows[0]!.fields).toEqual(fields)
  })

  // Fails without: the step before keeping the fields of its one stop, and no fields where two stops may differ.
  it('carries the fields as the step before from one step and not from two', () => {
    const items: Given[] = [{ path: 'items', type: 'group', list: true, fields: [{ path: 'title', type: 'string' }] }]
    const nodes = [manual(), givingNode('a', 'agent', items), givingNode('b', 'agent', items), givingNode('end', 'output', [])]
    const one: Graph = { nodes, edges: [link('start', 'a'), link('a', 'end')] }
    const two: Graph = { nodes, edges: [link('start', 'a'), link('start', 'b'), link('a', 'end'), link('b', 'end')] }

    expect(source(sourcesFor(one, 'end'), 'last').rows[0]!.fields).toEqual(items[0]!.fields)
    expect(source(sourcesFor(two, 'end'), 'last').rows[0]).not.toHaveProperty('fields')
  })

  // Fails without: mayNotRun, and the step before taking only the keys every node it stops at gives.
  it('marks a node off some way as one that may not have run, and the step before offers what both ways give', () => {
    const sources = sourcesFor(branch, 'end')

    expect(sources.map((found) => found.key)).toEqual(['input', 'sort', 'a', 'b', 'last'])
    expect(source(sources, 'sort').mayNotRun).toBe(false)
    expect(source(sources, 'a').mayNotRun).toBe(true)
    expect(source(sources, 'b').mayNotRun).toBe(true)
    expect(source(sources, 'last').rows).toEqual([
      { path: 'last.text', words: 'text', type: 'string', list: false },
      { path: 'last.score', words: 'score', type: 'any', list: false },
    ])
  })

  // Fails without: a node's heading as design §8 words it, its type with an article and in lower case.
  it('heads a node by its id and its type as a thing, a type with no words as it is named', () => {
    const graph: Graph = {
      nodes: [manual(), givingNode('sort', 'agent', AGENT), givingNode('check', 'judge', [{ path: 'verdict', type: 'string' }]), givingNode('crm', 'crm.lookup', null), givingNode('write', 'agent', AGENT)],
      edges: [link('start', 'sort'), link('sort', 'check'), link('check', 'crm'), link('crm', 'write')],
    }

    expect(sourcesFor(graph, 'write').map((found) => found.heading)).toEqual(['What this run is given', 'sort, an agent', 'check, a judge', 'crm, crm.lookup', 'The step before'])
  })

  // Fails without: a node standing in a loop with the reader, itself among them, being offered as one that may not have run.
  it('offers the nodes of a loop, the reader itself among them, as ones that may not have run', () => {
    const sources = sourcesFor(loop, 'write')

    expect(sources.map((found) => found.key)).toEqual(['input', 'write', 'check', 'last'])
    expect(source(sources, 'write').mayNotRun).toBe(true)
    expect(source(sources, 'check').mayNotRun).toBe(true)
  })

  // Fails without: the walk back passing through a node that gives nothing.
  it('takes the step before from the node before a condition', () => {
    const graph: Graph = {
      nodes: [manual(), givingNode('sort', 'agent', AGENT), givingNode('route', 'condition', []), givingNode('next', 'output', [])],
      edges: [link('start', 'sort'), link('sort', 'route'), link('route', 'next', 'yes')],
    }

    expect(source(sourcesFor(graph, 'next'), 'last').rows.map((row) => row.path)).toEqual(['last.text', 'last.structured', 'last.structured.tags'])
  })

  // Fails without: only the nodes this node can be reached from being offered.
  it('does not offer a node that cannot have run before', () => {
    expect(sourcesFor(line, 'sort').map((found) => found.key)).toEqual(['input', 'last'])
  })

  // Fails without: the step before being left out where the walk back finds no node.
  it('offers no step before at a node with nothing before it', () => {
    const graph: Graph = { nodes: [manual(), givingNode('alone', 'agent', AGENT)], edges: [] }

    expect(sourcesFor(graph, 'alone').map((found) => found.key)).toEqual(['input'])
  })

  // Fails without: no input offered where the graph has no trigger, so nothing says the trigger names no field.
  it('offers no input where the graph has no trigger', () => {
    const graph: Graph = { nodes: [givingNode('sort', 'agent', AGENT), givingNode('write', 'agent', AGENT)], edges: [link('sort', 'write')] }

    expect(sourcesFor(graph, 'write').map((found) => found.key)).toEqual(['sort', 'last'])
  })

  // Fails without: each stop's rows past a list left out before the step before merges them.
  it('offers no item field as the step before where its stops disagree on a list', () => {
    const graph: Graph = {
      nodes: [
        manual(),
        givingNode('route', 'condition', []),
        givingNode('a', 'agent', [
          { path: 'items', type: 'group', list: true },
          { path: 'items.title', type: 'string' },
        ]),
        givingNode('b', 'agent', [
          { path: 'items', type: 'group' },
          { path: 'items.title', type: 'string' },
        ]),
        givingNode('end', 'output', []),
      ],
      edges: [link('start', 'route'), link('route', 'a', 'yes'), link('route', 'b', 'else'), link('a', 'end'), link('b', 'end')],
    }

    expect(source(sourcesFor(graph, 'end'), 'last').rows.map((row) => row.path)).toEqual(['last.items'])
  })

  // Fails without: a source that says nothing asking for its key by hand.
  it('asks for a key by hand under a type that does not say what it gives, before or after the check answers', () => {
    for (const gives of [null, undefined]) {
      const graph: Graph = {
        nodes: [manual(), givingNode('crm', 'crm.lookup', gives), givingNode('write', 'agent', AGENT)],
        edges: [link('start', 'crm'), link('crm', 'write')],
      }
      const sources = sourcesFor(graph, 'write')

      expect(source(sources, 'crm')).toMatchObject({ heading: 'crm, crm.lookup', rows: [], byHand: { sentence: 'This type does not say what it gives.', prefix: 'nodes.crm.' } })
      expect(source(sources, 'last')).toMatchObject({ rows: [], byHand: { sentence: 'This type does not say what it gives.', prefix: 'last.' } })
    }
  })

  // Fails without: the trigger's sentence and box where it names no field.
  it('asks for a key under a manual trigger with no list', () => {
    const input = source(sourcesFor({ nodes: [manual(null), givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write'), 'input')

    expect(input).toMatchObject({ rows: [], byHand: { sentence: "This flow's trigger names no field.", prefix: 'input.' } })
  })

  // Fails without: the chat trigger's text offered where its list names nothing, and the step before then saying nothing.
  it('offers text under a chat trigger with no list, with the box, and no text as the step before', () => {
    const chat = givingNode('start', 'trigger.chat', null, true)
    const sources = sourcesFor({ nodes: [chat, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write')

    expect(source(sources, 'input')).toMatchObject({
      rows: [{ path: 'input.text', words: 'text', type: 'string', list: false }],
      byHand: { sentence: "This flow's trigger names no field.", prefix: 'input.' },
    })
    expect(source(sources, 'last')).toMatchObject({ rows: [], byHand: { sentence: "This flow's trigger names no field.", prefix: 'last.' } })
  })

  // Fails without: the trigger's rows coming under input alone.
  it('offers a registered record trigger under input alone, with no box', () => {
    const record = givingNode(
      'start',
      'trigger.record',
      [
        { path: 'record', type: 'string' },
        { path: 'event', type: 'string' },
        { path: 'key', type: 'string' },
        { path: 'fields', type: 'group' },
        { path: 'fields.total', type: 'integer' },
        { path: 'changed', type: 'string', list: true },
      ],
      true,
    )
    const sources = sourcesFor({ nodes: [record, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write')

    expect(sources.map((found) => found.key)).toEqual(['input', 'last'])
    expect(source(sources, 'input').byHand).toBeNull()
    expect(source(sources, 'input').rows.map((row) => row.words)).toEqual(['record', 'event', 'key', 'fields', 'fields › total', 'changed'])
  })

  // Fails without: the kept fields and the box under an event trigger whose fields nothing names.
  it('offers the kept fields of an event nothing names, and the box after fields', () => {
    const event = givingNode(
      'start',
      'trigger.event',
      [
        { path: 'event', type: 'string' },
        { path: 'fields', type: 'any' },
      ],
      true,
    )
    const graph: Graph = { nodes: [event, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }
    const input = source(sourcesFor(graph, 'write', [{ name: 'total', type: 'integer', list: false }]), 'input')

    expect(input.rows.map((row) => [row.path, row.words, row.type])).toEqual([
      ['input.event', 'event', 'string'],
      ['input.fields', 'fields', 'any'],
      ['input.fields.total', 'fields › total', 'integer'],
    ])
    expect(input.byHand).toEqual({ sentence: 'Nothing names the fields of this event.', prefix: 'input.fields.' })
  })

  // Fails without: an event trigger that is not registered being read as a trigger that names no field.
  it('asks for a key under an event trigger that is not registered here', () => {
    const event = givingNode('start', 'trigger.event', null, true)
    const input = source(sourcesFor({ nodes: [event, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write', [{ name: 'total', type: 'integer', list: false }]), 'input')

    expect(input).toMatchObject({ rows: [], byHand: { sentence: "This flow's trigger names no field.", prefix: 'input.' } })
  })
})

describe('offeredByPath', () => {
  // Fails without: the first of two rows of one path held, as the server types the value by it.
  it('holds the first of two rows of one path', () => {
    const items: Given[] = [
      { path: 'items', type: 'group', list: true },
      { path: 'items', type: 'string' },
    ]
    const graph: Graph = {
      nodes: [manual(), givingNode('find', 'acme.find', items), givingNode('end', 'output', [])],
      edges: [link('start', 'find'), link('find', 'end')],
    }

    expect(offeredByPath(sourcesFor(graph, 'end')).get('nodes.find.items')).toMatchObject({ type: 'group', list: true })
  })
})

describe('ranBefore', () => {
  // Fails without: the walk back along every edge, in the graph's order.
  it('is every node this one can be reached from, in the graph order', () => {
    expect(ranBefore(branch, 'end')).toEqual(['start', 'sort', 'route', 'a', 'b'])
    expect(ranBefore(loop, 'write')).toEqual(['start', 'write', 'check'])
    expect(ranBefore(line, 'start')).toEqual([])
  })
})

describe('onEveryWay', () => {
  // Fails without: the node being taken out before the walk from the trigger.
  it('is whether the node cannot be reached from the trigger without it', () => {
    expect(onEveryWay(branch, 'sort', 'end')).toBe(true)
    expect(onEveryWay(branch, 'a', 'end')).toBe(false)
    expect(onEveryWay(loop, 'check', 'write')).toBe(false)
  })
})

describe('a step that is left by its failure', () => {
  const FAILED: Given[] = [{ path: 'failure', type: 'string', added: true }, { path: 'error', type: 'string', added: true }]
  const leaving = (type: string, gives: Given[] | null): GraphNode => ({ ...givingNode('sort', type, gives), ports: ['out', 'error'], config: { on_failure: 'error' } })
  const around = (sort: GraphNode): Graph => ({
    nodes: [manual(), sort, givingNode('after', 'agent', AGENT), givingNode('caught', 'agent', AGENT)],
    edges: [link('start', 'sort'), link('sort', 'after'), link('sort', 'caught', 'error')],
  })
  const paths = (graph: Graph, at: string, key: string): string[] => source(sourcesFor(graph, at), key).rows.map((row) => row.path)

  // Fails without: the step before taking the port its edge leaves by.
  it('gives the step after it the failure alone, and the step after out its own rows alone', () => {
    // As the check sends the rows of a step whose port is on: its own, then the two.
    const graph = around(leaving('agent', [...AGENT, ...FAILED]))

    expect(paths(graph, 'caught', 'last')).toEqual(['last.failure', 'last.error'])
    expect(paths(graph, 'after', 'last')).toEqual(['last.text', 'last.structured', 'last.structured.tags'])
  })

  // Fails without: only the rows that both ways hold being offered where a step is reached by each.
  it('offers what holds on both ways where a step is reached by out and by error', () => {
    const graph: Graph = {
      nodes: [manual(), leaving('agent', [...AGENT, { path: 'error', type: 'string' }, { path: 'failure', type: 'string', added: true }]), givingNode('after', 'agent', AGENT)],
      edges: [link('start', 'sort'), link('sort', 'after'), link('sort', 'after', 'error')],
    }
    const last = sourcesFor(graph, 'after').find((found) => found.key === 'last')

    expect((last?.rows ?? []).map((row) => row.path)).toEqual(['last.error'])
  })

  // Fails without: a type's own row kept after `out` where it is named as a row of the failure is.
  it('keeps a key the type gives itself under a name the failure uses', () => {
    const graph = around(leaving('host', [{ path: 'error', type: 'group' }, { path: 'failure', type: 'string', added: true }]))

    expect(paths(graph, 'after', 'last')).toEqual(['last.error'])
  })

  // Fails without: the two rows added for a type that says nothing of what it gives.
  it('offers the failure of a type that does not say what it gives', () => {
    const graph = around(leaving('host', null))
    const node = source(sourcesFor(graph, 'after'), 'sort')

    expect(node.rows.map((row) => [row.path, row.type])).toEqual([['nodes.sort.failure', 'string'], ['nodes.sort.error', 'string']])
    expect(node.byHand).not.toBeNull()
    expect(paths(graph, 'caught', 'last')).toEqual(['last.failure', 'last.error'])
  })
})

describe('stepBefore', () => {
  // Fails without: the walk back stopping at the nearest nodes that give something.
  it('is the nearest nodes before that give something', () => {
    expect(stepBefore(branch, 'end')).toEqual([{ id: 'a', failed: false }, { id: 'b', failed: false }])
    expect(stepBefore(branch, 'a')).toEqual([{ id: 'sort', failed: false }])
    expect(stepBefore(line, 'start')).toEqual([])
  })
})
