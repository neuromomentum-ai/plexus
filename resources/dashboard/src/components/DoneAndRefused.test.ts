import { expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import DoneAndRefused from './DoneAndRefused.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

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
