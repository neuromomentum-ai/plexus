import { sdkRule } from '../components/fields/model'
import type { CatalogEntry, ModelPrices, PlexusSettingChange, ProviderStatus, SettingKey, SettingShown, Wiring } from '../types'
import { toolChangeWords } from '../tools/words'
import { isObject, sentencesByKey, typedNumber } from '../plain'
import { endedWords, messageOf, outcomeOfSend, stampOf, writeRefusal } from '../api'
import { leastSpent, MONTHS } from '../format'
import { savedSentence } from '../writing'

/** What the Settings page and its changes say. */
export const SETTINGS = {
  heading: 'Settings',
  changes: 'Changes',
  providers: 'Providers',
  providerHead: 'Provider',
  keyHead: 'Key',
  modelsInCatalog: 'Models in the catalog',
  set: 'Set',
  notSet: 'Not set',
  defaultProvider: 'The default provider',
  noProvider: 'No provider is named in config/ai.php.',
  models: 'Models',
  modelsLead:
    "The models a node may choose, and their prices in USD per million tokens. Plexus brings the provider's current models with each release; a price set here, or a model added, is used instead. The default is what a new agent, judge or classifier starts with.",
  addModel: 'Add a model',
  modelHead: 'Model',
  input: 'Input',
  output: 'Output',
  cacheRead: 'Cache read',
  cacheWrite: 'Cache write',
  fromHead: 'From',
  usedByHead: 'Used by',
  isDefault: 'Default',
  turnedOff: 'turned off',
  unknownProvider: 'unknown',
  noPrice: 'no price',
  takesNone: 'none',
  edit: 'Edit',
  remove: 'Remove',
  turnOn: 'Turn on',
  actions: 'Actions',
  modelsFoot: 'A model a node uses cannot be removed; its nodes are named first.',
  noModel: 'The catalog holds no model.',
  limits: 'Limits',
  keeping: 'Keeping and mail',
  sectionsName: 'Sections of the settings',
  offInConfig: 'Off in config/plexus.php',
  bytesHelp: 'Changed here, never turned off: "no cap" is set only in config/plexus.php.',
  ceilingHelp: 'The ceiling is changed here, never taken away.',
  retentionHelp: 'plexus:prune removes older runs, their steps and what they were given.',
  digestHelp: 'To send none, set it in config/plexus.php.',
  waitsHelp: 'The mail holds the text the person is asked about. To send none, set it in config/plexus.php.',
  failuresHelp: "The mail holds the run's error. To send none, set it in config/plexus.php.",
  shownHelp: "A longer text is cut in the mail and stays whole on the run's page.",
  backOnSave: 'Goes back to config when the settings are saved.',
  save: 'Save the settings',
  saving: 'Saving…',
  saveNote: 'Saved together; each change is kept in "Changes" with who made it.',
  saved: 'The settings are saved.',
  readAgain: 'Read them again',
  readOnly: 'You may read these settings; changing them is for one the configurePlexus gate allows.',
  wiring: "The application's wiring",
  pathHead: 'Path',
  connectionHead: 'Database connection',
  queueHead: 'Queue',
  hooksHead: 'Hooks',
  leaveQuestion: 'Leave without saving? Your changes to the settings are not stored.',

  stale: 'These settings were saved after you opened them: read them again.',
  unmigrated: "Run php artisan migrate: the settings' tables are missing.",
  problems: 'The settings have problems.',
  notAllowed: 'You may not change the settings.',
  sessionEnded: endedWords('save the settings'),
  gone: 'There is no such model in the catalog.',
  failed: 'The settings could not be saved.',
  unanswered: 'No answer came: the settings may have been saved. Reload the page before saving them again.',
  rereadFailed: 'The settings could not be read again: try once more, or reload the page.',

  addLead: "A model the provider offers that Plexus does not bring yet. Its id is the one the provider's documentation gives.",
  modelId: 'Model id',
  pricesLegend: 'Prices, USD per million tokens',
  pricesHelp: 'A price left empty counts as zero.',
  highestTemperature: 'Highest temperature',
  temperatureHelp: 'From 0 to 2. Left empty, what config/plexus.php says of the model; with nothing there, the model takes no temperature and none is sent to it.',
  sdkSendsUpTo1: 'The SDK sends this model a temperature up to 1.',
  sdkSendsNone: 'The SDK sends this model no temperature.',
  takenAway: (value: string): string => `The highest temperature set here, ${value}, is taken away when this is saved.`,
  makeDefault: 'Make it the default for new nodes',
  turnItOff: "Turned off: a node's list and the default leave it out; its price still counts",
  noKey: 'no key set',
  cancel: 'Cancel',
  addTheModel: 'Add the model',
  editHeading: (model: string): string => `Edit ${model}`,
  editLead: 'Its provider, prices and highest temperature, whether it is the default for new nodes, and whether it is turned off.',
  saveTheModel: 'Save the model',
  modelSaved: savedSentence,
  modelAdded: (model: string): string => `${model} is added.`,
  modelRemoved: (model: string): string => `${model} is removed.`,
  modelBack: (model: string): string => `Nothing of ${model} is set here now.`,

  historyHeading: 'Changes of the settings',
  setting: 'Setting',
  was: 'Was',
  became: 'Became',
  older: 'Older changes',
  newer: 'Newer changes',
  noChange: 'No change of the settings is recorded.',
  noChangeHere: 'This page holds no change: the changes end on an earlier page.',
} as const

