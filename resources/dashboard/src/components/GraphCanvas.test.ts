import { Position, useVueFlow } from '@vue-flow/core'
import { describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'
import { leadsAlready } from '../graph/connectTarget'
import { edgeKey } from '../graph/shape'
import { STARTED_GAP } from '../graph/started'
import type { GraphEdge, GraphNode } from '../types'
import GraphCanvas from './GraphCanvas.vue'

/** Every list of cards Vue Flow was handed, in the order it was handed them, and the id of each drawing's store. */
const handed = vi.hoisted(() => [] as unknown[])
const flowIds = vi.hoisted(() => [] as string[])
/** The listeners each drawing hands Vue Flow, so that a test can emit what Vue Flow emits. */
const listeners = vi.hoisted(() => [] as Record<string, unknown>[])
/** Set by a test that looks at what the drawing puts in its nodes. */
const slotted = vi.hoisted(() => ({ on: false }))

// Vue Flow stands in as a component that keeps the `nodes` it is handed and draws nothing; the rest of the library is its own.
vi.mock('@vue-flow/core', async (original) => {
  const real = await original<typeof import('@vue-flow/core')>()
  const { defineComponent, h } = await import('vue')

  return {
    ...real,
    // A real handle needs the node Vue Flow would draw round it.
    Handle: defineComponent({ name: 'Handle', setup: () => () => null }),
    VueFlow: defineComponent({
      name: 'VueFlow',
      props: { id: { type: String, default: '' }, nodes: { type: Array, default: () => [] } },
      setup(props, { attrs, slots }) {
        flowIds.push(props.id)
        listeners.push(attrs)

        return () => {
          handed.push(props.nodes)

          const nodes = slotted.on ? (props.nodes as { id: string; type: string }[]) : []

          return h('div', nodes.map((node) => h('div', { 'data-id': node.id }, slots[`node-${node.type}`]?.({ id: node.id }))))
        }
      },
    }),
  }
})

// The judge of whether a port already leads to a card is its own, counted.
vi.mock('../graph/connectTarget', async (original) => {
  const real = await original<typeof import('../graph/connectTarget')>()

  return { ...real, leadsAlready: vi.fn(real.leadsAlready) }
})

function node(id: string): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: false, ports: ['out'], config: {} }
}

/** jsdom has no ResizeObserver, which Vue Flow asks for. */
function stubResizeObserver(): void {
  globalThis.ResizeObserver ??= class {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
  }
}

