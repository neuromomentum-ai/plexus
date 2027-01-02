// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps, words } from '../testing'
import type { RunStep } from '../types'
import StepValues from './StepValues.vue'

const { mount } = mountsApps()
const NONE = { given: 'Written when the step ends.', returned: 'Nothing yet.' }

describe('StepValues', () => {
  // Fails without: the two boxes of a step as one piece, with the sentence of a step that holds none.
  it('draws the two boxes, each with its sentence where the step holds no value', () => {
    const step = { sequence: 3, input: null, output: null } as RunStep
    const { root } = mount({ render: () => h(StepValues, { step, none: NONE }) })

    expect([...root.querySelectorAll('h3')].map(words)).toEqual(['What the node was given', 'What it returned'])
    expect(words(root)).toContain(NONE.given)
    expect(words(root)).toContain(NONE.returned)
    expect(words(root)).not.toContain('Tools it called')
  })

  const call = { name: 'look_up', arguments: null, result: null, failed: false, refused: null, cost_usd: null, duration_ms: 5, most_calls: null }

  // Fails without: the calls of an agent's step over the two boxes.
  it('lists the tools an agent called over what it was given', () => {
    const step = { sequence: 3, type: 'agent', input: null, output: null, tools: [call] } as unknown as RunStep
    const { root } = mount({ render: () => h(StepValues, { step, none: NONE }) })

    expect([...root.querySelectorAll('h3')].map(words)).toEqual(['Tools it called', 'What the node was given', 'What it returned'])
  })

  // Fails without: a tool step, which is its one call, with no list, and the sentence of one an evaluation answered.
  it('draws no list for a tool step, and says where an evaluation did not call it', () => {
    const made = (refused: string | null): string => {
      const step = { sequence: 3, type: 'tool', input: null, output: null, tools: [{ ...call, refused }] } as unknown as RunStep

      return words(mount({ render: () => h(StepValues, { step, none: NONE }) }).root)
    }

    expect(made(null)).toMatch(/^What the node was given/)
    expect(made('limit')).toMatch(/^What the node was given/)
    expect(made('evaluation')).toMatch(/^Not called in this evaluation\. The step was given the text set for the tool on the page Tools\./)
  })
})
