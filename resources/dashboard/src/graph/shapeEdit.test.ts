import { describe, expect, it } from 'vitest'
import type { Field, GraphNode } from '../types'
import type { Graph } from './edit'
import { connected, disconnected, idProblem, isId, layoutToSave, nextId, renamed, sameGraph, withConfig, withNode, withNodes, withPortsMoved, withoutConnections, withoutNode, withoutNodes } from './shapeEdit'
import { edge, judgeForm, noForm, routeToForm } from './testing'
import { NEWS } from '../values/testing'

const LOOP_FORM: Field[] = [
  { key: 'list', label: 'The list', kind: 'value', only: 'list' },
  { key: 'gives', label: 'Each item gives', kind: 'value', from: 'loop' },
]

function node(id: string, type = 'agent', config: Record<string, unknown> = {}): GraphNode {
  return { id, type, known: true, trigger: false, calls_model: true, ports: ['out'], config }
}

// The judge's form names `feedback_for` as a node; no other type has a form here.


function frozen<T>(value: T): T {
  if (typeof value === 'object' && value !== null) {
    Object.values(value).forEach(frozen)
    Object.freeze(value)
  }

  return value
}

const graph = (): Graph =>
  frozen({
    nodes: [node('a', 'trigger.chat'), node('b', 'agent', { model: 'm' }), node('c', 'output')],
    edges: [edge('a', 'out', 'b'), edge('b', 'out', 'c')],
  })

describe('nextId', () => {
  it('is the last word of the type', () => {
    expect(nextId({ nodes: [], edges: [] }, 'agent')).toBe('agent')
    expect(nextId({ nodes: [], edges: [] }, 'trigger.chat')).toBe('chat')
    expect(nextId({ nodes: [], edges: [] }, 'trigger.schedule')).toBe('schedule')
    expect(nextId({ nodes: [], edges: [] }, 'trigger.webhook')).toBe('webhook')
    expect(nextId({ nodes: [], edges: [] }, 'app.tools.search')).toBe('search')
  })

  it('counts on from 2 when the id is taken', () => {
    expect(nextId({ nodes: [node('agent')], edges: [] }, 'agent')).toBe('agent-2')
    expect(nextId({ nodes: [node('agent'), node('agent-2')], edges: [] }, 'agent')).toBe('agent-3')
    expect(nextId({ nodes: [node('agent'), node('agent-3')], edges: [] }, 'agent')).toBe('agent-2')
  })

  it('turns other characters than letters, digits, - and _ to -', () => {
    expect(nextId({ nodes: [], edges: [] }, 'my app/Search Tool')).toBe('my-app-Search-Tool')
    expect(nextId({ nodes: [], edges: [] }, 'a.b_c-d')).toBe('b_c-d')
  })

  it.each([[''], ['.'], ['x.'], ['???'], ['é']])('gives node for a type with no usable character: %j', (type) => {
    expect(nextId({ nodes: [], edges: [] }, type)).toBe('node')
  })

  it('does not change the graph', () => {
    const given = graph()
    const before = JSON.stringify(given)

    expect(Object.isFrozen(given.nodes[0]!.config)).toBe(true)
    expect(() => nextId(given, 'agent')).not.toThrow()
    expect(JSON.stringify(given)).toBe(before)
  })
})

describe('withNode', () => {
  it('adds a node of the type with no ports and no settings, last', () => {
    const given = graph()
    const next = withNode(given, 'agent', 'agent')

    expect(next.nodes.map((one) => one.id)).toEqual(['a', 'b', 'c', 'agent'])
    expect(next.nodes[3]).toEqual({ id: 'agent', type: 'agent', known: true, trigger: null, calls_model: null, ports: [], config: {} })
    expect(next.edges).toEqual(given.edges)
  })

  it('adds the node with the starting settings it is given', () => {
    // Fails without: `config` (the fourth argument) in the node withNode() adds.
    const next = withNode(graph(), 'agent', 'agent', { model: 'm' })

    expect(next.nodes[3]).toEqual({ id: 'agent', type: 'agent', known: true, trigger: null, calls_model: null, ports: [], config: { model: 'm' } })
  })

  it('never changes the graph given', () => {
    const given = graph()

    expect(() => withNode(given, 'agent', 'x')).not.toThrow()
    expect(given.nodes).toHaveLength(3)
  })
})

