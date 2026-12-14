import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, type App, type Component } from 'vue'
import { listenerOf } from '../listener/fixture'
import { canvasLine, type CanvasLine, WATCHING_WORDS } from '../trigger'
import type { FlowTrigger } from '../types'
import StartedLine from './StartedLine.vue'

const line = (over: Partial<CanvasLine> = {}): CanvasLine => ({
  strong: 'orders', code: null, rest: ': created, updated', notes: [WATCHING_WORDS], word: 'Watching only.', warn: true, said: ': created, updated.', ...over,
})

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
})

function drawn(props: { line: CanvasLine; inDrawing?: boolean }): HTMLElement {
  const root = document.createElement('div')
  app = createApp({ render: () => h(StartedLine, { to: '/flows/order-follow-up', ...props }) })
  app.component('RouterLink', { render() { return h('a', this.$slots.default?.()) } } as Component)
  app.mount(root)

  return root
}

describe('StartedLine', () => {
  it('says what the line gives after the leading words in the panel, and then its notes', () => {
    // Fails without: `said` in the panel's and the list's sentences.
    const panel = drawn({ line: line() })

    expect(panel.querySelector('p')!.textContent).toBe('orders: created, updated. Watching only: it starts nothing until it is turned on.')
  })

  // Fails without: the panel falling back to `rest` where a line has no `said`.
  it("says `rest` in the panel where the line gives no `said`, as a schedule's does", () => {
    const { said: _, ...schedule } = line({ strong: 'Every day', rest: ', UTC, on', notes: [] })

    expect(drawn({ line: schedule }).querySelector('p')!.textContent).toBe('Every day, UTC, on')
  })

  // Fails without: the drawing using `rest` and not `said`.
  it('says `rest` and the word in the drawing, never the sentences of the panel', () => {
    const box = drawn({ line: line({ rest: ': created, updated, on', said: ': created, updated. On.' }), inDrawing: true })

    expect(box.textContent).toContain('orders: created, updated, on')
    expect(box.textContent).not.toContain('created, updated. On.')
    expect(box.textContent).toContain('Watching only.')
    expect(box.textContent).not.toContain('it starts nothing until')
  })

  // Fails without: the watching sentence given among the notes; the word would be the one whose title is empty.
  it('holds the sentence of a trigger that watches in the title of its word', () => {
    const trigger: FlowTrigger = { kind: 'trigger.record', schedules: [], hooks: { address: null, off: null, tokens: [] }, asleep: [], queue: null, stamp: 'a', listener: listenerOf() }
    const box = drawn({ line: canvasLine(trigger, 'trigger.record', 4, { record: 'orders', on: ['created', 'updated'] })!, inDrawing: true })

    expect(box.querySelector('span')!.textContent).toBe('Watching only.')
    expect(box.querySelector('span')!.title).toBe(WATCHING_WORDS)
  })
})
