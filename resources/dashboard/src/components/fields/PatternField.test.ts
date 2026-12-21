import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field } from '../../types'
import PatternField from './PatternField.vue'

const PATTERN: Field = { key: 'pattern', label: 'Pattern', kind: 'pattern' }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  app = createApp({
    render: () =>
      h(PatternField, {
        field: PATTERN,
        value: held.value,
        id: 'pattern',
        describedBy: 'pattern-help',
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

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('PatternField', () => {
  // Fails without: the stored pattern in a box tied to its label and its help, sent as typed and taken out when emptied.
  it('draws the stored pattern and sends what is typed', async () => {
    const { root, sent } = await drawn('/\\d{4}/')
    const box = root.querySelector('input')!

    expect(box.value).toBe('/\\d{4}/')
    expect(root.querySelector(`label[for="${box.id}"]`)?.textContent?.trim()).toBe('Pattern')
    expect(box.getAttribute('aria-describedby')).toBe('pattern-help')

    await type(box, '/\\d{5}/')
    await type(box, '')
    expect(sent).toEqual(['/\\d{5}/', undefined])
  })

  // Fails without: a stored pattern that is no text shown as stored, never typed over.
  it('shows a pattern that is no text as stored, and empties it when started with rows', async () => {
    const { root, sent } = await drawn(['/a/'])

    expect(root.querySelector('input')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual(['/a/'])
    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Start with rows')!.click()
    await nextTick()

    expect(sent).toEqual([undefined])
    expect(root.querySelector('input')!.value).toBe('')
  })
})