describe('withoutNode', () => {
  it('takes the node and every connection from or to it', () => {
    const next = withoutNode(graph(), 'b')

    expect(next.nodes.map((one) => one.id)).toEqual(['a', 'c'])
    expect(next.edges).toEqual([])
  })

  it('keeps the connections of the others', () => {
    const next = withoutNode(graph(), 'c')

    expect(next.edges).toEqual([edge('a', 'out', 'b')])
  })

  it('answers the same object for an id the graph lacks', () => {
    const given = graph()

    expect(withoutNode(given, 'zzz')).toBe(given)
  })
})

describe('withoutNodes', () => {
  it('takes the nodes and every connection from or to any of them', () => {
    // Fails without: the node filter and the edge filter of withoutNodes().
    const next = withoutNodes(graph(), ['a', 'c'])

    expect(next.nodes.map((one) => one.id)).toEqual(['b'])
    expect(next.edges).toEqual([])
  })

  it('keeps the connections among the nodes left', () => {
    // Fails without: the edge filter keeping an edge whose two ends stay.
    const given = frozen({ nodes: [node('a'), node('b'), node('c')], edges: [edge('a', 'out', 'b'), edge('b', 'out', 'c')] })

    expect(withoutNodes(given, ['c', 'zzz']).edges).toEqual([edge('a', 'out', 'b')])
  })

  it('answers the same object when none of the ids is in the graph', () => {
    // Fails without: the identity answer for nothing to take out.
    const given = graph()

    expect(withoutNodes(given, ['zzz'])).toBe(given)
    expect(withoutNodes(given, [])).toBe(given)
  })
})

