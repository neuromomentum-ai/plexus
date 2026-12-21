import { describe, expect, it } from 'vitest'
import { isReactive, ref } from 'vue'
import type { Field, GraphEdge, GraphNode } from '../types'
import type { Graph } from './edit'
import { copiesOf, duplicated, duplicatedGroup, freeId } from './duplicate'

function node(id: string, extra: Partial<GraphNode> = {}): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: { model: 'm' }, ...extra }
}

const edge = (from: string, port: string, to: string): GraphEdge => ({ from, port, to })

const noForm = (): Field[] => []

// A guard node that uses `route_to` holds a node by the guard's fields: at the top, in a group and in each row.
const routeToForm = (type: string, config?: Record<string, unknown>): Field[] =>
  type === 'guard' && config?.use === 'route_to'
    ? [
        { key: 'to', label: 'To', kind: 'node' },
        { key: 'settings', label: 'Settings', kind: 'group', fields: [{ key: 'reviewer', label: 'Reviewer', kind: 'node' }] },
        { key: 'rules', label: 'Rules', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'node' }] },
      ]
    : []

describe('freeId', () => {
  it.each([
    [[], 'lang', 'lang'],
    [['lang'], 'lang', 'lang-2'],
    [['lang', 'lang-2'], 'lang', 'lang-3'],
    [['agent-2'], 'agent-2', 'agent-3'],
    [['agent-9'], 'agent-9', 'agent-10'],
    [['x-01'], 'x-01', 'x-01-2'],
    [['x-1'], 'x-1', 'x-1-2'],
    [['__proto__'], '__proto__', '__proto__-2'],
  ])('with %j taken, %s gives %s', (taken, id, expected) => {
    // Fails without: the counting on of a taken id in freeId().
    expect(freeId(new Set(taken), id)).toBe(expected)
  })
})

describe('duplicated', () => {
  const graph = (): Graph => ({
    nodes: [
      node('start', { trigger: true }),
      node('decide', { ports: ['loop', 'out'], config: { a: 1 }, reads: ['input.text'], problems: ['wrong'] }),
      node('route'),
      node('mystery', { known: false, trigger: null, calls_model: null, ports: ['x', 'y'] }),
    ],
    edges: [edge('start', 'out', 'decide'), edge('decide', 'loop', 'decide'), edge('decide', 'out', 'route'), edge('route', 'out', 'decide')],
  })

  it('copies the node under the next free id with only its connections to itself', () => {
    // Fails without: the copy of the node and the filter of its edges to itself.
    const made = duplicated(graph(), 'decide', noForm)

    expect(made!.node).toEqual({ id: 'decide-2', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['loop', 'out'], config: { a: 1 }, reads: ['input.text'] })
    expect('problems' in made!.node).toBe(false)
    expect(made!.edges).toEqual([edge('decide-2', 'loop', 'decide-2')])
  })

  it('shares no nested setting with the original', () => {
    // Fails without: the deep copy (copied()) of the config in duplicated().
    const nested = { nodes: [], edges: [], rules: [{ when: 'yes', to: ['a'] }] }
    const made = duplicated({ nodes: [node('plan', { config: nested })], edges: [] }, 'plan', noForm)

    expect(made!.node.config).toEqual(nested)
    expect(made!.node.config.rules).not.toBe(nested.rules)
    expect((made!.node.config.rules as { to: string[] }[])[0]!.to).not.toBe(nested.rules[0]!.to)
  })

  it('copies the settings of a graph held as the page holds it, in a deep ref', () => {
    // Fails without: copied()'s JSON round trip; structuredClone in its place throws on the reactive proxies.
    const held = ref<Graph>({ nodes: [node('plan', { config: { rules: [{ when: 'yes' }] } })], edges: [] })
    // A list a field spread from the reactive config: a raw array holding a reactive proxy.
    held.value.nodes[0]!.config = { ...held.value.nodes[0]!.config, rules: [...(held.value.nodes[0]!.config.rules as object[])] }
    const made = duplicated(held.value, 'plan', noForm)

    expect(made!.node.config).toEqual({ rules: [{ when: 'yes' }] })
    expect(isReactive(made!.node.config.rules)).toBe(false)
  })

  it('keeps a node of a type this application does not register as it is', () => {
    // Fails without: copying known and ports.
    const made = duplicated(graph(), 'mystery', noForm)

    expect(made!.node).toMatchObject({ id: 'mystery-2', known: false, ports: ['x', 'y'] })
    expect(made!.edges).toEqual([])
  })

  it('refuses a trigger and an id the graph lacks', () => {
    // Fails without: the trigger and the missing-node checks.
    expect(duplicated(graph(), 'start', noForm)).toBeNull()
    expect(duplicated(graph(), 'nobody', noForm)).toBeNull()
  })
})

