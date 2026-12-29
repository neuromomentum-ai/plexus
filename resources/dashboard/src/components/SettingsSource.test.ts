import { expect, it } from 'vitest'
import { h } from 'vue'
import SettingsSource from './SettingsSource.vue'
import { mountsApps, press } from '../testing'

const { mount } = mountsApps()

// Fails without: a button drawn where there is nothing to go back to.
it('draws the chip alone where no words for going back are given', () => {
  const { root } = mount({ render: () => h(SettingsSource, { source: { text: 'config', here: false }, back: null }) })

  expect(root.firstElementChild!.textContent).toBe('config')
  expect(root.querySelector('button')).toBeNull()
})

// Fails without: the button back to the config drawn under other words, or its press not said.
it('draws the button with its words beside the chip and says when it is pressed', async () => {
  let pressed = 0
  const { root } = mount({ render: () => h(SettingsSource, { source: { text: 'Set here', here: true }, back: 'Back to config (90)', onBack: () => pressed++ }) })
  const [chip, button] = root.firstElementChild!.children

  expect(chip!.textContent).toBe('Set here')
  expect(button!.textContent!.trim()).toBe('Back to config (90)')
  await press(root, 'Back to config (90)')
  expect(pressed).toBe(1)
})