/** The keys of each section, in the order the page shows them. */
export const LIMITS: SettingKey[] = ['max_prompt_bytes', 'max_steps', 'evaluations.monthly_limit_usd']
export const KEEPING: SettingKey[] = ['retention_days', 'abandoned_minutes', 'digest.to', 'waits.to', 'waits.shown_characters', 'failures.to']

/** The settings that hold addresses, as text, each with its field's help. */
export const ADDRESS_HELP: Partial<Record<SettingKey, string>> = { 'digest.to': SETTINGS.digestHelp, 'waits.to': SETTINGS.waitsHelp, 'failures.to': SETTINGS.failuresHelp }

/** The addresses of a stored list: parted at commas, each trimmed, none empty. */
export const addressesOf = (text: string): string[] => text.split(',').map((address) => address.trim()).filter((address) => address !== '')

/** The text a list of addresses is stored as: parted by a comma and a space, empty for none. */
export const addressText = (rows: string[]): string => rows.join(', ')
const KEYS: SettingKey[] = [...LIMITS, ...KEEPING]

/** Each value's label, as the server names it in its sentences. */
export const LABELS: Record<SettingKey, string> = {
  max_prompt_bytes: 'The most a model call may send, in bytes',
  max_steps: 'The most steps a run may take',
  'evaluations.monthly_limit_usd': 'Evaluations may spend a month, USD',
  retention_days: 'Runs are kept, days',
  abandoned_minutes: 'A run is abandoned after, minutes',
  'digest.to': 'The weekly digest goes to',
  'waits.to': 'A wait for a person is mailed to',
  'waits.shown_characters': "The most a wait's mail shows, in characters",
  'failures.to': 'A run that fails is mailed to',
}

export const CEILING: SettingKey = 'evaluations.monthly_limit_usd'

/** The day of an instant in UTC, as "6 Dec"; empty when it cannot be read. */
function dayMonth(iso: string | null): string {
  const at = iso === null ? null : new Date(iso)

  return at === null || Number.isNaN(at.getTime()) ? '' : `${at.getUTCDate()} ${MONTHS[at.getUTCMonth()]}`
}

/** The words with the day of an instant after them, where it can be read. */
export const withDay = (words: string, iso: string | null): string => {
  const day = dayMonth(iso)

  return day === '' ? words : `${words} · ${day}`
}

/** Where a value comes from: the config, or set here on a day. */
export function valueSource(value: Pick<SettingShown, 'from' | 'at'>): string {
  return value.from === 'here' ? withDay('Set here', value.at) : 'config'
}

