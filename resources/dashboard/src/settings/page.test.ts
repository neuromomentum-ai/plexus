import { describe, expect, it } from 'vitest'
import type { CatalogEntry, PlexusSettingChange, SettingKey, SettingShown } from '../types'
import {
  addBody,
  backLabel,
  bytesWords,
  changeBody,
  changeSubject,
  changeWords,
  historyFooter,
  KEEPING,
  LABELS,
  modelBackLabel,
  modelForm,
  modelPath,
  modelSource,
  offersBack,
  offInConfig,
  outcomeOf,
  priceText,
  problemLines,
  problemsOf,
  providerModelsWords,
  savesOf,
  SETTINGS,
  spentWords,
  toForm,
  usedByWords,
  valueSource,
  valuesToSend,
  wiringWords,
} from './page'

const value = (given: Partial<SettingShown> = {}): SettingShown => ({ value: 50, config: 50, from: 'config', at: null, actor: null, ...given })

const model = (given: Partial<CatalogEntry> = {}): CatalogEntry => ({
  model: 'claude-haiku-5-5',
  provider: 'anthropic',
  prices: { input: 1, output: 5, cache_read: 0.1, cache_write: 1.25 },
  from: 'plexus',
  under: 'plexus',
  added: false,
  off: false,
  default: false,
  at: null,
  actor: null,
  used_by: 0,
  ...given,
})

const values = (given: Partial<Record<SettingKey, SettingShown>> = {}): Record<SettingKey, SettingShown> => ({
  max_prompt_bytes: value({ value: 1048576, config: 1048576 }),
  max_steps: value(),
  'evaluations.monthly_limit_usd': value({ value: 12, config: 8, from: 'here', at: '2026-12-06T21:14:00Z', actor: 'ada@example.com', spent: { usd: '3.40', partial: false } }),
  retention_days: value({ value: 90, config: 90 }),
  abandoned_minutes: value({ value: 15, config: 15 }),
  'digest.to': value({ value: 'owner@example.com', config: 'owner@example.com' }),
  'waits.to': value({ value: null, config: null }),
  ...given,
})

describe('valueSource', () => {
  it('says a value is the config\'s, or set here on the day it was set', () => {
    expect(valueSource(value())).toBe('config')
    expect(valueSource(value({ from: 'here', at: '2026-12-06T21:14:00Z' }))).toBe('Set here · 6 Dec')
  })

  it('says set here without a day it cannot read', () => {
    expect(valueSource(value({ from: 'here', at: null }))).toBe('Set here')
  })
})

describe('modelSource', () => {
  it('says where a model comes from: Plexus, the config, set here or added here, with the day', () => {
    expect(modelSource(model())).toBe('Plexus')
    expect(modelSource(model({ from: 'config' }))).toBe('config')
    expect(modelSource(model({ from: 'here', at: '2026-12-06T09:00:00Z' }))).toBe('Set here · 6 Dec')
    expect(modelSource(model({ from: 'here', added: true, at: '2026-12-06T09:00:00Z' }))).toBe('Added here · 6 Dec')
  })
})

describe('backLabel', () => {
  it("names the config's value the page goes back to, a price in two decimals", () => {
    expect(backLabel('evaluations.monthly_limit_usd', 8)).toBe('Back to config (8.00)')
    expect(backLabel('evaluations.monthly_limit_usd', '8')).toBe('Back to config (8.00)')
    expect(backLabel('evaluations.monthly_limit_usd', ' 12.5 ')).toBe('Back to config (12.50)')
    expect(backLabel('max_steps', 50)).toBe('Back to config (50)')
    expect(backLabel('digest.to', 'ops@example.com')).toBe('Back to config (ops@example.com)')
    expect(backLabel('waits.to', null)).toBe('Back to config (off in config/plexus.php)')
  })

  it("says the config turns it off when the config is null, never as the page's own choice", () => {
    expect(backLabel('retention_days', null)).toBe('Back to config (off in config/plexus.php)')
  })
})

