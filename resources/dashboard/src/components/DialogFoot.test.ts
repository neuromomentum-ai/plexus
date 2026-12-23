import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './dialogFoot'
import { mountsApps, words } from '../testing'
import { secondaryButtonClass } from '../style'

const { mount } = mountsApps()

describe('DialogFoot', () => {
  // Fails without: the row of the foot, the cancel button with its word and class, and the action in the slot after it.
  it('draws the cancel button first and the action after it', async () => {
    const { root } = mount({ render: () => h(DialogFoot, { cancel: 'Close' }, () => h('button', { type: 'submit' }, 'Go')) })
    await nextTick()
    const foot = root.firstElementChild!
    const [cancel, action] = [...foot.querySelectorAll('button')]

    expect(foot.className).toBe('flex flex-wrap justify-end gap-2')
    expect(cancel!.type).toBe('button')
    expect(words(cancel)).toBe('Close')
    expect(cancel!.className).toBe(secondaryButtonClass)
    expect(words(action)).toBe('Go')
  })

  // Fails without: the cancel button aria-disabled only while `disabled` holds, and the cancel emit.
  it('says aria-disabled only while disabled and emits cancel on a press', async () => {
    let cancels = 0
    const idle = mount({ render: () => h(DialogFoot, { cancel: 'Cancel', onCancel: () => cancels++ }) })
    const held = mount({ render: () => h(DialogFoot, { cancel: 'Cancel', disabled: true }) })
    await nextTick()

    expect(idle.root.querySelector('button')!.hasAttribute('aria-disabled')).toBe(false)
    expect(held.root.querySelector('button')!.getAttribute('aria-disabled')).toBe('true')

    idle.root.querySelector('button')!.click()

    expect(cancels).toBe(1)
  })

  // Fails without: `button` exposed as the cancel button element, which a dialog hands to modal.show() to focus.
  it('exposes the cancel button element', async () => {
    const foot = ref<InstanceType<typeof DialogFoot> | null>(null)
    const { root } = mount({ render: () => h(DialogFoot, { ref: foot, cancel: 'Cancel' }) })
    await nextTick()

    expect(foot.value!.button).toBe(root.querySelector('button'))
  })
})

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
