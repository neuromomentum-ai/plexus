import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import WarnLine from './WarnLine.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

describe('WarnLine', () => {
  // Fails without: the warn colour and the dot before the words of a warning line, and the muted colour with no dot otherwise.
  it('draws a dot and the warn colour for a warning and the muted colour for a plain line', async () => {
    const { root } = mount({
      render: () => h('div', [h(WarnLine, { warn: true }, () => 'Not found.'), h(WarnLine, { warn: false }, () => 'Held.')]),
    })
    await nextTick()
    const [warning, plain] = [...root.querySelectorAll('p')]

    expect(warning!.classList.contains('text-warn-ink')).toBe(true)
    expect(warning!.querySelector('svg')).not.toBeNull()
    expect(words(warning!)).toBe('Not found.')
    expect(plain!.classList.contains('text-muted')).toBe(true)
    expect(plain!.querySelector('svg')).toBeNull()
  })

  // Fails without: the wrap prop puts the break-anywhere class on the paragraph for a field's line, and a node's line stays without it.
  it('adds the break-anywhere class to the paragraph only when asked', async () => {
    const { root } = mount({
      render: () => h('div', [h(WarnLine, { warn: true, wrap: true }, () => 'Changed.'), h(WarnLine, { warn: true }, () => 'Held.')]),
    })
    await nextTick()
    const [wrapped, plain] = [...root.querySelectorAll('p')]

    expect(wrapped!.classList.contains('[overflow-wrap:anywhere]')).toBe(true)
    expect(plain!.classList.contains('[overflow-wrap:anywhere]')).toBe(false)
  })
})
