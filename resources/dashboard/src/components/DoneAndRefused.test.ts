import { expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import DoneAndRefused from './DoneAndRefused.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

// Fails without: the reading drawn in the one status paragraph, in the place of what was said.
it('draws one status paragraph from the start, with the moving mark and the reading in the place of what was done', async () => {
  const line = ref<{ said: string | null; reading: string | null }>({ said: null, reading: null })
  const { root } = mount({ render: () => h(DoneAndRefused, { ...line.value, alert: null, of: '', box: null }) })
  const status = root.querySelector('[role="status"]')!

  for (const [said, reading, words, marks] of [
    [null, null, '', 0],
    ['noon is off.', null, 'noon is off.', 0],
    ['noon is off.', 'Reading…', 'Reading…', 1],
    [null, 'Reading…', 'Reading…', 1],
  ] as const) {
    line.value = { said, reading }
    await nextTick()
    expect([...root.querySelectorAll('[role="status"]')]).toEqual([status])
    expect([status.textContent, status.querySelectorAll('svg.plexus-wait[aria-hidden="true"]').length, status.classList.contains('sr-only')]).toEqual([words, marks, words === ''])
  }
})

// Fails without: the paragraph of the refusal handed to the page while it stands, for the page to focus, and none once it is gone.
it('hands the page the paragraph of the refusal while there is one', async () => {
  const alert = ref<string | null>(null)
  const box = ref<HTMLElement | null>(null)
  const { root } = mount({ render: () => h(DoneAndRefused, { said: null, alert: alert.value, of: 'Daily news', box: box.value, 'onUpdate:box': (is: HTMLElement | null) => (box.value = is) }) })
  expect(box.value).toBeNull()

  for (const sentence of ['No.', null, 'Not now.']) {
    alert.value = sentence
    await nextTick()
    expect(box.value).toBe(root.querySelector('[role="alert"]'))
  }
  box.value!.focus()
  expect(document.activeElement).toBe(box.value)
})
