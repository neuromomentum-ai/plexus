import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import ChangedValues from './ChangedValues.vue'
import { buttons, mountsApps, press } from '../testing'

const { mount } = mountsApps()

const value = { name: 'prompt', of: 'prompt of write', note: null, was: 'a'.repeat(250), was_set: true, now: 'b'.repeat(250), now_set: true }

describe('ChangedValues', () => {
  // Fails without: each side's tint on its long text, and one unfolding for the table and the list.
  it('tints a long text by its side and unfolds that side in the table and in the list', async () => {
    const { root } = mount({
      render: () => h(ChangedValues, { title: 'Changed', from: { id: 1, number: 1, hash: 'aaaa' }, to: { id: 2, number: 2, hash: 'bbbb' }, values: [value] }),
    })
    const tinted = (tint: string) => [...root.querySelectorAll(`.${tint}`)].map((box) => box.textContent!.trim()[0])

    expect(tinted('bg-fail-tint')).toEqual(['a', 'a'])
    expect(tinted('bg-pass-tint')).toEqual(['b', 'b'])

    await press(root, 'Show all 250 characters')

    expect(buttons(root, 'Show less')).toHaveLength(2)
    expect([...root.querySelectorAll('[role="group"][aria-label="prompt of write, version 1"]')]).toHaveLength(2)
    expect(buttons(root, 'Show all 250 characters')).toHaveLength(2)
  })
})
