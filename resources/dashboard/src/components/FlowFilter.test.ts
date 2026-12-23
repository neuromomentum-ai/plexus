import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import FlowFilter from './FlowFilter.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('FlowFilter', () => {
  // Fails without: the "Any flow" choice, one option per flow, and the chosen slug written back to the model.
  it('lists any flow and each flow, and writes the chosen slug to the model', async () => {
    const flow = ref('')
    const options = [{ slug: 'news', name: 'News' }, { slug: 'mail', name: 'Mail' }]
    const { root } = mount({
      render: () => h(FlowFilter, { modelValue: flow.value, 'onUpdate:modelValue': (to?: string) => (flow.value = to ?? ''), options }),
    })
    await nextTick()
    const select = root.querySelector('select')!

    expect([...select.options].map((one) => one.textContent)).toEqual(['Any flow', 'News', 'Mail'])
    select.value = 'mail'
    select.dispatchEvent(new Event('change'))
    await nextTick()
    expect(flow.value).toBe('mail')
  })
})
