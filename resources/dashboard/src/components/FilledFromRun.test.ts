import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import FilledFromRun from './FilledFromRun.vue'
import { mountsApps, words } from '../testing'
import type { RunFill } from '../cases/fromRun'

const { mount } = mountsApps()

const from = { run: { id: 812, started_at: '2026-12-13T12:31:00Z', version: 7 }, before: 0, handled: ['fetch', 'sum'], skipped: [['In this run the step ', { code: 'cut' }, ' was skipped.']] } as RunFill

describe('FilledFromRun', () => {
  // Fails without: a step the run went on from is not said, or the note stands in more than one box.
  it('gives each step it went on from a line of its own', () => {
    const { root } = mount({ render: () => h(FilledFromRun, { from }) })
    const notes = root.querySelectorAll('[role="note"]')

    expect(notes).toHaveLength(1)
    expect([...notes[0]!.querySelectorAll('p > span.block')].map(words)).toEqual([
      'In this run the step fetch failed and the run went on by its port error.',
      'In this run the step sum failed and the run went on by its port error.',
      'In this run the step cut was skipped.',
    ])
    expect([...notes[0]!.querySelectorAll('code')].map(words)).toEqual(['fetch', 'error', 'sum', 'error', 'cut'])
  })
})