describe('renamed', () => {
  it('changes the node id and the ends of its connections, and no setting where none reads it', () => {
    const given = graph()
    const { graph: next, changed } = renamed(given, 'b', 'x', noForm)

    expect(changed).toBe(0)
    expect(next.nodes.map((one) => one.id)).toEqual(['a', 'x', 'c'])
    expect(next.nodes[1]).toEqual({ ...given.nodes[1], id: 'x' })
    expect(next.nodes[0]).toBe(given.nodes[0])
    expect(next.edges).toEqual([edge('a', 'out', 'x'), edge('x', 'out', 'c')])
  })

  it('answers the same object for an id the graph lacks', () => {
    const given = graph()

    expect(renamed(given, 'zzz', 'x', noForm).graph).toBe(given)
  })

  // Fails without: a step of a loop kept to the loop's old id until the next check answers.
  it('moves the loop its steps stand in', () => {
    const next = renamed(NEWS, 'each_item', 'each_story', noForm).graph

    expect(next.nodes.filter((one) => one.loop === 'each_story').map((one) => one.id)).toEqual(['summarize', 'translate'])
  })

  // Fails without: the bare paths of a loop's own settings moved by the kinds its form names.
  it("moves the paths of a loop's list and of what each item gives", () => {
    const form = (type: string): Field[] => (type === 'foreach' ? LOOP_FORM : [])
    const config = { list: 'nodes.pick_news.structured.stories', gives: 'nodes.translate.text' }
    const given: Graph = { ...NEWS, nodes: NEWS.nodes.map((one) => (one.id === 'each_item' ? { ...one, config } : one)) }
    const configOf = (moved: Graph): unknown => moved.nodes.find((one) => one.id === 'each_item')!.config

    expect(configOf(renamed(given, 'pick_news', 'pick', form).graph)).toEqual({ ...config, list: 'nodes.pick.structured.stories' })
    expect(configOf(renamed(given, 'translate', 'in_english', form).graph)).toEqual({ ...config, gives: 'nodes.in_english.text' })
  })

  it('does not look at the new id: the check is idProblem', () => {
    expect(renamed(graph(), 'b', 'a b', noForm).graph.nodes[1]!.id).toBe('a b')
  })

  it('rewrites the settings of every node that reads it, its own among them, and counts them', () => {
    // Fails without: each node's config given through reread() with its type's form in renamed().
    const given = frozen({
      nodes: [
        node('sort', 'agent', { prompt: 'Again: {{ feedback.sort.reason }}' }),
        node('check', 'judge', { feedback_for: 'sort', rubric: 'Short.' }),
        node('route', 'condition', { cases: [{ port: 'calm', path: 'nodes.sort.structured.tone', equals: 'calm' }] }),
        node('reply', 'output', { text: '{{ nodes.sort.text }}', data: { tone: '{{ nodes.sort.structured.tone }}' } }),
        node('other', 'output', { text: '{{ nodes.check.text }}' }),
      ],
      edges: [],
    })
    const { graph: next, changed } = renamed(given, 'sort', 'rank', judgeForm)

    expect(changed).toBe(5)
    expect(next.nodes.map((one) => one.config)).toEqual([
      { prompt: 'Again: {{ feedback.rank.reason }}' },
      { feedback_for: 'rank', rubric: 'Short.' },
      { cases: [{ port: 'calm', path: 'nodes.rank.structured.tone', equals: 'calm' }] },
      { text: '{{ nodes.rank.text }}', data: { tone: '{{ nodes.rank.structured.tone }}' } },
      { text: '{{ nodes.check.text }}' },
    ])
    expect(next.nodes[0]!.id).toBe('rank')
    expect(next.nodes[4]).toBe(given.nodes[4])
  })

  it("rewrites a guard node's settings of the kind node by the fields of the guard it uses", () => {
    // Fails without: rereadNode() handing formOf() the node's config beside its type.
    const given = frozen({
      nodes: [node('writer'), node('route', 'guard', { use: 'route_to', to: 'writer', settings: { reviewer: 'writer' }, rules: [{ to: 'writer' }, { to: 'other' }] })],
      edges: [],
    })

    expect(renamed(given, 'writer', 'drafter', routeToForm).graph.nodes[1]!.config).toEqual({ use: 'route_to', to: 'drafter', settings: { reviewer: 'drafter' }, rules: [{ to: 'drafter' }, { to: 'other' }] })
  })

  it("moves a reader's readings and their states where a setting holds them, and leaves a reading in the type's code", () => {
    // Fails without: rereadNode() moving `reads` and the keys of `states` by the new config.
    const reader = node('reply', 'output', { text: '{{ nodes.sort.text }}' })
    const given = frozen({
      nodes: [node('sort'), { ...reader, reads: ['nodes.sort.text', 'nodes.sort.structured.kept'], states: { 'nodes.sort.text': 'known' as const, 'nodes.sort.structured.kept': 'unsaid' as const } }],
      edges: [],
    })
    const moved = renamed(given, 'sort', 'rank', noForm).graph.nodes[1]!

    expect(moved.reads).toEqual(['nodes.rank.text', 'nodes.sort.structured.kept'])
    expect(moved.states).toEqual({ 'nodes.rank.text': 'known', 'nodes.sort.structured.kept': 'unsaid' })
  })
})

describe('isId', () => {
  it.each([['a'], ['x_y-9'], ['A1'], ['__proto__']])('accepts %j', (id) => {
    // Fails without: the ID test of isId().
    expect(isId(id)).toBe(true)
  })

  it.each([[''], ['a.b'], ['a b'], ['a\n'], ['é']])('refuses %j', (id) => {
    // Fails without: the anchors and the one-or-more of ID.
    expect(isId(id)).toBe(false)
  })
})

describe('idProblem', () => {
  it('is null for the node own id and for a free valid id', () => {
    expect(idProblem(graph(), 'b', 'b')).toBeNull()
    expect(idProblem(graph(), 'b', 'x_y-9')).toBeNull()
  })

  it.each([[''], ['a b'], ['a.b'], ['é'], ['a\n'], ['a/b']])('refuses %j with the sentence of the characters', (to) => {
    expect(idProblem(graph(), 'b', to)).toBe('An id may hold only letters, digits, - and _.')
  })

  it('refuses the id of another node, case matters', () => {
    expect(idProblem(graph(), 'b', 'c')).toBe('Another node is named c.')
    expect(idProblem(graph(), 'b', 'C')).toBeNull()
  })
})

