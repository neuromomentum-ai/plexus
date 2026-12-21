import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field } from '../../types'
import ListField from './ListField.vue'

const PHRASES: Field = { key: 'phrases', label: 'Phrases', kind: 'list', add: 'Add a phrase' }
const TEXTS: Field = { key: 'texts', label: 'Texts', kind: 'list' }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** The field as a form holds it: what it sends is given back to it. */
async function drawn(field: Field, value: unknown): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  app = createApp({
    render: () =>
      h(ListField, {
        field,
        value: held.value,
        id: 'phrases',
        describedBy: 'phrases-help',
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

const press = async (root: HTMLElement, name: string): Promise<void> => {
  ;[...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)!.click()
  await nextTick()
}
const boxes = (root: HTMLElement): HTMLInputElement[] => [...root.querySelectorAll('input')]

describe('ListField', () => {
  // Fails without: a stored list drawn a row a text under its label, its help tied to the rows, and a row removed sent as the list left.
  it('draws a row a stored text and sends the list as it is edited', async () => {
    const { root, sent } = await drawn(PHRASES, ['refund', 'chargeback'])

    expect(root.textContent).toContain('Phrases')
    expect(boxes(root).map((box) => box.value)).toEqual(['refund', 'chargeback'])
    expect(root.querySelector('[role="group"]')!.getAttribute('aria-describedby')).toBe('phrases-help')

    await press(root, 'Remove refund')
    expect(sent).toEqual([['chargeback']])
  })

  // Fails without: the field's own words on the adding button, and "Add a text" where it gives none.
  it.each([
    [PHRASES, 'Add a phrase'],
    [TEXTS, 'Add a text'],
  ])('says the adding button of %j', async (field, words) => {
    const { root } = await drawn(field, undefined)

    await press(root, words)
    expect(boxes(root)).toHaveLength(1)
  })

  // Fails without: a stored value that is no list of texts shown as stored, never drawn as rows and written over.
  it.each([[['a', 2]], ['refund'], [{ a: 'b' }]])('shows %j as stored, and empties it when started with rows', async (value) => {
    const { root, sent } = await drawn(TEXTS, value)

    expect(boxes(root)).toEqual([])
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual(value)
    expect(sent).toEqual([])

    await press(root, 'Start with rows')
    expect(sent).toEqual([undefined])
    expect(root.querySelector('pre')).toBeNull()
  })
})
