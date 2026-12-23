import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import RefusedSummary from './RefusedSummary.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('RefusedSummary', () => {
  // Fails without: the labelled alert, its listed items, the read-again button and the exposed focus of a refused save.
  it('draws the refusal, emits readAgain from its button and focuses its box', async () => {
    const summary = ref<InstanceType<typeof RefusedSummary> | null>(null)
    let again = 0
    const { root } = mount({
      render: () =>
        h(
          RefusedSummary,
          { ref: summary, headingId: 'x-refused', heading: 'Not saved', alert: 'Refused.', intro: 'Set these', listed: true, again: 'Read again', onReadAgain: () => again++ },
          () => h('li', 'One fault'),
        ),
    })
    await nextTick()
    const box = root.querySelector('div')!

    expect(box.getAttribute('role')).toBe('alert')
    expect(box.getAttribute('aria-labelledby')).toBe('x-refused')
    expect(root.querySelector('h2#x-refused')!.textContent).toBe('Not saved')
    expect(root.querySelector('ul li')!.textContent).toBe('One fault')

    root.querySelector('button')!.click()
    summary.value!.focus()

    expect(again).toBe(1)
    expect(document.activeElement).toBe(box)
  })
})
