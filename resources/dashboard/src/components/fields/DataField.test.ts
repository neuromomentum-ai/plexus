import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, GraphNode } from '../../types'
import { stubLayout } from '../../values/fixture'
import DataField from './DataField.vue'

const DATA: Field = { key: 'data', label: 'Data', kind: 'values', help: "Extra named values of the answer. The names text, fixed, ended_at and route are the output's own and may not be used." }

const node = (id: string, type: string, more: Partial<GraphNode> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: ['out'], config: {}, ...more })

/** A chat trigger, then the output `end` whose data is drawn. */
const GRAPH: Graph = {
  nodes: [node('start', 'trigger.chat', { trigger: true }), node('end', 'output', { gives: null })],
  edges: [{ from: 'start', port: 'out', to: 'end' }],
}

let app: App | null = null

beforeAll(() => {
  stubLayout()
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown, more: { problems?: string[]; readOnly?: boolean } = {}): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(DataField, {
        field: DATA,
        value: held.value,
        id: 'data',
        describedBy: '',
        nodeId: 'end',
        help: DATA.help!,
        changed: null,
        graph: GRAPH,
        problems: more.problems ?? [],
        readOnly: more.readOnly,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, invalid }
}

const names = (root: HTMLElement): HTMLInputElement[] =>
  [...root.querySelectorAll('label')].filter((one) => one.textContent!.trim() === 'Name').map((one) => document.getElementById(one.htmlFor) as HTMLInputElement)
/** What the boxes of the values are labelled by, as a screen reader says them. */
const valueLabels = (root: HTMLElement): string[] =>
  [...root.querySelectorAll('[aria-labelledby$="-value-label"]')].map((box) => document.getElementById(box.getAttribute('aria-labelledby')!)!.textContent!.trim())
const typeName = async (box: HTMLInputElement, text: string): Promise<void> => {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}
const press = async (root: HTMLElement, name: string): Promise<void> => {
  ;[...root.querySelectorAll('button')].find((button) => button.textContent!.trim() === name)!.click()
  await nextTick()
}

describe('DataField', () => {
  // Fails without: a row for each stored value, in the stored order, and nothing sent for drawing them.
  it('draws a row a stored value in its order, and sends nothing', async () => {
    const { root, sent } = await drawn({ order: '{{ input.order }}', tags: 'x' })

    expect(names(root).map((box) => box.value)).toEqual(['order', 'tags'])
    expect(sent).toEqual([])
  })

  // Fails without: a changed name written as the same value under the new key.
  it('writes a renamed value under its new name with its text kept', async () => {
    const { root, sent } = await drawn({ order: '{{ input.order }}', tags: 'x' })

    await typeName(names(root)[0]!, 'item')

    expect(sent).toEqual([{ item: '{{ input.order }}', tags: 'x' }])
  })

  // Fails without: an empty map, which arrives as an empty list, drawn as no row rather than as stored.
  it('draws a stored empty list as no row and its button', async () => {
    const { root } = await drawn([])

    expect(names(root)).toEqual([])
    expect(root.textContent).toContain('Add a value')
    expect(root.textContent).not.toContain('Start with rows')
  })

  // Fails without: a value box labelled by its row's name, so a screen reader says which value it holds.
  it('labels the box of a value by its name', async () => {
    const { root } = await drawn({ kind: 'a' })

    expect(valueLabels(root)).toEqual(['kind'])
  })

  // Fails without: the fallback to Value while a row has no name.
  it('labels the box of a value with no name Value', async () => {
    const { root } = await drawn({ kind: 'a' })

    await typeName(names(root)[0]!, '')

    expect(valueLabels(root)).toEqual(['Value'])
  })

  // Fails without: a name of spaces alone read as no name, so the box keeps a label a screen reader can say.
  it('labels the box of a value named by spaces alone Value', async () => {
    const { root } = await drawn({ kind: 'a' })

    await typeName(names(root)[0]!, '  ')

    expect(valueLabels(root)).toEqual(['Value'])
  })

  // Fails without: a stored null, which the server takes as no data, drawn as no row rather than as stored.
  it('draws a stored null as no row and its button, and sends nothing', async () => {
    const { root, sent } = await drawn(null)

    expect(names(root)).toEqual([])
    expect(root.textContent).toContain('Add a value')
    expect(root.textContent).not.toContain('Rows cannot draw')
    expect(sent).toEqual([])
  })

  // Fails without: a row named as one before it left out of what is written, so the first keeps its value.
  it('writes the first of two values of one name', async () => {
    const { root, sent } = await drawn({ order: 'a', tags: 'b' })

    await typeName(names(root)[1]!, 'order')

    expect(sent.at(-1)).toEqual({ order: 'a' })
  })

  // Fails without: two rows of one name said, and refused until one is renamed.
  it('says two values of one name and reports them invalid until one is renamed', async () => {
    const { root, invalid } = await drawn({ order: 'a', tags: 'b' })

    await typeName(names(root)[1]!, 'order')

    expect(root.textContent).toContain('Two values are named order.')
    expect(invalid).toEqual([true])

    await typeName(names(root)[1]!, 'tags')

    expect(invalid).toEqual([true, false])
  })

  // Fails without: the server's sentence of a reserved name drawn under the row that holds it.
  it("says under its row that a name is the output's own", async () => {
    const { root } = await drawn({ route: 'x' }, { problems: ['data.route is a name the output writes itself'] })

    expect(root.querySelector('fieldset')!.textContent).toContain('data.route is a name the output writes itself')
  })

  // Fails without: the stored value rows cannot draw shown as stored, and its button sending the config without the key.
  it('shows a stored list as stored, with no box to type in, and Start with rows empties it', async () => {
    const { root, sent } = await drawn(['order'])

    expect(root.querySelector('input, [role=textbox]')).toBeNull()
    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
  })

  // Fails without: a new row added last, and written once it has a name.
  it('adds a row last, written once it has a name', async () => {
    const { root, sent } = await drawn({ order: 'a' })

    await press(root, 'Add a value')

    expect(sent).toEqual([])
    await typeName(names(root)[1]!, 'tags')

    expect(sent).toEqual([{ order: 'a', tags: '' }])
  })

  // Fails without: the read-only data drawn as names and their texts.
  it('read only, draws each stored value by its name with its text', async () => {
    const { root } = await drawn({ order: 'a' }, { readOnly: true })

    expect(root.querySelector('input, [role=textbox]')).toBeNull()
    expect(root.querySelector('dt')!.textContent).toBe('order')
    expect(root.querySelector('dd')!.textContent).toBe('a')
  })

  // Fails without: each value's field known by its row's name, so an Undo puts the focus back in the row that asked.
  it('gives the focus back to the row that asked for an Undo after a row above it was removed', async () => {
    const stored = { order: 'a', tags: 'b' }
    const { root } = await drawn(stored)
    const texts = (): HTMLElement[] => [...root.querySelectorAll<HTMLElement>('[role=textbox]')]

    await press(root, 'Remove')
    texts()[0]!.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true, bubbles: true, cancelable: true }))
    app!.unmount()
    document.body.innerHTML = ''
    const again = await drawn(stored)
    const boxes = [...again.root.querySelectorAll<HTMLElement>('[role=textbox]')]

    expect(document.activeElement).toBe(boxes[1])
  })
})