describe('GraphCanvas', () => {
  // Fails without: the triangle of the prop `failed` above a map's node, the line of a loop under one, each with its room in the fitted view.
  it('draws the triangle above a failed step and what a run says of each', async () => {
    stubResizeObserver()
    slotted.on = true
    const root = document.createElement('div')
    const graph = { nodes: [node('a'), node('b')], edges: [] }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 } }
    const app = createApp({
      render: () =>
        h(GraphCanvas, { graph, positions, mode: 'map', movable: false, connectable: false, chosen: [], lit: null, openKey: null, visits: new Map<string, number | string>([['a', 'item 7 of 12'], ['b', 3]]), failed: new Set(['b']) }),
    })

    app.mount(root)
    await nextTick()
    slotted.on = false
    const of = (id: string) => root.querySelector(`[data-id="${id}"]`)!
    const drawn = handed.at(-1) as { type: string; position: { x: number; y: number } }[]

    expect(of('a').querySelector('svg')).toBeNull()
    expect(of('b').querySelector('svg.stroke-fail-ink')).not.toBeNull()
    expect(of('a').textContent).toContain('item 7 of 12')
    expect(of('b').textContent).toContain('3×')
    expect(drawn.filter((it) => it.type === 'room').map((room) => room.position.y < Math.min(...drawn.filter((it) => it.type !== 'room').map((card) => card.position.y))).sort()).toEqual([false, true])
    app.unmount()
  })

  // Fails without: the pale accent on the dots and connections of the route before a going on.
  it('draws the route before a going on paler', async () => {
    stubResizeObserver()
    slotted.on = true
    const root = document.createElement('div')
    const edges = [{ from: 'a', port: 'out', to: 'b' }, { from: 'b', port: 'out', to: 'c' }]
    const graph = { nodes: [node('a'), node('b'), node('c')], edges }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 }, c: { x: 640, y: 0 } }
    const lit = { nodes: new Set(['a', 'b', 'c']), edges: new Set(edges.map((edge) => edgeKey(edge))) }
    const app = createApp({
      render: () => h(GraphCanvas, { graph, positions, mode: 'map', movable: false, connectable: false, chosen: [], lit, earlier: new Set(['a']), openKey: null }),
    })

    app.mount(root)
    await nextTick()
    slotted.on = false
    const dot = (id: string) => root.querySelector(`[data-id="${id}"] > div`)!.className

    expect([dot('a').includes('border-accent-pale'), dot('b').includes('border-accent-pale'), dot('b').includes('border-accent ')]).toEqual([true, false, true])
    expect((listeners.at(-1) as { edges: { class: string }[] }).edges.map((edge) => edge.class)).toEqual(['is-lit is-earlier', 'is-lit'])
      app.unmount()
    })

  // Fails without: the marks of a run on the editor's drawing: a card given its mark, and the connection into the step at work flowing.
  it('marks the cards of the canvas and lets the connection into the step at work flow', async () => {
    stubResizeObserver()
    slotted.on = true
    const root = document.createElement('div')
    const edges = [{ from: 'a', port: 'out', to: 'b' }]
    const graph = { nodes: [node('a'), node('b')], edges }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 } }
    const lit = { nodes: new Set(['a', 'b']), edges: new Set(edges.map((edge) => edgeKey(edge))) }
    const app = createApp({
      render: () =>
        h(GraphCanvas, { graph, positions, mode: 'canvas', movable: false, connectable: false, chosen: [], lit, running: { node: 'b', words: 'running 4 s' }, flowing: edgeKey(edges[0]!), openKey: null }),
    })

    app.mount(root)
    await nextTick()
    slotted.on = false

    expect(root.querySelector('[data-id="b"]')!.textContent).toContain('running 4 s')
    expect(root.querySelector('[data-id="a"] > div')!.getAttribute('style')).toContain('var(--color-accent)')
    expect((listeners.at(-1) as { edges: { class: string }[] }).edges.map((edge) => edge.class)).toEqual(['is-lit is-flowing'])
    app.unmount()
  })

  // Fails without: the drawing reading places through shown() in both its modes.
  it.each(['canvas', 'map'] as const)('draws a card that would stand on another moved down, as a %s', async (mode) => {
    stubResizeObserver()
    const tall = { ...node('publish'), type: 'approval', config: { question: 'Publish this?' }, ports: ['approved', 'rejected', 'expired'] }
    const low = { ...node('notify'), type: 'tool', config: { tool: 'send_message' } }
    const app = createApp({
      render: () => h(GraphCanvas, { graph: { nodes: [tall, low], edges: [] }, positions: { publish: { x: 0, y: 0 }, notify: { x: 0, y: 120 } }, mode, movable: false, connectable: false, chosen: [], lit: null, openKey: null }),
    })

    app.mount(document.createElement('div'))
    await nextTick()
    const y = (id: string) => (handed.at(-1) as { id: string; position: { y: number } }[]).find((one) => one.id === id)!.position.y

    expect(y('notify') - y('publish')).toBe(mode === 'canvas' ? 208 : 208 + (104 - 56) / 2 - (176 - 56) / 2)
    app.unmount()
  })

  // Fails without: the line under a loop's card counted among what a connection back goes under.
  it('leads a connection back under the line of its loop', async () => {
    stubResizeObserver()
    const edges = [{ from: 'b', port: 'out', to: 'a' }]
    const graph = { nodes: [node('a'), node('b')], edges }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 } }
    const lowest = async (said: number | string): Promise<number> => {
      const app = createApp({
        render: () => h(GraphCanvas, { graph, positions, mode: 'map', movable: false, connectable: false, chosen: [], lit: null, openKey: null, visits: new Map([['a', said]]) }),
      })

      app.mount(document.createElement('div'))
      await nextTick()
      app.unmount()

      return Math.max(...(handed.at(-1) as { position: { y: number } }[]).map(({ position }) => position.y))
    }

    expect((await lowest('12 of 12')) - (await lowest(12))).toBe(27)
  })

  // Fails without: what hangs under the cards reckoned from strings and a boolean; each read of a run would draw the map again.
  it('hands Vue Flow the same list of nodes when only the words of a run change', async () => {
    stubResizeObserver()
    const state = reactive({ at: 7 })
    const graph = { nodes: [node('a'), node('b')], edges: [{ from: 'b', port: 'out', to: 'a' }] }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 } }
    const app = createApp({
      render: () => h(GraphCanvas, { graph, positions, mode: 'map', movable: false, connectable: false, chosen: [], lit: null, openKey: null, visits: new Map([['a', `item ${state.at} of 12`]]), running: { node: 'b', words: `running ${state.at} s` } }),
    })

    app.mount(document.createElement('div'))
    await nextTick()
    const first = handed.at(-1)

    state.at = 8
    await nextTick()

    expect(handed.at(-1)).toBe(first)
    app.unmount()
  })

  it('hands Vue Flow the same list of cards when only the choice changes', async () => {
    // Fails without: the untracked read of the choice, `toRaw(chosenNow)`, where the cards are made in GraphCanvas.vue's
    // `cardNodes` (tried by hand with `chosenNow.has(node.id)`: a new list for each change, two hundred cards drawn again).
    stubResizeObserver()
    const state = reactive({ chosen: ['a'] as string[] })
    // The graph and the places are the same objects at each drawing of the page, as the page's own are between edits.
    const graph = { nodes: [node('a'), node('b'), node('c')], edges: [] }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 }, c: { x: 640, y: 0 } }
    const app = createApp({
      render: () => h(GraphCanvas, { graph, positions, mode: 'canvas', movable: true, connectable: false, chosen: state.chosen, lit: null, openKey: 1 }),
    })

    app.mount(document.createElement('div'))
    await nextTick()
    const first = handed.at(-1)

    expect(first).toHaveLength(3)

    state.chosen = ['a', 'b']
    await nextTick()
    state.chosen = ['c']
    await nextTick()

    expect(handed.at(-1)).toBe(first)
    app.unmount()
  })

  it('is not drawn again when the view is panned', async () => {
    // Fails without: the drag's threshold reckoned apart, `dragThreshold`, in GraphCanvas.vue (tried by hand with
    // `DRAG_SLOP / viewport.zoom` read in the template: the whole drawing is drawn again at each frame of a pan).
    stubResizeObserver()
    const graph = { nodes: [node('a'), node('b')], edges: [] }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 } }
    const chosen = ['a']
    let drawn = 0
    const app = createApp({
      render: () => h(GraphCanvas, { graph, positions, mode: 'canvas', movable: true, connectable: false, chosen, lit: null, openKey: 1 }),
    })

    // Counts each drawing of GraphCanvas again after its first.
    app.mixin({
      updated(this: { $options: { __name?: string } }) {
        if (this.$options.__name === 'GraphCanvas') {
          drawn++
        }
      },
    })
    app.mount(document.createElement('div'))
    await nextTick()
    const { viewport } = useVueFlow(flowIds.at(-1)!)
    const before = drawn

    viewport.value = { ...viewport.value, x: viewport.value.x + 40 }
    await nextTick()
    viewport.value = { ...viewport.value, y: viewport.value.y + 30 }
    await nextTick()

    expect(drawn).toBe(before)
    app.unmount()
  })

  /**
   * A mounted drawing of the cards `a` (its port `out`), `b` and `c`: what it emits of a port's drags and of a move, in
   * order (`said`), the listeners it hands Vue Flow, called by hand (at a release, `onConnect` before `onConnectEnd`),
   * and its listbox, where its keys are heard. `state` is read at each drawing.
   */
  function drawingOf(state: { connectable: boolean; graph?: { nodes: GraphNode[]; edges: GraphEdge[] } }, root = document.createElement('div'), edges: GraphEdge[] = []) {
    stubResizeObserver()
    const said: string[] = []
    const graph = { nodes: [node('a'), node('b'), node('c')], edges }
    const positions = { a: { x: 0, y: 0 }, b: { x: 320, y: 0 } }
    const app = createApp({
      render: () =>
        h(GraphCanvas, {
          graph: state.graph ?? graph,
          positions,
          mode: 'canvas',
          movable: true,
          connectable: state.connectable,
          chosen: [],
          lit: null,
          openKey: 1,
          onConnectStart: () => said.push('start'),
          onConnect: (from: string, port: string, to: string) => said.push(`connect ${from} ${port} ${to}`),
          onConnectNone: () => said.push('none'),
          onMoved: () => said.push('moved'),
        }),
    })

    app.mount(root)
    const flow = listeners.at(-1) as Record<'onConnectStart' | 'onConnect' | 'onConnectEnd', (...args: unknown[]) => void>
    const listbox = root.querySelector<HTMLElement>('[role="listbox"]')!

    return { said, flow, listbox, app }
  }

  /** Escape pressed on the drawing's listbox; whether its default was prevented. */
  function escape(listbox: HTMLElement): boolean {
    return !listbox.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
  }

  /** What the drawing emits of a port's drags, in order, Vue Flow's own emits driven by hand. */
  function dragsSaid(connectable: boolean): string[] {
    const { said, flow, app } = drawingOf({ connectable })

    // A port let go on a card that takes it.
    flow.onConnectStart({})
    flow.onConnect({ source: 'a', sourceHandle: 'p0', target: 'b', targetHandle: null })
    flow.onConnectEnd()
    // A port let go where nothing takes it, or a press let go in place.
    flow.onConnectStart({})
    flow.onConnectEnd()
    app.unmount()

    return said
  }

  it('says when a port\'s drag begins, and that it ended with nothing connected only after a drag that connected nothing', () => {
    // Fails without: `emit('connectNone')` in connectOver() of GraphCanvas.vue (tried by hand), or `emit('connectStart')`
    // in connectStarted() (reasoned: the same list would lack 'start').
    expect(dragsSaid(true)).toEqual(['start', 'connect a out b', 'start', 'none'])
  })

  it('emits nothing of a drag where no port can be connected', () => {
    // Fails without: `connecting` choosing `said` or `silent` in connectStarted() of GraphCanvas.vue (tried by hand, when it
    // was a flag of its own), or the `said` guard of connectOver() (reasoned: 'none' would be emitted).
    expect(dragsSaid(false)).toEqual([])
  })

  it('ends a port\'s drag on Escape, takes the key, and lets the release that follows connect nothing; the next drag connects', () => {
    // Fails without: the Escape of walk() in GraphCanvas.vue that ends a port's drag (watched failing before it was written:
    // the key is not taken), or the guard of connected() that lets only a drag in `said` connect, not one `stopped` (tried by
    // hand: the release connects a to b).
    const { said, flow, listbox, app } = drawingOf({ connectable: true })

    flow.onConnectStart({})
    expect(escape(listbox)).toBe(true)
    expect(said).toEqual(['start', 'none'])

    // The button let go later, over a card that takes the port: Vue Flow still emits both.
    flow.onConnect({ source: 'a', sourceHandle: 'p0', target: 'b', targetHandle: null })
    flow.onConnectEnd()
    expect(said).toEqual(['start', 'none'])

    flow.onConnectStart({})
    flow.onConnect({ source: 'a', sourceHandle: 'p0', target: 'b', targetHandle: null })
    flow.onConnectEnd()
    expect(said).toEqual(['start', 'none', 'start', 'connect a out b'])
    app.unmount()
  })

  it('says that a drag ended exactly when it said that the drag began, though the reader\'s role changed meanwhile', async () => {
    // Fails without: the drag's own `said` read in connectOver() of GraphCanvas.vue in place of `connecting` (watched failing
    // before it was written).
    const state = reactive({ connectable: true })
    const { said, flow, listbox, app } = drawingOf(state)

    // A drag begun where a port can be connected, ended where none can: by a release, and by Escape.
    flow.onConnectStart({})
    state.connectable = false
    await nextTick()
    flow.onConnectEnd()
    state.connectable = true
    await nextTick()
    flow.onConnectStart({})
    state.connectable = false
    await nextTick()
    escape(listbox)
    flow.onConnectEnd()
    expect(said).toEqual(['start', 'none', 'start', 'none'])

    // A drag begun where no port can be connected, ended where one can.
    flow.onConnectStart({})
    state.connectable = true
    await nextTick()
    flow.onConnectEnd()
    expect(said).toEqual(['start', 'none', 'start', 'none'])
    app.unmount()
  })

  it('keeps Vue Flow from panning the view after Escape has ended a drag, until the release that follows', async () => {
    // Fails without: `:auto-pan-on-connect="drag !== 'stopped'"` on VueFlow in GraphCanvas.vue (watched failing before it was written:
    // Vue Flow pans on after Escape, until the button is let go).
    const { flow, listbox, app } = drawingOf({ connectable: true })
    const pans = (): unknown => (flow as unknown as Record<string, unknown>)['auto-pan-on-connect']

    await nextTick()
    expect(pans()).toBe(true)
    flow.onConnectStart({})
    await nextTick()
    expect(pans()).toBe(true)
    escape(listbox)
    await nextTick()
    expect(pans()).toBe(false)
    flow.onConnectEnd()
    await nextTick()
    expect(pans()).toBe(true)
    app.unmount()
  })

  it('says that a drag ended with nothing connected when the drawing goes while a port is dragged', () => {
    // Fails without: the onBeforeUnmount() that ends a drag under way in GraphCanvas.vue (watched failing before it was
    // written: the status line keeps the hint).
    const { said, flow, app } = drawingOf({ connectable: true })

    flow.onConnectStart({})
    app.unmount()
    expect(said).toEqual(['start', 'none'])
  })

  it('shows nothing at the pointer, and refuses no card, once a port can no longer be connected during its drag', async () => {
    // Fails without: the `!connecting.value` of `pointed` in GraphCanvas.vue (tried by hand: the note of the port's own
    // card stays).
    const state = reactive({ connectable: true })
    const root = document.createElement('div')
    const { flow, app } = drawingOf(state, root)
    const store = useVueFlow(flowIds.at(-1)!)
    const shown = () => ({ note: root.querySelector('.plexus-connect-note') !== null, refusing: root.querySelector('.plexus-graph.is-refusing') !== null })

    store.setNodes([
      { id: 'a', position: { x: 0, y: 0 } },
      { id: 'b', position: { x: 320, y: 0 } },
    ])
    // `a`'s port held where Vue Flow finds `a`'s own handle within reach: the port's own card.
    flow.onConnectStart({})
    store.startConnection({ nodeId: 'a', id: 'p0', type: 'source', position: Position.Right, x: 0, y: 0 }, { x: 0, y: 0 })
    store.updateConnection({ x: 10, y: 10 }, { nodeId: 'a', id: null, type: 'target', position: Position.Left, x: 0, y: 0 }, 'valid')
    await nextTick()
    expect(shown()).toEqual({ note: true, refusing: true })

    state.connectable = false
    await nextTick()
    expect(shown()).toEqual({ note: false, refusing: false })
    app.unmount()
  })

  /**
   * The words at the line's end while `a`'s port is held where Vue Flow finds `b`'s own handle, with the connections
   * given.
   */
  async function wordsOver(edges: GraphEdge[]): Promise<string | null> {
    const root = document.createElement('div')
    const { flow, app } = drawingOf({ connectable: true }, root, edges)
    const store = useVueFlow(flowIds.at(-1)!)

    store.setNodes([
      { id: 'a', position: { x: 0, y: 0 } },
      { id: 'b', position: { x: 320, y: 0 } },
      { id: 'c', position: { x: 640, y: 0 } },
    ])
    flow.onConnectStart({})
    store.startConnection({ nodeId: 'a', id: 'p0', type: 'source', position: Position.Right, x: 0, y: 0 }, { x: 0, y: 0 })
    store.updateConnection({ x: 330, y: 10 }, { nodeId: 'b', id: null, type: 'target', position: Position.Left, x: 320, y: 0 }, 'valid')
    await nextTick()
    const words = root.querySelector('.plexus-connect-words')?.textContent ?? null

    app.unmount()

    return words
  }

  it('says over the card a port already leads to that it leads there, judged as the connect command judges it', async () => {
    // Fails without: `leadsAlready()` given to ConnectNote as `already` by `pointed` in GraphCanvas.vue (watched failing
    // before it was written: "Connect out to b"; tried by hand without `:already` on ConnectNote).
    expect(await wordsOver([{ from: 'a', port: 'out', to: 'b' }])).toBe('out already leads to b')
    // A port that leads elsewhere, or that leads there and elsewhere too, is connected there by letting go.
    expect(await wordsOver([{ from: 'a', port: 'out', to: 'c' }])).toBe('Connect out to b')
    expect(
      await wordsOver([
        { from: 'a', port: 'out', to: 'b' },
        { from: 'a', port: 'out', to: 'c' },
      ]),
    ).toBe('Connect out to b')
  })

  it('asks once whether the port already leads to the card while the pointer moves over that card', async () => {
    // Fails without: the computed `already` of its own, which reads the graph and the three ids alone, in GraphCanvas.vue
    // (watched failing before it was written: asked again when Vue Flow handed another object naming the same end handle,
    // and when the view panned; a move of the pointer's point alone, the end handle the same, never asked again).
    const root = document.createElement('div')
    const state = reactive<{ connectable: boolean; graph?: { nodes: GraphNode[]; edges: GraphEdge[] } }>({ connectable: true })
    const { flow, app } = drawingOf(state, root, [{ from: 'a', port: 'out', to: 'b' }])
    const store = useVueFlow(flowIds.at(-1)!)
    const words = () => root.querySelector('.plexus-connect-words')?.textContent ?? null
    const overB = () => ({ nodeId: 'b', id: null, type: 'target' as const, position: Position.Left, x: 320, y: 0 })

    store.setNodes([
      { id: 'a', position: { x: 0, y: 0 } },
      { id: 'b', position: { x: 320, y: 0 } },
      { id: 'c', position: { x: 640, y: 0 } },
    ])
    flow.onConnectStart({})
    store.startConnection({ nodeId: 'a', id: 'p0', type: 'source', position: Position.Right, x: 0, y: 0 }, { x: 0, y: 0 })
    const end = overB()
    store.updateConnection({ x: 330, y: 10 }, end, 'valid')
    await nextTick()
    expect(words()).toBe('out already leads to b')
    const before = vi.mocked(leadsAlready).mock.calls.length

    // The pointer's point moved, the end handle the same.
    store.updateConnection({ x: 340, y: 20 }, end, 'valid')
    await nextTick()
    expect(words()).toBe('out already leads to b')
    // Vue Flow's end handle another object naming the same handle, as each move of the pointer hands it.
    store.updateConnection({ x: 350, y: 30 }, overB(), 'valid')
    await nextTick()
    expect(words()).toBe('out already leads to b')
    // The view panned under the held port.
    store.viewport.value = { ...store.viewport.value, x: store.viewport.value.x + 40 }
    await nextTick()
    expect(words()).toBe('out already leads to b')

    expect(vi.mocked(leadsAlready).mock.calls.length).toBe(before)

    // A pin: the graph changed elsewhere while the port is still held over b, and the question is asked once more (it holds
    // by construction: `already` reads the graph).
    state.graph = {
      nodes: [node('a'), node('b'), node('c')],
      edges: [
        { from: 'a', port: 'out', to: 'b' },
        { from: 'b', port: 'out', to: 'c' },
      ],
    }
    await nextTick()
    expect(words()).toBe('out already leads to b')
    expect(vi.mocked(leadsAlready).mock.calls.length).toBe(before + 1)
    app.unmount()
  })

  it('marks the drawing while a port is held over its own card, and not over another card', async () => {
    // Fails without: `'is-over-own'` on the drawing's root in GraphCanvas.vue (watched failing before it was written). That
    // the line is then hidden is canvas-connect.spec.ts's.
    const root = document.createElement('div')
    const { flow, app } = drawingOf({ connectable: true }, root)
    const store = useVueFlow(flowIds.at(-1)!)
    const marked = () => root.querySelector('.plexus-graph.is-over-own') !== null

    store.setNodes([
      { id: 'a', position: { x: 0, y: 0 } },
      { id: 'b', position: { x: 320, y: 0 } },
      { id: 'c', position: { x: 640, y: 0 } },
    ])
    flow.onConnectStart({})
    store.startConnection({ nodeId: 'a', id: 'p0', type: 'source', position: Position.Right, x: 0, y: 0 }, { x: 0, y: 0 })
    store.updateConnection({ x: 10, y: 10 }, { nodeId: 'a', id: null, type: 'target', position: Position.Left, x: 0, y: 0 }, 'valid')
    await nextTick()
    expect(marked()).toBe(true)

    store.updateConnection({ x: 330, y: 10 }, { nodeId: 'b', id: null, type: 'target', position: Position.Left, x: 320, y: 0 }, 'valid')
    await nextTick()
    expect(marked()).toBe(false)

    flow.onConnectEnd()
    await nextTick()
    expect(marked()).toBe(false)
    app.unmount()
  })

  it('puts a card that a finger drags by another where the page has it, once that other has left the graph', async () => {
    // Fails without: the watch over `finger` in GraphCanvas.vue (watched failing before it was written: Vue Flow takes the
    // drag's listeners off with the card pressed, so nothing says the drag's end, and the other card is held for good).
    const state = reactive<{ connectable: boolean; graph?: { nodes: GraphNode[]; edges: GraphEdge[] } }>({ connectable: true })
    const { flow, app } = drawingOf(state)
    const { onNodeDragStart, onNodesChange } = flow as unknown as Record<'onNodeDragStart' | 'onNodesChange', (said: unknown) => void>
    const dragged = [
      { id: 'a', position: { x: 40, y: 90 } },
      { id: 'b', position: { x: 360, y: 90 } },
    ]

    onNodeDragStart({ node: dragged[1], nodes: dragged, event: { touches: [] } })
    onNodesChange(dragged.map((card) => ({ ...card, type: 'position', dragging: true })))
    state.graph = { nodes: [node('a'), node('c')], edges: [] }
    await nextTick()

    expect(handed.at(-1)).toContainEqual(expect.objectContaining({ id: 'a', position: { x: 0, y: 0 } }))
    app.unmount()
  })

  it('says a move at a drag\'s end while a card it carried is in the graph, and none once they have all left it', async () => {
    // Fails without: the `byId` guard of setDown() in GraphCanvas.vue (watched failing before it was written: the page is
    // told of a move of no card, and its line no longer says what took the card away).
    const state = reactive<{ connectable: boolean; graph?: { nodes: GraphNode[]; edges: GraphEdge[] } }>({ connectable: true })
    const { said, flow, app } = drawingOf(state)
    const { onNodesChange } = flow as unknown as Record<'onNodesChange', (changes: unknown) => void>
    const end = [{ id: 'b', type: 'position', dragging: false }]

    onNodesChange(end)
    expect(said).toEqual(['moved'])

    state.graph = { nodes: [node('a'), node('c')], edges: [] }
    await nextTick()
    onNodesChange(end)
    expect(said).toEqual(['moved'])
    app.unmount()
  })

  // Fails without: the places of every card as drawn said at a drop, a card shown pushed among them.
  it('says the places of the dragged cards alone', async () => {
    stubResizeObserver()
    const tall = { ...node('publish'), type: 'approval', config: { question: 'Publish this?' }, ports: ['approved', 'rejected', 'expired'] }
    const low = { ...node('notify'), type: 'tool', config: { tool: 'send_message' } }
    const said: unknown[] = []
    const app = createApp({
      render: () => h(GraphCanvas, { graph: { nodes: [tall, low], edges: [] }, positions: { publish: { x: 0, y: 0 }, notify: { x: 0, y: 120 } }, mode: 'canvas', movable: true, connectable: false, chosen: [], lit: null, openKey: 1, onMoved: (places: unknown) => said.push(places) }),
    })

    app.mount(document.createElement('div'))
    await nextTick()
    const store = useVueFlow(flowIds.at(-1)!)

    store.setNodes(handed.at(-1) as Parameters<typeof store.setNodes>[0] & object)
    store.getNodes.value.find((card) => card.id === 'publish')!.position = { x: 40, y: 8 }
    const { onNodesChange } = listeners.at(-1) as Record<'onNodesChange', (changes: unknown) => void>

    onNodesChange([{ id: 'publish', position: { x: 40, y: 8 }, type: 'position', dragging: true }])
    onNodesChange([{ id: 'publish', type: 'position', dragging: false }])

    expect(said).toEqual([{ publish: { x: 40, y: 8 } }])
    app.unmount()
  })

  it('ends a drag at the release of a still press made during it, and says its move', async () => {
    // Fails without: the end in dragStopped() of GraphCanvas.vue (watched failing before it was written: after a release the
    // page never heard, the press that sets the card down gives no change, so no move is said and the card is held for good).
    const state = reactive<{ connectable: boolean; graph?: { nodes: GraphNode[]; edges: GraphEdge[] } }>({ connectable: true })
    const { said, flow, app } = drawingOf(state)
    const { onNodeDragStop, onNodesChange } = flow as unknown as Record<'onNodeDragStop' | 'onNodesChange', (said: unknown) => void>

    onNodesChange([{ id: 'b', position: { x: 360, y: 90 }, type: 'position', dragging: true }])
    onNodeDragStop({})
    await nextTick()

    expect(said).toEqual(['moved'])
    expect(handed.at(-1)).toContainEqual(expect.objectContaining({ id: 'b', position: { x: 320, y: 0 } }))

    // An ordinary drag, whose end the changes tell first, says one move.
    onNodesChange([{ id: 'b', position: { x: 360, y: 90 }, type: 'position', dragging: true }])
    onNodesChange([{ id: 'b', type: 'position', dragging: false }])
    onNodeDragStop({})
    expect(said).toEqual(['moved', 'moved'])
    app.unmount()
  })

  it('leaves Escape alone with no drag under way', () => {
    // Fails without: the `dragging` guard of the Escape in walk() of GraphCanvas.vue (tried by hand: the key is taken).
    const { said, listbox, flow, app } = drawingOf({ connectable: true })

    expect(escape(listbox)).toBe(false)
    flow.onConnectStart({})
    flow.onConnectEnd()
    expect(escape(listbox)).toBe(false)
    expect(said).toEqual(['start', 'none'])
    app.unmount()
  })
})

