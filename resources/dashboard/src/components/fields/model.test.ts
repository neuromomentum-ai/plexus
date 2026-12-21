import { describe, expect, it } from 'vitest'
import sdkCases from '../../../../../tests/fixtures/forms/sdk-rule.json?raw'
import cases from '../../../../../tests/fixtures/forms/temperature-cases.json?raw'
import type { ModelDetail, ModelSetting, Registry } from '../../types'
import { providerFor, sdkRule, settingsOf, temperatureSent, thinkingOn, unnamed } from './model'

interface Case {
  stored: unknown
  highest: number | null
  sent: number | null
  why: string | null
  thinking?: boolean
  sdk?: boolean
}

const THINKING = { type: 'enabled', budget_tokens: 2048 }

describe('temperatureSent', () => {
  // Fails without: temperatureSent() answering the table both languages read, the reason with the number.
  it.each(JSON.parse(cases) as Case[])('answers $sent for $stored, the reason $why', (row) => {
    expect(temperatureSent(row.stored, row.highest, row.thinking === true ? THINKING : undefined, row.sdk === true)).toEqual({ sent: row.sent, why: row.why })
  })

  // Fails without: no temperature stored answered as nothing to send and no reason.
  it('answers nothing and no reason where no temperature is stored', () => {
    expect(temperatureSent(undefined, 1, THINKING, true)).toEqual({ sent: null, why: null })
  })
})

describe('thinkingOn', () => {
  // Fails without: the server's rule, any object or list whose type is not disabled.
  it.each([
    [THINKING, true],
    [{ type: 'adaptive' }, true],
    [[], true],
    [{ type: 'disabled' }, false],
    ['thinking', false],
    [null, false],
    [undefined, false],
  ])('reads %j as %s', (thinking, on) => {
    expect(thinkingOn(thinking)).toBe(on)
  })
})

describe('sdkRule', () => {
  // Fails without: sdkRule() answering the table the server's ModelCatalog::byTheSdk() and SDK_SENDS read.
  it.each(JSON.parse(sdkCases) as { model: string; provider: string | null; decides: boolean; highest: number | null }[])('reads $model of $provider as decided $decides, up to $highest', (row) => {
    expect(sdkRule(row.model, row.provider)).toEqual({ decides: row.decides, highest: row.decides ? row.highest : null })
  })
})

const detail = (model: string, provider: string | null): ModelDetail => ({ model, provider, temperature: null, by_sdk: false, off: false })
const DETAILS = [detail('claude-haiku-4-5', 'anthropic'), detail('gpt-5.2', 'openai'), detail('mistral-large', 'mistral'), detail('local-one', null)]
const PROVIDERS = ['anthropic', 'openai']

describe('providerFor', () => {
  // Fails without: the model's provider set where the field was left at the SDK's default.
  it("follows the model where the field was left at the SDK's default", () => {
    expect(providerFor('gpt-5.2', DETAILS, PROVIDERS, { provider: undefined, was: null })).toBe('openai')
  })

  // Fails without: the field that held the earlier model's provider read as one the model set.
  it("follows the model where the field held the earlier model's provider", () => {
    expect(providerFor('gpt-5.2', DETAILS, PROVIDERS, { provider: 'anthropic', was: 'claude-haiku-4-5' })).toBe('openai')
  })

  // Fails without: a provider a person set otherwise left as it is.
  it('keeps a provider a person set otherwise', () => {
    expect(providerFor('gpt-5.2', DETAILS, PROVIDERS, { provider: 'anthropic', was: null })).toBe('keep')
    expect(providerFor('gpt-5.2', DETAILS, PROVIDERS, { provider: 'anthropic', was: 'mistral-large' })).toBe('keep')
  })

  // Fails without: a followed provider taken out where the new model names none, or one config/ai.php lacks.
  it("takes a followed provider out where the model names none config/ai.php holds, and leaves an empty one", () => {
    expect(providerFor('mistral-large', DETAILS, PROVIDERS, { provider: 'anthropic', was: 'claude-haiku-4-5' })).toBeUndefined()
    expect(providerFor('local-one', DETAILS, PROVIDERS, { provider: 'anthropic', was: 'claude-haiku-4-5' })).toBeUndefined()
    expect(providerFor('unknown', DETAILS, PROVIDERS, { provider: 'anthropic', was: 'claude-haiku-4-5' })).toBeUndefined()
    expect(providerFor('mistral-large', DETAILS, PROVIDERS, { provider: undefined, was: null })).toBe('keep')
  })

  // Fails without: a provider the form set by following read as followed, though the model before it was the provider's default.
  it('follows the model where the form set the provider by following', () => {
    expect(providerFor('gpt-5.2', DETAILS, PROVIDERS, { provider: 'anthropic', was: null, followed: true })).toBe('openai')
  })

  // Fails without: the provider's default chosen for the model leaving the provider as it is.
  it("leaves the provider as it is where the model is the provider's default", () => {
    expect(providerFor(undefined, DETAILS, PROVIDERS, { provider: 'anthropic', was: 'claude-haiku-4-5' })).toBe('keep')
  })
})