describe('modelBackLabel', () => {
  it('goes back to what lies beneath what is set here: the config, or Plexus', () => {
    expect(modelBackLabel(model({ from: 'here', under: 'config' }))).toBe('Back to config')
    expect(modelBackLabel(model({ from: 'config', under: 'config' }))).toBe('Back to config')
    expect(modelBackLabel(model({ from: 'here', under: 'plexus' }))).toBe('Back to Plexus')
  })
})

describe('offersBack', () => {
  it('is offered on a model with anything set here that is not the default', () => {
    expect(offersBack(model({ at: '2026-12-06T10:00:00+00:00', default: false }))).toBe(true)
    expect(offersBack(model({ at: '2026-12-06T10:00:00+00:00', default: true }))).toBe(false)
    expect(offersBack(model({ at: null, default: false }))).toBe(false)
  })
})

describe('modelPath', () => {
  it('addresses a model by its id, each part of an id with a slash encoded on its own', () => {
    expect(modelPath('claude-haiku-5-5')).toBe('settings/models/claude-haiku-5-5')
    expect(modelPath('meta/llama 4?')).toBe('settings/models/meta/llama%204%3F')
  })
})

describe('offInConfig', () => {
  it('is a value the config turns off and nothing sets here', () => {
    expect(offInConfig(value({ value: null, config: null }))).toBe(true)
    expect(offInConfig(value({ value: 7, config: null, from: 'here' }))).toBe(false)
    expect(offInConfig(value())).toBe(false)
  })
})

describe('spentWords', () => {
  it('says what evaluations spent this month', () => {
    expect(spentWords({ usd: '3.40', partial: false })).toBe('3.40 spent this month.')
  })

  it('says a sum that holds a call with no price as at least what it is, and why', () => {
    expect(spentWords({ usd: '3.40', partial: true })).toBe('At least 3.40 spent this month: some calls have no price.')
  })
})

describe('bytesWords', () => {
  it('says a size in the unit it is a whole of', () => {
    expect(bytesWords(1048576)).toBe('1 MiB')
    expect(bytesWords(2048)).toBe('2 KiB')
    expect(bytesWords(1536)).toBe('1.5 KiB')
    expect(bytesWords(500)).toBe('500 bytes')
    expect(bytesWords('x')).toBe('')
  })
})

describe('usedByWords and providerModelsWords', () => {
  it('counts the nodes that name a model', () => {
    expect(usedByWords(0)).toBe('none')
    expect(usedByWords(1)).toBe('1 node')
    expect(usedByWords(6)).toBe('6 nodes')
  })

  it("counts a provider's models, and says when the default is one of them", () => {
    const models = [model({ default: true }), model({ model: 'b' }), model({ model: 'c', provider: 'openai' })]
    expect(providerModelsWords({ name: 'anthropic', models: 2 }, models)).toBe('2, one of them the default')
    expect(providerModelsWords({ name: 'openai', models: 1 }, models)).toBe('1')
    expect(providerModelsWords({ name: 'mistral', models: 0 }, models)).toBe('none')
  })
})

describe('priceText', () => {
  it('writes a price in two decimals, or more when it has them', () => {
    expect(priceText(3)).toBe('3.00')
    expect(priceText(0.8)).toBe('0.80')
    expect(priceText(0.075)).toBe('0.075')
    expect(priceText(undefined)).toBe('0.00')
  })
})

describe('problemsOf', () => {
  it("reads a refusal's sentences by field, the dotted keys as they are", () => {
    expect(
      problemsOf({
        message: 'The settings have problems.',
        problems: { max_steps: ['The most steps a run may take must be a whole number above zero.'], 'evaluations.monthly_limit_usd': ['x'], odd: 'no list', empty: [] },
      }),
    ).toEqual({ max_steps: ['The most steps a run may take must be a whole number above zero.'], 'evaluations.monthly_limit_usd': ['x'] })
  })

  it('reads none from an answer with no problems', () => {
    expect(problemsOf(null)).toEqual({})
    expect(problemsOf({ problems: [] })).toEqual({})
  })
})

