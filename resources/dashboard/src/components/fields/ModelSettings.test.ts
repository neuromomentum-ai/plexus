import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import type { ModelDetail, ModelSetting, Registry } from '../../types'
import ModelSettings from './ModelSettings.vue'
import { describing, mountsApps, type } from '../../testing'

const detail = (model: string, provider: string | null, temperature: number | null, bySdk = false): ModelDetail => ({ model, provider, temperature, by_sdk: bySdk, off: false })

const VERBOSITY: ModelSetting = { key: 'verbosity', label: 'Verbosity', kind: 'choice', options: ['low', 'high'], help: "How long the model's answers are.", path: ['text', 'verbosity'], models: ['gpt-5.2'] }
const STORE: ModelSetting = { key: 'store', label: 'Keep the answers', kind: 'toggle', path: ['store', 'on'], models: ['gpt-5.2'] }
const SEED: ModelSetting = { key: 'seed', label: 'Seed', kind: 'number', path: ['seed'], models: ['mistral-large'] }
const TONE: ModelSetting = { key: 'tone', label: 'Tone', kind: 'text', path: ['style', 'tone'], models: ['mistral-large'] }

const REGISTRY: Registry = {
  nodes: [],
  tools: [],
  guards: [],
  histories: [],
  sources: [],
  models: ['claude-haiku-4-5', 'gpt-5.2', 'mistral-large', 'plain-one'],
  default_model: null,
  skills: [],
  tool_details: [],
  model_efforts: [{ model: 'gpt-5.2', provider: 'openai', path: ['reasoning', 'effort'], values: ['low', 'high'] }],
  model_details: [detail('claude-haiku-4-5', 'anthropic', 1, true), detail('gpt-5.2', 'openai', null), detail('mistral-large', 'mistral', 1.5), detail('plain-one', null, null)],
  model_settings: [VERBOSITY, STORE, SEED, TONE],
}

const { mount, unmount } = mountsApps()

/** Draws the block as a node's form does: each update replaces the config, and the block is drawn again from it. */
async function drawn(config: Record<string, unknown>, temperature = true): Promise<{ root: HTMLElement; sent: Record<string, unknown>[]; faults: boolean[]; give: (next: Record<string, unknown>) => Promise<void> }> {
  const held = reactive({ config })
  const sent: Record<string, unknown>[] = []
  const faults: boolean[] = []
  const { root } = mount({
    render: () =>
      h(ModelSettings, {
        model: held.config.model,
        provider: held.config.provider,
        config: held.config,
        registry: REGISTRY,
        temperature,
        stored: null,
        versionNumber: 1,
        id: 'block',
        onUpdate: (change: (config: Record<string, unknown>) => Record<string, unknown>) => {
          const next = change(held.config)

          sent.push(next)
          held.config = next
        },
        onInvalid: (bad: boolean) => faults.push(bad),
      }),
  })
  await nextTick()

  const give = async (next: Record<string, unknown>): Promise<void> => {
    held.config = next
    await nextTick()
  }

  return { root, sent, faults, give }
}

const controlIfDrawn = (root: HTMLElement, label: string): HTMLInputElement & HTMLSelectElement => {
  const id = [...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)?.htmlFor

  return root.querySelector(`[id="${id}"]`) as HTMLInputElement & HTMLSelectElement
}