const setting = (key: string, more: Partial<ModelSetting>): ModelSetting => ({ key, label: key, kind: 'text', path: [key], models: ['gpt-5.2'], ...more })
const registryWith = (settings: ModelSetting[]): Registry => ({
  nodes: [],
  tools: [],
  guards: [],
  histories: [],
  sources: [],
  models: [],
  default_model: null,
  skills: [],
  tool_details: [],
  model_efforts: [{ model: 'gpt-5.2', provider: 'openai', path: ['reasoning', 'effort'], values: ['low', 'high'] }],
  model_settings: settings,
})

describe('settingsOf', () => {
  // Fails without: the settings of model_settings narrowed to those that name the model.
  it('gives the settings that name the model, in their order, and none to another model', () => {
    const verbosity = setting('verbosity', { kind: 'choice', options: ['low', 'high'], path: ['text', 'verbosity'] })
    const seed = setting('seed', { kind: 'number', min: 0, max: 9 })
    const registry = registryWith([verbosity, setting('other', { models: ['claude-haiku-4-5'] }), seed])

    expect(settingsOf('gpt-5.2', registry)).toEqual([verbosity, seed])
    expect(settingsOf('mistral-large', registry)).toEqual([])
    expect(settingsOf(undefined, registry)).toEqual([])
    expect(settingsOf('gpt-5.2', null)).toEqual([])
  })

  // Fails without: a setting that writes a key another field writes, or that cannot be drawn, left out.
  it("leaves out one at the effort's path or inside another's, a choice with no list and a number whose min is above its max", () => {
    const kept = setting('text', { path: ['text'] })
    const registry = registryWith([
      setting('effort', { path: ['reasoning', 'effort'] }),
      setting('reasoning', { path: ['reasoning'] }),
      kept,
      setting('verbosity', { path: ['text', 'verbosity'] }),
      setting('tone', { kind: 'choice' }),
      setting('size', { kind: 'number', min: 5, max: 1 }),
    ])

    expect(settingsOf('gpt-5.2', registry)).toEqual([kept])
  })
})

describe('unnamed', () => {
  // Fails without: the keys of options that no field's path covers, by their path, deep where a path goes deeper.
  it('lists the keys no path covers, in their order, by their whole path', () => {
    const options = { thinking: { type: 'enabled' }, output_config: { effort: 'high', format: 'json' }, text: 'plain' }

    expect(unnamed(options, [['output_config', 'effort'], ['text', 'verbosity']])).toEqual([
      { path: ['thinking'], value: { type: 'enabled' } },
      { path: ['output_config', 'format'], value: 'json' },
      { path: ['text'], value: 'plain' },
    ])
  })

  // Fails without: options that are no object, or empty, listed as nothing.
  it.each([[undefined], [[]], [{}], ['x']])('lists nothing of %j', (options) => {
    expect(unnamed(options, [])).toEqual([])
  })
})
