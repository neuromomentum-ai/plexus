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
  })
})