describe('copiesOf', () => {
  it('counts on with no clash among the copies and no clash with what is taken: lang and lang-2 into {lang}', () => {
    // Fails without: the copies being added to `taken` as the copying goes, in copiesOf().
    const made = copiesOf(new Set(['lang']), [node('lang'), node('lang-2')], [edge('lang', 'out', 'lang-2')], noForm)

    expect(made.pairs).toEqual([['lang', 'lang-2'], ['lang-2', 'lang-3']])
    expect(made.nodes.map((one) => one.id)).toEqual(['lang-2', 'lang-3'])
    expect(made.edges).toEqual([edge('lang-2', 'out', 'lang-3')])
  })

  it('keeps an id that is free', () => {
    // Fails without: freeId() answering the id itself when it is free.
    const made = copiesOf(new Set(['other']), [node('lang'), node('plan')], [], noForm)

    expect(made.pairs).toEqual([['lang', 'lang'], ['plan', 'plan']])
  })

  it('leaves a trigger out with its connections, and says so', () => {
    // Fails without: the trigger branch of copiesOf().
    const made = copiesOf(new Set(), [node('start', { trigger: true }), node('check')], [edge('start', 'out', 'check')], noForm)

    expect(made.nodes.map((one) => one.id)).toEqual(['check'])
    expect(made.triggers).toEqual(['start'])
    expect(made.edges).toEqual([])
  })

  it('copies the settings, not the object of the original', () => {
    // Fails without: copied() of the config in copiesOf().
    const original = node('plan', { config: { rules: [1] } })
    const made = copiesOf(new Set(), [original], [], noForm)

    expect(made.nodes[0]!.config).toEqual({ rules: [1] })
    expect(made.nodes[0]!.config).not.toBe(original.config)
  })

  it('copies a node named __proto__ and its connection like any other', () => {
    // Fails without: the Map (not a plain object) holding the new ids.
    const made = copiesOf(new Set(['__proto__']), [node('__proto__'), node('b')], [edge('__proto__', 'out', 'b')], noForm)

    expect(made.pairs).toEqual([['__proto__', '__proto__-2'], ['b', 'b']])
    expect(made.edges).toEqual([edge('__proto__-2', 'out', 'b')])
  })
})

