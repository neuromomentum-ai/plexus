import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import type { Field, Registry } from '../types'
import { alsoStored } from './fields/values'
import JudgeModel from './JudgeModel.vue'
import { choose, mountsApps } from '../testing'

const { mount } = mountsApps()

const FIELDS: Field[] = [
  { key: 'model', label: 'Model', kind: 'choice', help: 'One of the models of Settings.', options: 'models' },
  { key: 'provider', label: 'Provider', kind: 'choice', options: 'providers' },
  { key: 'max_tokens', label: 'Max tokens', kind: 'number' },
  { key: 'timeout', label: 'Timeout, seconds', kind: 'number' },
]

const registry = (can = true): Registry =>
  ({
    models: ['claude-sonnet-5-5', 'gpt-x', 'claude-sonnet-4-5', 'no-temp'],
    providers: ['anthropic', 'openai'],
    model_details: [
      { model: 'claude-sonnet-5-5', provider: 'anthropic', temperature: 1, by_sdk: true, off: false },
      { model: 'gpt-x', provider: 'openai', temperature: 2, by_sdk: false, off: false },
      { model: 'claude-sonnet-4-5', provider: 'anthropic', temperature: 1, by_sdk: true, off: false },
      { model: 'no-temp', provider: null, temperature: null, by_sdk: false, off: false },
    ],
    model_efforts: [],
    model_settings: [],
    can: { configure: can },
  }) as unknown as Registry

async function drawn(model: Record<string, unknown>, faults: Record<string, string[]> = {}, can = true): Promise<{ root: HTMLElement; held: { model: Record<string, unknown> } }> {
  const held = reactive({ model })

  const { root } = mount({ render: () => h(JudgeModel, { model: held.model, fields: FIELDS, registry: registry(can), id: 'j', faults, onUpdate: (next: Record<string, unknown>) => (held.model = next) }) })
  await nextTick()

  return { root, held }
}

describe('JudgeModel', () => {
  // Fails without: the judge's model offers "The provider's default", which a judge cannot be left at.
  it("offers the models of Settings and no provider's default", async () => {
    const { root } = await drawn({})
    const select = root.querySelector<HTMLSelectElement>('select#j-model')!

    expect([...select.options].map((option) => option.textContent!.trim()).filter((text) => text !== '')).toEqual(['no-temp', 'claude-sonnet-5-5', 'claude-sonnet-4-5', 'gpt-x'])
    expect(select.textContent).not.toContain("The provider's default")
  })

  // Fails without: choosing a model leaves the provider of the model before it, as on a node the provider follows.
  it('sets the provider the catalog names for the model chosen', async () => {
    const { root, held } = await drawn({ model: 'gpt-x', provider: 'openai' })

    await choose(root.querySelector<HTMLSelectElement>('select#j-model')!, 'claude-sonnet-5-5')

    expect(held.model).toEqual({ model: 'claude-sonnet-5-5', provider: 'anthropic' })
  })

  // Fails without: a refused model said between its choice and the help, and named before the help to assistive technology.
  it('says a problem above the help', async () => {
    const { root } = await drawn({ model: 'gpt-x' }, { model: ['model must be one of Settings'] })
    const said = root.querySelector('#j-model')!.getAttribute('aria-describedby')!.split(' ').map((id) => document.getElementById(id)!)

    expect(said.map((one) => one.textContent!.trim())).toEqual(['model must be one of Settings', 'One of the models of Settings.'])
    expect(said[0]!.compareDocumentPosition(said[1]!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: the model's own fields and its settings are not drawn under the choice, so max tokens and temperature stay JSON.
  it('draws max tokens, timeout and the settings of the model chosen', async () => {
    const { root, held } = await drawn({ model: 'claude-sonnet-5-5' })
    const tokens = root.querySelector<HTMLInputElement>('input#j-max_tokens')!

    tokens.value = '400'
    tokens.dispatchEvent(new Event('input'))
    await nextTick()

    expect(held.model).toEqual({ model: 'claude-sonnet-5-5', max_tokens: 400 })
    expect(root.textContent).toContain('Settings of claude-sonnet-5-5')
    expect(root.textContent).toContain('Temperature')
  })

  // Fails without: the server's sentence for a key is not said under its field.
  it('says the sentence of the server under the field of its key', async () => {
    const { root } = await drawn({ model: 'gpt-x' }, { max_tokens: ['judge.max_tokens must be a positive whole number'], temperature: ['judge.temperature is no number'] })

    expect(root.querySelector('#j-max_tokens-error')!.textContent).toContain('judge.max_tokens must be a positive whole number')
    expect(root.querySelector('#j-temperature-error')!.textContent).toContain('judge.temperature is no number')
  })

  // Fails without: one who may not change the settings is offered "Add a model".
  it('says who adds a model to one who may not', async () => {
    const { root } = await drawn({}, {}, false)

    expect(root.textContent).toContain('A model is added by one who may change the settings.')
  })

  // Fails without: Save is locked for a missing model and nothing says why.
  it('says a model must be chosen, marks the select and describes it by the sentence', async () => {
    const { root } = await drawn({})
    const select = root.querySelector('select#j-model')!

    expect(root.querySelector('#j-model-waits')!.textContent).toContain('Choose a model for the judge.')
    expect(select.getAttribute('aria-invalid')).toBe('true')
    expect(select.getAttribute('aria-describedby')).toContain('j-model-waits')
  })

  // Fails without: the temperature's sentence stands apart from its field, which is not marked and takes no focus from the summary's link.
  it('says the server sentence for the temperature under its field, which is the link target', async () => {
    const { root } = await drawn({ model: 'gpt-x', temperature: 9 }, { temperature: ['judge.temperature must be 0 to 2'] })
    const input = root.querySelector('input#j-temperature')!

    expect(input.getAttribute('aria-invalid')).toBe('true')
    expect(input.getAttribute('aria-describedby')).toContain('j-temperature-error')
    expect(root.querySelector('#j-temperature-error')!.textContent).toContain('judge.temperature must be 0 to 2')
  })

  // Fails without: a temperature the model does not take is dropped, or not listed as stored.
  it('lists a temperature the model does not take under Also stored, and keeps it', () => {
    const config = { model: 'no-temp', temperature: 0.5 }
    const listed = alsoStored(config, FIELDS, registry(), 'judge')!

    expect(listed.temperature).toMatchObject([{ path: ['temperature'], value: 0.5 }])
    expect(listed.temperature[0]!.why).toContain('takes no temperature')
  })

  // Fails without: beside a thinking that is on the temperature is sent or listed, instead of off and unlisted.
  it('turns the temperature off beside thinking that is on, and lists nothing', async () => {
    const config = { model: 'claude-sonnet-4-5', temperature: 0.5, options: { thinking: { type: 'enabled', budget_tokens: 1024 } } }
    const { root } = await drawn(config)

    const temperature = root.querySelector<HTMLInputElement>('input#j-temperature')!

    expect(temperature.readOnly).toBe(true)
    expect(temperature.getAttribute('aria-disabled')).toBe('true')
    expect(alsoStored(config, FIELDS, registry(), 'judge')!.temperature).toEqual([])
  })
})
