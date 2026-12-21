import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field, GraphNode } from '../../types'
import PortField from './PortField.vue'

const node = (id: string, ports: string[]): GraphNode => ({ id, type: 'agent', known: true, trigger: false, calls_model: false, ports, config: {} })
const NODES = [node('route', ['', 'billing', 'support']), node('ask', ['yes', 'no'])]

const PORT: Field = { key: 'port', label: 'Port', kind: 'port', of: 'node' }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown, siblings: Record<string, unknown>): Promise<{ root: HTMLElement; sent: unknown[]; held: { value: unknown; siblings: Record<string, unknown> } }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown; siblings: Record<string, unknown> }>({ value, siblings })
  const sent: unknown[] = []
  const context: OptionContext = { registry: null, knowledge: [], skills: [], graph: { nodes: NODES } }
  app = createApp({
    render: () =>
      h(PortField, {
        field: PORT,
        value: held.value,
        id: 'port',
        describedBy: '',
        context,
        siblings: held.siblings,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, held }
}

const options = (select: HTMLSelectElement): string[] =>
  [...select.options].map((option) => [option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : null, option.textContent?.trim()].filter((part) => part !== null).join(': '))

describe('PortField', () => {
  // Fails without: the ports of the node its sibling names, as the canvas lists them, after "Choose a port", the label tied to the choice.
  it('offers the ports of the node the field beside it chose', async () => {
    const { root, sent } = await drawn('billing', { node: 'route' })
    const select = root.querySelector('select')!

    expect(root.querySelector(`label[for="${select.id}"]`)?.textContent?.trim()).toBe('Port')
    expect(options(select)).toEqual(['Choose a port', 'billing', 'support'])
    expect(select.value).toBe('billing')

    select.value = 'support'
    select.dispatchEvent(new Event('change'))
    await nextTick()
    expect(sent).toEqual(['support'])
  })

  // Fails without: a stored port kept as stored where no node is chosen, or where the node lacks it.
  it.each<[Record<string, string>, string]>([
    [{}, 'billing'],
    [{ node: 'gone' }, 'billing (not a port of gone)'],
    [{ node: 'ask' }, 'billing (not a port of ask)'],
  ])('keeps a stored port beside %j, and sends nothing for it', async (siblings, words) => {
    const { root, sent } = await drawn('billing', siblings)
    const select = root.querySelector('select')!

    expect(options(select)).toContain(`Stored in this node: ${words}`)
    expect(select.value).toBe('billing')
    expect(sent).toEqual([])
  })

  // Fails without: the reason beside a stored port the chosen node lacks, and that node's ports under their own heading.
  it('says beside a stored port the chosen node lacks that it is not a port of that node', async () => {
    const { root } = await drawn('billing', { node: 'ask' })
    const select = root.querySelector('select')!

    expect(options(select)).toEqual(['Choose a port', 'Stored in this node: billing (not a port of ask)', 'Ports of ask: yes', 'Ports of ask: no'])
    expect(select.selectedOptions[0]!.textContent?.trim()).toBe('billing (not a port of ask)')
  })

  // Fails without: "Choose a port" alone where no node is chosen.
  it('offers no port where no node is chosen', async () => {
    const { root } = await drawn(undefined, {})

    expect(options(root.querySelector('select')!)).toEqual(['Choose a port'])
  })

  // Fails without: the port emptied when the node beside it changes, and only then.
  it('empties the port when the node beside it changes', async () => {
    const { sent, held } = await drawn('billing', { node: 'route' })

    held.siblings = { node: 'route' }
    await nextTick()
    expect(sent).toEqual([])

    held.siblings = { node: 'ask' }
    await nextTick()
    expect(sent).toEqual([undefined])
  })

  // Fails without: a stored port that is no name shown as stored.
  it('shows a stored port that is no name as stored', async () => {
    const { root, sent } = await drawn(['billing'], { node: 'route' })

    expect(root.querySelector('select')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual(['billing'])
    expect(sent).toEqual([])
  })
})

describe('PortField, on a graph with its edges', () => {
  // Fails without: the ports read as the canvas reads them, with a port an edge leaves by that the node's type does not list.
  it('offers a port an edge leaves the node by', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const graph = { nodes: NODES, edges: [{ from: 'ask', port: 'later', to: 'route' }] }
    const context: OptionContext = { registry: null, knowledge: [], skills: [], graph }
    app = createApp({ render: () => h(PortField, { field: PORT, value: undefined, id: 'port', describedBy: '', context, siblings: { node: 'ask' } }) })
    app.mount(root)
    await nextTick()

    expect(options(root.querySelector('select')!)).toEqual(['Choose a port', 'yes', 'no', 'later'])
  })
})
