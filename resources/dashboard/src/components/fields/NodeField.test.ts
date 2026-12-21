import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field, GraphNode } from '../../types'
import NodeField from './NodeField.vue'

const node = (id: string, type: string): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: ['out'], config: {} })
const NODES = [node('start', 'trigger.manual'), node('draft', 'agent'), node('ask', 'approval'), node('review', 'agent'), node('reply', 'output')]

const FEEDBACK: Field = { key: 'feedback_for', label: 'Feedback for', kind: 'node', types: ['agent'], none: 'Nobody' }
const ANY: Field = { key: 'then', label: 'Then', kind: 'node' }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(field: Field, value: unknown, more: Partial<OptionContext> = {}): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const context: OptionContext = { registry: null, knowledge: [], skills: [], graph: { nodes: NODES }, ...more }
  app = createApp({
    render: () =>
      h(NodeField, {
        field,
        value: held.value,
        id: 'feedback',
        describedBy: 'feedback-help',
        context,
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

const options = (select: HTMLSelectElement): string[] =>
  [...select.options].map((option) => [option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : null, option.textContent?.trim()].filter((part) => part !== null).join(': '))

async function choose(select: HTMLSelectElement, value: string): Promise<void> {
  select.value = value
  select.dispatchEvent(new Event('change'))
  await nextTick()
}

describe('NodeField', () => {
  // Fails without: the graph's nodes narrowed to the field's types, its label and help tied to the choice, and none writing no key.
  it('offers the nodes of its types after its own none, and writes no key for none', async () => {
    const { root, sent } = await drawn(FEEDBACK, 'draft')
    const select = root.querySelector('select')!

    expect(root.querySelector(`label[for="${select.id}"]`)?.textContent?.trim()).toBe('Feedback for')
    expect(select.getAttribute('aria-describedby')).toBe('feedback-help')
    expect(options(select)).toEqual(['Nobody', 'draft', 'review'])

    await choose(select, 'review')
    await choose(select, '')
    expect(sent).toEqual(['review', undefined])
  })

  // Fails without: "Choose a node" where the field names no words of its own, and every node where it names no types.
  it('says "Choose a node" and offers every node where the field says neither', async () => {
    const { root } = await drawn(ANY, undefined)

    expect(options(root.querySelector('select')!)).toEqual(['Choose a node', 'start', 'draft', 'ask', 'review', 'reply'])
  })

  // Fails without: a stored id that is no node of the graph kept and said so, in the canvas's words.
  it('keeps a stored id the graph lacks, said so, and sends nothing for it', async () => {
    const { root, sent } = await drawn(FEEDBACK, 'gone')

    expect(options(root.querySelector('select')!)).toContain('Stored in this node: gone (not a node of this graph)')
    expect(sent).toEqual([])
  })

  // Fails without: the words and the order of the place the field stands in, where it says them.
  it('takes its words of a stored id and the output nodes first from the place it stands in', async () => {
    const { root } = await drawn(ANY, 'gone', { places: { stored: 'Stored in this case', lacking: 'not a node of version 3', outputsFirst: true } })

    expect(options(root.querySelector('select')!)).toEqual([
      'Choose a node',
      'Output nodes: reply',
      'Other nodes: start',
      'Other nodes: draft',
      'Other nodes: ask',
      'Other nodes: review',
      'Stored in this case: gone (not a node of version 3)',
    ])
  })

  // Fails without: a stored value that is no id shown as stored, never chosen over.
  it('shows a stored value that is no id as stored, and empties it when started with rows', async () => {
    const { root, sent } = await drawn(FEEDBACK, { id: 'draft' })

    expect(root.querySelector('select')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual({ id: 'draft' })
    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Start with rows')!.click()
    await nextTick()

    expect(sent).toEqual([undefined])
    expect(root.querySelector('select')!.value).toBe('')
  })
})
