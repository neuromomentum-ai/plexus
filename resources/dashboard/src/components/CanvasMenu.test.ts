import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import type { Registry } from '../types'
import CanvasMenu from './CanvasMenu.vue'

const KEYS = {
  undo: 'Ctrl+Z',
  redo: 'Ctrl+Y',
  delete: 'Del',
  duplicate: 'Ctrl+D',
  rename: 'F2',
  copy: 'Ctrl+C',
  paste: 'Ctrl+V',
  said: { undo: 'Control+Z', redo: 'Control+Y', delete: 'Delete', duplicate: 'Control+D', rename: 'F2', copy: 'Control+C', paste: 'Control+V' },
}

const REGISTRY = { nodes: ['judge', 'guard', 'acme.check'].map((type) => ({ type, trigger: false, calls_model: false, form: [] })) } as unknown as Registry

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

describe('CanvasMenu', () => {
  // Fails without: the types found ranked as one list, so Enter adds the best match across the groups.
  it('adds with Enter the best match of the whole list, though an earlier group holds a match in its line only', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const added: string[] = []
    app = createApp({
      render: () => h(CanvasMenu, { at: { x: 10, y: 10 }, reader: 'edit', mayArrange: true, registry: REGISTRY, paste: null, keys: KEYS, onAdd: (type: string) => added.push(type) }),
    })
    app.mount(root)
    await nextTick()

    const box = document.querySelector<HTMLInputElement>('[role="combobox"]')!

    box.value = 'check'
    box.dispatchEvent(new Event('input'))
    await nextTick()
    box.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }))

    expect(added).toEqual(['acme.check'])
  })
})