describe('ModelSettings', () => {
  // Fails without: the sentence in the place of the block while no model is chosen.
  it('asks for a model while none is chosen', async () => {
    const { root } = await drawn({})

    expect(root.textContent!.trim()).toBe('Choose a model to set its settings.')
  })

  // Fails without: the block named by its model, and the sentence where nothing is known of it.
  it('says the catalog names no setting for a model with none', async () => {
    const { root } = await drawn({ model: 'plain-one' })

    expect(root.querySelector('[role=group]')!.textContent).toContain('Settings of plain-one')
    expect(root.textContent).toContain('The catalog names no setting for this model.')
    expect(root.querySelector('input, select')).toBeNull()
  })

  // Fails without: the effort drawn in the block and written at its path under options.
  it("draws the effort and writes it at the catalog's path", async () => {
    const { root, sent } = await drawn({ model: 'gpt-5.2' })
    const effort = controlIfDrawn(root, 'Effort')
    effort.value = 'high'
    effort.dispatchEvent(new Event('change'))
    await nextTick()

    expect(sent.at(-1)).toEqual({ model: 'gpt-5.2', options: { reasoning: { effort: 'high' } } })
  })

  // Fails without: the temperature drawn where the model takes one, written as a number from 0 to its highest.
  it('draws the temperature with its range and writes only a number in range', async () => {
    const { root, sent, faults } = await drawn({ model: 'mistral-large', max_tokens: 400 })
    const field = controlIfDrawn(root, 'Temperature')

    expect(describing(root, field)).toContain("From 0 to 1.5. Left empty, the model's own default.")

    await type(field, '0.4')
    expect(sent.at(-1)).toEqual({ model: 'mistral-large', max_tokens: 400, temperature: 0.4 })

    await type(field, '1.6')
    expect(sent).toHaveLength(1)
    expect(faults.at(-1)).toBe(true)
    expect(field.getAttribute('aria-invalid')).toBe('true')

    await type(field, '')
    expect(sent.at(-1)).toEqual({ model: 'mistral-large', max_tokens: 400 })
    expect(faults.at(-1)).toBe(false)
  })

  // Fails without: the Temperature field drawn again, its fault taken with it, when the model's highest changes.
  it('takes a range refusal away when another model with a higher highest is chosen', async () => {
    const { root, faults, give } = await drawn({ model: 'claude-haiku-4-5' })

    await type(controlIfDrawn(root, 'Temperature'), '1.2')
    expect(faults.at(-1)).toBe(true)

    await give({ model: 'mistral-large' })

    expect(faults.at(-1)).toBe(false)
    expect(root.textContent).not.toContain('This is not a number from 0 to 1.')
  })

  // Fails without: no temperature drawn for a model that takes none, one Settings lacks, or a type that reads none.
  it('draws no temperature for a model that takes none, one Settings does not hold, or a type that does not read it', async () => {
    expect(controlIfDrawn((await drawn({ model: 'gpt-5.2' })).root, 'Temperature')).toBeNull()
    unmount()
    const lacking = await drawn({ model: 'claude-3-opus', temperature: 0.7 })
    expect(controlIfDrawn(lacking.root, 'Temperature')).toBeNull()
    expect(lacking.root.textContent).toContain('The catalog names no setting for this model.')
    unmount()
    expect(controlIfDrawn((await drawn({ model: 'mistral-large' }, false)).root, 'Temperature')).toBeNull()
  })

  // Fails without: a temperature beside a thinking that is on drawn off with its number and the reason, and on at once without it.
  it('draws the temperature off beside a thinking that is on, and on at once with the thinking taken out', async () => {
    const config = { model: 'claude-haiku-4-5', max_tokens: 400, temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } }
    const { root, sent, give } = await drawn(config)
    let field = controlIfDrawn(root, 'Temperature')

    expect(field.value).toBe('0.7')
    expect(field.readOnly).toBe(true)
    expect(field.getAttribute('aria-disabled')).toBe('true')
    expect(describing(root, field)).toBe('With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.')

    await give({ model: 'claude-haiku-4-5', max_tokens: 400, temperature: 0.7, options: { thinking: { type: 'disabled' } } })
    field = controlIfDrawn(root, 'Temperature')
    expect(field.readOnly).toBe(false)
    expect(field.getAttribute('aria-disabled')).toBeNull()
    expect(describing(root, field)).toContain("From 0 to 1. Left empty, the model's own default.")

    await give({ model: 'claude-haiku-4-5', max_tokens: 400, temperature: 0.7 })
    expect(controlIfDrawn(root, 'Temperature').readOnly).toBe(false)
    expect(sent).toEqual([])
  })

  // Fails without: the field off beside a thinking that is on where no temperature is stored, so none is typed that is not sent.
  it('draws the temperature off and empty beside a thinking that is on where none is stored', async () => {
    const { root } = await drawn({ model: 'claude-haiku-4-5', options: { thinking: { type: 'adaptive' } } })
    const field = controlIfDrawn(root, 'Temperature')

    expect(field.value).toBe('')
    expect(field.readOnly).toBe(true)
  })

  // Fails without: the field off beside a thinking that is on whatever is stored, and an off field taking no typing.
  it.each([[1.2], ['0.7']])('draws the temperature off and empty beside a thinking that is on, with %j stored, and takes no typing', async (stored) => {
    const { root, sent } = await drawn({ model: 'claude-haiku-4-5', temperature: stored, options: { thinking: { type: 'enabled' } } })
    const field = controlIfDrawn(root, 'Temperature')

    expect(field.value).toBe('')
    expect(field.readOnly).toBe(true)
    expect(describing(root, field)).toBe('With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.')

    await type(field, '0')
    expect(sent).toEqual([])
  })

  // Fails without: a stored value that is not sent left out of the field and kept in the config until one is typed.
  it('leaves a temperature out of range out of the field, keeps it, and writes the one typed in its place', async () => {
    const { root, sent } = await drawn({ model: 'mistral-large', temperature: 1.8 })
    const field = controlIfDrawn(root, 'Temperature')

    expect(field.value).toBe('')
    expect(sent).toEqual([])

    await type(field, '0.3')
    expect(sent.at(-1)).toEqual({ model: 'mistral-large', temperature: 0.3 })
  })

  // Fails without: the settings an application names drawn for their model and not for another, each at its path.
  it('draws the settings an application names for the model, and not those of another', async () => {
    const { root, sent } = await drawn({ model: 'gpt-5.2', options: { thinking: 'x' } })
    const verbosity = controlIfDrawn(root, 'Verbosity')

    expect(describing(root, verbosity)).toContain("How long the model's answers are.")
    expect([...verbosity.options].map((option) => option.textContent?.trim())).toEqual(['Not given', 'low', 'high'])
    expect(controlIfDrawn(root, 'Seed')).toBeNull()

    verbosity.value = 'low'
    verbosity.dispatchEvent(new Event('change'))
    await nextTick()
    expect(sent.at(-1)).toEqual({ model: 'gpt-5.2', options: { thinking: 'x', text: { verbosity: 'low' } } })
  })

  // Fails without: an emptied number and an emptied text writing no key, with each object they leave empty.
  it('writes no key for a number or a text emptied', async () => {
    const { root, sent } = await drawn({ model: 'mistral-large', options: { seed: 4, style: { tone: 'warm' } } })

    await type(controlIfDrawn(root, 'Seed'), '')
    expect(sent.at(-1)).toEqual({ model: 'mistral-large', options: { style: { tone: 'warm' } } })

    await type(controlIfDrawn(root, 'Tone'), '')
    expect(sent.at(-1)).toEqual({ model: 'mistral-large' })
  })

  // Fails without: a setting whose path passes through a stored value that is no object left undrawn, so the value is not written over.
  it('draws no setting whose path the stored options cannot hold', async () => {
    const { root } = await drawn({ model: 'mistral-large', options: { style: 'plain' } })

    expect(controlIfDrawn(root, 'Tone')).toBeNull()
    expect(controlIfDrawn(root, 'Seed')).not.toBeNull()
  })

  // Fails without: a toggle that is off writing no key, with each object it leaves empty.
  it('writes no key for a toggle that is off', async () => {
    const { root, sent } = await drawn({ model: 'gpt-5.2', options: { store: { on: true } } })
    const toggle = controlIfDrawn(root, 'Keep the answers')

    expect(toggle.checked).toBe(true)
    toggle.click()
    await nextTick()
    expect(sent.at(-1)).toEqual({ model: 'gpt-5.2' })
  })
})