describe('GraphCanvas: what it hands on', () => {
  async function drawnWith(props: Record<string, unknown>): Promise<HTMLElement> {
    stubResizeObserver()
    slotted.on = true
    const root = document.createElement('div')
    const app = createApp({ render: () => h(GraphCanvas, { mode: 'canvas', movable: false, connectable: false, chosen: [], lit: null, openKey: null, ...props } as never) })

    app.mount(root)
    await nextTick()
    slotted.on = false

    return root
  }

  // Fails without: the registry handed on to the cards, for a line that needs what holds when a setting is left empty.
  it('gives each card the registry', async () => {
    const waiting = { ...node('a'), type: 'approval', config: { question: 'Publish?' } }
    const registry = { nodes: [{ type: 'approval', form: [{ key: 'limit', label: 'Limit', kind: 'text', when_empty: '3 days' }] }] }
    const root = await drawnWith({ graph: { nodes: [waiting], edges: [] }, positions: { a: { x: 0, y: 0 } }, registry })

    expect(root.querySelector('[data-id="a"]')!.textContent).toContain('Waits up to 3 days for an answer')
  })

  // Fails without: the line beside a trigger placed by where the cards are shown.
  it("puts the line beside a trigger by the card's shown place", async () => {
    const graph = { nodes: [node('a'), node('start')], edges: [] }
    const started = new Map([['start', { strong: 'Daily', code: null, rest: '', notes: [] }]])
    await drawnWith({ graph, positions: { a: { x: 0, y: 0 }, start: { x: 0, y: 100 } }, started })
    const line = (handed.at(-1) as { id: string; position: { x: number; y: number } }[]).find((it) => it.id === 'started:start')!

    // The card is shown 32 px under the 128 px of the one above, at 160, and its line under it.
    expect(line.position).toEqual({ x: 0, y: 160 + 128 + STARTED_GAP })
  })

  // Fails without: a dot that a run waits at drawn in the colour of a wait.
  it('draws the dot a run waits at in the colour of a wait', async () => {
    const root = await drawnWith({ graph: { nodes: [node('a'), node('b')], edges: [] }, positions: {}, mode: 'map', running: { node: 'a', words: 'waiting', waiting: true } })
    const dot = (id: string) => root.querySelector(`[data-id="${id}"] > div`)!.className

    expect([dot('a').includes('border-warn-ink'), dot('b').includes('border-warn-ink')]).toEqual([true, false])
  })
})
