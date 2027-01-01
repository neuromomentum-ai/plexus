import { describe, expect, it } from 'vitest'
import { h, ref } from 'vue'
import ShowMore from './ShowMore.vue'
import { button, mountsApps, press } from '../testing'

const { mount } = mountsApps()

describe('ShowMore', () => {
  // Fails without: one button for rows held back, which says whether they are shown and what it shows.
  it('says its words by its state and names what it shows', async () => {
    const open = ref(false)
    const { root } = mount({ render: () => h(ShowMore, { open: open.value, more: 'Show all 12 cases', controls: 'rows', onPress: () => (open.value = !open.value) }) })

    expect(button(root, 'Show all 12 cases').getAttribute('aria-expanded')).toBe('false')
    expect(button(root, 'Show all 12 cases').getAttribute('aria-controls')).toBe('rows')

    await press(root, 'Show all 12 cases')

    expect(button(root, 'Show less').getAttribute('aria-expanded')).toBe('true')
  })

  // Fails without: a button that only adds rows saying no state it does not have.
  it('says no state where it only adds rows', () => {
    const { root } = mount({ render: () => h(ShowMore, { open: null, more: 'Show the next 20' }) })

    expect(button(root, 'Show the next 20').hasAttribute('aria-expanded')).toBe(false)
  })
})
