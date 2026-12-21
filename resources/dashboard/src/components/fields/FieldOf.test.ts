import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field, GraphNode } from '../../types'
import FieldOf from './FieldOf.vue'

const node = (id: string, type: string, ports: string[] = ['out']): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports, config: {} })
const CONTEXT: OptionContext = { registry: null, knowledge: [], skills: [], graph: { nodes: [node('draft', 'agent', ['yes', 'no']), node('reply', 'output')] } }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(field: Field, value: unknown, more: { siblings?: Record<string, unknown>; readOnly?: boolean; refusal?: string } = {}): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(FieldOf, {
        field,
        value: held.value,
        id: 'option',
        context: CONTEXT,
        siblings: more.siblings ?? {},
        readOnly: more.readOnly,
        refusal: more.refusal,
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

/** The control a label names, by the label's words. */
const control = (root: HTMLElement, label: string): HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement =>
  document.getElementById([...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)!.htmlFor) as HTMLInputElement

async function set(element: HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement, value: string): Promise<void> {
  element.value = value
  element.dispatchEvent(new Event(element instanceof HTMLSelectElement ? 'change' : 'input'))
  await nextTick()
}

describe('FieldOf', () => {
  // Fails without: each kind a guard's or a check's field may be drawn by its own control, and what is set there sent as the field's value.
  it.each<[Field, unknown, string, unknown]>([
    [{ key: 'fallback', label: 'Fallback', kind: 'text' }, 'Sorry.', 'Thanks.', 'Thanks.'],
    [{ key: 'note', label: 'Note', kind: 'long_text' }, 'A line.', 'Two lines.', 'Two lines.'],
    [{ key: 'most', label: 'Most', kind: 'number' }, 3, '4', 4],
    [{ key: 'lang', label: 'Language', kind: 'choice', options: ['en', 'lt'] }, 'en', 'lt', 'lt'],
    [{ key: 'limit', label: 'Limit', kind: 'duration', units: ['hour', 'day'] }, '2 hours', '3', '3 hours'],
    [{ key: 'pattern', label: 'Pattern', kind: 'pattern' }, '/a/', '/b/', '/b/'],
    [{ key: 'agent', label: 'Agent', kind: 'node', types: ['agent'] }, undefined, 'draft', 'draft'],
  ])('draws %j by its kind', async (field, value, typed, sent) => {
    const { root, sent: sends } = await drawn(field, value)

    await set(control(root, field.label), typed)
    expect(sends).toEqual([sent])
  })

  // Fails without: a toggle drawn as a box to tick.
  it('draws a toggle as a box to tick', async () => {
    const { root, sent } = await drawn({ key: 'strict', label: 'Strict', kind: 'toggle' }, false)

    root.querySelector<HTMLInputElement>('input[type=checkbox]')!.click()
    await nextTick()
    expect(sent).toEqual([true])
  })

  // Fails without: a list drawn as rows.
  it('draws a list as rows', async () => {
    const { root } = await drawn({ key: 'phrases', label: 'Phrases', kind: 'list' }, ['refund'])

    expect([...root.querySelectorAll('input')].map((box) => box.value)).toEqual(['refund'])
  })

  // Fails without: the siblings handed to a port, which reads the node beside it.
  it('draws a port by the node beside it', async () => {
    const { root } = await drawn({ key: 'port', label: 'Port', kind: 'port', of: 'node' }, undefined, { siblings: { node: 'draft' } })

    expect([...(control(root, 'Port') as HTMLSelectElement).options].map((option) => option.value)).toEqual(['', 'yes', 'no'])
  })

  // Fails without: a group and rows drawn with their own fields.
  it.each<[Field, unknown]>([
    [{ key: 'reply', label: 'Reply', kind: 'group', fields: [{ key: 'text', label: 'Text', kind: 'text' }] }, { text: 'Hi.' }],
    [{ key: 'steps', label: 'Steps', kind: 'rows', fields: [{ key: 'text', label: 'Text', kind: 'text' }] }, [{ text: 'Hi.' }]],
  ])('draws %j with its fields', async (field, value) => {
    const { root } = await drawn(field, value)

    expect((control(root, 'Text') as HTMLInputElement).value).toBe('Hi.')
  })

  // Fails without: the field's help said under it and tied to its control.
  it('says the help under the field, tied to its control', async () => {
    const { root } = await drawn({ key: 'fallback', label: 'Fallback', kind: 'text', help: 'Said in the place of the answer.' }, '')
    const box = control(root, 'Fallback')

    expect(document.getElementById(box.getAttribute('aria-describedby')!)?.textContent?.trim()).toBe('Said in the place of the answer.')
  })

  // Fails without: a fault of a number or a duration reported to the one that holds the field.
  it('reports a fault of the field it draws', async () => {
    const { invalid } = await drawn({ key: 'for', label: 'Wait for', kind: 'duration', required: true }, undefined)

    expect(invalid).toEqual([true])
  })

  // Fails without: a field of a kind it may not draw shown as stored, and its value left as it is.
  it.each<[Field, unknown]>([
    [{ key: 'schema', label: 'Schema', kind: 'json' }, { a: 1 }],
    [{ key: 'skills', label: 'Skills', kind: 'names', options: 'skills' }, ['tone']],
  ])('shows %j as stored', async (field, value) => {
    const { root, sent } = await drawn(field, value)

    expect(root.querySelector('input, select, textarea')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual(value)
    expect(sent).toEqual([])
  })

  // Fails without: a field read only said in words, with nothing to change.
  it.each<[Field, unknown, string]>([
    [{ key: 'phrases', label: 'Phrases', kind: 'list' }, ['refund', 'chargeback'], 'refund\nchargeback'],
    [{ key: 'limit', label: 'Limit', kind: 'duration' }, '2 hours', '2 hours'],
    [{ key: 'fallback', label: 'Fallback', kind: 'text' }, undefined, 'Not set'],
    // Fails without: an empty list read only said as one, not as JSON.
    [{ key: 'phrases', label: 'Phrases', kind: 'list' }, [], 'An empty list.'],
  ])('reads %j in words when it is read only', async (field, value, words) => {
    const { root } = await drawn(field, value, { readOnly: true })

    expect(root.querySelector('input, select, textarea, button')).toBeNull()
    expect(root.textContent).toContain(field.label)
    expect(root.querySelector('p')!.textContent).toBe(words)
  })
})

describe('FieldOf: a refusal said under the field', () => {
  const REFUSAL = 'the withhold guard needs the option fallback'

  // Fails without: a sentence given from outside said under the control, the control in its fault state and tied to it.
  it.each<[Field, string]>([
    [{ key: 'fallback', label: 'Fallback', kind: 'long_text' }, 'Fallback'],
    [{ key: 'fallback', label: 'Fallback', kind: 'text' }, 'Fallback'],
    [{ key: 'pattern', label: 'Pattern', kind: 'pattern' }, 'Pattern'],
    [{ key: 'tone', label: 'Tone', kind: 'choice', options: ['calm', 'warm'] }, 'Tone'],
    [{ key: 'most', label: 'Most', kind: 'number' }, 'Most'],
    [{ key: 'after', label: 'After', kind: 'duration' }, 'After'],
    [{ key: 'answer', label: 'Answer', kind: 'node' }, 'Answer'],
  ])('says it under a field of the kind $kind', async (field, label) => {
    const { root, invalid } = await drawn(field, undefined, { refusal: REFUSAL })
    const box = control(root, label)

    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect((box.getAttribute('aria-describedby') ?? '').split(' ').map((id) => document.getElementById(id)?.textContent?.trim())).toContain(REFUSAL)
    expect(invalid).toEqual([])
  })

  // Fails without: no fault state and no sentence where none is given.
  it('says nothing where none is given', async () => {
    const { root } = await drawn({ key: 'fallback', label: 'Fallback', kind: 'text' }, undefined)

    expect(control(root, 'Fallback').getAttribute('aria-invalid')).toBeNull()
    expect(root.textContent).not.toContain('needs the option')
  })
})
