import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import FoldSummary from './FoldSummary.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

describe('FoldSummary', () => {
  // Fails without: one mark for a fold the browser keeps.
  it('is the summary of its details, the chevron before its words', () => {
    const { root } = mount({ render: () => h('details', [h(FoldSummary, { id: 'held' }, () => '1 problem')]) })
    const summaries = root.querySelectorAll('details > summary')

    expect(summaries).toHaveLength(1)
    expect(words(summaries[0]!)).toBe('1 problem')
    expect(summaries[0]!.firstElementChild?.tagName.toLowerCase()).toBe('svg')
    expect(summaries[0]!.id).toBe('held')
  })
})
