import { effectScope, shallowRef } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nodeForm } from '../components/testing'
import type { Unsent } from '../components/fields/unsent'
import { clone } from '../plain'
import { mountsApps, settle, type } from '../testing'
import type { Registry } from '../types'
import { useCanvasEdits } from './canvasEdits'
import type { Graph } from './edit'
import { keptOf, resumed, withTaken, type KeptVersion } from './keptEdits'
import { portedNode } from './testing'

const { mount } = mountsApps()

const stored = (): Graph => ({
  nodes: [
    { ...portedNode('start', 'start', ['out']), trigger: true },
    { ...portedNode('sort', 'route', ['yes', 'no']), reads: ['input.text'] },
    portedNode('reply', 'agent', ['out']),
    portedNode('decline', 'agent', ['out']),
  ],
  edges: [
    { from: 'start', port: 'out', to: 'sort' },
    { from: 'sort', port: 'yes', to: 'reply' },
    { from: 'sort', port: 'no', to: 'decline' },
  ],
})

const places = () => ({ start: { x: 0, y: 0 }, sort: { x: 300, y: 0 }, reply: { x: 600, y: 0 }, decline: { x: 600, y: 200 } })

const scopes: ReturnType<typeof effectScope>[] = []

afterEach(() => {
  scopes.splice(0).forEach((scope) => scope.stop())
})

function canvas(graph: Graph = stored()) {
  const scope = effectScope()
  const read = shallowRef<Graph | null>(graph)
  const layout = { save: vi.fn() }
  const edits = scope.run(() => useCanvasEdits({ stored: () => read.value, mayEdit: () => true, mayArrange: () => true, layout, mac: false, formOf: () => [] }))!

  scopes.push(scope)
  edits.arrive(places(), 'sort')

  return { edits, read, layout }
}

/** What the browser gives back of what was kept. */
const kept = (edits: ReturnType<typeof canvas>['edits'], note = '', unsent = new Map<string, string>()): KeptVersion => clone(keptOf(edits, note, unsent)!)

/** A renamed node with a condition and a case half made, an added one placed, and one taken out. */
function edited() {
  const page = canvas()

  page.edits.setConfig('sort', { conditions: [{ path: 'input.text', operator: '', value: null }], cases: [{ port: '', compare: 'equals', value: '' }] })
  page.edits.rename('sort', 'triage')
  page.edits.add('agent', { x: 40, y: 50 }, { model: 'm' })
  page.edits.remove(['decline'], [])

  return page
}

describe('keptOf', () => {
  // Fails without: a version only looked at gets a draft.
  it('is null with no edit and no text a box cannot send', () => {
    expect(keptOf(canvas().edits, 'a note', new Map())).toBeNull()
  })

  // Fails without: a text a box cannot send is lost where nothing else was changed.
  it('holds a text a box cannot send where the graph is not edited', () => {
    expect(kept(canvas().edits, '', new Map([['sort extra', '{"a":']])).unsent).toEqual([['sort extra', '{"a":']])
  })

  // Fails without: what the server says of a node is kept and shown later as if it still held, or places it stores are.
  it('holds what the person changed and nothing the server says', () => {
    const { graph, places: held, gone } = kept(edited().edits)

    expect(graph.nodes[0]).toEqual({ id: 'start', type: 'start', config: {} })
    expect(held).toEqual({ agent: { x: 40, y: 50 } })
    expect(gone).toEqual({ decline: { x: 600, y: 200 } })
  })
})

describe('withTaken', () => {
  // Fails without: the form holds a number by another key than the one "Continue" reads, and a number its box takes by now is not taken.
  it('takes the numbers typed in the boxes the form draws for the model, once those boxes take them', async () => {
    const form = [{ key: 'model', label: 'Model', kind: 'choice', options: 'models' }]
    const upTo = (max: number): Registry =>
      ({
        nodes: [{ type: 'agent', form }],
        models: ['m'],
        providers: [],
        model_details: [{ model: 'm', provider: null, temperature: max, by_sdk: false, off: false }],
        model_settings: [{ key: 'seed', label: 'Seed', kind: 'number', path: ['seed'], models: ['m'], max }],
      }) as unknown as Registry
    const node = { ...portedNode('reply', 'agent', ['out']), config: { model: 'm' } }
    const unsent: Unsent = new Map()
    const { root } = mount({ render: () => nodeForm(node, unsent, { form, registry: upTo(1) }) })
    await settle()
    const [temperature, seed] = root.querySelectorAll<HTMLInputElement>('input[type="number"]')
    await type(temperature!, '2')
    await type(seed!, '3')

    const left: KeptVersion = { graph: { nodes: [node], edges: [] }, origins: [], places: {}, gone: {}, note: '', unsent: [...unsent] }
    const taken = withTaken(left, upTo(5))

    expect(taken.graph.nodes[0]!.config).toEqual({ model: 'm', temperature: 2, options: { seed: 3 } })
    expect(taken.unsent).toEqual([])
  })
})

describe('resumed', () => {
  // Fails without: a half-made row, a rename, an added or a removed node comes back otherwise than it was left.
  it('gives the graph as it was left, over the stored graph of now', () => {
    const { edits } = edited()

    expect(JSON.stringify(resumed(kept(edits), stored()).graph)).toBe(JSON.stringify(edits.graph.value))
  })

  // Fails without: a node made from one the stored graph lacks is shown as an edit of it.
  it('takes a node whose origin the stored graph lacks for an added one', () => {
    const now = stored()
    const { graph, origins } = resumed(kept(edited().edits), { ...now, nodes: now.nodes.filter((node) => node.id !== 'sort') })

    expect(origins.get('triage')).toBeNull()
    expect(graph.nodes.find((node) => node.id === 'triage')?.ports).toEqual([])
  })
})

describe('resume', () => {
  // Fails without: a card moved since stands where it was, a kept one has no place, or a deleted one's place is forgotten.
  it('puts the edits back over a version just read, each card in its place, and asks no save', () => {
    const left = edited().edits
    const { edits, layout } = canvas()

    edits.arrive({ ...places(), sort: { x: 310, y: 10 } }, 'sort')
    edits.resume(kept(left))

    expect(edits.isEdited.value).toBe(true)
    expect(edits.positions.value).toEqual({ start: { x: 0, y: 0 }, triage: { x: 310, y: 10 }, reply: { x: 600, y: 0 }, agent: { x: 40, y: 50 } })
    expect(edits.gone.value).toEqual({ decline: { x: 600, y: 200 } })
    expect(edits.chosen.value).toEqual(['triage'])
    expect(layout.save).not.toHaveBeenCalled()
  })

  // Fails without: Undo goes behind the edits that were put back, or giving them up leaves something of them.
  it('is not undone, and gives the stored graph back when the edits are given up', () => {
    const left = edited().edits
    const { edits, read } = canvas()

    edits.resume(kept(left))
    expect(edits.canUndo.value).toBe(false)

    edits.discard()
    expect(edits.graph.value).toBe(read.value)
    expect(edits.positions.value).toEqual(places())
  })
})
