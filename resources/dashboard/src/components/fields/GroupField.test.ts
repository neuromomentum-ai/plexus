import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field, GraphNode } from '../../types'
import FieldOf from './FieldOf.vue'
import GroupField from './GroupField.vue'

const node = (id: string, ports: string[]): GraphNode => ({ id, type: 'agent', known: true, trigger: false, calls_model: false, ports, config: {} })
const CONTEXT: OptionContext = { registry: null, knowledge: [], skills: [], graph: { nodes: [node('route', ['billing', 'support']), node('ask', ['yes', 'no'])] } }

const STEP: Field = {
  key: 'step',
  label: 'Step',
  kind: 'group',
  fields: [
    { key: 'node', label: 'Node', kind: 'node' },
    { key: 'port', label: 'Port', kind: 'port', of: 'node' },
    { key: 'note', label: 'Note', kind: 'text' },
    { key: 'for', label: 'Wait for', kind: 'duration', required: true },
    { key: 'inner', label: 'Inner', kind: 'group', fields: [] },
  ],
}

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown, readOnly = false): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(GroupField, {
        field: STEP,
        value: held.value,
        id: 'step',
        describedBy: '',
        context: CONTEXT,
        readOnly,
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

const control = (root: HTMLElement, label: string): HTMLInputElement | HTMLSelectElement =>
  document.getElementById([...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)!.htmlFor) as HTMLInputElement

async function set(element: HTMLInputElement | HTMLSelectElement, value: string): Promise<void> {
  element.value = value
  element.dispatchEvent(new Event(element instanceof HTMLSelectElement ? 'change' : 'input'))
  await nextTick()
  await nextTick()
}

const STORED = { node: 'route', port: 'billing', for: '2 hours', inner: { deep: true }, extra: 1 }

describe('GroupField', () => {
  // Fails without: each field of the group drawn from its key, and an edit sent as the whole object, every other key kept as stored.
  it('draws its fields from the stored object and sends the object as a field changes', async () => {
    const { root, sent } = await drawn(STORED)

    expect(root.textContent).toContain('Step')
    expect(control(root, 'Port').value).toBe('billing')

    await set(control(root, 'Note') as HTMLInputElement, 'Ask twice.')
    expect(sent).toEqual([{ ...STORED, note: 'Ask twice.' }])

    await set(control(root, 'Note') as HTMLInputElement, '')
    expect(sent.at(-1)).toEqual(STORED)
  })

  // Fails without: the port of the group read by the node of the group, and emptied in the object when that node changes.
  it('empties the port when the node of the group changes', async () => {
    const { root, sent } = await drawn(STORED)

    await set(control(root, 'Node'), 'ask')
    expect(sent.at(-1)).toEqual({ node: 'ask', for: '2 hours', inner: { deep: true }, extra: 1 })
    expect([...(control(root, 'Port') as HTMLSelectElement).options].map((option) => option.value)).toEqual(['', 'yes', 'no'])
  })

  // Fails without: a field of a group or rows inside a group shown as stored, never drawn.
  it('shows a group inside the group as stored', async () => {
    const { root } = await drawn(STORED)

    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual({ deep: true })
  })

  // Fails without: the faults of its fields reported as one.
  it('reports a fault of a field of the group, and its end', async () => {
    const { root, invalid } = await drawn({ node: 'route' })

    expect(invalid).toEqual([true])
    await set(control(root, 'Wait for') as HTMLInputElement, '5')
    expect(invalid).toEqual([true, false])
  })

  // Fails without: a stored value that is no object shown as stored, never drawn as fields.
  it.each([['x'], [['a']]])('shows %j as stored, and empties it when started with rows', async (value) => {
    const { root, sent } = await drawn(value)

    expect(root.querySelector('input, select')).toBeNull()
    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Start with rows')!.click()
    await nextTick()

    expect(sent).toEqual([undefined])
    expect(control(root, 'Note').value).toBe('')
  })

  // Fails without: an empty object, which arrives as [], drawn as an empty group.
  it('draws an empty list as an empty group', async () => {
    const { root } = await drawn([])

    expect(control(root, 'Note').value).toBe('')
  })

  // Fails without: a read-only group saying in words what it shows as stored, with nothing to press, its own value too.
  it.each([[STORED, '{"deep":true}'], ['x', 'x']])('reads %j that it cannot draw in words when it is read only', async (value, words) => {
    const { root } = await drawn(value, true)

    expect(root.querySelector('button, input, select')).toBeNull()
    expect(root.textContent).toContain(words)
  })

  // Fails without: the group read only drawn as words.
  it('reads its fields in words when it is read only', async () => {
    const { root } = await drawn({ node: 'route', note: 'Ask twice.' }, true)

    expect(root.querySelector('input, select, button')).toBeNull()
    expect(root.textContent).toContain('Ask twice.')
  })
})

describe('GroupField, with fields keyed as its own parts', () => {
  // Fails without: an inner field's id built apart from the ids the group and its fields build for their own parts.
  it('ties each field to its own label, and no two elements share an id', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const field: Field = {
      key: 'reply',
      label: 'Reply',
      kind: 'group',
      help: 'What is said.',
      fields: [
        { key: 'label', label: 'Its label', kind: 'text' },
        { key: 'help', label: 'Its help', kind: 'text', help: 'Said under it.' },
      ],
    }
    app = createApp({ render: () => h(FieldOf, { field, value: { label: 'a', help: 'b' }, id: 'reply', context: CONTEXT, siblings: {} }) })
    app.mount(root)
    await nextTick()

    expect((control(root, 'Its label') as HTMLInputElement).value).toBe('a')
    expect((control(root, 'Its help') as HTMLInputElement).value).toBe('b')
    const ids = [...root.querySelectorAll('[id]')].map((element) => element.id)
    expect(ids.filter((id, at) => ids.indexOf(id) !== at)).toEqual([])
  })
})
