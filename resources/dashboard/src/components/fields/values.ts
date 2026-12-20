/** What a form's fields decide, apart from the components that draw them, so each decision is tested alone. */
import { empty, sameConfig, withoutAt, withSetting } from '../../graph/edit'
import type { Option } from '../../registry'
import type { Field, GraphNode, ModelEffort } from '../../types'

type Config = Record<string, unknown>

/** The key a form reports a JSON field by when it holds the keys no field covers (or the whole config): it is no field's key. */
export const OTHER_KEY = '\u0000other'

const has = (object: object, key: string): boolean => Object.prototype.hasOwnProperty.call(object, key)

function isObject(value: unknown): value is Config {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** Nothing, or an empty list or object: what a config leaves out. */
function blank(value: unknown): boolean {
  return value === undefined || value === null || value === '' || (typeof value === 'object' && Object.keys(value).length === 0)
}

/**
 * Whether the form says "A trigger has no settings." in place of an empty Settings field: a trigger with no form and no
 * config, in the version shown too (`stored` is the node's config there, null for a node it does not hold), so a trigger
 * whose stored settings are emptied while they are typed keeps the field until the version is saved.
 */
export function saysNoSettings(node: GraphNode, form: Field[], stored: Config | null): boolean {
  return node.trigger === true && form.length === 0 && empty(node.config) && (stored === null || empty(stored))
}

/**
 * A stored map of names to texts as rows of a name and its text, in the stored order; null for any other value. An
 * empty map arrives as an empty list; a stored null is no rows.
 */
export function namedTexts(value: unknown): { name: string; text: string }[] | null {
  if (value === null) {
    return []
  }

  if (Array.isArray(value)) {
    return value.length === 0 ? [] : null
  }

  if (!isObject(value)) {
    return null
  }

  const rows = Object.entries(value).map(([name, text]) => ({ name, text }))

  return rows.every((row) => typeof row.text === 'string') ? (rows as { name: string; text: string }[]) : null
}

/** The rows as a map of names to texts, a row with no name left out; nothing when no row is left. */
export function namedMap(rows: { name: string; text: string }[]): Record<string, string> | undefined {
  const kept = rows.filter((row) => row.name !== '')

  return kept.length === 0 ? undefined : Object.fromEntries(kept.map((row) => [row.name, row.text]))
}

/** What a text input's text becomes: the key's value, or nothing when the input was emptied. */
export function textFrom(text: string): string | undefined {
  return text === '' ? undefined : text
}

/** What a text input shows of the key's value: a string as it is, anything else nothing (`textNote` says what is stored). */
export function textShown(value: unknown): string {
  return typeof value === 'string' ? value : ''
}

/**
 * A text as a text box holds it: every line ending read back as `\n`. Shown as stored, `\r\n` would differ from the box
 * after each keystroke and the caret would jump to the end. `withStoredLineEndings` restores the stored endings.
 */
export function areaText(value: unknown): string {
  return textShown(value).replace(/\r\n?/g, '\n')
}

/** The note under a text field that holds something that is no text, which an input cannot show; typing replaces it. */
export function textNote(value: unknown): string | null {
  return value === undefined || typeof value === 'string' ? null : `Stored as ${JSON.stringify(value)}, which is not text.`
}

/** The note under a names field that holds something that is no list: the first tick or untick replaces it. */
export function namesNote(value: unknown): string | null {
  return value === undefined || Array.isArray(value) ? null : `Stored as ${JSON.stringify(value)}, which is not a list of names.`
}

const NUMBER =/^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i

/**
 * What a number input's text becomes. A browser answers an empty text for text that is no number (`badInput`), which is
 * then not the same as an emptied field.
 */
export function numberFrom(text: string, badInput: boolean): { ok: true; value: number | undefined } | { ok: false } {
  const trimmed = text.trim()

  if (trimmed === '') {
    return badInput ? { ok: false } : { ok: true, value: undefined }
  }

  const value = NUMBER.test(trimmed) ? Number(trimmed) : NaN

  return Number.isFinite(value) ? { ok: true, value } : { ok: false }
}

/** What a number field says when the config holds something that is no number, which an input cannot show. */
export function numberNote(value: unknown): string | null {
  return value === undefined || typeof value === 'number' ? null : `Stored as ${JSON.stringify(value)}, which is not a number.`
}

/** The list of a `names` field after a name is ticked (appended) or unticked (taken out where it is); an empty list is nothing. */
export function nextNames(current: unknown, name: string, ticked: boolean): unknown[] | undefined {
  const list = Array.isArray(current) ? [...current] : []
  const next = ticked ? (list.includes(name) ? list : [...list, name]) : list.filter((item) => item !== name)

  return next.length === 0 ? undefined : next
}

/** The skills a node's `skills` ticks, in its order and once; nothing of what is no name or no list. */
export function skillsTicked(config: Config): string[] {
  return Array.isArray(config.skills) ? [...new Set(config.skills.filter((name): name is string => typeof name === 'string'))] : []
}

/** The names a node's `preload` holds, as a list of names; nothing when it holds something that is no list. */
export function givenAtOnce(config: Config): string[] {
  return Array.isArray(config.preload) ? config.preload.filter((name): name is string => typeof name === 'string') : []
}

/**
 * The config without the unticked skill's name in `preload`, and without the key when none is left, so a node that
 * never used it is saved as it was. The same config when `preload` is no list.
 */
export function withGivenKept(config: Config): Config {
  if (!Array.isArray(config.preload)) {
    return config
  }

  const ticked = skillsTicked(config)
  const kept = config.preload.filter((name): name is string => typeof name === 'string' && ticked.includes(name))

  if (kept.length === config.preload.length) {
    return config
  }

  const { preload: _gone, ...rest } = config

  return kept.length === 0 ? rest : { ...rest, preload: kept }
}

/**
 * The config with `preload` in the order `skills` holds its names: the engine appends the skills given at once in that
 * order, so another order behaves the same and would hash as another version. A name not among the skills (shown, and
 * kept, as it is stored) follows the others. The same object when it is in order or is no list.
 */
export function withGivenInOrder(config: Config): Config {
  if (!Array.isArray(config.preload)) {
    return config
  }

  const order = skillsTicked(config)
  const rank = (name: unknown): number => (typeof name === 'string' && order.includes(name) ? order.indexOf(name) : Number.POSITIVE_INFINITY)
  const sorted = [...config.preload].sort((a, b) => (rank(a) === rank(b) ? 0 : rank(a) < rank(b) ? -1 : 1))

  return sorted.every((name, i) => name === (config.preload as unknown[])[i]) ? config : { ...config, preload: sorted }
}

/**
 * The skills "Given at once" offers: those ticked under "Skills", in the order that list shows its ticks (the options,
 * then a name that is none of them), so the two lists read alike.
 */
export function givenOffer(config: Config, skillOptions: Option[]): Option[] {
  return namesRows(config.skills, skillOptions, 'skills')
    .filter((row) => row.ticked)
    .map((row) => ({ value: row.value, label: row.value }))
}

export interface NameRow extends Option {
  ticked: boolean
}

/**
 * What a value that is not on offer is said to be, by where the options come from: a registered name the registry does
 * not hold, a knowledge name the version does not hold, a skill the library does not have (a version that holds its copy
 * still runs it, and a save keeps it), a value outside a fixed list. A model is typed, so it has none.
 */
function notOnOffer(source: Field['options']): string | null {
  switch (source) {
    case 'models':
      return null
    case 'tools':
    case 'guards':
    case 'histories':
    case 'records':
    case 'events':
      return 'not registered here'
    case 'knowledge':
      return 'not in this version'
    case 'skills':
      return 'not in the library'
    default:
      return 'not one of the choices'
  }
}

/**
 * A box an option, ticked when the list holds it; then a ticked box for each name the list holds that is no option,
 * said to be what `said` says, or what the source of the options says when `said` is left out.
 */
export function namesRows(current: unknown, options: Option[], source: Field['options'], said?: string): NameRow[] {
  const names = Array.isArray(current) ? current.filter((item): item is string => typeof item === 'string') : []
  const offered = new Set(options.map((option) => option.value))
  const extra = [...new Set(names)].filter((name) => !offered.has(name))

  return [
    ...options.map((option) => ({ ...option, ticked: names.includes(option.value) })),
    ...extra.map((name) => ({ value: name, label: `${name} (${said ?? notOnOffer(source) ?? 'not registered here'})`, ticked: true })),
  ]
}

/**
 * A row's label as its name and what is said after it in brackets (`(not in the library)`), so the name can stand in a
 * face of its own; a label that is not the name, or the name alone, has nothing after it.
 */
export function labelParts(row: Option): { name: string; aside: string | null } {
  const rest = row.label.startsWith(`${row.value} (`) && row.label.endsWith(')') ? row.label.slice(row.value.length + 1) : null

  return rest === null ? { name: row.label, aside: null } : { name: row.value, aside: rest }
}

/** The value of the option that stands for a stored value that is no string: no name can be it. Choosing it again changes nothing. */
export const STORED_OPTION = '\u0000stored'

/**
 * The options of a select: a value the config holds that is none of them stays, so it is never dropped silently. A value
 * that is no string is one option of its own, said as JSON, and stays in the config until another option is chosen.
 */
export function choiceOptions(current: unknown, options: Option[], source: Field['options']): Option[] {
  if (current === undefined || current === '') {
    return options
  }

  if (typeof current !== 'string') {
    return [...options, { value: STORED_OPTION, label: `${JSON.stringify(current)} (not a name)` }]
  }

  const said = notOnOffer(source)

  return said === null || options.some((option) => option.value === current) ? options : [...options, { value: current, label: `${current} (${said})` }]
}

/** The text of a JSON field: the value with two spaces of indentation, nothing for a key that is absent. */
export function jsonText(value: unknown): string {
  return value === undefined ? '' : (JSON.stringify(value, null, 2) ?? '')
}

/** What a JSON field's text becomes: its parsed value, nothing for an emptied field, or a refusal. */
export function parseJson(text: string): { ok: true; value: unknown } | { ok: false } {
  if (text.trim() === '') {
    return { ok: true, value: undefined }
  }

  try {
    return { ok: true, value: JSON.parse(text) as unknown }
  } catch {
    return { ok: false }
  }
}

/**
 * Whether the value a JSON field is given is what it last emitted (an emptied field and a key the config leaves out are
 * one thing): then the text stays as it is typed, and only another value is written over it.
 */
export function jsonIsCurrent(given: unknown, last: { value: unknown } | null): boolean {
  if (last === null) {
    return false
  }

  return (blank(given) && blank(last.value)) || sameConfig(given, last.value)
}

/**
 * Whether a JSON field reads its text again from the value it is given: only when that value is neither what the field
 * last emitted nor what it was last given. So a value that arrives again as it was (another field changed, the object is
 * new) leaves the text alone, whether or not the text parses.
 */
export function jsonRereads(given: unknown, emitted: { value: unknown } | null, seen: { value: unknown }): boolean {
  return !jsonIsCurrent(given, emitted) && !jsonIsCurrent(given, seen)
}

/** The earlier object while the new one says the same (to the engine), so what is watched does not change for nothing. */
export function keepIfSame<T>(before: T | null, next: T): T {
  return before !== null && sameConfig(before, next) ? before : next
}

/** The sentence that refuses what was typed into the field of the keys no other field covers, or nothing when it is allowed. */
export function refuseOthers(value: unknown, form: Field[], held: readonly string[] | null = null): string | null {
  if (value === undefined || (Array.isArray(value) && value.length === 0)) {
    return null
  }

  if (!isObject(value)) {
    return 'This is not an object of settings.'
  }

  const covered = new Set(form.map((field) => field.key))
  const key = Object.keys(value).find((name) => covered.has(name))

  if (key !== undefined) {
    return `${key} has a field of its own above.`
  }

  return held !== null && valueAt(value, held) !== undefined ? `${held.join(' › ')} has a field of its own above.` : null
}

/**
 * The config with the keys no field covers replaced by what the JSON field holds; the covered keys stay as they are.
 * The string a choice holds at the `held` path stays too, written back where the others leave room for it.
 */
export function withOthers(config: Config, form: Field[], others: unknown, held: readonly string[] | null = null): Config {
  const covered = new Set(form.map((field) => field.key))
  const kept = Object.entries(config).filter(([key]) => covered.has(key))
  const result = Object.fromEntries([...kept, ...(isObject(others) ? Object.entries(others) : [])])
  const effort = held === null ? undefined : valueAt(config, held)

  return held !== null && typeof effort === 'string' && fitsPath(result, held) ? setAt(result, held, effort) : result
}

/** Whether every parent on the path of the config is absent, an object or an empty list, and the value absent or a string. */
function fitsPath(config: Config, path: readonly string[]): boolean {
  let current: unknown = config

  for (const [index, key] of path.entries()) {
    if (!isObject(current)) {
      return false
    }

    if (!has(current, key)) {
      return true
    }

    const next = current[key]

    if (index === path.length - 1) {
      return typeof next === 'string'
    }

    if (Array.isArray(next) && next.length === 0) {
      return true
    }

    current = next
  }

  return true
}

/** The entry of the catalog whose Effort the node's form draws under Model, or none when a condition of it fails. */
export function effortChoice(form: Field[], config: Config, efforts: readonly ModelEffort[] | undefined): ModelEffort | null {
  if (efforts === undefined || !form.some((field) => field.key === 'model' && field.kind === 'choice' && field.options === 'models') || form.some((field) => field.key === 'options')) {
    return null
  }

  const { model, provider } = config

  if (typeof model !== 'string') {
    return null
  }

  return efforts.find((entry) => entry.model === model && (provider === undefined || provider === '' || provider === entry.provider) && fitsPath(config, heldPath(entry))) ?? null
}

/** Where a choice's value is held in the node's config. */
export function heldPath(choice: ModelEffort): string[] {
  return ['options', ...choice.path]
}

/** What the config holds at the path; nothing where a parent is absent or is no object. */
export function valueAt(config: Config, path: readonly string[]): unknown {
  let current: unknown = config

  for (const key of path) {
    if (!isObject(current) || !has(current, key)) {
      return undefined
    }

    current = current[key]
  }

  return current
}

/** The config with the value at the path, each parent made an object (an empty list read as one); a key that is there keeps its place. */
function setAt(config: Config, path: readonly string[], value: unknown): Config {
  const [key, ...rest] = path

  if (key === undefined) {
    return config
  }

  if (rest.length === 0) {
    return withStored(config, key, value)
  }

  const child = has(config, key) ? config[key] : undefined

  // What is no object (an absent parent, an empty list) is made one; the callers have checked (`fitsPath`) that nothing else is there.
  return withStored(config, key, setAt(isObject(child) ? child : {}, rest, value))
}

/**
 * The config after the effort's new value at the path. `undefined` takes the key out with each parent it empties, but a
 * parent the stored version holds empty (`[]`, `{}`) gets that value back, as an emptied field does (`withField`).
 */
export function withValueAt(config: Config, path: readonly string[], value: string | undefined, was: Config | null): Config {
  if (value !== undefined) {
    return setAt(config, path, value)
  }

  const next = withoutAt(config, path)

  if (was === null) {
    return next
  }

  for (let depth = 1; depth < path.length; depth++) {
    const prefix = path.slice(0, depth)
    const held = valueAt(was, prefix)

    if (valueAt(next, prefix) === undefined && typeof held === 'object' && held !== null && empty(held)) {
      return setAt(next, prefix, held)
    }
  }

  return next
}

/** What the Effort select offers: Not set, the catalog's values in order, and a stored value the catalog does not list, noted. */
export function effortOptions(choice: ModelEffort, current: unknown): Option[] {
  const options = [{ value: '', label: 'Not set' }, ...choice.values.map((value) => ({ value, label: value }))]

  return typeof current === 'string' && current !== '' && !choice.values.includes(current)
    ? [...options, { value: current, label: `${current} (not in the catalog for this model)` }]
    : options
}

/** The sentence under the Effort choice, which says where the value is stored. */
export function effortHelp(choice: ModelEffort): string {
  return `How much the model reasons before it answers; the provider's default when not set. Stored as ${heldPath(choice).join('.')}.`
}

/** A string is said as it was when it is short and on one line; an empty one as two quotes, as the panel says it. */
function sayable(value: string): boolean {
  return value.length <= 60 && !/[\r\n]/.test(value)
}

/** The line under a field whose value differs from the stored version's, or nothing when it does not differ. */
export function changedLine(label: string, version: number, was: { set: boolean; value: unknown }, now: unknown): string | null {
  if (was.set ? sameConfig(was.value, now) : now === undefined) {
    return null
  }

  if (!was.set) {
    return `${label} is not set in version ${version}.`
  }

  const value = was.value

  if ((typeof value === 'string' && sayable(value)) || typeof value === 'number' || typeof value === 'boolean') {
    return `${label} is ${typeof value !== 'string' ? String(value) : value === '' ? 'empty' : `“${value}”`} in version ${version}.`
  }

  return `Changed since version ${version}.`
}

/** The form's rows: adjacent number fields share a row of up to three, every other field has one to itself. */
export function fieldRows(form: Field[]): Field[][] {
  const rows: Field[][] = []

  for (const field of form) {
    const last = rows[rows.length - 1]

    if (field.kind === 'number' && last !== undefined && last.length < 3 && last.every((one) => one.kind === 'number')) {
      last.push(field)
    } else {
      rows.push([field])
    }
  }

  return rows
}

/**
 * The rows a text area has once its text is in it: from the rows it has, one more while the text does not fit, or one
 * less while it still fits in one fewer; never fewer than four or more than sixteen. `fits` asks the browser.
 */
export function rowsAfter(rows: number, fits: (rows: number) => boolean): number {
  let now = Math.min(16, Math.max(4, rows))

  if (fits(now)) {
    while (now > 4 && fits(now - 1)) {
      now--
    }
  } else {
    while (now < 16 && !fits(now)) {
      now++
    }
  }

  return now
}

/** The text with every `\r\n` read as `\n`, as a text area holds it. */
const asTyped = (text: string): string => text.replace(/\r\n/g, '\n')

/**
 * What a long text field's typed text is stored as, given the stored text. A text area holds `\n` only: when the typed
 * text is the stored one read that way, the stored text is the value; when the stored text has `\r\n` and no bare `\n`,
 * the typed text is written with `\r\n`, so an unrelated edit does not rewrite every line.
 */
function withStoredLineEndings(typed: string, was: { set: boolean; value: unknown }): string {
  if (!was.set || typeof was.value !== 'string' || !was.value.includes('\r\n')) {
    return typed
  }

  if (typed === asTyped(was.value)) {
    return was.value
  }

  return /(^|[^\r])\n/.test(was.value) ? typed : typed.replace(/\n/g, '\r\n')
}

/** The config with `key` holding `value` even when that is empty, in the place the key has, or last. */
function withStored(config: Config, key: string, value: unknown): Config {
  return Object.prototype.hasOwnProperty.call(config, key)
    ? Object.fromEntries(Object.entries(config).map(([name, held]) => [name, name === key ? value : held]))
    : { ...config, [key]: value }
}

/**
 * The config after a field's new value, which `withSetting` makes with two exceptions that keep what the stored version
 * has: a field emptied whose key the stored version holds with a value that is itself empty (`[]`, `""`, `{}`) gets
 * that value back, so the key can be reached again by hand; and a long text keeps the line endings it was stored with.
 */
export function withField(config: Config, field: Field, value: unknown, was: { set: boolean; value: unknown }): Config {
  if (empty(value)) {
    return was.set && empty(was.value) ? withStored(config, field.key, was.value) : withSetting(config, field.key, value)
  }

  return withSetting(config, field.key, field.kind === 'long_text' && typeof value === 'string' ? withStoredLineEndings(value, was) : value)
}
