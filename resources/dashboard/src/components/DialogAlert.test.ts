import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import DialogAlert from './DialogAlert.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('DialogAlert', () => {
  // Fails without: the exposed focus, so a dialog's refusal is drawn but the focus never reaches it.
  it('draws the words as a focusable alert, and its exposed focus lands on that div', async () => {
    const alert = ref<InstanceType<typeof DialogAlert> | null>(null)
    const { root } = mount({ render: () => h(DialogAlert, { ref: alert }, () => 'The key was refused.') })
    await nextTick()
    const line = root.querySelector('div')!

    expect(line.textContent).toBe('The key was refused.')
    expect(line.getAttribute('role')).toBe('alert')
    expect(line.tabIndex).toBe(-1)

    alert.value!.focus()

    expect(document.activeElement).toBe(line)
  })
})
