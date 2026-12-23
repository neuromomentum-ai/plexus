import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import AlertLine from './AlertLine.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

describe('AlertLine', () => {
  // Fails without: the alert is not a focusable alert, so a refused save cannot move focus to it.
  it('draws the words as a focusable alert with the triangle', async () => {
    const { root } = mount({ render: () => h(AlertLine, null, () => 'The save was refused.') })
    await nextTick()
    const line = root.querySelector('div')!

    expect(words(line)).toBe('The save was refused.')
    expect(line.getAttribute('role')).toBe('alert')
    expect(line.tabIndex).toBe(-1)
    expect(line.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true')
  })
})
