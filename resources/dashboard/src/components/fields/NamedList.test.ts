import { describe, expect, it } from 'vitest'
import { h, nextTick, type Component } from 'vue'
import { mountsApps } from '../../testing'
import NamedList from './NamedList.vue'

const { mount } = mountsApps()

describe('NamedList', () => {
  // Fails without: each name with the slot's content for its row, a name that is there twice too.
  it('lists each name with what stands under it', async () => {
    const rows = [
      { name: 'city', says: 'Vilnius' },
      { name: 'city', says: 'Kaunas' },
    ]
    const under = ({ row }: { row: { says: string } }) => [h('p', row.says), h('p', 'more')]
    const { root } = mount({
      render: () => h(NamedList as unknown as Component, { label: 'Values', rows }, { default: under }),
    })
    await nextTick()

    expect(root.querySelector('dl')!.getAttribute('aria-label')).toBe('Values')
    expect([...root.querySelectorAll('dt')].map((name) => name.textContent)).toEqual(['city', 'city'])
    expect([...root.querySelectorAll('dd')].map((value) => value.textContent)).toEqual(['Vilniusmore', 'Kaunasmore'])
  })
})