/** Where a model comes from: Plexus, the config, its prices set here, or added here. */
export function modelSource(model: Pick<CatalogEntry, 'from' | 'added' | 'at'>): string {
  if (model.added) {
    return withDay('Added here', model.at)
  }

  return model.from === 'here' ? withDay('Set here', model.at) : model.from === 'config' ? 'config' : 'Plexus'
}

/**
 * A value as its field and its button write it: nothing as empty, the ceiling in two decimals, also when the config gives
 * it as a numeric string (read from env()).
 */
export function valueText(key: SettingKey, value: unknown): string {
  if (value === null || value === undefined) {
    return ''
  }

  const number = typeof value === 'number' ? value : typeof value === 'string' && value.trim() !== '' ? Number(value) : Number.NaN

  return key === CEILING && Number.isFinite(number) ? number.toFixed(2) : String(value)
}

/**
 * The button that removes a value set here, with the config's value it goes back to; a config that is null is said to
 * be off in the file, so "off" is never offered as the page's own choice.
 */
export function backLabel(key: SettingKey, config: unknown): string {
  return `Back to config (${config === null || config === undefined ? 'off in config/plexus.php' : valueText(key, config)})`
}

/** The button that removes what is set here of a model the catalog or the config brings: back to what lies beneath it. */
export function modelBackLabel(model: Pick<CatalogEntry, 'under'>): string {
  return model.under === 'config' ? 'Back to config' : 'Back to Plexus'
}

/** Whether a model's row offers "Back to Plexus" or "Back to config": something of it is set here and it is not the default. */
export function offersBack(model: Pick<CatalogEntry, 'at' | 'default'>): boolean {
  return model.at !== null && !model.default
}

/** The API's address of a model: an id may hold a slash, so each part of it is encoded on its own. */
export function modelPath(model: string): string {
  return `settings/models/${model.split('/').map(encodeURIComponent).join('/')}`
}

/** A value the config turns off and that nothing sets here: the page says so and offers a field to set one. */
export function offInConfig(value: Pick<SettingShown, 'config' | 'from'>): boolean {
  return value.from === 'config' && (value.config === null || value.config === undefined)
}

/** What evaluations spent this month, at least that when a call had no price. */
export function spentWords(spent: { usd: string; partial: boolean }): string {
  const { first, why } = leastSpent(spent.partial)

  return `${first}${spent.usd} spent this month${why}.`
}

/** A size in bytes in the largest unit of which it is at least one: "1 MiB", "1.5 KiB", "500 bytes". */
export function bytesWords(bytes: unknown): string {
  if (typeof bytes !== 'number' || !Number.isFinite(bytes)) {
    return ''
  }

  const unit = (size: number, name: string) => `${Number((bytes / size).toFixed(2))} ${name}`

  return bytes >= 1024 * 1024 ? unit(1024 * 1024, 'MiB') : bytes >= 1024 ? unit(1024, 'KiB') : `${bytes} bytes`
}

/** How many nodes name a model. */
export function usedByWords(count: number): string {
  return count === 0 ? 'none' : count === 1 ? '1 node' : `${count} nodes`
}

/** How many nodes name a model, as the narrow list's line says it after the highest temperature. */
export function usedByLine(count: number): string {
  return count === 0 ? 'no nodes' : usedByWords(count)
}

/** How many of the catalog's models name a provider, and whether the default is one of them. */
export function providerModelsWords(provider: Pick<ProviderStatus, 'name' | 'models'>, models: CatalogEntry[]): string {
  if (provider.models === 0) {
    return 'none'
  }

  return models.some((model) => model.default && model.provider === provider.name) ? `${provider.models}, one of them the default` : String(provider.models)
}

/** A price in two decimals, or in as many as it has past them; a price left out is zero. */
export function priceText(price: number | undefined): string {
  const number = typeof price === 'number' && Number.isFinite(price) ? price : 0

  return Number(number.toFixed(2)) === number ? number.toFixed(2) : String(number)
}

