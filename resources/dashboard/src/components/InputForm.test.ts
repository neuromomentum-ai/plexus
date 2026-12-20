import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { inputFrom, stateFrom, type FormState } from '../runInputForm'
import type { InputField } from './fields/inputFields'
import InputForm from './InputForm.vue'

const field = (name: string, more: Partial<InputField> = {}): InputField => ({ name, type: 'string', list: false, required: false, values: [], fields: [], ...more })

/** The fields of "Run tenders now". */
const TENDERS = [
  field('notice', { type: 'group', required: true, fields: [field('title', { required: true }), field('value', { type: 'number' }), field('above_threshold', { type: 'boolean' })] }),
  field('documents', { list: true }),
]

/** A list of groups. */
const NEWS = [field('items', { type: 'group', list: true, fields: [field('title', { required: true }), field('link')] })]

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** The form as a dialog holds it: what it emits is given back to it. */
async function shown(fields: InputField[], stored: Record<string, unknown>, problems: Record<string, string[]> = {}) {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ state: FormState }>({ state: stateFrom(fields, stored) })
  app = createApp({
    render: () =>
      h(InputForm, {
        id: 'run',
        fields,
        modelValue: held.state,
        problems,
        'onUpdate:modelValue': (next: FormState) => {
          held.state = next
        },
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, held }
}

const labels = (root: Element): string[] => [...root.querySelectorAll('label, legend')].map((one) => (one.textContent ?? '').replace(/\s+/g, ' ').trim())
const control = <T extends HTMLElement>(root: Element, label: string): T => {
  const of = [...root.querySelectorAll('label')].find((one) => (one.textContent ?? '').replace(/\s+/g, ' ').trim() === label)!

  return root.querySelector<T>(`[id="${of.getAttribute('for')}"]`)!
}
const button = (root: Element, name: string): HTMLButtonElement =>
  [...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)!
const described = (root: Element, element: Element): string[] =>
  (element.getAttribute('aria-describedby') ?? '').split(' ').map((id) => root.querySelector(`[id="${id}"]`)?.textContent?.trim() ?? '')

async function type(box: HTMLInputElement | HTMLTextAreaElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('InputForm', () => {
  // Fails without: a control of the field's kind, under its name and its type in words, in the list's order.
  it('draws "Run tenders now": a group as a box of its own, a choice for yes or no, rows for a list', async () => {
    const { root, held } = await shown(TENDERS, { notice: { title: 'Road maintenance, lot 3', value: 184000.5, above_threshold: true } })

    expect(root.textContent).toContain('What the run is given')
    expect(labels(root)).toEqual(['notice Group of fields, required', 'title Text, required', 'value Number', 'above_threshold Yes or no'])
    expect(control(root, 'title Text, required').tagName).toBe('TEXTAREA')
    expect(control<HTMLInputElement>(root, 'value Number').value).toBe('184000.5')
    const choice = control<HTMLSelectElement>(root, 'above_threshold Yes or no')
    expect([...choice.options].map((option) => option.text)).toEqual(['Not given', 'Yes', 'No'])
    expect(choice.value).toBe('true')
    expect(described(root, choice)).toEqual(['Left at "Not given", the run is not given it.'])
    expect(root.querySelector('code')?.textContent).toBe('notice')
    expect(root.textContent).toContain('documents')
    expect(button(root, 'Add a value')).toBeDefined()

    await type(control(root, 'value Number'), '184000,50')
    expect(held.state.notice).toEqual({ group: { title: { text: 'Road maintenance, lot 3' }, value: { text: '184000,50' }, above_threshold: { choice: 'true' } } })
  })

  // Fails without: a problem of a field inside a group read by its path, so it stands nowhere or under the group.
  it("stands a problem under its box inside a group, and the box says it", async () => {
    const { root } = await shown(TENDERS, {}, { 'notice.title': ['notice.title is required'] })
    const box = control(root, 'title Text, required')
    const line = root.querySelector('[role="alert"]')!

    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect(line.textContent?.trim()).toBe('notice.title is required')
    expect(described(root, box)).toContain('notice.title is required')
    expect(box.closest('fieldset')!.contains(line)).toBe(true)
  })

  // Fails without: a required choice with no value drawn at its first value, or offered "Not given".
  it('draws a required choice with no value at "Choose", the server\'s sentence under it, and writes the one picked', async () => {
    const { root, held } = await shown([field('urgent', { type: 'boolean', required: true })], {}, { urgent: ['urgent is required'] })
    const choice = control<HTMLSelectElement>(root, 'urgent Yes or no, required')

    expect([...choice.options].map((option) => [option.value, option.text])).toEqual([['', 'Choose'], ['true', 'Yes'], ['false', 'No']])
    expect(choice.value).toBe('')
    expect(described(root, choice)).toEqual(['urgent is required'])

    choice.value = 'true'
    choice.dispatchEvent(new Event('change'))
    await nextTick()
    expect(held.state.urgent).toEqual({ choice: 'true' })
    expect(inputFrom([field('urgent', { type: 'boolean', required: true })], held.state)).toEqual({ urgent: true })
    expect([...choice.options].map((option) => option.text)).toEqual(['Yes', 'No'])
  })

  // Fails without: a field of any type drawn with no word of how it is given.
  it('says how a field of any type is given', async () => {
    const { root } = await shown([field('total', { type: 'any' })], { total: 7 })

    expect(described(root, control(root, 'total any value'))).toEqual(['Its type is not named, so it is given as a number where it reads as one, else as a text.'])
  })

  // Fails without: a tick written into the state other than as the list of the values ticked.
  it('draws a list of texts with values as a tick a value', async () => {
    const { root, held } = await shown([field('changed', { list: true, values: ['status', 'total'] })], { changed: ['total'] })
    const ticks = [...root.querySelectorAll<HTMLInputElement>('input[type="checkbox"]')]

    expect(ticks.map((tick) => tick.checked)).toEqual([false, true])
    ticks[0]!.click()
    await nextTick()
    expect(held.state.changed).toEqual({ ticked: ['status', 'total'] })
  })

  // Fails without: the ticks' values left out of their label, where the ticks show them; a choice keeps them.
  it('labels ticks by their type alone, and a choice of a text with its values', async () => {
    const { root } = await shown([field('event', { values: ['created', 'updated'] }), field('changed', { list: true, values: ['id', 'status', 'total'] })], {})
    const words = [...root.querySelectorAll('label, span[id$="--label"]')].map((one) => (one.textContent ?? '').replace(/\s+/g, ' ').trim()).filter((one) => /^(event|changed) /.test(one))

    expect(words).toEqual(['event Text, one of created, updated', 'changed List of texts'])
  })
})

describe('InputForm: a list of groups', () => {
  const stored = { items: [{ title: 'A' }, { title: 'B' }] }
  const titles = (root: Element): string[] => [...root.querySelectorAll<HTMLTextAreaElement>('textarea')].filter((box) => box.id.endsWith('-title')).map((box) => box.value)

  // Fails without: the items drawn as one item, or "Add an item" leaving the caret where it was.
  it('draws an item a box, and adds an empty one with the caret in its first box', async () => {
    const { root } = await shown(NEWS, stored)

    expect(labels(root).filter((one) => one.startsWith('Item'))).toEqual(['Item 1', 'Item 2'])
    button(root, 'Add an item to items').click()
    await nextTick()
    await nextTick()

    expect(titles(root)).toEqual(['A', 'B', ''])
    expect(document.activeElement).toBe(control(root.querySelectorAll('fieldset fieldset')[2]!, 'title Text, required'))
  })

  // Fails without: Remove taking another item than its own, or Move down moving none.
  it('removes an item and moves one down', async () => {
    const { root } = await shown(NEWS, { items: [{ title: 'A' }, { title: 'B' }, { title: 'C' }] })

    button(root, 'Remove item 1').click()
    await nextTick()
    expect(titles(root)).toEqual(['B', 'C'])

    const first = root.querySelectorAll('fieldset fieldset')[0]!
    ;[...first.querySelectorAll('button')].find((one) => one.textContent?.trim() === 'Move down')!.click()
    await nextTick()
    expect(titles(root)).toEqual(['C', 'B'])
  })

  // Fails without: an item's field read by its place counted from 0, so the problem stands under the wrong item.
  it("stands a problem of an item's field under that item's box", async () => {
    const { root } = await shown(NEWS, stored, { 'items.1.title': ['items.1.title is required'] })
    const second = root.querySelectorAll('fieldset fieldset')[1]!

    expect(second.querySelector('legend')?.textContent?.trim()).toBe('Item 2')
    expect(second.querySelector('[role="alert"]')?.textContent?.trim()).toBe('items.1.title is required')
    expect(control(second, 'title Text, required').getAttribute('aria-invalid')).toBe('true')
  })

  // Fails without: the line that says an empty list gives the run none.
  it('says so where there is no item', async () => {
    const { root } = await shown(NEWS, {})

    expect(root.textContent).toContain('No item. The run is given none.')
  })
})

describe('InputForm: a text box', () => {
  const measured = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollHeight')!
  let height = 0

  beforeEach(() => {
    Object.defineProperty(Element.prototype, 'scrollHeight', { configurable: true, get: () => height })
  })

  afterEach(() => {
    Object.defineProperty(Element.prototype, 'scrollHeight', measured)
  })

  // Fails without: a box one line high that grows to its text as it is drawn, typed in and filled from outside.
  it('is one line high and grows to hold its text', async () => {
    height = 20
    const { root, held } = await shown([field('key')], { key: '1042' })
    const box = root.querySelector('textarea')!

    expect(box.getAttribute('rows')).toBe('1')
    expect(box.style.height).toBe('20px')

    height = 60
    await type(box, 'A summary long enough to wrap onto three lines')
    expect(box.style.height).toBe('60px')

    height = 100
    held.state = stateFrom([field('key')], { key: 'A fill that holds more lines still' })
    await nextTick()
    expect(box.style.height).toBe('100px')
  })

  // Fails without: a box drawn while its dialog is still hidden left at no height, measured as 0 before it is laid out.
  it('keeps the height of its row while it is not laid out', async () => {
    height = 0
    const { root } = await shown([field('key')], { key: '1042' })

    expect(root.querySelector('textarea')!.style.height).toBe('')
  })
})
