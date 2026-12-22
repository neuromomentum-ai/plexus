import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { exampleForm, type OutputForm } from '../cases/examples'
import type { Graph } from '../graph/edit'
import type { GraphNode } from '../types'
import OutputParts from './OutputParts.vue'

const node = (id: string, type: string, ports: string[], config: Record<string, unknown> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports, config })
const GRAPH = {
  nodes: [node('ask', 'agent', ['yes', 'no']), node('done', 'output', [], { data: { topic: '{{ x }}' } }), node('declined', 'output', [], { data: { reason: '{{ y }}' } })],
  edges: [],
} as Graph

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const settle = async (): Promise<void> => {
  await nextTick()
  await nextTick()
}

async function drawn(read: unknown, graph: Graph | null = GRAPH, form: OutputForm = exampleForm(read)) {
  const root = document.createElement('div')
  document.body.append(root)
  const state = reactive<{ output: OutputForm }>({ output: form })
  const invalid: boolean[] = []
  app = createApp({
    render: () => h(OutputParts, { id: 'out', output: state.output, graph, number: 3, onUpdate: (next: OutputForm) => (state.output = next), onInvalid: (is: boolean) => invalid.push(is) }),
  })
  app.mount(root)
  await settle()

  return { root, state, invalid }
}

const labelled = (root: HTMLElement, label: string): HTMLSelectElement => document.getElementById([...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)!.htmlFor) as HTMLSelectElement
const button = (root: HTMLElement, text: string): HTMLButtonElement => [...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === text || one.getAttribute('aria-label') === text)!
const choose = async (element: HTMLSelectElement, value: string): Promise<void> => {
  element.value = value
  element.dispatchEvent(new Event('change'))
  await settle()
}

describe('OutputParts', () => {
  // Fails without: where a run ended drawn as a typed name, or without the output nodes first.
  it('chooses where it ended among the nodes, and says "Not said" first', async () => {
    const { root, state } = await drawn({ text: 'a', ended_at: 'done' })
    const ended = labelled(root, 'Ended at')

    expect([...ended.options].map((option) => option.textContent?.trim())).toEqual(['Not said', 'declined', 'done', 'ask'])
    expect(ended.value).toBe('done')
    await choose(ended, 'declined')
    expect(state.output.ended_at).toBe('declined')
  })

  // Fails without: the names a value may take would not follow the node it ended at.
  it('offers the names the node it ended at gives, else those of every output node', async () => {
    const { root, state } = await drawn({ text: 'a', ended_at: 'done' })

    button(root, 'Add a value').click()
    await settle()
    expect([...(root.querySelector('select[aria-label="Name of value 1"]') as HTMLSelectElement).options].map((option) => option.textContent?.trim())).toEqual(['Choose a name', 'topic'])
    await choose(labelled(root, 'Ended at'), '')
    expect(state.output.ended_at).toBe('')
    expect([...(root.querySelector('select[aria-label="Name of value 1"]') as HTMLSelectElement).options].map((option) => option.textContent?.trim())).toEqual(['Choose a name', 'reason', 'topic'])
  })

  // Fails without: a stored route of texts would be drawn as steps, or lost.
  it('shows a route of another shape as stored, never typed over, and starts again with rows', async () => {
    const { root, state } = await drawn({ text: 'a', route: ['a', 'b'] })

    expect(root.textContent).toContain('The way the run went')
    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')
    expect(root.querySelector('pre')?.textContent).toContain('"a"')
    expect(root.querySelector('select[aria-label="Node of step 1"]')).toBeNull()
    button(root, 'Start with rows').click()
    await settle()
    expect(state.output.route).toEqual([])
    expect(button(root, 'Add a step')).toBeDefined()
  })

  // Fails without: a key of the application that is no text would be drawn as a value, or lost.
  it('lists a stored key that is no text under "Also stored in this example", and removes it', async () => {
    const { root, state } = await drawn({ text: 'a', count: 5, topic: 'x' })

    expect(root.textContent).toContain('Also stored in this example')
    expect(root.textContent).toContain('count')
    expect((root.querySelector('input[aria-label="Value 1"]') as HTMLInputElement).value).toBe('x')
    button(root, 'Remove count').click()
    await settle()
    expect(state.output.also).toEqual({})
  })

  // Fails without: the half made step of a route would not hold the save, from this part of the form.
  it('says to the page when a step or a value is half made', async () => {
    const { root, invalid } = await drawn({ text: 'a' })

    button(root, 'Add a step').click()
    await settle()
    await choose(document.getElementById('out-route-0-node') as HTMLSelectElement, 'ask')
    expect(invalid.at(-1)).toBe(true)
    button(root, 'Remove step 1').click()
    await settle()
    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: the help of the values not said, or said under the wrong heading.
  it('says what the values are and what the way is', async () => {
    const { root } = await drawn({ text: 'a' })

    expect(root.textContent).toContain('A node and the port it left by, in the order the run passed them, the node it ended at last. Read by the check left_by.')
    expect(root.textContent).toContain('What the answer also holds')
    expect(root.textContent).toContain('The values the output node it ended at names in its data. A check of your application may read them.')
  })
})

describe('OutputParts: a name of the application', () => {
  const own = { nodes: [node('done', 'output', [], { data: { earlier: '{{ x }}', topic: '{{ y }}' } })], edges: [] } as Graph
  const names = (root: HTMLElement): string[] => [...(root.querySelector('select[aria-label="Name of value 1"]') as HTMLSelectElement).options].map((option) => option.textContent?.trim() ?? '')

  // Fails without: an example could hold a value under "earlier", which is written over by its earlier outputs and lost on save.
  it('does not offer the key an example says itself, and offers it to an earlier output', async () => {
    const example = await drawn({ text: 'a' }, own)

    button(example.root, 'Add a value').click()
    await settle()
    expect(names(example.root)).toEqual(['Choose a name', 'topic'])

    const earlier = exampleForm({ earlier: [{ text: 'b' }] }).earlier
    const output = Array.isArray(earlier) ? earlier[0] : null
    const other = await drawn(null, own, output!)

    button(other.root, 'Add a value').click()
    await settle()
    expect(names(other.root)).toEqual(['Choose a name', 'earlier', 'topic'])
  })
})
