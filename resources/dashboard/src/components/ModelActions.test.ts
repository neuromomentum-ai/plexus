import { expect, it } from 'vitest'
import { h } from 'vue'
import ModelActions from './ModelActions.vue'
import { mountsApps, press } from '../testing'
import type { CatalogEntry } from '../types'

const { mount } = mountsApps()

const model = (over: Partial<CatalogEntry>) => ({ model: 'one', off: false, added: false, default: false, at: null, under: null, ...over }) as CatalogEntry

function drawn(over: Partial<CatalogEntry>): { root: HTMLElement; said: string[]; labels: () => (string | null)[] } {
  const said: string[] = []
  const on = Object.fromEntries(['On', 'Edit', 'Remove', 'Back'].map((event) => [`on${event}`, () => said.push(event.toLowerCase())]))
  const { root } = mount({ render: () => h(ModelActions, { model: model(over), ...on }) })

  return { root, said, labels: () => [...root.children].map((child) => (child.tagName === 'BUTTON' ? child.getAttribute('aria-label') : child.tagName)) }
}

// Fails without: a turned off model offering anything but to turn it on.
it('offers a turned off model the button that turns it on, alone', async () => {
  const { root, said, labels } = drawn({ off: true })
  expect(labels()).toEqual(['Turn on one'])
  await press(root, 'Turn on')
  expect(said).toEqual(['on'])
})

// Fails without: the buttons wrapped in an element of their own, or one that removes a model or goes back under the wrong name or event.
it.each([
  [{}, ['Edit one'], 'Edit', ['edit']],
  [{ added: true, at: '2026-01-01' }, ['Edit one', 'Remove one'], 'Remove', ['remove']],
  [{ at: '2026-01-01', under: 'config' as const }, ['Edit one', 'Back to config: one'], 'Back to config', ['back']],
  [{ at: '2026-01-01' }, ['Edit one', 'Back to Plexus: one'], 'Back to Plexus', ['back']],
  [{ at: '2026-01-01', default: true }, ['Edit one'], 'Edit', ['edit']],
])('draws the buttons of %o beside each other and says which was pressed', async (over, names, pressed, events) => {
  const { root, said, labels } = drawn(over)
  expect(labels()).toEqual(names)
  await press(root, pressed)
  expect(said).toEqual(events)
})
