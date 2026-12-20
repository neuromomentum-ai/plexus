import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import StoredOnly from './StoredOnly.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function shown(value: unknown, problems: string[] = []): Promise<{ root: HTMLElement; restarts: number[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const restarts: number[] = []
  app = createApp({ render: () => h(StoredOnly, { id: 'input', label: 'Input', value, problems, onRestart: () => restarts.push(1) }) })
  app.mount(root)
  await nextTick()

  return { root, restarts }
}

describe('StoredOnly', () => {
  // Fails without: a setting rows cannot draw being typed over, or hidden, where it should be shown as stored.
  it('shows the stored value as text, with nothing to type in, and says why', async () => {
    const { root } = await shown({ order: 'integer' }, ['input must be a list of fields'])

    expect(root.querySelector('input, textarea, select, [contenteditable]')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual({ order: 'integer' })
    expect(root.textContent).toContain('Input')
    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')
    expect(root.textContent).toContain('input must be a list of fields')
  })

  // Fails without: the one way out of a setting rows cannot draw.
  it('asks for the setting to start again with rows', async () => {
    const { root, restarts } = await shown('x')
    const start = [...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Start with rows')!

    start.click()
    await nextTick()

    expect(restarts).toHaveLength(1)
  })
})