describe('connected', () => {
  it('adds a connection last when the port leads nowhere', () => {
    const next = connected(graph(), 'c', 'out', 'a')

    expect(next.edges).toEqual([edge('a', 'out', 'b'), edge('b', 'out', 'c'), edge('c', 'out', 'a')])
  })

  it('changes where a port leads, in place', () => {
    const next = connected(graph(), 'a', 'out', 'c')

    expect(next.edges).toEqual([edge('a', 'out', 'c'), edge('b', 'out', 'c')])
  })

  it('keeps the first of several connections leaving one port, now leading there, and drops the others', () => {
    const many = frozen({
      nodes: [node('a'), node('b'), node('c'), node('d')],
      edges: [edge('a', 'x', 'b'), edge('a', 'out', 'b'), edge('a', 'out', 'c'), edge('d', 'out', 'a')],
    })

    expect(connected(many, 'a', 'out', 'd').edges).toEqual([edge('a', 'x', 'b'), edge('a', 'out', 'd'), edge('d', 'out', 'a')])
  })

  it('answers the same object when the port already leads there alone', () => {
    const given = graph()

    expect(connected(given, 'a', 'out', 'b')).toBe(given)
  })

  it('answers the same object for a node the graph lacks, at either end', () => {
    const given = graph()

    expect(connected(given, 'zzz', 'out', 'a')).toBe(given)
    expect(connected(given, 'a', 'out', 'zzz')).toBe(given)
  })

  it('never changes the graph given', () => {
    expect(() => connected(graph(), 'a', 'out', 'c')).not.toThrow()
  })
})

describe('disconnected', () => {
  it('takes away the connections leaving the port', () => {
    const next = disconnected(graph(), 'a', 'out')

    expect(next.edges).toEqual([edge('b', 'out', 'c')])
    expect(next.nodes).toEqual(graph().nodes)
  })

  it('answers the same object for a port that leads nowhere', () => {
    const given = graph()

    expect(disconnected(given, 'c', 'out')).toBe(given)
    expect(disconnected(given, 'a', 'other')).toBe(given)
  })
})

describe('withConfig', () => {
  it('changes one node config, and keeps the other nodes', () => {
    const given = graph()
    const next = withConfig(given, 'b', { model: 'n' })

    expect(next.nodes[1]).toEqual({ ...given.nodes[1], config: { model: 'n' } })
    expect(next.nodes[0]).toBe(given.nodes[0])
    expect(next.edges).toBe(given.edges)
  })

  it('answers the same object for an id the graph lacks and for a config that says the same', () => {
    const given = graph()

    expect(withConfig(given, 'zzz', { a: 1 })).toBe(given)
    expect(withConfig(given, 'b', { model: 'm' })).toBe(given)
  })
})

describe('withPortsMoved', () => {
  const sorting = (): Graph =>
    frozen({
      nodes: [node('a', 'trigger.chat'), node('sort', 'classify'), node('x', 'output'), node('y', 'output'), node('z', 'output')],
      edges: [edge('a', 'out', 'sort'), edge('sort', 'en', 'x'), edge('sort', 'lt', 'y'), edge('sort', 'old', 'z')],
    })

  // Fails without: every move read against the edges as they stood, so a swap swaps and does not merge.
  it("moves the node's edges by one mapping, a swap swapping", () => {
    expect(withPortsMoved(sorting(), 'sort', [{ from: 'en', to: 'lt' }, { from: 'lt', to: 'en' }]).edges).toEqual([edge('a', 'out', 'sort'), edge('sort', 'lt', 'x'), edge('sort', 'en', 'y'), edge('sort', 'old', 'z')])
  })

  // Fails without: a move onto a port that an edge which stays leaves by dropped, its edge left where it is.
  it('drops a move onto a port an edge that stays already leaves by', () => {
    expect(withPortsMoved(sorting(), 'sort', [{ from: 'en', to: 'old' }]).edges).toEqual(sorting().edges)
  })

  // Fails without: `edge.from === id` where the edges are moved, so another node's edge by the same port stays.
  it('moves no edge of another node that leaves by the same port', () => {
    const given = frozen({ nodes: sorting().nodes, edges: [...sorting().edges, edge('x', 'en', 'y')] })

    expect(withPortsMoved(given, 'sort', [{ from: 'en', to: 'de' }]).edges).toEqual([edge('a', 'out', 'sort'), edge('sort', 'de', 'x'), edge('sort', 'lt', 'y'), edge('sort', 'old', 'z'), edge('x', 'en', 'y')])
  })

  // Fails without: `edge.from === id` where the node's ports are read, so an edge arriving by that port is no port of it.
  it('answers the very graph for a port of the node that only an edge arriving at it is on', () => {
    const given = frozen({ nodes: sorting().nodes, edges: [...sorting().edges, edge('x', 'in', 'sort')] })

    expect(withPortsMoved(given, 'sort', [{ from: 'in', to: 'de' }])).toBe(given)
  })
})

