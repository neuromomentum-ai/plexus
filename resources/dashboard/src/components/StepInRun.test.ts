// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps, words } from '../testing'
import type { RunStep } from '../types'
import StepInRun from './StepInRun.vue'

const { mount } = mountsApps()
const NONE = { given: 'Nothing recorded.', returned: 'Nothing recorded.' }
const step = { sequence: 4, input: { week: 50 }, output: { rows: 12 } } as unknown as RunStep

const mounted = (plays: number, line: string | null) => mount({ render: () => h(StepInRun, { run: 412, step, plays, line, none: NONE }) }).root

describe('StepInRun', () => {
  // Fails without: the box of a played step in the editor's panel, read with the viewer of a value.
  it('shows what the step was given and what it returned in that run', () => {
    const box = mounted(3, 'Step 4, left by out after 12 ms')

    expect(words(box.querySelector('h3'))).toBe('In run 412')
    expect(words(box)).toContain('Step 4, left by out after 12 ms')
    expect(words(box)).toContain('The last of 3 plays.')
    expect([...box.querySelectorAll('h3')].map(words).slice(1)).toEqual(['What the node was given', 'What it returned'])
    expect(words(box)).toContain('week')
    expect(words(box)).toContain('rows')
    expect(words(mounted(1, null))).not.toContain('plays.')
  })
})