describe('outcomeOf', () => {
  it('is saved on a 200', () => {
    expect(outcomeOf(200, { saved: true, stamp: 'a' })).toEqual({ saved: true, stale: false, alert: null, fields: {} })
  })

  it('offers to read them again on a 409, in the server\'s sentence', () => {
    expect(outcomeOf(409, { message: 'These settings were saved after you opened them: read them again.' })).toEqual({
      saved: false,
      stale: true,
      alert: 'These settings were saved after you opened them: read them again.',
      fields: {},
    })
    expect(outcomeOf(409, null).alert).toBe(SETTINGS.stale)
  })

  it("says a 422's sentence and its problems by field", () => {
    expect(outcomeOf(422, { message: 'claude-a is the default: make another model the default first.', problems: { off: ['claude-a is the default: make another model the default first.'] } })).toEqual({
      saved: false,
      stale: false,
      alert: 'claude-a is the default: make another model the default first.',
      fields: { off: ['claude-a is the default: make another model the default first.'] },
    })
  })

  it('says the tables are missing on a 503, and the other refusals in words', () => {
    expect(outcomeOf(503, { message: 'x' }).alert).toBe("Run php artisan migrate: the settings' tables are missing.")
    expect(outcomeOf(403, null).alert).toBe('You may not change the settings.')
    expect(outcomeOf(419, null).alert).toBe('Your session has ended: reload the page to save the settings.')
    expect(outcomeOf(404, { message: 'There is no model x in the catalog.' }).alert).toBe('There is no model x in the catalog.')
    expect(outcomeOf(0, null).alert).toBe('The settings could not be saved.')
  })
})

describe('problemLines', () => {
  it("says each problem after its field's label, and one of no field as it is", () => {
    expect(problemLines({ model: ['claude-sonnet-5-5 is already in the catalog. Edit its prices there.'], back: ['claude-a has nothing set here.'] })).toEqual([
      'Model id: claude-sonnet-5-5 is already in the catalog. Edit its prices there.',
      'claude-a has nothing set here.',
    ])
    expect(problemLines({ 'prices.input': ['prices.input must be a number at or above zero.'] })).toEqual(['Input: prices.input must be a number at or above zero.'])
  })
})

describe('toForm and valuesToSend', () => {
  it('writes a ceiling the config gives as a numeric string in two decimals', () => {
    expect(toForm(values({ 'evaluations.monthly_limit_usd': value({ value: '8', config: '8' }) }))['evaluations.monthly_limit_usd']).toBe('8.00')
  })

  it('starts each field from the value used, a price in two decimals, nothing as empty', () => {
    expect(toForm(values({ retention_days: value({ value: null, config: null }) }))).toEqual({
      max_prompt_bytes: '1048576',
      max_steps: '50',
      'evaluations.monthly_limit_usd': '12.00',
      retention_days: '',
      abandoned_minutes: '15',
      'digest.to': 'owner@example.com',
      'waits.to': '',
    })
  })

  it('sends only what was changed: a whole number, a price as a number, text as typed', () => {
    const shown = values()
    const form = { ...toForm(shown), max_steps: ' 7 ', 'evaluations.monthly_limit_usd': '12.5', 'digest.to': 'a@example.com, b@example.com' }
    expect(valuesToSend(shown, form, {})).toEqual({ max_steps: 7, 'evaluations.monthly_limit_usd': 12.5, 'digest.to': 'a@example.com, b@example.com' })
  })

  // Fails without: an address setting sent through numberOf(), so digits typed reach the server as a number.
  it('sends the text of an address setting as typed, also when it is all digits', () => {
    const shown = values()
    expect(valuesToSend(shown, { ...toForm(shown), 'digest.to': '12', 'waits.to': '12' }, {})).toEqual({ 'digest.to': '12', 'waits.to': '12' })
  })

  it('sends what is not a number as typed, so the server says what is wrong with it, and an emptied field as empty', () => {
    const shown = values()
    expect(valuesToSend(shown, { ...toForm(shown), max_steps: 'many', retention_days: '' }, {})).toEqual({ max_steps: 'many', retention_days: '' })
  })

  it('sends null for a value going back to config', () => {
    const shown = values()
    expect(valuesToSend(shown, toForm(shown), { 'evaluations.monthly_limit_usd': true })).toEqual({ 'evaluations.monthly_limit_usd': null })
  })

  it('leaves an untouched field that the config turns off out of the save', () => {
    const shown = values({ retention_days: value({ value: null, config: null }) })
    expect(valuesToSend(shown, toForm(shown), {})).toEqual({})
  })
})

