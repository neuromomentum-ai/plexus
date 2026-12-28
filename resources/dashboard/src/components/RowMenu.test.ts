import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import RowMenu from './RowMenu.vue'
import RowMenuButton from './RowMenuButton.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('RowMenu', () => {
  // Fails without: the menu named by the row, one item per action of the row, and the chosen action said to the parent.
  it('draws the actions of a row as a named menu and says the one chosen', async () => {
    const chosen: string[] = []
    const opener = document.createElement('button')
    mount({
      render: () =>
        h(RowMenu, {
          menu: { at: { x: 10, y: 10 }, opener },
          row: { menu: 'Actions for the time 9:00', actions: [{ action: 'pause', word: 'Pause' }, { action: 'delete', word: 'Delete' }] },
          onChoose: (action: string) => chosen.push(action),
        }),
    })
    await nextTick()
    const menu = document.body.querySelector('[role="menu"]')!
    const items = [...menu.querySelectorAll<HTMLElement>('[role="menuitem"]')]

    expect(menu.getAttribute('aria-label')).toBe('Actions for the time 9:00')
    expect(items.map((one) => one.textContent?.trim())).toEqual(['Pause', 'Delete'])
    items[1]!.click()
    expect(chosen).toEqual(['delete'])
  })
})

describe('RowMenuButton', () => {
  // Fails without: the name and the two states taken from the parent, the parent's class kept, and the button itself handed over at a press.
  it('says its name and its states, and hands itself to the parent when pressed', async () => {
    const pressed: HTMLElement[] = []
    const [open, busy] = [ref(false), ref(false)]
    const { root } = mount({
      render: () => h(RowMenuButton, { name: 'Actions for the time 9:00', open: open.value, busy: busy.value, class: 'wide:hidden', onPress: (opener: HTMLElement) => pressed.push(opener) }),
    })
    const button = root.querySelector('button')!

    expect(button.getAttribute('aria-label')).toBe('Actions for the time 9:00')
    expect([button.getAttribute('aria-expanded'), button.hasAttribute('aria-disabled')]).toEqual(['false', false])
    expect(button.classList).toContain('wide:hidden')
    button.click()
    expect(pressed).toEqual([button])
    open.value = busy.value = true
    await nextTick()
    expect([button.getAttribute('aria-expanded'), button.getAttribute('aria-disabled')]).toEqual(['true', 'true'])
  })
})