/** A model's highest temperature as its row says it: the number as the answer gives it, "none" where it takes none. */
export function highestText(model: Pick<CatalogEntry, 'temperature'>): string {
  return model.temperature === null ? SETTINGS.takesNone : String(model.temperature)
}

/** A refusal's sentences by the field the server names, its dotted keys as they are. */
export function problemsOf(body: unknown): Record<string, string[]> {
  return sentencesByKey(isObject(body) ? body.problems : null)
}

export interface Outcome {
  saved: boolean
  stale: boolean
  alert: string | null
  fields: Record<string, string[]>
  /** The stamp the settings have by that save. */
  stamp?: string
}

/** The sentences of a save's refusals; those of the settings where a page gives none of its own. */
export interface OutcomeWords {
  problems: string
  unmigrated: string
  notAllowed: string
  sessionEnded: string
  gone: string
  stale: string
  failed: string
  unanswered: string
}

/** What a save of the values, of a model or of a tool's limits came to, by its status and its answer. */
export function outcomeOf(status: number, body: unknown, say: OutcomeWords = SETTINGS): Outcome {
  if (status === 200 || status === 201) {
    const stamp = stampOf(body)

    return { saved: true, stale: false, alert: null, fields: {}, ...(stamp === null ? {} : { stamp }) }
  }

  const message = messageOf(body)
  const refused = (alert: string, extra: Partial<Outcome> = {}): Outcome => ({ saved: false, stale: false, alert, fields: {}, ...extra })

  if (status === 422) {
    return refused(message ?? say.problems, { fields: problemsOf(body) })
  }

  // A 503 of a host or a proxy has a message too, so the route's own is known by its sentence.
  if (status === 503 && message === say.unmigrated) {
    return refused(message)
  }

  const alert = writeRefusal(status, {
    forbidden: say.notAllowed,
    ended: say.sessionEnded,
    gone: message ?? say.gone,
    stale: message ?? say.stale,
    failed: say.failed,
    lost: say.unanswered,
  })

  return refused(alert, { stale: status === 409 })
}

/** What a save came to, from the call that made it: saved when it resolves, else the outcome of what it was refused with. */
export const outcomeOfCall = (call: () => Promise<unknown>, say: OutcomeWords = SETTINGS): Promise<Outcome> => outcomeOfSend(call, (status, body) => outcomeOf(status, body, say))

const MODEL_LABELS: Record<string, string> = {
  model: SETTINGS.modelId,
  provider: 'Provider',
  'prices.input': SETTINGS.input,
  'prices.output': SETTINGS.output,
  'prices.cache_read': SETTINGS.cacheRead,
  'prices.cache_write': SETTINGS.cacheWrite,
  temperature: SETTINGS.highestTemperature,
}

/** A model's refusal as the dialog lists it: each sentence after its field's label, one of no field as it is. */
export function problemLines(fields: Record<string, string[]>): string[] {
  return Object.entries(fields).flatMap(([field, lines]) => lines.map((line) => (MODEL_LABELS[field] === undefined ? line : `${MODEL_LABELS[field]}: ${line}`)))
}

export type ValuesForm = Record<SettingKey, string>

/** The fields of the values, from the values used. */
export function toForm(values: Record<SettingKey, SettingShown>): ValuesForm {
  return Object.fromEntries(KEYS.map((key) => [key, valueText(key, values[key]?.value)])) as ValuesForm
}

/**
 * What a save sends: each value changed from the one opened (a number as a number, text as typed, an emptied field as
 * empty, which the server refuses), and null for each going back to config. A field left as it was is left out.
 */
export function valuesToSend(values: Record<SettingKey, SettingShown>, form: ValuesForm, back: Partial<Record<SettingKey, boolean>>): Record<string, unknown> {
  const opened = toForm(values)
  const sent: Record<string, unknown> = {}

  for (const key of KEYS) {
    if (back[key] === true) {
      sent[key] = null
    } else if (form[key] !== opened[key]) {
      sent[key] = key in ADDRESS_HELP ? form[key] : typedNumber(form[key], false)
    }
  }

  return sent
}

