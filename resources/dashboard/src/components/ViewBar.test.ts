import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { button, mountsApps, press } from '../testing'
import ViewBar from './ViewBar.vue'

const { mount } = mountsApps()

function draw() {
  const said: string[] = []
  const tell = (what: string) => () => said.push(what)
  const { root } = mount({
    render: () =>
      h(ViewBar, { percent: 80, onZoomOut: tell('out'), onWhole: tell('whole'), onZoomIn: tell('in'), onFit: tell('fit') }, () => h('button', { type: 'button' }, 'Tidy up')),
  })

  return { root, said }
}

describe('ViewBar', () => {
  // Fails without: each of the view's four buttons telling the drawing its own press, and the page's button after them in the bar.
  it('tells which of its buttons was pressed and holds what the page adds after them', async () => {
    const { root, said } = draw()

    for (const name of ['Zoom out', '80%, zoom to 100%', 'Zoom in', 'Fit to view']) {
      await press(root, name)
    }

    expect(said).toEqual(['out', 'whole', 'in', 'fit'])
    expect([...root.querySelectorAll('[aria-label="View"] button')].at(-1)).toBe(button(root, 'Tidy up'))
  })

  // Fails without: the arrows walking the bar's buttons, the page's own among them.
  it('moves from its last button to the one the page added on the right arrow', () => {
    const { root } = draw()
    const fit = button(root, 'Fit to view')
    fit.focus()
    fit.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }))

    expect(document.activeElement).toBe(button(root, 'Tidy up'))
  })
})
