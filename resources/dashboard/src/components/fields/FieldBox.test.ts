import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import FieldBox from './FieldBox.vue'
import { mountsApps } from '../../testing'

const { mount } = mountsApps()

describe('FieldBox', () => {
  // Fails without: a label that does not belong to the control beside it, so a click or a reader reaches nothing.
  it('ties the label to the slotted control by its id', async () => {
    const { root } = mount({ render: () => h(FieldBox, { id: 'name', label: 'Name' }, { default: () => h('input', { id: 'name' }) }) })
    await nextTick()

    const label = root.querySelector('label')!
    expect(label.textContent).toBe('Name')
    expect(label.getAttribute('for')).toBe('name')
    expect(root.querySelector('input')!.id).toBe('name')
  })
})
