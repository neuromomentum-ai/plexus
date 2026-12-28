import { describe, expect, it } from 'vitest'
import { h, ref, shallowReactive, type Component } from 'vue'
import type { CheckForm } from '../../cases/checks'
import { portedNode } from '../../graph/testing'
import { mountsApps, settle, type } from '../../testing'
import type { Field } from '../../types'
import CheckOptions from '../CheckOptions.vue'
import JudgeModel from '../JudgeModel.vue'
import { nodeForm } from '../testing'
import GroupField from './GroupField.vue'
import RowsField from './RowsField.vue'
import { provideUnsent, type Unsent } from './unsent'

const { mount } = mountsApps()

const number = (key: string): Field => ({ key, label: key, kind: 'number' })
const model: Field = { key: 'model', label: 'Model', kind: 'choice', options: 'models' }
const registry = {
  nodes: [],
  models: ['m'],
  providers: [],
  model_details: [{ model: 'm', provider: null, temperature: 2, by_sdk: false, off: false }],
  model_settings: ['top_k', 'seed'].map((key) => ({ key, label: key, kind: 'number', path: [key], models: ['m'], max: 10 })),
  guards: ['limit'],
  guard_details: [{ name: 'limit', requires: [], validates: false, fields: [number('least'), number('most')] }],
}
const context = { registry: null, knowledge: [], skills: [], graph: { nodes: [] } }
const holder = { id: 'x', describedBy: '', context }

/** A form as its page holds it: what it sends is given back to it once it is drawn again. */
function held<T>(component: Component, prop: string, first: T, more: Record<string, unknown>, event = 'onUpdate', map?: Unsent): { root: HTMLElement; now: () => T } {
  const state = shallowReactive<{ now: T }>({ now: first })
  const unsent = ref<Unsent>(map ?? new Map())
  const { root } = mount({
    setup() {
      provideUnsent(unsent)

      return () => h(component, { ...more, [prop]: state.now, [event]: (next: T) => (state.now = next) })
    },
  })

  return { root, now: () => state.now }
}

/** A node's form, which is given its node and sends its settings. */
function nodeHeld(type: string, config: Record<string, unknown>, form: Field[], unsent?: Unsent): { root: HTMLElement; now: () => Record<string, unknown> } {
  const node = shallowReactive({ now: { ...portedNode('a', type, []), config } })
  const { root } = mount({
    render: () => nodeForm(node.now, unsent, { form, registry, onChange: (next: Record<string, unknown>) => (node.now = { ...node.now, config: next }) }),
  })

  return { root, now: () => node.now.config }
}

const agent = { model: 'm' }
const check: CheckForm = { use: 'length', options: {}, read: {} } as unknown as CheckForm
const said = { name: 'length', requires: [], validates: true, fields: [number('least'), number('most')] }

describe('two changes made before the form is drawn again', () => {
  // Fails without: the second change made from what the first left, so it writes the settings of before over the first.
  it.each<[string, () => { root: HTMLElement; now: () => unknown }, unknown]>([
    ['a field and a setting of the model of a node', () => nodeHeld('agent', agent, [number('retries'), model]), { model: 'm', retries: 1, options: { seed: 2 } }],
    ["two options of a node's guard", () => nodeHeld('guard', { use: 'limit' }, [{ key: 'on', label: 'On', kind: 'toggle' }]), { use: 'limit', least: 1, most: 2 }],
    ['two fields of a group', () => held(GroupField, 'value', {}, { ...holder, field: { key: 'g', label: 'G', kind: 'group', fields: [number('least'), number('most')] } }), { least: 1, most: 2 }],
    ['two fields of an item', () => held(RowsField, 'value', [{}], { ...holder, field: { key: 'g', label: 'G', kind: 'rows', fields: [number('least'), number('most')] } }), [{ least: 1, most: 2 }]],
    ['two options of a check', () => held(CheckOptions, 'check', check, { said, graph: null, number: null, id: 'x', faults: {} }), { options: { least: 1, most: 2 } }],
    ["a field and a setting of a judge's model", () => held(JudgeModel, 'model', agent, { fields: [model, number('max_tokens')], registry, id: 'x', faults: {} }), { model: 'm', max_tokens: 1, options: { seed: 2 } }],
  ])('both stand: %s', async (_, draw, after) => {
    const { root, now } = draw()
    await settle()
    const numbers = [...root.querySelectorAll<HTMLInputElement>('input[type="number"]')]

    void type(numbers[0]!, '1')
    void type(numbers.at(-1)!, '2')
    await settle()

    expect(now()).toMatchObject(after as object)
  })

  // Fails without: two kept numbers of one model that both fit by now both sent; the box of each showed its number, and the settings held one.
  it.each<[string, (unsent: Unsent) => { now: () => unknown }, (key: string) => string]>([
    ['a node', (unsent) => nodeHeld('agent', agent, [model], unsent), (key) => `a model-settings--setting-${key}`],
    ['a judge', (unsent) => held(JudgeModel, 'model', agent, { fields: [model], registry, id: 'judge', faults: {} }, 'onUpdate', unsent), (key) => `judge-settings--setting-${key}`],
  ])('both stand: the kept numbers of the model of %s', async (_, draw, key) => {
    const unsent: Unsent = new Map([[key('top_k'), '9'], [key('seed'), '8']])
    const { now } = draw(unsent)
    await settle()

    expect(now()).toEqual({ model: 'm', options: { top_k: 9, seed: 8 } })
    expect(unsent.size).toBe(0)
  })
})
