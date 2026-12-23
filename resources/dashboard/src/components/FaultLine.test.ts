import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import FaultLine from './FaultLine.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

describe('FaultLine', () => {
  // Fails without: the sentence loses its triangle, or the id and role the place gives it do not reach the line.
  it('draws the words with the triangle and the id and role it is given', async () => {
    const { root } = mount({ render: () => h(FaultLine, { id: 'x-fault', role: 'alert' }, () => 'Say why.') })
    await nextTick()
    const line = root.querySelector('p')!

    expect(words(line)).toBe('Say why.')
    expect(line.id).toBe('x-fault')
    expect(line.getAttribute('role')).toBe('alert')
    expect(line.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true')
  })
})