describe('the model form', () => {
  it('starts from a model, or empty with the provider given', () => {
    expect(modelForm(model({ default: true }))).toEqual({ model: 'claude-haiku-5-5', provider: 'anthropic', input: '1.00', output: '5.00', cache_read: '0.10', cache_write: '1.25', default: true, off: false })
    expect(modelForm(null, 'anthropic')).toEqual({ model: '', provider: 'anthropic', input: '', output: '', cache_read: '', cache_write: '', default: false, off: false })
  })

  it('adds a model with its four prices, a price left empty as zero', () => {
    const form = { ...modelForm(null, 'anthropic'), model: ' claude-fable-5-2 ', input: '0.80', output: '4', cache_read: '', cache_write: 'x', default: true }
    expect(addBody(form)).toEqual({ model: 'claude-fable-5-2', provider: 'anthropic', prices: { input: 0.8, output: 4, cache_read: 0, cache_write: 'x' }, default: true })
  })

  it('changes only what was changed of a model', () => {
    const shown = model()
    expect(changeBody(shown, modelForm(shown))).toEqual({})
    expect(changeBody(shown, { ...modelForm(shown), output: '5.50', off: true })).toEqual({ prices: { output: 5.5 }, off: true })
    expect(changeBody(shown, { ...modelForm(shown), provider: 'openai', default: true })).toEqual({ provider: 'openai', default: true })
  })
})

const change = (given: Partial<PlexusSettingChange>): PlexusSettingChange => ({ at: '2026-12-06T21:14:00Z', actor: 'owner@example.com', via: 'dashboard', subject: '', before: null, after: null, ...given })

describe('changeSubject', () => {
  it("parts a model's subject into its words and its id", () => {
    expect(changeSubject('Model claude-fable-5-2')).toEqual({ lead: 'Model', id: 'claude-fable-5-2' })
    expect(changeSubject('Price of claude-haiku-5-5')).toEqual({ lead: 'Price of', id: 'claude-haiku-5-5' })
    expect(changeSubject('Evaluations may spend a month')).toEqual({ lead: 'Evaluations may spend a month', id: null })
  })
})