describe('withNodes', () => {
  it('adds the nodes and then the edges last, in order, keeping those before', () => {
    // Fails without: the two spreads of withNodes().
    const before = graph()
    const next = withNodes(before, [node('d'), node('e')], [edge('d', 'out', 'e'), edge('e', 'out', 'd')])

    expect(next.nodes.map((one) => one.id)).toEqual(['a', 'b', 'c', 'd', 'e'])
    expect(next.edges).toEqual([edge('a', 'out', 'b'), edge('b', 'out', 'c'), edge('d', 'out', 'e'), edge('e', 'out', 'd')])
    expect(before.nodes).toHaveLength(3)
    expect(before.edges).toHaveLength(2)
  })
})

describe('withoutConnections', () => {
  it('drops every edge from or to the node and keeps every node', () => {
    // Fails without: the filter of withoutConnections(), on either end.
    const next = withoutConnections(graph(), 'b')

    expect(next.nodes).toEqual(graph().nodes)
    expect(next.edges).toEqual([])
    expect(withoutConnections(graph(), 'a').edges).toEqual([edge('b', 'out', 'c')])
    expect(withoutConnections(graph(), 'c').edges).toEqual([edge('a', 'out', 'b')])
  })

  it('answers the very graph when no edge touches the node', () => {
    // Fails without: the early return of withoutConnections().
    const given = { nodes: [...graph().nodes, node('d')], edges: graph().edges }

    expect(withoutConnections(given, 'd')).toBe(given)
    expect(withoutConnections(given, 'nobody')).toBe(given)
  })
})

describe('sameGraph', () => {
  it('holds for a graph and a copy of it', () => {
    expect(sameGraph(graph(), JSON.parse(JSON.stringify(graph())))).toBe(true)
  })

  it('does not mind the order of nodes or of connections', () => {
    const given = graph()

    expect(sameGraph(given, { nodes: [...given.nodes].reverse(), edges: [...given.edges].reverse() })).toBe(true)
  })

  it('does not compare the server reading of a node', () => {
    const given = graph()
    const other = { nodes: given.nodes.map((one) => ({ ...one, known: false, ports: [], trigger: null, calls_model: null })), edges: given.edges }

    expect(sameGraph(given, other)).toBe(true)
  })

  it('compares settings as sameConfig does', () => {
    const given = graph()

    expect(sameGraph(given, withConfig(given, 'b', { model: 'n' }))).toBe(false)
    expect(sameGraph(given, { ...given, nodes: [given.nodes[0]!, { ...given.nodes[1]!, config: { model: 'm', extra: {} } }, given.nodes[2]!] })).toBe(false)
    expect(sameGraph({ nodes: [node('a', 'agent', { o: {} })], edges: [] }, { nodes: [node('a', 'agent', { o: [] })], edges: [] })).toBe(true)
  })

  it('tells a node of another type, a node more or less and a node of another id', () => {
    const given = graph()

    expect(sameGraph(given, { ...given, nodes: [given.nodes[0]!, { ...given.nodes[1]!, type: 'judge' }, given.nodes[2]!] })).toBe(false)
    expect(sameGraph(given, withoutNode(given, 'c'))).toBe(false)
    expect(sameGraph(given, withNode(given, 'agent', 'd'))).toBe(false)
    expect(sameGraph(given, renamed(given, 'b', 'x', noForm).graph)).toBe(false)
  })

  it('tells a connection more, less or elsewhere', () => {
    const given = graph()

    expect(sameGraph(given, disconnected(given, 'a', 'out'))).toBe(false)
    expect(sameGraph(given, connected(given, 'c', 'out', 'a'))).toBe(false)
    expect(sameGraph(given, connected(given, 'a', 'out', 'c'))).toBe(false)
    expect(sameGraph(given, { ...given, edges: [edge('a', 'other', 'b'), edge('b', 'out', 'c')] })).toBe(false)
  })

  it('is symmetric: two nodes of one id on either side is never the same as a graph without that', () => {
    const twice = { nodes: [node('x'), node('x')], edges: [] }
    const other = { nodes: [node('x'), node('y')], edges: [] }

    expect(sameGraph(twice, other)).toBe(false)
    expect(sameGraph(other, twice)).toBe(false)
    expect(sameGraph(twice, { nodes: [node('x'), node('x')], edges: [] })).toBe(true)
  })

  it('takes connections as a set: a repeated one is the same one', () => {
    const given = graph()

    expect(sameGraph(given, { ...given, edges: [...given.edges, given.edges[0]!] })).toBe(true)
  })
})