/** Raised when what is kept of the settings' edits changes its shape. */
export const SETTINGS_SHAPE = 1

/** The edits of the values that are kept: the fields typed in, and which go back to config. */
export interface KeptValues {
  values: Partial<ValuesForm>
  back: SettingKey[]
}

/** What the fields hold that differs from `opened`, its keys in one order however the form was filled. */
export const keptValues = (form: ValuesForm, opened: ValuesForm, back: Partial<Record<SettingKey, boolean>>): KeptValues => ({
  values: Object.fromEntries(KEYS.filter((key) => back[key] !== true && form[key] !== opened[key]).map((key) => [key, form[key]])),
  back: KEYS.filter((key) => back[key] === true),
})

export interface ModelForm {
  model: string
  provider: string
  input: string
  output: string
  cache_read: string
  cache_write: string
  temperature: string
  default: boolean
  off: boolean
}

export const PRICE_KEYS = ['input', 'output', 'cache_read', 'cache_write'] as const

/**
 * The dialog's fields: a model's own to edit it, or empty with the provider given to add one. The highest temperature
 * box holds what is set here, never what the config or the SDK's rule gives.
 */
export function modelForm(model: CatalogEntry | null, provider = ''): ModelForm {
  if (model === null) {
    return { model: '', provider, input: '', output: '', cache_read: '', cache_write: '', temperature: '', default: false, off: false }
  }

  const price = (key: (typeof PRICE_KEYS)[number]) => (model.prices === null ? '' : priceText(model.prices[key]))

  return {
    model: model.model,
    provider: model.provider ?? '',
    input: price('input'),
    output: price('output'),
    cache_read: price('cache_read'),
    cache_write: price('cache_write'),
    temperature: model.temperature_here === null ? '' : String(model.temperature_here),
    default: model.default,
    off: model.off,
  }
}

/**
 * Whether the SDK's rule decides the temperature of the model the dialog holds, and the highest it sends: the row's own
 * answer while the provider is the row's, else the rule asked of the id and the provider the row will have.
 */
export function temperatureRule(model: CatalogEntry | null, form: ModelForm): { decides: boolean; highest: number | null } {
  const provider = form.provider !== '' ? form.provider : (model?.provider ?? null)

  if (model !== null && provider === model.provider) {
    return { decides: model.temperature_by_sdk, highest: model.temperature_by_sdk ? model.temperature : null }
  }

  return sdkRule(model?.model ?? form.model.trim(), provider)
}

/** The number set here that a save takes away, where the SDK decides for the row as the dialog holds it; null for none. */
export function takenAway(model: CatalogEntry | null, form: ModelForm): number | null {
  return model !== null && temperatureRule(model, form).decides ? model.temperature_here : null
}

/** What the SDK sends a model it decides for, as the dialog says it in the field's place. */
export const sdkWords = (rule: { highest: number | null }): string => (rule.highest === null ? SETTINGS.sdkSendsNone : SETTINGS.sdkSendsUpTo1)

/** A highest temperature as typed: null for an empty box, a number from 0 to 2, or undefined for any other text. */
export function highestOf(text: string): number | null | undefined {
  const trimmed = text.trim()

  if (trimmed === '') {
    return null
  }

  const number = /^(\d+(\.\d*)?|\.\d+)$/.test(trimmed) ? Number(trimmed) : Number.NaN

  return number >= 0 && number <= 2 ? number : undefined
}

/**
 * A highest temperature as sent: the number, null for none, or the text as typed for the server to say what is wrong
 * with it.
 */
const temperatureOf = (text: string): number | string | null => {
  const highest = highestOf(text)

  return highest === undefined ? text : highest
}

/** A price as typed: empty is zero, a number a number, anything else as typed. */
const priceOf = (text: string): number | string => (text.trim() === '' ? 0 : typedNumber(text, false))

/**
 * What adding a model sends: its id, provider, four prices and whether it is the default, and its highest temperature
 * where one is typed and the SDK does not decide.
 */
