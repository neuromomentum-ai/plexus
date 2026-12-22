import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import type { Graph } from '../graph/edit'
import type { Given, GraphNode } from '../types'
import AskedChoice from './AskedChoice.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const node = (id: string, type: string, gives: Given[] | undefined, trigger = false): GraphNode => ({ id, type, known: true, trigger, calls_model: false, ports: [], config: {}, ...(gives === undefined ? {} : { gives }) })

const graph: Graph = {
  nodes: [node('start', 'trigger.manual', [{ path: 'order', type: 'string' }], true), node('draft', 'agent', [{ path: 'text', type: 'string' }, { path: 'tags', type: 'string', list: true }])],
  edges: [{ from: 'start', port: 'out', to: 'draft' }],
}

async function drawn(value: string): Promise<{ root: HTMLElement; sent: string[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const sent: string[] = []

  app = createApp({ render: () => h('div', [h('span', { id: 'asked-label' }, 'What the flow asked, from'), h(AskedChoice, { id: 'asked', value, graph, onUpdate: (path: string) => sent.push(path) })]) })
  app.mount(root)
  await nextTick()

  return { root, sent }
}

const open = async (root: HTMLElement): Promise<void> => {
  root.querySelector<HTMLButtonElement>('button#asked')!.click()
  await nextTick()
}

describe('AskedChoice', () => {
  // Fails without: an empty value is shown as an empty box and not as the turn's text.
  it("says the turn's text where nothing is chosen", async () => {
    const { root } = await drawn('')

    expect(root.querySelector('button#asked')!.textContent).toContain("The turn's text")
  })

  // Fails without: the list offers the run's input, or lists no text of a node, or lists a list of texts.
  it("offers the turn's text first, then the texts of the nodes by node, and no list", async () => {
    const { root } = await drawn('')

    await open(root)
    const rows = [...root.querySelectorAll('[role="option"]')].map((row) => row.textContent!.replace(/\s+/g, ' ').trim())

    expect(rows).toEqual(["The turn's text, Text", 'order, Text', 'text, Text'])
    expect([...root.querySelectorAll('[role="group"] > p')].map((heading) => heading.textContent)).toEqual(['The run', 'start', 'draft'])
  })

  // Fails without: choosing the turn's text sends nothing, so the path cannot be emptied again.
  it('sends the path chosen, and an empty one for the turn\'s text', async () => {
    const { root, sent } = await drawn('nodes.draft.text')

    await open(root)
    const rows = [...root.querySelectorAll<HTMLElement>('[role="option"]')]
    rows.find((row) => row.textContent!.includes("The turn's text"))!.click()
    await nextTick()

    expect(sent).toEqual([''])
  })

  // Fails without: a stored path no node gives is dropped or goes unsaid.
  it('keeps a stored path no node gives, and says so', async () => {
    const { root, sent } = await drawn('nodes.gone.text')

    expect(root.querySelector('button#asked')!.textContent).toContain('gone')
    expect(root.textContent).toContain('No node of the newest version gives this text. It is kept until another is chosen.')
    expect(sent).toEqual([])
  })
})
