/** What the model's block decides apart from the components that draw it: the temperature sent, the provider, the settings. */
import type { Option } from '../../registry'
import type { Field, ModelDetail, ModelSetting, Registry } from '../../types'
import { isObject } from '../../plain'

/** Why a stored temperature is not sent: the model takes none, it is out of range, it is no number, or thinking is on. */
export type NotSent = 'none' | 'outside' | 'no number' | 'thinking'

type Config = Record<string, unknown>

/** The temperature as the model's block draws it. */
export const TEMPERATURE: Field = { key: 'temperature', label: 'Temperature', kind: 'number' }

/** Whether a thinking the options hold is on, as the server reads it: any object or list whose `type` is not `disabled`. */
export function thinkingOn(thinking: unknown): boolean {
  return typeof thinking === 'object' && thinking !== null && (thinking as Config).type !== 'disabled'
}

/**
 * The temperature a call is given, as the server's reader answers it, and why a stored one is not: `highest` is the
 * highest the model takes (null for none), `thinking` what the options hold at `thinking`, `sdk` whether the SDK's
 * rule decides.
 */
export function temperatureSent(stored: unknown, highest: number | null, thinking: unknown, sdk: boolean): { sent: number | null; why: NotSent | null } {
  if (stored === undefined) {
    return { sent: null, why: null }
  }

  if (typeof stored !== 'number' || !Number.isFinite(stored)) {
    return { sent: null, why: 'no number' }
  }

  if (highest === null) {
    return { sent: null, why: 'none' }
  }

  if (stored < 0 || stored > highest) {
    return { sent: null, why: 'outside' }
  }

  return sdk && thinkingOn(thinking) ? { sent: null, why: 'thinking' } : { sent: stored, why: null }
}

/** The highest temperature a model of Settings takes, and whether a thinking of the options leaves it off; null where the model takes none. */
export function temperatureBox(model: unknown, options: unknown, registry: Registry | null): { highest: number; off: boolean } | null {
  const detail = registry?.model_details?.find((one) => one.model === model)

  return detail === undefined || detail.temperature === null ? null : { highest: detail.temperature, off: detail.by_sdk && thinkingOn(isObject(options) ? options.thinking : undefined) }
}

/** Whether a model takes a temperature, as its details of the registry say. */
export const modelTakesTemperature = (model: unknown, registry: Registry | null): boolean => temperatureBox(model, undefined, registry) !== null

/** The ids of Anthropic's models the SDK sends a temperature, as the server's ModelCatalog::SDK_SENDS reads them. */
const SDK_SENDS = /^claude-(3-|(opus|sonnet|haiku)-4(-[0-6])?(-\d{8})?$)/

/**
 * Whether the SDK's rule decides a model's temperature, as the server's ModelCatalog::byTheSdk() answers it for the
 * provider the model's row will have (anthropic, or none and an id that begins claude-), and the highest it sends.
 */
export function sdkRule(model: string, provider: string | null): { decides: boolean; highest: number | null } {
  const decides = provider === 'anthropic' || (provider === null && model.startsWith('claude-'))

  return { decides, highest: decides && SDK_SENDS.test(model) ? 1 : null }
}

/** Whether the provider follows the model: it is empty, the earlier model's own, or the form set it by following. */
export function followsModel(details: readonly ModelDetail[], held: { provider: unknown; was: string | null; followed?: boolean }): boolean {
  const earlier = held.was === null ? null : (details.find((detail) => detail.model === held.was)?.provider ?? null)

  return held.provider === undefined || held.provider === '' || held.followed === true || (earlier !== null && held.provider === earlier)
}

/**
 * The provider once the model is chosen, where it follows the model (`followsModel`): the model's provider where
 * config/ai.php names it, else none (the SDK's default). `keep` leaves the field: a provider chosen by hand, the
 * provider's default chosen for the model, or the provider it already holds.
 */
export function providerFor(model: unknown, details: readonly ModelDetail[], providers: readonly string[], held: { provider: unknown; was: string | null; followed?: boolean }): string | undefined {
  if (typeof model !== 'string' || !followsModel(details, held)) {
    return 'keep'
  }

  const own = details.find((detail) => detail.model === model)?.provider ?? null
  const next = own !== null && providers.includes(own) ? own : undefined

  return next === held.provider || (next === undefined && (held.provider === undefined || held.provider === '')) ? 'keep' : next
}

/** Whether one path is the other or lies inside it: a field of either would write the other's key. */
const overlaps = (a: readonly string[], b: readonly string[]): boolean => (a.length <= b.length ? a : b).every((key, at) => key === (a.length <= b.length ? b : a)[at])

/** Whether the setting can be drawn: a choice with a list of its own, a number whose range holds a number. */
const drawable = (setting: ModelSetting): boolean =>
  setting.path.length > 0 && (setting.kind !== 'choice' || (setting.options ?? []).length > 0) && (setting.kind !== 'number' || setting.min === undefined || setting.max === undefined || setting.min <= setting.max)

