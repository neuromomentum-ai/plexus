import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import RefusedSummary from './RefusedSummary.vue'
import { mountsApps, words } from '../testing'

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

  // Fails without: an empty heading, or a label that names none, where the refusal has no heading; or a box that is then no alert and takes no focus.
  it('stands without a heading as an alert that takes the focus', async () => {
    const summary = ref<InstanceType<typeof RefusedSummary> | null>(null)
    const { root } = mount({ render: () => h(RefusedSummary, { ref: summary, headingId: 'x-refused', heading: null, alert: 'No answer came.', intro: null, listed: false, again: null }) })
    await nextTick()
    const box = root.querySelector('[role="alert"]')!

    expect(box.hasAttribute('aria-labelledby')).toBe(false)
    expect(root.querySelector('h2')).toBeNull()
    expect(words(box)).toBe('No answer came.')

    summary.value!.focus()

    expect(document.activeElement).toBe(box)
  })
})
