import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps } from '../testing'
import StepsFailed from './StepsFailed.vue'

const { mount } = mountsApps()

const shown = (failed_steps: number, status = 'done') => mount({ render: () => h(StepsFailed, { run: { status, failed_steps } }) }).root

describe('the mark of a run in which a step failed', () => {
  // Fails without: nothing drawn at 0.
  it('is not there when no step failed', () => {
    expect(shown(0).textContent).toBe('')
    expect(shown(0).querySelector('svg')).toBeNull()
  })

  // Fails without: the run's status asked.
  it('is not there for a run that is not done', () => {
    expect(shown(1, 'failed').textContent).toBe('')
  })

  // Fails without: the triangle, and the singular and the plural of the words.
  it.each([[1, '1 step failed'], [2, '2 steps failed']])('says of %i', (count, words) => {
    const root = shown(count)

    expect(root.textContent!.trim()).toBe(words)
    expect(root.querySelector('svg')).not.toBeNull()
  })
})