describe('duplicatedGroup', () => {
  const graph = (): Graph => ({
    nodes: [node('start', { trigger: true }), node('check'), node('decide', { ports: ['loop', 'out'] }), node('route'), node('outside')],
    edges: [
      edge('start', 'out', 'check'),
      edge('check', 'out', 'decide'),
      edge('decide', 'out', 'route'),
      edge('route', 'out', 'outside'),
      edge('outside', 'out', 'check'),
      edge('decide', 'loop', 'decide'),
    ],
  })

  it('copies each node under a free id, with the connections among the group following the new ids', () => {
    // Fails without: the copy of each node and the filter of the edges to those with both ends in the group.
    const made = duplicatedGroup(graph(), ['check', 'decide', 'route'], noForm)

    expect(made.nodes.map((one) => one.id)).toEqual(['check-2', 'decide-2', 'route-2'])
    expect(made.pairs).toEqual([['check', 'check-2'], ['decide', 'decide-2'], ['route', 'route-2']])
    expect(made.edges).toEqual([edge('check-2', 'out', 'decide-2'), edge('decide-2', 'out', 'route-2'), edge('decide-2', 'loop', 'decide-2')])
    expect(made.triggers).toEqual([])
    expect(made.nodes[1]).toMatchObject({ type: 'agent', ports: ['loop', 'out'], config: { model: 'm' } })
  })

  it('never copies a connection to or from a node outside the group', () => {
    // Fails without: the `both ends in the group` test of the edge filter.
    const made = duplicatedGroup(graph(), ['check', 'decide'], noForm)

    expect(made.edges).toEqual([edge('check-2', 'out', 'decide-2'), edge('decide-2', 'loop', 'decide-2')])
  })

  it('leaves a trigger out, says so, and drops the connections it had', () => {
    // Fails without: the trigger branch of duplicatedGroup().
    const made = duplicatedGroup(graph(), ['start', 'check', 'decide'], noForm)

    expect(made.nodes.map((one) => one.id)).toEqual(['check-2', 'decide-2'])
    expect(made.triggers).toEqual(['start'])
    expect(made.pairs).toEqual([['check', 'check-2'], ['decide', 'decide-2']])
    expect(made.edges.some((one) => one.from === 'start' || one.to === 'start')).toBe(false)
  })

  it('counts on with no clash among the copies: lang and lang-2 give lang-3 and lang-4', () => {
    // Fails without: the copies being added to the ids taken as the copying goes.
    const made = duplicatedGroup({ nodes: [node('lang'), node('lang-2')], edges: [edge('lang', 'out', 'lang-2')] }, ['lang', 'lang-2'], noForm)

    expect(made.pairs).toEqual([['lang', 'lang-3'], ['lang-2', 'lang-4']])
    expect(made.edges).toEqual([edge('lang-3', 'out', 'lang-4')])
  })

  it('gives nothing for a group of triggers alone, and ignores an id the graph lacks', () => {
    // Fails without: the trigger and missing-node checks.
    expect(duplicatedGroup(graph(), ['start'], noForm)).toEqual({ nodes: [], edges: [], pairs: [], triggers: ['start'] })
    expect(duplicatedGroup(graph(), ['nobody'], noForm)).toEqual({ nodes: [], edges: [], pairs: [], triggers: [] })
  })

  it('gives a copy that reads another copy the new id of that one, and leaves a reading of a node outside the group', () => {
    // Fails without: each copy's config given through reread() with the copied ids in copiesOf().
    const reader = node('reply', { config: { text: '{{ nodes.sort.text }} and {{ nodes.outside.text }}' }, reads: ['nodes.sort.text', 'nodes.outside.text'] })
    const made = duplicatedGroup({ nodes: [node('sort'), reader, node('outside')], edges: [] }, ['sort', 'reply'], noForm)

    expect(made.nodes[1]).toMatchObject({ id: 'reply-2', config: { text: '{{ nodes.sort-2.text }} and {{ nodes.outside.text }}' }, reads: ['nodes.sort-2.text', 'nodes.outside.text'] })
    expect(duplicatedGroup({ nodes: [node('sort'), reader], edges: [] }, ['reply'], noForm).nodes[0]!.config).toEqual(reader.config)
  })

  it("gives a copied judge's feedback_for the copy of the agent copied with it, by the judge's form", () => {
    // Fails without: the form handed to rereadNode() in copiesOf().
    const judgeForm = (type: string): Field[] => (type === 'judge' ? [{ key: 'feedback_for', label: 'Feedback for', kind: 'node' }] : [])
    const made = duplicatedGroup({ nodes: [node('sort'), node('check', { type: 'judge', config: { feedback_for: 'sort' } })], edges: [] }, ['sort', 'check'], judgeForm)

    expect(made.nodes[1]).toMatchObject({ id: 'check-2', config: { feedback_for: 'sort-2' } })
  })

  it("gives a copied guard node's settings of the kind node the copy of the node copied with it, by the guard's fields", () => {
    // Fails without: the node's config handed to formOf() by rereadNode() in copiesOf().
    const route = node('route', { type: 'guard', config: { use: 'route_to', to: 'writer', settings: { reviewer: 'writer' }, rules: [{ to: 'writer' }] } })
    const made = duplicatedGroup({ nodes: [node('writer'), route], edges: [] }, ['writer', 'route'], routeToForm)

    expect(made.nodes[1]).toMatchObject({ id: 'route-2', config: { use: 'route_to', to: 'writer-2', settings: { reviewer: 'writer-2' }, rules: [{ to: 'writer-2' }] } })
  })

  it('copies in the order of the ids given, not of the graph', () => {
    // Fails without: the walk over `ids` (not over graph.nodes) in duplicatedGroup().
    expect(duplicatedGroup(graph(), ['route', 'check'], noForm).pairs).toEqual([['route', 'route-2'], ['check', 'check-2']])
  })

  it('shares no setting with the originals and drops what a check found', () => {
    // Fails without: copied() and the `problems` drop in the group's copy.
    const nested = { rules: [{ to: ['a'] }] }
    const made = duplicatedGroup({ nodes: [node('plan', { config: nested, problems: ['wrong'] })], edges: [] }, ['plan'], noForm)

    expect(made.nodes[0]!.config.rules).not.toBe(nested.rules)
    expect('problems' in made.nodes[0]!).toBe(false)
  })

  it('is what duplicated() answers for one id', () => {
    // Pin: duplicated() is the one-id case of duplicatedGroup(); the older tests above hold its fields.
    const one = duplicatedGroup(graph(), ['decide'], noForm)

    expect(duplicated(graph(), 'decide', noForm)).toEqual({ node: one.nodes[0], edges: one.edges })
  })
})
