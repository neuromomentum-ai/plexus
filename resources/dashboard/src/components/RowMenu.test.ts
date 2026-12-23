import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import RowMenu from './RowMenu.vue'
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
