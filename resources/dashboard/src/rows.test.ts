import { expect, it } from 'vitest'
import { createApp, h } from 'vue'
import { keepsFocus } from './rows'

// Fails without: the box's hold kept to a focus that went to nothing. jsdom draws nothing, so an element there is always as one the width hides.
it('keepsFocus gives the box the focus its content lost to nothing, and takes none that went to another element', () => {
  const root = document.createElement('div')
  document.body.append(root)
  createApp({ render: () => [h('section', keepsFocus, [h('a', { href: '#' })]), h('button')] }).mount(root)
  const [box, link, button] = ['section', 'a', 'button'].map((tag) => root.querySelector<HTMLElement>(tag)!) as [HTMLElement, HTMLElement, HTMLElement]

  link.focus()
  button.focus()
  expect(document.activeElement).toBe(button)

  link.focus()
  link.blur()
  expect(document.activeElement).toBe(box)
})
