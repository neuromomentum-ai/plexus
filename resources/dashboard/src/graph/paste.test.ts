import { describe, expect, it } from 'vitest'
import type { Field, GraphEdge, GraphNode } from '../types'
import { clipFrom, clipOf, type Clip, type ClipSource } from './clipboard'
import type { Graph } from './edit'
import { CARD_WIDTH, cardSize } from './shape'
import { pastedInto } from './paste'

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

const source: ClipSource = { flow: { slug: 'editable', name: 'Editable' }, version: { id: 7, number: 2 } }

/** A clip of the nodes of a graph, as the page makes one. */
const clipping = (nodes: GraphNode[], edges: GraphEdge[], places: Record<string, { x: number; y: number }>): Clip => clipOf({ nodes, edges }, nodes.map((one) => one.id), places, source)!

describe('pastedInto', () => {
  it('keeps an id that is free and counts on where it is taken', () => {
    // Fails without: copiesOf() over the ids of the graph in pastedInto().
    const clip = clipping([node('lang'), node('plan')], [], {})
    const pasted = pastedInto({ nodes: [node('lang')], edges: [] }, clip, noForm)

    expect(pasted.pairs).toEqual([['lang', 'lang-2'], ['plan', 'plan']])
    expect(pasted.nodes.map((one) => one.id)).toEqual(['lang-2', 'plan'])
  })

  it('pastes lang and lang-2 into a graph that has lang as lang-2 and lang-3, connected, replacing nothing', () => {
    // Fails without: the copies being added to the ids taken as the pasting goes.
    const clip = clipping([node('lang'), node('lang-2')], [edge('lang', 'out', 'lang-2')], {})
    const target: Graph = { nodes: [node('lang', { config: { model: 'mine' } })], edges: [] }
    const pasted = pastedInto(target, clip, noForm)

    expect(pasted.pairs).toEqual([['lang', 'lang-2'], ['lang-2', 'lang-3']])
    expect(pasted.edges).toEqual([edge('lang-2', 'out', 'lang-3')])
    expect(target.nodes).toEqual([node('lang', { config: { model: 'mine' } })])
  })

  it('brings the connections among the pasted and no other', () => {
    // Fails without: the edges of the clip handed to copiesOf() in pastedInto().
    const clip = clipping([node('a'), node('b')], [edge('a', 'out', 'b'), edge('b', 'out', 'b')], {})
    const pasted = pastedInto({ nodes: [node('a'), node('b'), node('c')], edges: [edge('c', 'out', 'a')] }, clip, noForm)

    expect(pasted.edges).toEqual([edge('a-2', 'out', 'b-2'), edge('b-2', 'out', 'b-2')])
  })

  it('gives a pasted node that reads another pasted one the new id of that one, and leaves a reading of a node outside the paste', () => {
    // Fails without: the copies' configs given through reread() in copiesOf().
    const reader = node('other_language', { config: { prompt: '{{ nodes.lang.text }} and {{ nodes.outside.text }}' }, reads: ['nodes.lang.text', 'nodes.outside.text'] })
    const clip = clipping([node('lang'), reader], [], {})
    const pasted = pastedInto({ nodes: [node('lang')], edges: [] }, clip, noForm)

    expect(pasted.pairs).toEqual([['lang', 'lang-2'], ['other_language', 'other_language']])
    expect(pasted.nodes[1]).toMatchObject({ config: { prompt: '{{ nodes.lang-2.text }} and {{ nodes.outside.text }}' }, reads: ['nodes.lang-2.text', 'nodes.outside.text'] })
    expect('stale' in pasted).toBe(false)
  })

  it("gives a pasted judge's feedback_for the new id of the agent pasted with it, by the judge's form", () => {
    // Fails without: the form handed to copiesOf() in pastedInto().
    const judgeForm = (type: string): Field[] => (type === 'judge' ? [{ key: 'feedback_for', label: 'Feedback for', kind: 'node' }] : [])
    const clip = clipping([node('lang'), node('check', { type: 'judge', config: { feedback_for: 'lang' } })], [], {})

    expect(pastedInto({ nodes: [node('lang'), node('check')], edges: [] }, clip, judgeForm).nodes[1]!.config).toEqual({ feedback_for: 'lang-2' })
  })

  it("gives a pasted guard node's settings of the kind node the new id of the node pasted with it, by the guard's fields", () => {
    // Fails without: the node's config handed to formOf() through copiesOf() in pastedInto().
    const clip = clipping([node('writer'), node('route', { type: 'guard', config: { use: 'route_to', to: 'writer', settings: { reviewer: 'writer' }, rules: [{ to: 'writer' }] } })], [], {})

    expect(pastedInto({ nodes: [node('writer'), node('route')], edges: [] }, clip, routeToForm).nodes[1]!.config).toEqual({ use: 'route_to', to: 'writer-2', settings: { reviewer: 'writer-2' }, rules: [{ to: 'writer-2' }] })
  })

  it('keeps the settings byte for byte where every id is kept', () => {
    // Fails without: only a placeholder whose path moves written anew in reread().
    const clip = clipping([node('lang'), node('other_language', { config: { prompt: '{{nodes.lang.text}}' } })], [], {})

    expect(pastedInto({ nodes: [], edges: [] }, clip, noForm).nodes[1]!.config).toEqual({ prompt: '{{nodes.lang.text}}' })
  })

  it('gives a node that reads its own state the id it is pasted under', () => {
    // Fails without: the node's own id among those its config is reread by.
    const clip = clipping([node('a', { config: { prompt: 'Again: {{ feedback.a.reason }}' } })], [], {})

    expect(pastedInto({ nodes: [node('a')], edges: [] }, clip, noForm).nodes[0]!.config).toEqual({ prompt: 'Again: {{ feedback.a-2.reason }}' })
  })

  it('leaves a trigger out with its connections, and re-bases the places to the nodes that are pasted', () => {
    // Fails without: the re-basing over the pasted nodes alone, not the whole clip.
    const clip = clipping(
      [node('start', { trigger: true }), node('check'), node('decide')],
      [edge('start', 'out', 'check'), edge('check', 'out', 'decide')],
      { start: { x: 0, y: 0 }, check: { x: 300, y: 100 }, decide: { x: 700, y: 40 } },
    )
    const pasted = pastedInto({ nodes: [], edges: [] }, clip, noForm)

    expect(pasted.triggers).toEqual(['start'])
    expect(pasted.nodes.map((one) => one.id)).toEqual(['check', 'decide'])
    expect(pasted.edges).toEqual([edge('check', 'out', 'decide')])
    expect(pasted.places).toEqual({ check: { x: 0, y: 60 }, decide: { x: 400, y: 0 } })
  })

  it('gives no nodes for a clip of a trigger alone', () => {
    // Fails without: the empty case of the box and the places in pastedInto().
    const clip = clipping([node('start', { trigger: true })], [], {})

    expect(pastedInto({ nodes: [], edges: [] }, clip, noForm)).toEqual({ nodes: [], edges: [], pairs: [], triggers: ['start'], places: {}, size: { width: 0, height: 0 } })
  })

  it('keys the places by the id the node has here', () => {
    // Fails without: the places keyed by the new id, not the id as copied.
    const clip = clipping([node('a'), node('b')], [], { a: { x: 10, y: 10 }, b: { x: 110, y: 10 } })
    const pasted = pastedInto({ nodes: [node('a')], edges: [] }, clip, noForm)

    expect(pasted.places).toEqual({ 'a-2': { x: 0, y: 0 }, b: { x: 100, y: 0 } })
  })

  it('measures the box of two cards side by side by cardSize', () => {
    // Fails without: the box taken over the cards' right and bottom edges in pastedInto().
    const tall = node('tall', { ports: ['a', 'b', 'c'] })
    const flat = node('flat')
    const clip = clipping([flat, tall], [], { flat: { x: 0, y: 0 }, tall: { x: 300, y: 0 } })
    const pasted = pastedInto({ nodes: [], edges: [] }, clip, noForm)

    expect(pasted.size).toEqual({ width: 300 + CARD_WIDTH, height: Math.max(cardSize(flat).height, cardSize(tall).height) })
    expect(cardSize(tall).height).toBeGreaterThan(cardSize(flat).height)
  })

  it('pastes a node named __proto__, with the place of an own key and nothing polluted', () => {
    // Fails without: Object.fromEntries for the places; an assignment on a plain object sets the prototype.
    const json = '{"plexus":"nodes","v":1,"source":{"flow":{"slug":"s","name":"n"},"version":{"id":1,"number":1}},"nodes":[{"id":"__proto__","type":"agent","known":true,"trigger":false,"calls_model":true,"ports":["out"],"config":{"__proto__":{"polluted":true}},"at":{"x":5,"y":5}},{"id":"b","type":"agent","known":true,"trigger":false,"calls_model":true,"ports":["out"],"reads":["nodes.__proto__.x"],"config":{"text":"{{ nodes.__proto__.x }}"},"at":{"x":105,"y":5}}],"edges":[{"from":"__proto__","port":"out","to":"b"}]}'
    const clip = clipFrom(JSON.parse(json))!
    const pasted = pastedInto({ nodes: [node('__proto__')], edges: [] }, clip, noForm)

    expect(pasted.pairs).toEqual([['__proto__', '__proto__-2'], ['b', 'b']])
    expect(Object.keys(pasted.places)).toEqual(['__proto__-2', 'b'])
    expect(pasted.nodes[1]!.config).toEqual({ text: '{{ nodes.__proto__-2.x }}' })
    expect(pasted.edges).toEqual([edge('__proto__-2', 'out', 'b')])
    expect(({} as Record<string, unknown>).polluted).toBeUndefined()

    const lone = pastedInto({ nodes: [], edges: [] }, clip, noForm)

    expect(Object.hasOwn(lone.places, '__proto__')).toBe(true)
    expect(lone.places['__proto__']).toEqual({ x: 0, y: 0 })
  })

  it('gives nodes without the place of the clip, and settings that are not the clip own', () => {
    // Fails without: the drop of `at` and the copy of the config through copiesOf().
    const clip = clipping([node('a')], [], { a: { x: 1, y: 1 } })
    const pasted = pastedInto({ nodes: [], edges: [] }, clip, noForm)

    expect('at' in pasted.nodes[0]!).toBe(false)
    expect(pasted.nodes[0]!.config).toEqual(clip.nodes[0]!.config)
    expect(pasted.nodes[0]!.config).not.toBe(clip.nodes[0]!.config)
  })
})
