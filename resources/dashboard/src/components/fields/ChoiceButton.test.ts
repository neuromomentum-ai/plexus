import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import ChoiceButton from './ChoiceButton.vue'
import { mountsApps } from '../../testing'

const { mount } = mountsApps()

describe('ChoiceButton', () => {
  // Fails without: the button does not name its label and shown text, offer the dialog list, or point at the list only while it is open.
  it('draws the button that opens a list, pointing at the list while it is open', async () => {
    const open = ref(false)
    const { root } = mount({ render: () => h(ChoiceButton, { id: 'pick', open: open.value, describedBy: 'pick-note' }, () => 'Shown') })
    await nextTick()
    const button = root.querySelector('button')!

    expect(button.id).toBe('pick')
    expect(button.type).toBe('button')
    expect(button.getAttribute('aria-labelledby')).toBe('pick-label pick-shown')
    expect(button.getAttribute('aria-describedby')).toBe('pick-note')
    expect(button.getAttribute('aria-haspopup')).toBe('dialog')
    expect(button.getAttribute('aria-expanded')).toBe('false')
    expect(button.hasAttribute('aria-controls')).toBe(false)
    expect(button.textContent).toBe('Shown')

    open.value = true
    await nextTick()

    expect(button.getAttribute('aria-expanded')).toBe('true')
    expect(button.getAttribute('aria-controls')).toBe('pick-values')
  })

  // Fails without: a refused value does not turn the border red, or says itself invalid where the caller did not ask, or is not said where it did.
  it('turns the border red when refused and says invalid only when asked to', async () => {
    const plain = mount({ render: () => h(ChoiceButton, { id: 'a', open: false, describedBy: '', refused: true }) })
    const said = mount({ render: () => h(ChoiceButton, { id: 'b', open: false, describedBy: '', refused: true, invalid: true }) })
    const fine = mount({ render: () => h(ChoiceButton, { id: 'c', open: false, describedBy: '', invalid: true }) })
    await nextTick()
    const buttons = [plain, said, fine].map((one) => one.root.querySelector('button')!)

    expect(buttons.map((button) => button.classList.contains('border-fail'))).toEqual([true, true, false])
    expect(buttons.map((button) => button.getAttribute('aria-invalid'))).toEqual([null, 'true', null])
  })

  // Fails without: a disabled field can still be pressed, or the press and the click are not told to the caller.
  it('says the press and the click, and does not when disabled', async () => {
    const heard: string[] = []
    const props = { id: 'pick', open: false, describedBy: '', onPress: () => heard.push('press'), onToggle: () => heard.push('toggle') }
    const live = mount({ render: () => h(ChoiceButton, props) })
    const off = mount({ render: () => h(ChoiceButton, { ...props, disabled: true }) })
    await nextTick()
    const button = live.root.querySelector('button')!

    button.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
    button.click()
    off.root.querySelector('button')!.click()

    expect(heard).toEqual(['press', 'toggle'])
    expect(off.root.querySelector('button')!.disabled).toBe(true)
  })

  // Fails without: the caller cannot give the focus back to the button when the list closes.
  it('gives the focus to its button when asked', async () => {
    let box: { focus(): void } | null = null
    const { root } = mount({ render: () => h(ChoiceButton, { id: 'pick', open: false, describedBy: '', ref: (instance) => { box = instance as { focus(): void } | null } }) })
    await nextTick()

    box!.focus()

    expect(document.activeElement).toBe(root.querySelector('button'))
  })
})
