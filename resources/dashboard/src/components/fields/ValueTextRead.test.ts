import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, type App } from 'vue'
import type { GraphNode } from '../../types'
import ValueTextRead from './ValueTextRead.vue'

const draft: GraphNode = { id: 'draft', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: {}, states: { 'nodes.sorted.text': 'gone', 'input.order': 'unsaid' } }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

function drawn(text: string): HTMLElement {
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(ValueTextRead, { text, node: draft }) })
  app.mount(root)

  return root
}

describe('ValueTextRead', () => {
  // Fails without: the words and each placeholder drawn as a piece in its state, with nothing to press or to type in.
  it('draws the words and the pieces in their states, and nothing to press', () => {
    const root = drawn('Order {{ input.order }} from {{ nodes.sorted.text }}, {{ nodes.sort.text }}.')
    const pieces = [...root.querySelectorAll('.cm-piece')]

    expect(pieces.map((piece) => piece.firstElementChild!.textContent)).toEqual(['input › order', 'sorted › text', 'sort › text'])
    expect(pieces.map((piece) => piece.className)).toEqual(['cm-piece cm-piece-unsaid', 'cm-piece cm-piece-gone', 'cm-piece'])
    expect(root.textContent).toContain('sorted › text, a value of the run, gone')
    expect(root.textContent!.startsWith('Order ')).toBe(true)
    expect(root.querySelector('button, input, textarea, [contenteditable]')).toBeNull()
  })

  // Fails without: drawable(), which leaves a placeholder broken across lines as the words it is.
  it('leaves braces that are no placeholder, and one broken across lines, as words', () => {
    const root = drawn('{ "a": 1 } {{ not one }} {{\n input.text }}')

    expect(root.querySelector('.cm-piece')).toBeNull()
    expect(root.textContent).toBe('{ "a": 1 } {{ not one }} {{\n input.text }}')
  })
})
