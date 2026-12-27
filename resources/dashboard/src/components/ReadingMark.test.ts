import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import ReadingMark from './ReadingMark.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('ReadingMark', () => {
  // Fails without: the moving 16 px PlexusMark before the slot's span in ReadingMark.
  it('the small mark stands before the words', () => {
    const { root } = mount({ render: () => h(ReadingMark, null, () => 'Reading the graph…') })
    const [mark, words] = [root.querySelector('svg.plexus-mark')!, root.querySelector('svg + span')!]

    expect(mark.getAttribute('width')).toBe('16')
    expect([words.textContent, root.textContent]).toEqual(['Reading the graph…', 'Reading the graph…'])
  })
})