export function addBody(form: ModelForm): Record<string, unknown> {
  const temperature = temperatureRule(null, form).decides ? null : temperatureOf(form.temperature)

  return {
    model: form.model.trim(),
    provider: form.provider,
    prices: Object.fromEntries(PRICE_KEYS.map((key) => [key, priceOf(form[key])])),
    ...(temperature === null ? {} : { temperature }),
    default: form.default,
  }
}

/** What changing a model sends: only what differs from the model as read; a price changed alone keeps the others. */
export function changeBody(model: CatalogEntry, form: ModelForm): Record<string, unknown> {
  const opened = modelForm(model)
  const body: Record<string, unknown> = {}

  if (form.provider !== opened.provider) {
    body.provider = form.provider
  }

  const prices = Object.fromEntries(PRICE_KEYS.filter((key) => form[key] !== opened[key]).map((key) => [key, priceOf(form[key])]))

  if (Object.keys(prices).length > 0) {
    body.prices = prices
  }

  // While the SDK decides, what the box holds is not sent, and a number set here is taken away.
  if (temperatureRule(model, form).decides) {
    if (takenAway(model, form) !== null) {
      body.temperature = null
    }
  } else if (form.temperature !== opened.temperature) {
    body.temperature = temperatureOf(form.temperature)
  }

  if (form.default !== opened.default) {
    body.default = form.default
  }

  if (form.off !== opened.off) {
    body.off = form.off
  }

  return body
}

/** A change's subject, the id of its model or the name of its tool apart so the page sets it in the code's type. */
export function changeSubject(subject: string): { lead: string; id: string | null } {
  const found = /^(Model|Price of|Tool) (.+)$/.exec(subject)

  return found === null ? { lead: subject, id: null } : { lead: found[1]!, id: found[2]! }
}

interface ModelState {
  provider: string | null
  prices: ModelPrices | null
  added: boolean
  off: boolean
  default: boolean
  /** Null for none set here, and for a change that holds no such key. */
  temperature: number | null
}

const BLANK: ModelState = { provider: null, prices: null, added: false, off: false, default: false, temperature: null }

const stateOf = (value: unknown): ModelState | null => (isObject(value) ? { ...BLANK, ...(value as Partial<ModelState>) } : null)
const pricesOf = (value: unknown): ModelPrices | null => (isObject(value) ? (value as ModelPrices) : null)

function pricesWords(prices: ModelPrices, cache: boolean): string {
  const main = `${priceText(prices.input)} / ${priceText(prices.output)}`

  return cache ? `${main}, cache ${priceText(prices.cache_read)} / ${priceText(prices.cache_write)}` : main
}

const sameCache = (a: ModelPrices, b: ModelPrices) => (a.cache_read ?? 0) === (b.cache_read ?? 0) && (a.cache_write ?? 0) === (b.cache_write ?? 0)

/** A model's highest temperature set here, as its change says it; empty for none. */
const highestWords = (state: ModelState): string => (state.temperature === null ? '' : `highest temperature ${state.temperature}`)

/**
 * A model added here, whole: its provider, its four prices, its highest temperature, and whether it is turned off or
 * the default.
 */
function addedWords(state: ModelState): string {
  return [state.provider ?? SETTINGS.unknownProvider, state.prices === null ? SETTINGS.noPrice : pricesWords(state.prices, true), highestWords(state), state.off ? 'turned off' : '', state.default ? 'the default' : '']
    .filter((part) => part !== '')
    .join(', ')
}

/** What was set here of a model the catalog or the config brings. */
function setHereWords(state: ModelState): string {
  const parts = [state.provider === null ? '' : `provider ${state.provider}`, state.prices === null ? '' : pricesWords(state.prices, false), highestWords(state), state.off ? 'turned off' : '', state.default ? 'the default' : ''].filter(
    (part) => part !== '',
  )

  return parts.length === 0 ? 'set here' : parts.join(', ')
}

