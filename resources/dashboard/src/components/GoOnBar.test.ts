import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { button, mountsApps, press } from '../testing'
import GoOnBar from './GoOnBar.vue'

const { mount } = mountsApps()

function draw(why: string | null) {
  const goOn = vi.fn()
  const { root } = mount({ render: () => h(GoOnBar, { chosen: 3, why, notice: null, onGoOn: goOn }) })

  return { root, goOn }
}

describe('GoOnBar', () => {
  // Fails without: the count, and the button that asks.
  it('says how many are chosen and asks to send them', async () => {
    const { root, goOn } = draw(null)
    await press(root, 'Go on')

    expect(root.textContent).toContain('3 chosen')
    expect(goOn).toHaveBeenCalledOnce()
  })

  // Fails without: the button kept off with its reason, which a screen reader hears as its description.
  it('keeps the button off with the reason beside it', async () => {
    const { root, goOn } = draw('No queue.')
    await press(root, 'Go on')
    const off = button(root, 'Go on')

    expect(off.getAttribute('aria-disabled')).toBe('true')
    expect(root.querySelector(`#${off.getAttribute('aria-describedby')}`)!.textContent).toBe('No queue.')
    expect(goOn).not.toHaveBeenCalled()
  })
})
