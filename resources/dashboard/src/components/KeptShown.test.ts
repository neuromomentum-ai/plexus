import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import KeptShown from './KeptShown.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

describe('KeptShown', () => {
  // Fails without: the heading, the sentence that nothing is typed, and the held edits as indented JSON in a block that can be focused.
  it('draws the heading, the note and the edits as focusable indented JSON', async () => {
    const { root } = mount({ render: () => h(KeptShown, { held: { name: 'Edited', list: [1] } }) })
    await nextTick()
    const block = root.querySelector('pre')!

    expect(words(root)).toContain('The edits, as they were kept')
    expect(words(root)).toContain('Shown to be read and copied. Nothing here is typed.')
    expect(block.textContent).toBe(JSON.stringify({ name: 'Edited', list: [1] }, null, 2))
    expect(block.getAttribute('tabindex')).toBe('0')
    expect(root.querySelector('textarea, input')).toBeNull()
  })

  // Fails without: a long value is shown whole, with no Show all button cutting it.
  it('shows a long value whole', async () => {
    const { root } = mount({ render: () => h(KeptShown, { held: { text: 'x'.repeat(5000) } }) })
    await nextTick()

    expect(root.querySelector('pre')!.textContent).toContain('x'.repeat(5000))
    expect(root.querySelector('button')).toBeNull()
  })
})
