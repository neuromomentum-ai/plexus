import { describe, expect, it, onTestFinished, vi } from 'vitest'
import { createApp, h, nextTick, shallowRef } from 'vue'
import { BACK_GAP, backPath, type Box } from '../graph/back'
import BackEdge from './BackEdge.vue'

/** The line and the place of its name each time Vue Flow's own edge was drawn. */
const drawn = vi.hoisted(() => [] as { path: string; labelY: number }[])

// Vue Flow's edge stands in as a component that keeps the line it is handed and draws nothing; the rest of the
// library is its own.
vi.mock('@vue-flow/core', async (original) => {
  const real = await original<typeof import('@vue-flow/core')>()
  const { defineComponent, h } = await import('vue')

  return {
    ...real,
    BaseEdge: defineComponent({
      name: 'BaseEdge',
      props: { path: { type: String, default: '' }, labelY: { type: Number, default: 0 } },
      setup(props) {
        return () => {
          drawn.push({ path: props.path, labelY: props.labelY })

          return h('g')
        }
      },
    }),
  }
})

const box = (x: number, y = 0, width = 240, height = 56): Box => ({ x, y, width, height })

const edge = { id: 'e0', source: 'judge', target: 'agent', sourceX: 1040, sourceY: 28, targetX: 500, targetY: 28 }

function draw(boxes: Map<string, Box>, below: number, extra: Box[] = []): void {
  const data = { port: 'fail', map: false, lane: 0, gap: BACK_GAP, extra, below }
  const app = createApp({ render: () => h('svg', [h(BackEdge, { ...edge, data, boxes: () => boxes })]) })

  app.mount(document.createElement('div'))
  app.unmount()
}

describe('BackEdge', () => {
  it('runs back under a card in its way as the boxes it is handed have it, not at the height stored with it', () => {
    // Fails without: the ends and the others read from `props.boxes` in BackEdge.vue's `below` (tried with the old
    // `useVueFlow().getNodes`: this edge's store holds no nodes, so the line runs at the stored height, 999).
    drawn.length = 0
    const between = box(800, 10, 240, 120)
    const boxes = new Map([
      ['judge', box(800 + 300, 0)],
      ['agent', box(500, 0)],
      ['other', between],
    ])

    draw(boxes, 999)

    expect(drawn.at(-1)).toEqual({ path: backPath(1040, 28, 500, 28, 130 + BACK_GAP).path, labelY: 130 + BACK_GAP })
  })

  it('runs back at the height stored with it while one of its ends has no box', () => {
    // Fails without: the `props.data.below` answer when an end is missing in BackEdge.vue's `below` (tried by hand with
    // the ends' boxes taken as found: the line throws on the missing end and is not drawn).
    drawn.length = 0
    const boxes = new Map([
      ['judge', box(1100, 0)],
      ['other', box(800, 10, 240, 120)],
    ])

    draw(boxes, 999)

    expect(drawn.at(-1)).toEqual({ path: backPath(1040, 28, 500, 28, 999).path, labelY: 999 })
  })

  it('runs back under a box it is given in its way too, as the chip under the node at work', () => {
    // Fails without: `others.push(...props.data.extra)` in BackEdge.vue's `below` (tried by hand without it: the line
    // runs under the two cards alone, at 56 + the gap, through the chip).
    drawn.length = 0
    const boxes = new Map([
      ['judge', box(1100, 0)],
      ['agent', box(500, 0)],
    ])

    draw(boxes, 999, [box(800, 10, 240, 120)])

    expect(drawn.at(-1)).toEqual({ path: backPath(1040, 28, 500, 28, 130 + BACK_GAP).path, labelY: 130 + BACK_GAP })
  })

  it('is drawn again only when its height changes, and what hands it the boxes is not drawn again at all', async () => {
    // Fails without: the boxes read through the getter inside BackEdge.vue's `below`, `props.boxes()` (tried by hand
    // with the map handed as the prop's value, as GraphCanvas.vue's slot did: the parent, BackEdge and its line are
    // drawn again at each change of the boxes, the height the same or not).
    drawn.length = 0
    const judge = box(1100, 0)
    const agent = box(500, 0)
    const boxes = shallowRef(new Map([['judge', judge], ['agent', agent], ['far', box(3000, 0)]]))
    const data = { port: 'fail', map: false, lane: 0, gap: BACK_GAP, extra: [], below: 999 }
    const getter = () => boxes.value
    let parent = 0
    let own = 0
    const app = createApp({
      render: () => {
        parent += 1

        return h('svg', [h(BackEdge, { ...edge, data, boxes: getter, onVnodeUpdated: () => (own += 1) })])
      },
    })

    app.mount(document.createElement('div'))
    expect(drawn.at(-1)!.labelY).toBe(56 + BACK_GAP)

    // A card far off the line moves: the height stays.
    boxes.value = new Map([['judge', judge], ['agent', agent], ['far', box(3100, 40)]])
    await nextTick()

    expect([parent, own, drawn.length]).toEqual([1, 0, 1])

    // A card comes into the line's way: the height changes, and BackEdge alone is drawn again.
    boxes.value = new Map([['judge', judge], ['agent', agent], ['far', box(800, 10, 240, 120)]])
    await nextTick()

    expect([parent, own, drawn.length]).toEqual([1, 1, 2])
    expect(drawn.at(-1)!.labelY).toBe(130 + BACK_GAP)
    app.unmount()
  })

  // Fails without: the edge made anew once a font has loaded; Vue Flow measures a name when it is made, in the face of
  // that moment, and its box would stay too narrow or too wide for the name.
  it('is made anew once a web font has loaded, so that its name is measured in it, until it is gone', async () => {
    const fonts = new EventTarget()
    Object.defineProperty(document, 'fonts', { configurable: true, value: fonts })
    onTestFinished(() => void Reflect.deleteProperty(document, 'fonts'))
    const boxes = new Map([['judge', box(1100, 0)], ['agent', box(500, 0)]])
    const root = document.createElement('div')
    const data = { port: 'fail', map: false, lane: 0, gap: BACK_GAP, extra: [], below: 0 }
    const app = createApp({ render: () => h('svg', [h(BackEdge, { ...edge, data, boxes: () => boxes })]) })
    app.mount(root)
    const first = root.querySelector('g')

    await nextTick()
    expect(root.querySelector('g')).toBe(first)

    fonts.dispatchEvent(new Event('loadingdone'))
    await nextTick()
    expect(root.querySelectorAll('g')).toHaveLength(1)
    expect(root.querySelector('g')).not.toBe(first)

    const taken = vi.spyOn(fonts, 'removeEventListener')
    app.unmount()
    expect(taken).toHaveBeenCalledOnce()
  })
})
