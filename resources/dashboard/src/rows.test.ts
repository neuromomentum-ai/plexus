import { expect, it } from 'vitest'
import { createApp, h } from 'vue'
import { flowChoices, keepsFocus } from './rows'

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

// Fails without: a flow that the address names and the list lacks is not among the choices, so the filter shows another flow than the one it filters by.
it('offers the flows by slug and name, and a chosen slug the list lacks under its slug, once', () => {
  const flows = [{ slug: 'answering', name: 'Answering' }]

  expect(flowChoices(flows, '')).toEqual([{ slug: 'answering', name: 'Answering' }])
  expect(flowChoices(flows, 'answering')).toEqual([{ slug: 'answering', name: 'Answering' }])
  expect(flowChoices(flows, 'gone')).toEqual([{ slug: 'answering', name: 'Answering' }, { slug: 'gone', name: 'gone' }])
  expect(flowChoices([], 'gone')).toEqual([{ slug: 'gone', name: 'gone' }])
})
