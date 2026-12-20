import { EditorView } from '@codemirror/view'
import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, GraphNode, Registry, ToolArgument } from '../../types'
import { stubLayout } from '../../values/fixture'
import ArgumentsField from './ArgumentsField.vue'

const ARGUMENTS: Field = { key: 'arguments', label: 'Arguments', kind: 'arguments', help: 'The arguments the tool takes, as the tool names them. Each reaches the tool as a text.' }

const node = (id: string, type: string, more: Partial<GraphNode> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: ['out'], config: {}, ...more })

/** A chat trigger, then the tool node `fetch` whose arguments are drawn. */
const GRAPH: Graph = {
  nodes: [node('start', 'trigger.chat', { trigger: true }), node('fetch', 'tool', { gives: null })],
  edges: [{ from: 'start', port: 'out', to: 'fetch' }],
}

const registry = (named: ToolArgument[] | null): Registry => ({
  nodes: [],
  tools: ['read_feed'],
  guards: [],
  histories: [],
  sources: [],
  models: [],
  default_model: null,
  skills: [],
  tool_details: [{ name: 'read_feed', description: 'Reads feeds.', brought_by: [], arguments: named }],
})

const FEEDS: ToolArgument[] = [{ name: 'feeds', description: 'The names of the feeds to read, separated by commas.' }]

let app: App | null = null

beforeAll(() => {
  stubLayout()
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown, more: { named?: ToolArgument[] | null; tool?: string | null; readOnly?: boolean; problems?: string[] } = {}): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  app = createApp({
    render: () =>
      h(ArgumentsField, {
        field: ARGUMENTS,
        value: held.value,
        id: 'arguments',
        describedBy: '',
        nodeId: 'fetch',
        changed: null,
        graph: GRAPH,
        registry: registry(more.named === undefined ? FEEDS : more.named),
        problems: more.problems ?? [],
        tool: more.tool === undefined ? 'read_feed' : more.tool,
        readOnly: more.readOnly,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent }
}

const labels = (root: HTMLElement): string[] => [...root.querySelectorAll('[role=textbox]')].map((box) => document.getElementById(box.getAttribute('aria-labelledby')!)!.textContent!.trim())
const press = async (root: HTMLElement, name: string): Promise<void> => {
  ;[...root.querySelectorAll('button')].find((button) => (button.getAttribute('aria-label') ?? button.textContent!.trim()) === name)!.click()
  await nextTick()
}
const viewOf = (root: HTMLElement, at: number): EditorView => EditorView.findFromDOM(root.querySelectorAll<HTMLElement>('.cm-editor')[at]!)!
const typeAll = async (root: HTMLElement, at: number, text: string): Promise<void> => {
  const view = viewOf(root, at)
  view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } })
  await nextTick()
}

describe('ArgumentsField', () => {
  // Fails without: an editor for each argument the tool names, labelled by its name with the tool's words of it as its help.
  it('draws an editor for each argument the tool names, with its description, and the help names the tool', async () => {
    const { root, sent } = await drawn({ feeds: '{{ input.text }}' })

    expect(labels(root)).toEqual(['feeds'])
    expect(root.textContent).toContain('The names of the feeds to read, separated by commas.')
    expect(root.querySelector('#arguments-help')!.textContent!.trim()).toBe('The arguments read_feed takes, as the tool names them. Each reaches the tool as a text.')
    expect(sent).toEqual([])
  })

  // Fails without: the type every argument reaches the tool as, said in words beside its name.
  it("says beside each argument's name that it is a text", async () => {
    const { root } = await drawn({ feeds: 'tech' })
    const label = document.getElementById(root.querySelector('[role=textbox]')!.getAttribute('aria-labelledby')!)!

    expect(label.parentElement!.textContent!.replace(/\s+/g, ' ').trim()).toBe('feeds Text')
  })

  // Fails without: a stored argument the tool does not name drawn as an editor of its own, its fault under it, and removed by its button.
  it('says of a stored argument the tool does not name under its editor, and its button removes it', async () => {
    const { root, sent } = await drawn({ extra: 'x', feeds: '{{ input.text }}' })
    const box = root.querySelectorAll('[role=textbox]')[1]!
    const described = box.getAttribute('aria-describedby')!.split(' ').map((id) => document.getElementById(id)?.textContent ?? '').join(' ')

    expect(labels(root)).toEqual(['feeds', 'extra'])
    expect(described).toContain('read_feed takes no argument named extra')
    expect(root.querySelectorAll('.cm-editor')).toHaveLength(2)
    await press(root, 'Remove extra')

    expect(sent).toEqual([{ feeds: '{{ input.text }}' }])
  })

  // Fails without: an emptied argument left out, and with none left the key not written.
  it('writes no emptied argument, and no key with none left', async () => {
    const { root, sent } = await drawn({ feeds: 'tech' })

    await typeAll(root, 0, '')

    expect(sent).toEqual([undefined])
  })

  // Fails without: the box and button by which an argument is added where the tool's arguments are not said.
  it('where the tool says no arguments, draws the stored ones and adds one by its name, written once it holds a text', async () => {
    const { root, sent } = await drawn({ feeds: 'tech' }, { named: null })

    expect(root.textContent).toContain("This tool's arguments are not said here. Add one by its name.")
    expect(labels(root)).toEqual(['feeds'])

    const box = document.getElementById(root.querySelector<HTMLLabelElement>('label')!.htmlFor) as HTMLInputElement
    box.value = 'q'
    box.dispatchEvent(new Event('input'))
    await press(root, 'Add an argument')

    expect(labels(root)).toEqual(['feeds', 'q'])
    expect(sent).toEqual([])

    await typeAll(root, 1, 'news')

    expect(sent).toEqual([{ feeds: 'tech', q: 'news' }])
  })

  // Fails without: an empty name said under the box, and a name already held taking the focus to its own editor.
  it('says under the box that an argument needs a name, and goes to the editor of a name already held', async () => {
    const { root } = await drawn({ feeds: 'tech' }, { named: null })
    const box = document.getElementById(root.querySelector<HTMLLabelElement>('label')!.htmlFor) as HTMLInputElement

    await press(root, 'Add an argument')
    const line = root.querySelector('[role=alert]')!

    expect(line.textContent!.trim()).toBe('Type the name of the argument first.')
    expect(box.getAttribute('aria-describedby')!.split(' ')).toContain(line.id)

    box.value = 'feeds'
    box.dispatchEvent(new Event('input'))
    await press(root, 'Add an argument')
    await nextTick()

    expect(labels(root)).toEqual(['feeds'])
    expect(document.activeElement).toBe(root.querySelector('[role=textbox]'))
    expect(root.querySelector('[role=alert]')).toBeNull()
  })

  // Fails without: the stored value rows cannot draw shown as stored, and its button sending the config without the key.
  it('shows a stored value that is no map of texts as stored, and Start with rows empties it', async () => {
    const { root, sent } = await drawn(['feeds'])

    expect(root.querySelector('[role=textbox]')).toBeNull()
    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
  })

  // Fails without: the read-only arguments drawn as names and their texts, with no box to type in.
  it('read only, draws each stored argument by its name with its text', async () => {
    const { root } = await drawn({ feeds: 'tech' }, { readOnly: true })

    expect(root.querySelector('[role=textbox]')).toBeNull()
    expect(root.querySelector('dt')!.textContent).toBe('feeds')
    expect(root.querySelector('dd')!.textContent).toBe('tech')
  })
})