/** What a model's change changed, on each side: only the parts that differ. */
function modelChangeWords(before: ModelState | null, after: ModelState | null): { was: string; became: string } {
  if (before === null && after?.added === true) {
    return { was: 'not in the catalog', became: addedWords(after) }
  }

  if (after === null) {
    return before?.added === true ? { was: addedWords(before), became: 'not in the catalog' } : { was: before === null ? 'nothing set here' : setHereWords(before), became: 'nothing set here' }
  }

  const a = before ?? BLANK
  const was: string[] = []
  const became: string[] = []

  if (a.provider !== after.provider) {
    was.push(a.provider === null ? 'no provider set here' : `provider ${a.provider}`)
    became.push(after.provider === null ? 'no provider set here' : `provider ${after.provider}`)
  }

  if (a.temperature !== after.temperature) {
    was.push(a.temperature === null ? 'no highest temperature set here' : highestWords(a))
    became.push(after.temperature === null ? 'no highest temperature set here' : highestWords(after))
  }

  if (a.off !== after.off) {
    was.push(a.off ? 'turned off' : 'on')
    became.push(after.off ? 'turned off' : 'on')
  }

  if (a.default !== after.default) {
    was.push(a.default ? 'the default' : 'not the default')
    became.push(after.default ? 'the default' : 'not the default')
  }

  return { was: was.join(', ') || setHereWords(a), became: became.join(', ') || setHereWords(after) }
}

const CEILING_SUBJECT = LABELS[CEILING].split(', ')[0]

/** A value's side of a change: "config" for none set here, the ceiling in USD. */
function valueSide(subject: string, value: unknown): string {
  if (value === null || value === undefined) {
    return 'config'
  }

  return subject === CEILING_SUBJECT && typeof value === 'number' ? `${value.toFixed(2)} USD` : typeof value === 'string' ? value : JSON.stringify(value)
}

/** What a change of the settings was and became, in words. */
export function changeWords(change: PlexusSettingChange): { was: string; became: string } {
  const { lead, id } = changeSubject(change.subject)

  if (id !== null && lead === 'Model') {
    return modelChangeWords(stateOf(change.before), stateOf(change.after))
  }

  if (id !== null && lead === 'Tool') {
    return toolChangeWords(change.before, change.after)
  }

  if (id !== null && lead === 'Price of') {
    const before = pricesOf(change.before)
    const after = pricesOf(change.after)
    const cache = before !== null && after !== null && !sameCache(before, after)

    return { was: before === null ? SETTINGS.noPrice : pricesWords(before, cache), became: after === null ? SETTINGS.noPrice : pricesWords(after, cache) }
  }

  return { was: valueSide(change.subject, change.before), became: valueSide(change.subject, change.after) }
}

/** The changes gathered by save: one after another at the same second, by the same one, the same way. */
export function savesOf(changes: PlexusSettingChange[]): PlexusSettingChange[][] {
  const saves: PlexusSettingChange[][] = []

  for (const change of changes) {
    const last = saves.at(-1)
    const first = last?.[0]

    if (last !== undefined && first !== undefined && first.at === change.at && first.actor === change.actor && first.via === change.via) {
      last.push(change)
    } else {
      saves.push([change])
    }
  }

  return saves
}

const slashed = (path: string) => `/${path.replace(/^\/+|\/+$/g, '')}`

export function wiringWords(wiring: Wiring): { path: string; connection: string; queue: string; hooks: string } {
  return {
    path: wiring.path === null ? '/' : slashed(wiring.path),
    connection: wiring.connection ?? 'the default',
    queue: `${wiring.queue.connection ?? 'the default connection'}, ${wiring.queue.name === null ? 'the default queue' : `queue ${wiring.queue.name}`}`,
    hooks: wiring.hooks.path === null ? 'none' : `${slashed(wiring.hooks.path)}, at most ${wiring.hooks.max_bytes} bytes`,
  }
}

/** The line under the changes: how many a page holds, "Older changes" while there are some, and that none is pruned (plexus:prune leaves them). */
export function historyFooter(older: boolean): string {
  return older ? 'Fifty to a page, with "Older changes" below. A change is never pruned.' : 'Fifty to a page. A change is never pruned.'
}