/**
 * The settings an application names for the model, in their order: one that can be drawn and writes no key the effort
 * or an earlier setting writes. The effort's path is the catalog's for the model, under any provider.
 */
export function settingsOf(model: unknown, registry: Pick<Registry, 'model_efforts' | 'model_settings'> | null): ModelSetting[] {
  if (typeof model !== 'string' || registry === null) {
    return []
  }

  const taken: string[][] = (registry.model_efforts ?? []).filter((entry) => entry.model === model).map((entry) => entry.path)
  const settings: ModelSetting[] = []

  for (const setting of registry.model_settings ?? []) {
    if (setting.models.includes(model) && drawable(setting) && !taken.some((path) => overlaps(path, setting.path))) {
      settings.push(setting)
      taken.push(setting.path)
    }
  }

  return settings
}

/** The keys of the options that no path of `named` covers, in their order, each by its whole path. */
export function unnamed(options: unknown, named: readonly (readonly string[])[]): { path: string[]; value: unknown }[] {
  if (!isObject(options)) {
    return []
  }

  return Object.entries(options).flatMap(([key, value]) => {
    const under = named.filter((path) => path[0] === key).map((path) => path.slice(1))

    if (under.length === 0 || (!isObject(value) && under.every((path) => path.length > 0))) {
      return [{ path: [key], value }]
    }

    return under.some((path) => path.length === 0) ? [] : unnamed(value, under).map((entry) => ({ path: [key, ...entry.path], value: entry.value }))
  })
}

/**
 * The models of a choice under their provider in the catalog, the providers in the order of their names; a model with
 * none stands first, alone.
 */
export function modelGroups(options: readonly Option[], details: readonly ModelDetail[]): { alone: Option[]; groups: { provider: string; options: Option[] }[] } {
  const alone: Option[] = []
  const byProvider = new Map<string, Option[]>()

  for (const option of options) {
    const provider = details.find((detail) => detail.model === option.value)?.provider ?? null

    if (provider === null) {
      alone.push(option)
    } else {
      byProvider.set(provider, [...(byProvider.get(provider) ?? []), option])
    }
  }

  const groups = [...byProvider.entries()].map(([provider, listed]) => ({ provider, options: listed }))

  return { alone, groups: groups.sort((a, b) => (a.provider < b.provider ? -1 : a.provider > b.provider ? 1 : 0)) }
}

/** The words of the model's block: the choice of the model and of the provider, and the model's settings. */
export const MODEL_WORDS = {
  providersDefault: "The provider's default",
  sdksDefault: "The SDK's default",
  stored: 'Stored in this node',
  modelLacking: 'Not among the models of Settings. It is kept until another is chosen.',
  providerLacking: 'Not among the providers of config/ai.php. It is kept until another is chosen.',
  addedByOthers: 'A model is added by one who may change the settings.',
  settingsUnread: 'The settings could not be read: try once more.',
  settingsOf: (model: string): string => `Settings of ${model}`,
  chooseModel: 'Choose a model to set its settings.',
  notGiven: 'Not given',
  noSetting: 'The catalog names no setting for this model.',
  temperatureHelp: (max: number): string => `From 0 to ${max}. Left empty, the model's own default.`,
  thinking: (model: string): string => `With thinking on, ${model} takes no temperature, so none is sent.`,
  takesNone: (model: string): string => `${model} takes no temperature, so it is not sent.`,
  outside: (model: string, max: number, value: number): string => `${model} takes a temperature up to ${max}, so ${value} is not sent.`,
  noNumber: 'This is not a number, so it is not sent.',
  notKnown: (model: string): string => `${model} is not among the models of Settings, so whether it is sent is not known here.`,
  noModel: 'No model is chosen, so it is not sent.',
}

/** The sentence of a stored temperature that a thinking turned on holds back, on a model of Settings; undefined for any other. */
export function heldBackWords(stored: unknown, model: unknown, details: readonly ModelDetail[], thinking: unknown): string | undefined {
  const detail = details.find((one) => one.model === model)

  return detail !== undefined && temperatureSent(stored, detail.temperature, thinking, detail.by_sdk).why === 'thinking' ? MODEL_WORDS.thinking(detail.model) : undefined
}

/**
 * Why a stored temperature is not sent, as "Also stored in this node" says it; undefined where it is not listed, as the
 * field draws it (sent, or held back beside a thinking that is on).
 */
export function notSentWords(stored: unknown, model: string | null, details: readonly ModelDetail[], thinking: unknown): string | undefined {
  if (model === null) {
    return MODEL_WORDS.noModel
  }

  const detail = details.find((one) => one.model === model)

  if (detail === undefined) {
    return MODEL_WORDS.notKnown(model)
  }

  const { why } = temperatureSent(stored, detail.temperature, thinking, detail.by_sdk)

  return why === 'no number' ? MODEL_WORDS.noNumber : why === 'none' ? MODEL_WORDS.takesNone(model) : why === 'outside' ? MODEL_WORDS.outside(model, detail.temperature!, stored as number) : undefined
}

