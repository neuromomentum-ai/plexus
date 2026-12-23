import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import NamedTextsRead from './NamedTextsRead.vue'
import { mountsApps } from '../../testing'

const { mount } = mountsApps()
const rows = [
  { name: 'city', text: 'Vilnius' },
  { name: 'year', text: '2026' },
]

describe('NamedTextsRead', () => {
  // Fails without: named texts read without their names, or a list that no label names.
  it('lists each name with its text under the label of the field', async () => {
    const { root } = mount({ render: () => h(NamedTextsRead, { label: 'Arguments', rows, node: null }) })
    await nextTick()

    expect(root.querySelector('dl')!.getAttribute('aria-label')).toBe('Arguments')
    expect([...root.querySelectorAll('dt')].map((name) => name.textContent)).toEqual(['city', 'year'])
    expect(root.querySelectorAll('dd')).toHaveLength(2)
  })
})
