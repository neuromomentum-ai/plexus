import { afterEach, describe, expect, it } from 'vitest'
import { effectScope, nextTick, reactive, type EffectScope } from 'vue'
import { useHeadMenu } from './headMenu'

let scope: EffectScope

afterEach(() => {
  scope.stop()
  document.body.innerHTML = ''
})

/** A head's menu on the page `/flows`, beside its button and a link of the head, which has the focus. */
function menuOn() {
  const route = reactive({ fullPath: '/flows' })
  const button = document.createElement('button')
  const link = document.createElement('a')
  link.href = '/flows'
  document.body.append(button, link)
  link.focus()
  scope = effectScope()

  return { route, button, link, menu: scope.run(() => useHeadMenu(route))! }
}

const key = (name: string) => new KeyboardEvent('keydown', { key: name })

describe('useHeadMenu', () => {
  it('starts closed, and toggle opens and closes it', () => {
    // Fails without: toggle().
    const { menu } = menuOn()
    expect(menu.open.value).toBe(false)

    menu.toggle()
    expect(menu.open.value).toBe(true)

    menu.toggle()
    expect(menu.open.value).toBe(false)
  })

  it('closes at any change of the address', async () => {
    // Fails without: the address watched.
    const { route, menu } = menuOn()
    menu.toggle()

    route.fullPath = '/flows?page=2'
    await nextTick()

    expect(menu.open.value).toBe(false)
  })

  it('closes on Escape, with the focus put on the button', () => {
    // Fails without: onKeydown().
    const { button, menu } = menuOn()
    menu.toggle()

    menu.onKeydown(key('Escape'), button)

    expect(menu.open.value).toBe(false)
    expect(document.activeElement).toBe(button)
  })

  it('leaves the focus where it is on Escape while closed, and on another key', () => {
    // Fails without: the two conditions of onKeydown().
    const { button, link, menu } = menuOn()

    menu.onKeydown(key('Escape'), button)
    expect(menu.open.value).toBe(false)
    expect(document.activeElement).toBe(link)

    menu.toggle()
    menu.onKeydown(key('Tab'), button)
    expect(menu.open.value).toBe(true)
    expect(document.activeElement).toBe(link)
  })
})
