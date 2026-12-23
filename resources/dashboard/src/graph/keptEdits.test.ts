import { effectScope, shallowRef } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { clone } from '../plain'
import { useCanvasEdits } from './canvasEdits'
import type { Graph } from './edit'
import { keptOf, resumed, type KeptVersion } from './keptEdits'
import { portedNode } from './testing'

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