describe('changeWords', () => {
  it('says a value set from the config, and the ceiling in USD', () => {
    expect(changeWords(change({ subject: 'Evaluations may spend a month', before: null, after: 12 }))).toEqual({ was: 'config', became: '12.00 USD' })
    expect(changeWords(change({ subject: 'The most steps a run may take', before: 50, after: null }))).toEqual({ was: '50', became: 'config' })
  })

  it('says a model added and removed', () => {
    const added = { provider: 'anthropic', prices: { input: 0.8, output: 4, cache_read: 0.08, cache_write: 1 }, added: true, off: false, default: false }
    expect(changeWords(change({ subject: 'Model claude-fable-5-2', before: null, after: added }))).toEqual({ was: 'not in the catalog', became: 'anthropic, 0.80 / 4.00, cache 0.08 / 1.00' })
    expect(changeWords(change({ subject: 'Model claude-fable-5-2', before: { ...added, default: true }, after: null }))).toEqual({ was: 'anthropic, 0.80 / 4.00, cache 0.08 / 1.00, the default', became: 'not in the catalog' })
  })

  it("says a model turned off, made the default, and set back to what it was", () => {
    const blank = { provider: null, prices: null, added: false, off: false, default: false }
    expect(changeWords(change({ subject: 'Model claude-sonnet-4-5', before: null, after: { ...blank, off: true } }))).toEqual({ was: 'on', became: 'turned off' })
    expect(changeWords(change({ subject: 'Model claude-a', before: { ...blank, default: true }, after: { ...blank, default: false } }))).toEqual({ was: 'the default', became: 'not the default' })
    expect(changeWords(change({ subject: 'Model claude-a', before: { ...blank, provider: 'openai', prices: { input: 1, output: 5, cache_read: 0, cache_write: 0 }, off: true }, after: null }))).toEqual({
      was: 'provider openai, 1.00 / 5.00, turned off',
      became: 'nothing set here',
    })
  })

  it("says a price, with the cache's when it changed", () => {
    expect(changeWords(change({ subject: 'Price of claude-haiku-5-5', before: { input: 1, output: 5, cache_read: 0.1, cache_write: 1.25 }, after: { input: 1.1, output: 5.5, cache_read: 0.1, cache_write: 1.25 } }))).toEqual({ was: '1.00 / 5.00', became: '1.10 / 5.50' })
    expect(changeWords(change({ subject: 'Price of m', before: { input: 1, output: 5, cache_read: 0.1, cache_write: 1.25 }, after: { input: 1, output: 5, cache_read: 0.2, cache_write: 1.25 } }))).toEqual({ was: '1.00 / 5.00, cache 0.10 / 1.25', became: '1.00 / 5.00, cache 0.20 / 1.25' })
    expect(changeWords(change({ subject: 'Price of m', before: null, after: { input: 1, output: 5 } }))).toEqual({ was: 'no price', became: '1.00 / 5.00' })
  })
})

describe('savesOf', () => {
  it('gathers the changes of one save: the same time, the same one and the same way', () => {
    const a = change({ subject: 'Model x' })
    const b = change({ subject: 'Evaluations may spend a month' })
    const c = change({ subject: 'Price of y', at: '2026-12-06T20:02:00Z' })
    const d = change({ subject: 'Price of z', at: '2026-12-06T20:02:00Z', via: 'console', actor: null })
    expect(savesOf([a, b, c, d])).toEqual([[a, b], [c], [d]])
    expect(savesOf([])).toEqual([])
  })
})

describe('wiringWords', () => {
  it("says the application's wiring as the page shows it", () => {
    expect(wiringWords({ path: 'plexus', connection: 'mariadb', queue: { connection: 'redis', name: 'plexus' }, hooks: { path: 'plexus-hooks', max_bytes: 65536 } })).toEqual({
      path: '/plexus',
      connection: 'mariadb',
      queue: 'redis, queue plexus',
      hooks: '/plexus-hooks, at most 65536 bytes',
    })
  })

  it('says the defaults and no hooks', () => {
    expect(wiringWords({ path: null, connection: null, queue: { connection: null, name: null }, hooks: { path: null, max_bytes: 65536 } })).toEqual({
      path: '/',
      connection: 'the default',
      queue: 'the default connection, the default queue',
      hooks: 'none',
    })
  })
})

describe('historyFooter', () => {
  it('says how many changes a page holds, the link to older ones while there are some, and that none is pruned', () => {
    expect(historyFooter(true)).toBe('Fifty to a page, with "Older changes" below. A change is never pruned.')
    expect(historyFooter(false)).toBe('Fifty to a page. A change is never pruned.')
  })
})

describe('the address settings', () => {
  // Fails without: waits.to missing from KEEPING, or its label or help not the mockup's.
  it('puts waits.to after the digest in Keeping and mail, with its label and help', () => {
    expect(KEEPING).toEqual(['retention_days', 'abandoned_minutes', 'digest.to', 'waits.to'])
    expect(LABELS['waits.to']).toBe('A wait for a person is mailed to')
    expect(SETTINGS.waitsHelp).toBe('Addresses parted by commas. The mail holds the text the person is asked about. To send none, set it in config/plexus.php.')
  })
})
