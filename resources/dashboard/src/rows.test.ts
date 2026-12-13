import { expect, it } from 'vitest'
import { createApp, h } from 'vue'
import { keepsFocus } from './rows'

const frame = () => new Promise(requestAnimationFrame)

// Fails without: the box's hold kept to a focus that is nowhere a frame later. jsdom draws nothing, so an element there is always as one the width hides.
it('keepsFocus gives the box the focus its content lost to nothing, and takes none that went to another element', async () => {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({ render: () => [h('section', keepsFocus, [h('a', { href: '#' })]), h('button')] }).mount(root)
  const [box, link, button] = ['section', 'a', 'button'].map((tag) => root.querySelector<HTMLElement>(tag)!) as [HTMLElement, HTMLElement, HTMLElement]

  link.focus()
  link.blur()
  button.focus()
  await frame()
  expect(document.activeElement).toBe(button)

  link.focus()
  link.blur()
  await frame()
  expect(document.activeElement).toBe(box)
})
