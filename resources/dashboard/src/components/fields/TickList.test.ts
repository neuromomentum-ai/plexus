import { expect, it } from 'vitest'
import { h, ref } from 'vue'
import { boxes, mountsApps } from '../../testing'
import TickList from './TickList.vue'

const { mount } = mountsApps()

// Fails without: the focus on the first refused row of the list, and on the first row where none is refused.
it.each([
  [['search', 'write'], 1],
  [undefined, 0],
])('takes the focus to a box, refused: %j', (refused, at) => {
  const list = ref<InstanceType<typeof TickList> | null>(null)
  const rows = ['mail', 'search', 'write'].map((name) => ({ value: name, name }))
  const { root } = mount({ render: () => h(TickList, { ref: list, legend: 'Tools', rows, ticked: [], refused }) })
  list.value!.focus()

  expect(document.activeElement).toBe(boxes(root)[at])
})