describe('layoutToSave', () => {
  const at = (x: number) => ({ x, y: x })

  it('sends a renamed node under the id it has in the stored version', () => {
    const origin = (id: string) => ({ a: 'a', x: 'b' })[id] ?? null

    expect(layoutToSave({ a: at(1), x: at(2) }, origin, {})).toEqual({ a: at(1), b: at(2) })
  })

  it('leaves out an added node and a position of a node the copy lacks', () => {
    const origin = (id: string) => (id === 'a' ? 'a' : null)

    expect(layoutToSave({ a: at(1), added: at(2), gone: at(3) }, origin, {})).toEqual({ a: at(1) })
  })

  it('gives every position as given, in the same order, for a graph that is not edited', () => {
    const same = (id: string) => id
    const given = { z: at(1), a: at(2), m: at(3) }

    expect(JSON.stringify(layoutToSave(given, same, {}))).toBe(JSON.stringify(given))
  })

  it('keeps a key named __proto__ as a key', () => {
    const given = JSON.parse('{"__proto__": {"x": 1, "y": 2}}') as Record<string, { x: number; y: number }>

    const sent = layoutToSave(given, (id) => id, {})

    expect(Object.keys(sent)).toEqual(['__proto__'])
    expect(Object.getPrototypeOf(sent)).toBe(Object.prototype)
  })

  it('adds the place of each stored node the copy lacks, after the others, under its stored id', () => {
    const origin = (id: string) => (id === 'a' ? 'a' : null)

    const sent = layoutToSave({ a: at(1), added: at(2) }, origin, { z: at(9), y: at(8) })

    expect(sent).toEqual({ a: at(1), z: at(9), y: at(8) })
    expect(Object.keys(sent)).toEqual(['a', 'z', 'y'])
  })

  it('prefers the place of the node that is there to the one held for a stored node of the same id', () => {
    const sent = layoutToSave({ a: at(1) }, (id) => id, { a: at(9) })

    expect(sent).toEqual({ a: at(1) })
  })

  it('is the positions as given when no stored node is gone', () => {
    const given = { z: at(1), a: at(2) }

    expect(JSON.stringify(layoutToSave(given, (id) => id, {}))).toBe(JSON.stringify(given))
  })

  it('treats ids like __proto__, constructor and toString as any other', () => {
    const names = ['__proto__', 'constructor', 'toString']
    const positions = Object.fromEntries(names.map((name, i) => [name, at(i)]))
    const gone = Object.fromEntries([['hasOwnProperty', at(7)]])
    const origin = (id: string) => (id === 'toString' ? null : id)

    const sent = layoutToSave(positions, origin, gone)

    expect(Object.keys(sent)).toEqual(['__proto__', 'constructor', 'hasOwnProperty'])
    expect(Object.getPrototypeOf(sent)).toBe(Object.prototype)
  })

  it('does not change what it is given', () => {
    const given = frozen({ a: at(1) })

    expect(() => layoutToSave(given, (id) => id, frozen({ b: at(2) }))).not.toThrow()
  })
})
