import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Given, GraphNode, PieceState } from '../../types'
import ValueChoice from './ValueChoice.vue'

const SORT: Given[] = [
  { path: 'text', type: 'string' },
  { path: 'structured', type: 'group' },
  { path: 'structured.count', type: 'integer' },
]

const node = (id: string, type: string, more: Partial<GraphNode> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: ['out'], config: {}, ...more })

/** A chat trigger, the agent `sort`, then the condition `route` whose "When" is drawn. */
const graph = (states: Record<string, PieceState> = {}): Graph => ({
  nodes: [node('start', 'trigger.chat', { trigger: true }), node('sort', 'agent', { gives: SORT }), node('route', 'condition', { gives: [], states })],
  edges: [
    { from: 'start', port: 'out', to: 'sort' },
    { from: 'sort', port: 'out', to: 'route' },
  ],
})

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(path: string, states: Record<string, PieceState> = {}): Promise<{ root: HTMLElement; sent: string[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const sent: string[] = []
  app = createApp({
    render: () => [
      h('span', { id: 'when-label' }, 'When'),
      h(ValueChoice, { id: 'when', path, graph: graph(states), node: 'route', describedBy: '', onUpdate: (chosen: string) => sent.push(chosen) }),
    ],
  })
  app.mount(root)
  await nextTick()

  return { root, sent }
}

const choice = (root: HTMLElement): HTMLButtonElement => root.querySelector<HTMLButtonElement>('button#when')!

describe('ValueChoice', () => {
  // Fails without: the choice saying "Choose a value" where it holds no path.
  it('says Choose a value while it holds none', async () => {
    const { root } = await drawn('')

    expect(choice(root).textContent?.trim()).toBe('Choose a value')
    expect(root.querySelector('.cm-piece')).toBeNull()
  })

  // Fails without: a held path drawn as a piece in its state, with its type in words.
  it('shows the piece it holds with its type in words', async () => {
    const { root } = await drawn('nodes.sort.structured.count')

    expect(root.querySelector('.cm-piece')!.textContent).toContain('sort › structured › count')
    expect(choice(root).textContent).toContain('Whole number')

    const { root: gone } = await (async () => {
      app?.unmount()
      document.body.innerHTML = ''

      return drawn('nodes.sort.zzz', { 'nodes.sort.zzz': 'gone' })
    })()
    expect(gone.querySelector('.cm-piece')!.className).toContain('cm-piece-gone')
  })

  // Fails without: the type kept in the choice's name and not drawn beside the piece.
  it('names the type of the piece it holds without drawing it', async () => {
    const { root } = await drawn('nodes.sort.structured.count')
    const type = [...root.querySelectorAll(`#when-shown span`)].find((one) => one.textContent === 'Whole number')!

    expect(type.className).toContain('sr-only')
  })

  // Fails without: the piece's own ×, beside the choice and not in it, sending an empty path and giving the focus back.
  it('takes the piece out by its ×, and gives the focus to the choice', async () => {
    const { root, sent } = await drawn('nodes.sort.structured.count')
    const remove = root.querySelector<HTMLButtonElement>('button[aria-label="Remove sort › structured › count"]')!

    expect(choice(root).contains(remove)).toBe(false)
    remove.click()
    await nextTick()

    expect(sent).toEqual([''])
    expect(document.activeElement).toBe(choice(root))
  })

  // Fails without: pressing the choice opening the list, and a row chosen sent as its bare path.
  it('opens the list, and a row chosen is sent as its bare path', async () => {
    const { root, sent } = await drawn('')

    choice(root).click()
    await nextTick()

    expect(choice(root).getAttribute('aria-expanded')).toBe('true')
    const row = [...root.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes('structured › count'))!
    row.click()
    await nextTick()

    expect(sent).toEqual(['nodes.sort.structured.count'])
    expect(root.querySelector('[role="dialog"]')).toBeNull()
    expect(document.activeElement).toBe(choice(root))
  })

  // Fails without: the line under the choice where not every run passes the node its piece reads.
  it('says where the node it reads may not have run', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const branched: Graph = {
      nodes: [node('start', 'trigger.chat', { trigger: true }), node('check', 'condition', { gives: [], ports: ['yes', 'else'] }), node('sort', 'agent', { gives: SORT }), node('route', 'condition', { gives: [] })],
      edges: [
        { from: 'start', port: 'out', to: 'check' },
        { from: 'check', port: 'yes', to: 'sort' },
        { from: 'check', port: 'else', to: 'route' },
        { from: 'sort', port: 'out', to: 'route' },
      ],
    }
    app = createApp({ render: () => h(ValueChoice, { id: 'when', path: 'nodes.sort.text', graph: branched, node: 'route', describedBy: '' }) })
    app.mount(root)
    await nextTick()

    expect(root.textContent).toContain('Not every run passes sort before this node; where it has not run, this is empty.')
    expect(choice(root).getAttribute('aria-describedby')).toBe('when-said when-note')
  })

  // Fails without: the button named by its label and what it shows, so its visible words are in its name, and the piece described.
  it('is named by its label and what it shows, and describes the piece', async () => {
    const { root } = await drawn('nodes.sort.text', { 'nodes.sort.text': 'gone' })

    expect(choice(root).getAttribute('aria-labelledby')).toBe('when-label when-shown')
    expect(root.querySelector('#when-shown')!.textContent!.replace(/\s+/g, ' ').trim()).toBe('sort › text Text')
    expect(root.querySelector('#when-shown [aria-hidden]')).toBeNull()
    expect(root.querySelector(`#${choice(root).getAttribute('aria-describedby')}`)!.textContent).toBe('sort › text, a value of the run, gone')
  })

  // Fails without: a refused choice said by its description alone, since a button takes no aria-invalid.
  it('says a refusal by its description, with no aria-invalid on the button', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({
      render: () => [
        h('span', { id: 'when-label' }, 'When'),
        h('p', { id: 'gone' }, 'When reads sorted › text, and the graph has no node sorted'),
        h(ValueChoice, { id: 'when', path: 'nodes.sorted.text', graph: graph(), node: 'route', describedBy: 'gone', refused: true }),
      ],
    })
    app.mount(root)
    await nextTick()

    expect(choice(root).hasAttribute('aria-invalid')).toBe(false)
    expect(choice(root).getAttribute('aria-describedby')!.split(' ')).toContain('gone')
  })
})
