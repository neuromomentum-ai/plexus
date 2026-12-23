import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import ModalDialog from './ModalDialog.vue'
import { useModal, type Modal } from './modal'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('ModalDialog', () => {
  // Fails without: the modal's `dialog` ref pointing at the dialog ModalDialog draws, so show() has nothing to open and close() nothing to close.
  it('is the dialog the modal opens and closes, and draws its contents only while it is shown', async () => {
    let modal: Modal | null = null
    const { root } = mount({
      setup() {
        modal = useModal()

        return () => h(ModalDialog, { modal: modal!, labelledBy: 'title', describedBy: 'text', class: 'sample' }, () => h('p', { id: 'title' }, 'Hello'))
      },
    })
    const dialog = root.querySelector('dialog')!

    expect(dialog.open).toBe(false)
    expect(dialog.querySelector('p')).toBeNull()
    expect(dialog.getAttribute('aria-labelledby')).toBe('title')
    expect(dialog.getAttribute('aria-describedby')).toBe('text')
    expect(dialog.classList.contains('sample')).toBe(true)
    expect(modal!.dialog.value).toBe(dialog)

    await modal!.show(() => null)

    expect(dialog.open).toBe(true)
    expect(dialog.querySelector('p')?.textContent).toBe('Hello')

    modal!.close()
    await nextTick()

    expect(dialog.open).toBe(false)
    expect(modal!.shown.value).toBe(false)
    expect(dialog.querySelector('p')).toBeNull()
  })
})
