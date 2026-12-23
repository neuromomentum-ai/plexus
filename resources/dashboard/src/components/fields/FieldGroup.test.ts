import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import FieldGroup from './FieldGroup.vue'
import { mountsApps } from '../../testing'

const { mount } = mountsApps()

async function shown(props: Record<string, unknown>): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(FieldGroup, { id: 'item', label: 'Item', describedBy: '', ...props }, { default: () => h('i', { id: 'body' }) }) })
  await nextTick()

  return root
}

describe('FieldGroup', () => {
  // Fails without: a group of controls with no name, or one named by something other than its label.
  it('names the group by its label and holds the body', async () => {
    const root = await shown({})
    const group = root.querySelector<HTMLElement>('[role="group"]')!

    expect(group.id).toBe('item')
    expect(group.getAttribute('aria-labelledby')).toBe('item-label')
    expect(root.querySelector('#item-label')!.textContent).toBe('Item')
    expect(group.querySelector('#body')).not.toBeNull()
  })

  // Fails without: help drawn with no id to point at, or a group described by nothing when it has a description.
  it('draws the help and points the group at what describes it', async () => {
    const root = await shown({ help: 'Say it.', describedBy: 'item-help' })
    const group = root.querySelector('[role="group"]')!

    expect(root.querySelector('#item-help')!.textContent).toBe('Say it.')
    expect(group.getAttribute('aria-describedby')).toBe('item-help')
  })

  // Fails without: an empty help line drawn, or an empty aria-describedby left on a group nothing describes.
  it('draws no help line and no description when it has none', async () => {
    const root = await shown({ help: null })
    const group = root.querySelector('[role="group"]')!

    expect(root.querySelector('#item-help')).toBeNull()
    expect(group.hasAttribute('aria-describedby')).toBe(false)
  })
})
