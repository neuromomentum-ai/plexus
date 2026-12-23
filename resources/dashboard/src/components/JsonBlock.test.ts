import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import JsonBlock from './JsonBlock.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('JsonBlock', () => {
  // Fails without: the block that takes focus has a role that takes a name, so a screen reader says what it entered.
  it('is a named region where it is shown whole', () => {
    const { root } = mount({ render: () => h(JsonBlock, { value: { a: 1 }, whole: true, label: 'The edits' }) })
    const region = root.querySelector('[role="region"]')

    expect(region?.getAttribute('aria-label')).toBe('The edits')
    expect(region?.textContent).toContain('"a": 1')
  })

  // Fails without: a block drawn cut, many to a page, stays out of the page's regions.
  it('is no region where it is cut', () => {
    const { root } = mount({ render: () => h(JsonBlock, { value: { a: 1 } }) })

    expect(root.querySelector('[role="region"]')).toBeNull()
  })
})
