import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field, GraphNode, ModelDetail, Registry } from '../../types'
import ChoiceField from './ChoiceField.vue'

const MODEL: Field = { key: 'model', label: 'Model', kind: 'choice', options: 'models' }
const PROVIDER: Field = { key: 'provider', label: 'Provider', kind: 'choice', options: 'providers' }

const detail = (model: string, provider: string | null, off = false): ModelDetail => ({ model, provider, temperature: null, by_sdk: false, off })

const REGISTRY: Registry = {
  nodes: [],
  tools: [],
  guards: [],
  histories: [],
  sources: [],
  models: ['claude-haiku-4-5', 'claude-opus-4-1', 'gpt-5.2', 'local-one'],
  default_model: null,
  skills: [],
  tool_details: [],
  providers: ['anthropic', 'openai'],
  model_details: [detail('claude-haiku-4-5', 'anthropic'), detail('claude-opus-4-1', 'anthropic'), detail('gpt-5.2', 'openai'), detail('local-one', null), detail('old-one', 'openai', true)],
}

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(field: Field, value: unknown, nodes: GraphNode[] = []): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const context: OptionContext = { registry: REGISTRY, knowledge: [], skills: [], graph: { nodes } }
  app = createApp({
    render: () =>
      h(ChoiceField, {
        field,
        value: held.value,
        id: 'model',
        describedBy: 'model-help',
        context,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent }
}

const options = (select: HTMLSelectElement): string[] =>
  [...select.options].map((option) => [option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : null, option.textContent?.trim()].filter((part) => part !== null).join(': '))

const describing = (root: HTMLElement, control: Element): string[] =>
  (control.getAttribute('aria-describedby') ?? '').split(' ').map((id) => root.querySelector(`[id="${id}"]`)?.textContent?.trim() ?? '')

async function choose(select: HTMLSelectElement, value: string): Promise<void> {
  select.value = value
  select.dispatchEvent(new Event('change'))
  await nextTick()
}

describe('ChoiceField of the models', () => {
  // Fails without: the models chosen from a list grouped by their provider, with no box to type an id into.
  it("offers the provider's default, then the models of Settings by their provider, and takes no typed id", async () => {
    const { root, sent } = await drawn(MODEL, 'gpt-5.2')
    const select = root.querySelector('select')!

    expect(root.querySelector('input')).toBeNull()
    expect(options(select)).toEqual(["The provider's default", 'local-one', 'anthropic: claude-haiku-4-5', 'anthropic: claude-opus-4-1', 'openai: gpt-5.2'])
    expect(select.value).toBe('gpt-5.2')

    await choose(select, '')
    expect(sent).toEqual([undefined])
  })

  // Fails without: a stored model Settings lacks kept chosen under its own heading, with the sentence tied to the choice.
  it('keeps a stored model Settings lacks chosen and says so', async () => {
    const { root, sent } = await drawn(MODEL, 'claude-3-opus')
    const select = root.querySelector('select')!

    expect(select.value).toBe('claude-3-opus')
    expect(options(select).at(-1)).toBe('Stored in this node: claude-3-opus')
    expect(describing(root, select)).toContain('Not among the models of Settings. It is kept until another is chosen.')
    expect(sent).toEqual([])
  })

  // Fails without: a model turned off in Settings kept chosen without the sentence, which is untrue of it.
  it('keeps a stored model turned off in Settings chosen, and does not say Settings lacks it', async () => {
    const { root } = await drawn(MODEL, 'old-one')
    const select = root.querySelector('select')!

    expect(select.value).toBe('old-one')
    expect(options(select).at(-1)).toBe('Stored in this node: old-one')
    expect(root.textContent).not.toContain('Not among the models of Settings.')
  })

  // Fails without: `requireModel` leaving out the provider's default.
  it("offers no provider's default where a model is required", async () => {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(ChoiceField, { field: MODEL, value: 'gpt-5.2', id: 'model', describedBy: '', context: { registry: REGISTRY, knowledge: [], skills: [], graph: { nodes: [] } }, requireModel: true }) })
    app.mount(root)
    await nextTick()

    expect(options(root.querySelector('select')!)).not.toContain("The provider's default")
  })
})

describe('ChoiceField of the providers', () => {
  // Fails without: the providers of the registry offered after the SDK's default, and a stored one it lacks kept and said.
  it("offers the SDK's default and the providers, and keeps a stored one config/ai.php lacks", async () => {
    const { root } = await drawn(PROVIDER, 'mistral')
    const select = root.querySelector('select')!

    expect(options(select)).toEqual(["The SDK's default", 'anthropic', 'openai', 'Stored in this node: mistral'])
    expect(select.value).toBe('mistral')
    expect(describing(root, select)).toContain('Not among the providers of config/ai.php. It is kept until another is chosen.')
  })
})
