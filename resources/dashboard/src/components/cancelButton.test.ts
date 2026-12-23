import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './cancelButton'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('useDialogFoot', () => {
  // Fails without: the foot ref a dialog binds to its DialogFoot and the cancel button it reads from it, which is null before the foot is drawn.
  it('reads the cancel button of the foot it is bound to', async () => {
    let cancelButton!: () => HTMLButtonElement | null
    const Host = defineComponent({
      setup() {
        const used = useDialogFoot()
        cancelButton = used.cancelButton
        return () => h(DialogFoot, { ref: used.foot, cancel: 'Close' })
      },
    })
    const { root } = mount(Host)

    await nextTick()

    expect(cancelButton()).toBe(root.querySelector('button'))
  })
})
