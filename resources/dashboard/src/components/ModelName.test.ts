import { expect, it } from 'vitest'
import { h } from 'vue'
import ModelName from './ModelName.vue'
import { mountsApps } from '../testing'
import type { CatalogEntry } from '../types'

const { mount } = mountsApps()

// Fails without: the default or turned off mark missing, or the name and its marks wrapped in an element of their own.
it.each([
  [{ default: false, off: false }, ['one']],
  [{ default: true, off: false }, ['one', 'Default']],
  [{ default: false, off: true }, ['one', 'turned off']],
  [{ default: true, off: true }, ['one', 'Default', 'turned off']],
])('draws the name and the marks of %o as spans beside each other', (marks, words) => {
  const { root } = mount({ render: () => h(ModelName, { model: { model: 'one', ...marks } as CatalogEntry }) })

  expect([...root.children].map((child) => [child.tagName, child.textContent])).toEqual(words.map((word) => ['SPAN', word]))
  expect(root.children[0]!.classList.contains('font-semibold')).toBe(!marks.off)
})
