import { describe, expect, it } from 'vitest'
import type { GraphEdge, GraphNode } from '../types'
import { clipFrom, clipOf, type Clip, type ClipSource } from './clipboard'
import type { Graph } from './edit'
import { CARD_WIDTH, cardSize } from './shape'
import { pastedInto } from './paste'

function node(id: string, extra: Partial<GraphNode> = {}): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: { model: 'm' }, ...extra }
}

const edge = (from: string, port: string, to: string): GraphEdge => ({ from, port, to })

const source: ClipSource = { flow: { slug: 'editable', name: 'Editable' }, version: { id: 7, number: 2 } }

/** A clip of the nodes of a graph, as the page makes one. */
const clipping = (nodes: GraphNode[], edges: GraphEdge[], places: Record<string, { x: number; y: number }>): Clip => clipOf({ nodes, edges }, nodes.map((one) => one.id), places, source)!

describe('pastedInto', () => {
  it('keeps an id that is free and counts on where it is taken', () => {
    // Fails without: copiesOf() over the ids of the graph in pastedInto().
    const clip = clipping([node('lang'), node('plan')], [], {})
    const pasted = pastedInto({ nodes: [node('lang')], edges: [] }, clip)

    expect(pasted.pairs).toEqual([['lang', 'lang-2'], ['plan', 'plan']])
    expect(pasted.nodes.map((one) => one.id)).toEqual(['lang-2', 'plan'])
  })

  it('pastes lang and lang-2 into a graph that has lang as lang-2 and lang-3, connected, replacing nothing', () => {
    // Fails without: the copies being added to the ids taken as the pasting goes.
    const clip = clipping([node('lang'), node('lang-2')], [edge('lang', 'out', 'lang-2')], {})
    const target: Graph = { nodes: [node('lang', { config: { model: 'mine' } })], edges: [] }
    const pasted = pastedInto(target, clip)

    expect(pasted.pairs).toEqual([['lang', 'lang-2'], ['lang-2', 'lang-3']])
    expect(pasted.edges).toEqual([edge('lang-2', 'out', 'lang-3')])
    expect(target.nodes).toEqual([node('lang', { config: { model: 'mine' } })])
  })

  it('brings the connections among the pasted and no other', () => {
    // Fails without: the edges of the clip handed to copiesOf() in pastedInto().
    const clip = clipping([node('a'), node('b')], [edge('a', 'out', 'b'), edge('b', 'out', 'b')], {})
    const pasted = pastedInto({ nodes: [node('a'), node('b'), node('c')], edges: [edge('c', 'out', 'a')] }, clip)

    expect(pasted.edges).toEqual([edge('a-2', 'out', 'b-2'), edge('b-2', 'out', 'b-2')])
  })

  it('says which pasted node still reads a copied id the paste renamed', () => {
    // Fails without: the stale list in pastedInto().
    const clip = clipping([node('lang'), node('other_language', { reads: ['nodes.lang.text', 'input.text', 'nodes.lang.text'] })], [], {})
    const pasted = pastedInto({ nodes: [node('lang')], edges: [] }, clip)

    expect(pasted.pairs).toEqual([['lang', 'lang-2'], ['other_language', 'other_language']])
    expect(pasted.stale).toEqual([{ node: 'other_language', reads: 'lang', now: 'lang-2' }])
  })

  it('says nothing is stale when the id kept, and when what is read was not copied', () => {
    // Fails without: the `renamed` test (the pair's two ids differing) of the stale list.
    const clip = clipping([node('lang'), node('other_language', { reads: ['nodes.lang.text', 'nodes.outside.text'] })], [], {})

    expect(pastedInto({ nodes: [], edges: [] }, clip).stale).toEqual([])
    expect(pastedInto({ nodes: [node('other_language'), node('x')], edges: [] }, clip).stale).toEqual([])
  })

  it('counts a node that reads its own copied id, once for each id it reads', () => {
    // Fails without: the own id being among those a node's reads are tested against.
    const clip = clipping([node('a', { reads: ['nodes.a.text'] }), node('b', { reads: ['nodes.a.x', 'nodes.b.y', 'nodes.a.z'] })], [], {})
    const pasted = pastedInto({ nodes: [node('a'), node('b')], edges: [] }, clip)

    expect(pasted.stale).toEqual([
      { node: 'a-2', reads: 'a', now: 'a-2' },
      { node: 'b-2', reads: 'a', now: 'a-2' },
      { node: 'b-2', reads: 'b', now: 'b-2' },
    ])
  })

  it('leaves a trigger out with its connections, and re-bases the places to the nodes that are pasted', () => {
    // Fails without: the re-basing over the pasted nodes alone, not the whole clip.
    const clip = clipping(
      [node('start', { trigger: true }), node('check'), node('decide')],
      [edge('start', 'out', 'check'), edge('check', 'out', 'decide')],
      { start: { x: 0, y: 0 }, check: { x: 300, y: 100 }, decide: { x: 700, y: 40 } },
    )
    const pasted = pastedInto({ nodes: [], edges: [] }, clip)

    expect(pasted.triggers).toEqual(['start'])
    expect(pasted.nodes.map((one) => one.id)).toEqual(['check', 'decide'])
    expect(pasted.edges).toEqual([edge('check', 'out', 'decide')])
    expect(pasted.places).toEqual({ check: { x: 0, y: 60 }, decide: { x: 400, y: 0 } })
  })

  it('gives no nodes for a clip of a trigger alone', () => {
    // Fails without: the empty case of the box and the places in pastedInto().
    const clip = clipping([node('start', { trigger: true })], [], {})

    expect(pastedInto({ nodes: [], edges: [] }, clip)).toEqual({ nodes: [], edges: [], pairs: [], triggers: ['start'], stale: [], places: {}, size: { width: 0, height: 0 } })
  })

  it('keys the places by the id the node has here', () => {
    // Fails without: the places keyed by the new id, not the id as copied.
    const clip = clipping([node('a'), node('b')], [], { a: { x: 10, y: 10 }, b: { x: 110, y: 10 } })
    const pasted = pastedInto({ nodes: [node('a')], edges: [] }, clip)

    expect(pasted.places).toEqual({ 'a-2': { x: 0, y: 0 }, b: { x: 100, y: 0 } })
  })

  it('measures the box of two cards side by side by cardSize', () => {
    // Fails without: the box taken over the cards' right and bottom edges in pastedInto().
    const tall = node('tall', { ports: ['a', 'b', 'c'] })
    const flat = node('flat')
    const clip = clipping([flat, tall], [], { flat: { x: 0, y: 0 }, tall: { x: 300, y: 0 } })
    const pasted = pastedInto({ nodes: [], edges: [] }, clip)

    expect(pasted.size).toEqual({ width: 300 + CARD_WIDTH, height: Math.max(cardSize(flat).height, cardSize(tall).height) })
    expect(cardSize(tall).height).toBeGreaterThan(cardSize(flat).height)
  })

  it('pastes a node named __proto__, with the place of an own key and nothing polluted', () => {
    // Fails without: Object.fromEntries for the places; an assignment on a plain object sets the prototype.
    const json = '{"plexus":"nodes","v":1,"source":{"flow":{"slug":"s","name":"n"},"version":{"id":1,"number":1}},"nodes":[{"id":"__proto__","type":"agent","known":true,"trigger":false,"calls_model":true,"ports":["out"],"config":{"__proto__":{"polluted":true}},"at":{"x":5,"y":5}},{"id":"b","type":"agent","known":true,"trigger":false,"calls_model":true,"ports":["out"],"reads":["nodes.__proto__.x"],"config":{},"at":{"x":105,"y":5}}],"edges":[{"from":"__proto__","port":"out","to":"b"}]}'
    const clip = clipFrom(JSON.parse(json))!
    const pasted = pastedInto({ nodes: [node('__proto__')], edges: [] }, clip)

    expect(pasted.pairs).toEqual([['__proto__', '__proto__-2'], ['b', 'b']])
    expect(Object.keys(pasted.places)).toEqual(['__proto__-2', 'b'])
    expect(pasted.stale).toEqual([{ node: 'b', reads: '__proto__', now: '__proto__-2' }])
    expect(pasted.edges).toEqual([edge('__proto__-2', 'out', 'b')])
    expect(({} as Record<string, unknown>).polluted).toBeUndefined()

    const lone = pastedInto({ nodes: [], edges: [] }, clip)

    expect(Object.hasOwn(lone.places, '__proto__')).toBe(true)
    expect(lone.places['__proto__']).toEqual({ x: 0, y: 0 })
  })

  it('gives nodes without the place of the clip, and settings that are not the clip own', () => {
    // Fails without: the drop of `at` and the copy of the config through copiesOf().
    const clip = clipping([node('a')], [], { a: { x: 1, y: 1 } })
    const pasted = pastedInto({ nodes: [], edges: [] }, clip)

    expect('at' in pasted.nodes[0]!).toBe(false)
    expect(pasted.nodes[0]!.config).toEqual(clip.nodes[0]!.config)
    expect(pasted.nodes[0]!.config).not.toBe(clip.nodes[0]!.config)
  })
})
