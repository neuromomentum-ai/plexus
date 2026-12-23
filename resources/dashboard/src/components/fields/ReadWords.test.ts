import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import ReadWords from './ReadWords.vue'
import { mountsApps } from '../../testing'

const { mount } = mountsApps()

describe('ReadWords', () => {
  // Fails without: a field read as words shown without its label, or with its line breaks run together.
  it('draws the label and the words, keeping the words line breaks', async () => {
    const { root } = mount({ render: () => h(ReadWords, { label: 'Notes', text: 'one\ntwo' }) })
    await nextTick()

    expect(root.querySelector('span')!.textContent).toBe('Notes')
    const words = root.querySelector('p')!
    expect(words.textContent).toBe('one\ntwo')
    expect(words.classList.contains('whitespace-pre-wrap')).toBe(true)
  })
})
