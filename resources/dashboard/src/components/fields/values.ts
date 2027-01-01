/** What a form's fields decide, apart from the components that draw them, so each decision is tested alone. */
import { empty, sameConfig, withoutAt, withSetting } from '../../graph/edit'
import { listed } from './classes'
import { parsed } from './duration'
import { fieldsOf, FIXED_WORDS_CONTEXT, optionsOf, type Option } from '../../registry'
import { FAILURE_PORT, isBuiltInType } from '../../graph/builtIn'
import type { Field, GraphNode, GuardDetail, ModelEffort, ModelSetting, Registry } from '../../types'
import { MODEL_WORDS, notSentWords, settingsOf, TEMPERATURE, temperatureBox, unnamed } from './model'
import { emptyQuoted, has, isObject, isStrings, NOT_SET, replacedAt, sentence, strings } from '../../plain'
import { pathWords } from '../../format'
import { nextTicked } from './ticked'

type Config = Record<string, unknown>

/** The key a form reports a JSON field by when it holds the keys no field covers (or the whole config): it is no field's key. */
export const OTHER_KEY = '\u0000other'

/** The label of that JSON field beside the fields of a form. */
export const OTHERS_LABEL = 'Other settings'

/** Its label by the form it stands in: beside no field it is the whole of the settings. */
export const othersLabel = (form: readonly Field[]): string => (form.length > 0 ? OTHERS_LABEL : 'Settings')

/** Whether the object holds the key itself. */
/** Nothing, or an empty list or object: what a config leaves out. */
export function blank(value: unknown): boolean {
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

/** A stored list of texts as rows draw it: nothing is none; null where it is no list, or holds anything but texts. */
export function textsFrom(value: unknown): string[] | null {
  if (value === undefined || value === null) {
    return []
  }

  return isStrings(value) ? value : null
}

/** The words of a stored node a graph lacks, and the order of its nodes, where the place a field stands in names none. */
export const GRAPH_PLACES = { stored: 'Stored in this node', lacking: 'not a node of this graph', outputsFirst: false }

/** The words of a stored port the chosen node lacks, and the heading of that node's ports beside it. */
export const PORT_PLACES = { lacking: (node: string): string => `not a port of ${node}`, ports: (node: string): string => `Ports of ${node}` }

/**
 * The id of a field inside a group, or inside a row of rows, by its place: `--` begins no suffix a holder or a field adds to
 * its own id (`-label`, `-help`, `-unit`), and the place is digits, so no key can make it equal another.
 */
export const nestedId = (holder: string, index: number, row?: number): string => `${row === undefined ? holder : rowId(holder, row)}--field-${index}`

/** The id of a row of rows, by its key. */
export const rowId = (holder: string, row: number): string => `${holder}--row-${row}`

/** The kinds a field inside a group or rows may be: those of a guard's or a check's field, but a group and rows. */
export const INNER_KINDS: readonly Field['kind'][] = ['text', 'long_text', 'number', 'toggle', 'choice', 'list', 'duration', 'pattern', 'node', 'port']

/** A stored group as its fields draw it: nothing, and an empty object (which arrives as []), are an empty group; null where it is no object. */
export function groupFrom(value: unknown): Config | null {
  if (value === undefined || value === null || (Array.isArray(value) && value.length === 0)) {
    return {}
  }

  return isObject(value) ? value : null
}

/** Stored rows as their fields draw them: nothing is none; null where it is no list of objects (an empty one arrives as []). */
export function itemsFrom(value: unknown): unknown[] | null {
  if (value === undefined || value === null) {
    return []
  }

  return Array.isArray(value) && value.every((item) => groupFrom(item) !== null && item !== null) ? value : null
}

/**
 * Whether a kind's control can draw a stored value; one it cannot is shown as stored. A duration draws nothing, an empty
 * text and a text parsed() reads; a pattern, a node and a port draw nothing and a text.
 */
export function drawsStored(kind: Field['kind'], value: unknown): boolean {
  switch (kind) {
    case 'list':
    case 'returns':
      return textsFrom(value) !== null
    case 'group':
      return groupFrom(value) !== null
    case 'rows':
      return itemsFrom(value) !== null
    case 'classes':
      return listed(value) !== null
    case 'duration':
      return value === undefined || value === null || value === '' || parsed(value) !== null
    case 'pattern':
    case 'node':
    case 'port':
      return value === undefined || typeof value === 'string'
    default:
      return true
  }
}

/** A stored value in words: a text as it is (an empty one as two quotes), a number or a yes or no as written, a list of texts a line each; null for any other. */
export function wordsOf(value: unknown): string | null {
  if (typeof value === 'string') {
    return emptyQuoted(value)
  }

  if (typeof value === 'number' || typeof value === 'boolean') {
    return String(value)
  }

  return isStrings(value) && value.length > 0 ? value.join('\n') : null
}

/** What a stored list with nothing in it is said as. */
export const EMPTY_LIST = 'An empty list.'

/** A stored value as a field read only says it: its words, not set for none, an empty list said so, and JSON for any other. */
export const readWords = (value: unknown): string =>
  wordsOf(value) ?? (value === undefined ? NOT_SET : Array.isArray(value) && value.length === 0 ? EMPTY_LIST : JSON.stringify(value))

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

/** What a number field says of a number typed outside its range. */
export function rangeWords(min: number | undefined, max: number | undefined): string {
  return min !== undefined && max !== undefined ? `This is not a number from ${min} to ${max}.` : min !== undefined ? `This is not a number of ${min} or more.` : `This is not a number of ${max} or less.`
}

/** What is wrong with a number input's text, read as `numberFrom` reads it, in a sentence; none where it can be sent. */
export function numberFault(read: ReturnType<typeof numberFrom>, min?: number, max?: number): string | null {
  if (!read.ok) {
    return 'This is not a number.'
  }

  const outside = read.value !== undefined && ((min !== undefined && read.value < min) || (max !== undefined && read.value > max))

  return outside ? rangeWords(min, max) : null
}

/** The list of a `names` field after a name is ticked or unticked; an empty list is nothing. */
export function nextNames(current: unknown, name: string, ticked: boolean): unknown[] | undefined {
  const next = nextTicked<unknown>(Array.isArray(current) ? current : [], name, ticked)

  return next.length === 0 ? undefined : next
}

/** The skills a node's `skills` ticks, in its order and once; nothing of what is no name or no list. */
export function skillsTicked(config: Config): string[] {
  return [...new Set(strings(config.skills))]
}

/** The names a node's `preload` holds, as a list of names; nothing when it holds something that is no list. */
export function givenAtOnce(config: Config): string[] {
  return strings(config.preload)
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
  const kept = strings(config.preload).filter((name) => ticked.includes(name))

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
 * still runs it, and a save keeps it), a flow that is not here, a value outside a fixed list. A model's choice says it
 * apart, so it has none.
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
    case 'mailboxes':
      return 'not registered here'
    case 'knowledge':
      return 'not in this version'
    case 'skills':
      return 'not in the library'
    case 'flows':
      return 'no flow is named so here'
    default:
      return 'not one of the choices'
  }
}

/**
 * A box an option, ticked when the list holds it; then a ticked box for each name the list holds that is no option,
 * said to be what `said` says, or what the source of the options says when `said` is left out.
 */
export function namesRows(current: unknown, options: Option[], source: Field['options'], said?: string): NameRow[] {
  const names = strings(current)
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
export function refuseOthers(value: unknown, form: Field[], held: readonly string[] | null = null, below: readonly Field[] = []): string | null {
  if (value === undefined || (Array.isArray(value) && value.length === 0)) {
    return null
  }

  if (!isObject(value)) {
    return 'This is not an object of settings.'
  }

  const covered = formKeys(form)
  const under = formKeys(below)
  const key = Object.keys(value).find((name) => covered.has(name) || under.has(name))

  if (key !== undefined) {
    return `${key} has a field of its own ${under.has(key) ? 'below' : 'above'}.`
  }

  return held !== null && valueAt(value, held) !== undefined ? `${pathWords(held)} has a field of its own above.` : null
}

export const TRY_AGAIN = 'try_again'
export const ON_FAILURE = 'on_failure'
export const FAILURE_LABEL = 'When this step fails'

/** The words a failure's field offers, in order. A number of tries is stored as the place of its word among them. */
const offeredWords = (field: Field): string[] => optionsOf(field, FIXED_WORDS_CONTEXT).map((option) => option.value)

/** What is stored for the word chosen in a failure's field; undefined, the default, stays. */
export const failureStored = (field: Field, word: unknown): unknown => (field.key === TRY_AGAIN && typeof word === 'string' ? offeredWords(field).indexOf(word) : word)

/**
 * A stored setting of a failed step as its choice is given it: a word of its options, or for a value never stored, its
 * JSON.
 */
export function failureShown(field: Field, config: Config): string | undefined {
  const stored = config[field.key]

  if (stored === undefined) {
    return undefined
  }

  if (field.key === TRY_AGAIN) {
    return (typeof stored === 'number' && stored > 0 ? offeredWords(field)[stored] : undefined) ?? JSON.stringify(stored)
  }

  return stored === FAILURE_PORT ? FAILURE_PORT : JSON.stringify(stored)
}

/** A stored setting of a failed step in the words its choice says it in. */
export function failureSaid(field: Field, config: Config): string {
  const shown = failureShown(field, config)
  const said = choiceOptions(shown, optionsOf(field, FIXED_WORDS_CONTEXT), field.options).find((option) => option.value === shown)

  return said?.label ?? shown ?? ''
}

/** The keys the fields of the form hold. */
export const formKeys = (form: readonly Field[]): Set<string> => new Set(form.map((field) => field.key))

/**
 * The config with the keys no field covers replaced by what the JSON field holds; the covered keys stay as they are.
 * The string a choice holds at the `held` path stays too, written back where the others leave room for it.
 */
export function withOthers(config: Config, form: Field[], others: unknown, held: readonly string[] | null = null): Config {
  const covered = formKeys(form)
  const kept = Object.entries(config).filter(([key]) => covered.has(key))
  const result = Object.fromEntries([...kept, ...(isObject(others) ? Object.entries(others) : [])])
  const effort = held === null ? undefined : valueAt(config, held)

  return held !== null && typeof effort === 'string' && fitsPath(result, held) ? setAt(result, held, effort) : result
}

/** Whether every parent on the path of the config is absent, an object or an empty list, and the value absent or a string. */
function fitsPath(config: Config, path: readonly string[]): boolean {
  const value = valueAt(config, path)

  return reaches(config, path) && (value === undefined || typeof value === 'string')
}

/** Whether a form draws the model's block: its model is chosen among the models, and it has no `options` field of its own. */
export function drawsModelBlock(form: readonly Field[]): boolean {
  return form.some((field) => field.key === 'model' && field.kind === 'choice' && field.options === 'models') && !form.some((field) => field.key === 'options')
}

/** The entry of the catalog whose Effort the node's form draws in the model's block; none when a condition fails. */
export function effortChoice(form: Field[], config: Config, efforts: readonly ModelEffort[] | undefined): ModelEffort | null {
  if (efforts === undefined || !drawsModelBlock(form)) {
    return null
  }

  return effortOf(config, efforts)
}

/**
 * The entry of the catalog whose Effort is drawn for the config's model and provider, where its path can hold a
 * choice; none otherwise.
 */
export function effortOf(config: Config, efforts: readonly ModelEffort[]): ModelEffort | null {
  const { model, provider } = config

  if (typeof model !== 'string') {
    return null
  }

  return efforts.find((entry) => entry.model === model && (provider === undefined || provider === '' || provider === entry.provider) && fitsPath(config, heldPath(entry))) ?? null
}

/** Whether a value can be written at the path: each parent on it is absent, an object or an empty list. */
export function reaches(config: Config, path: readonly string[]): boolean {
  let current: unknown = config

  for (const key of path.slice(0, -1)) {
    if (!isObject(current) || !has(current, key)) {
      return isObject(current)
    }

    const next = current[key]

    if (Array.isArray(next) && next.length === 0) {
      return true
    }

    current = next
  }

  return isObject(current)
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
 * The config after a new value at the path. `undefined` takes the key out with each parent it empties, but a
 * parent the stored version holds empty (`[]`, `{}`) gets that value back, as an emptied field does (`withField`).
 */
export function withValueAt(config: Config, path: readonly string[], value: unknown, was: Config | null): Config {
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

/** What the Effort select offers: Not given, the catalog's values in order, and a stored value the catalog does not list, noted. */
export function effortOptions(choice: ModelEffort, current: unknown): Option[] {
  const options = [{ value: '', label: MODEL_WORDS.notGiven }, ...choice.values.map((value) => ({ value, label: value }))]

  const held = sentence(current)

  return held !== null && !choice.values.includes(held)
    ? [...options, { value: held, label: `${held} (not in the catalog for this model)` }]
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

/**
 * The line under a field whose value differs from the stored version's, or nothing when it does not differ. `named`
 * names the key where its value cannot be said, as a list of removed keys does.
 */
export function changedLine(label: string, version: number, was: { set: boolean; value: unknown }, now: unknown, named = false): string | null {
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

  return named ? `${label} has been removed since version ${version}.` : `Changed since version ${version}.`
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
  return has(config, key)
    ? replacedAt(config, key, value)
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

/** The fields a guard or a check says for its options. A required choice has no default to stand on: it must be stored. */
export function optionFields(said: { fields: Field[]; requires: string[] }): Field[] {
  return said.fields.map((field) => (field.kind === 'choice' && said.requires.includes(field.key) ? { ...field, default: undefined } : field))
}

/** A guard's fields, but one keyed as a key of the node's own, which the node's field draws. */
export function guardFields(guard: GuardDetail, own: readonly string[]): Field[] {
  return optionFields(guard).filter((field) => !own.includes(field.key))
}

/** The guard a guard node uses, as the registry describes it; null for another type, or a guard it does not hold. */
export const guardOf = (registry: AlsoRegistry, type: string, config: Config): GuardDetail | null =>
  type === 'guard' ? (registry?.guard_details?.find((detail) => detail.name === config.use) ?? null) : null

/**
 * The keys that hold the options of the guard a guard node uses: what the guard says and requires, or every key of the
 * config where it says no fields. None for another node.
 */
export function optionKeys(config: Config, form: readonly Field[], registry: AlsoRegistry, type: string): string[] {
  const guard = guardOf(registry, type, config)

  if (guard === null) {
    return []
  }

  const said = guardFields(guard, [...formKeys(form)]).map((field) => field.key)

  return said.length === 0 ? Object.keys(config) : [...said, ...guard.requires]
}

/** The fields a node's settings are read by: its type's form, and on a guard node the fields of the guard it uses. */
export function fieldsOfNode(registry: Registry | null, type: string, config: Config): Field[] {
  const form = fieldsOf(registry, type)
  const guard = guardOf(registry, type, config)

  return guard === null ? form : [...form, ...guardFields(guard, form.map((field) => field.key))]
}

/** Whether the model's block draws a temperature: on the package's three types that call a model, where the block is drawn. */
export function takesTemperature(type: string, form: readonly Field[]): boolean {
  return ['agent', 'classify', 'judge'].includes(type) && drawsModelBlock(form)
}

/** The id of the model's block, after the id of the node's form. */
export const MODEL_BLOCK = 'model-settings'

/** The id of the model's block of a judge, after the id of the judge's form. */
export const JUDGE_BLOCK = 'settings'

/** The id of the temperature's box in the model's block. */
export const temperatureId = (block: string): string => nestedId(block, 1)

/** The id the text of a setting's box is held by: by its key, as the application may name another setting before it. */
export const settingId = (block: string, key: string): string => `${block}--setting-${key}`

/** A box of the model's block: the id its text is held by, where it writes, and the range of a number. */
export interface ModelBox {
  id: string
  path: string[]
  min?: number
  max?: number
}

/**
 * The boxes of the model's block `block` under its effort: the temperature, where `temperature` says that it is read and
 * the model takes one, and the settings whose path the config can hold.
 */
export function modelBoxes(block: string, model: string | null, config: Config, registry: Registry | null, temperature: boolean): { temperature: (ModelBox & { max: number; off: boolean }) | null; settings: (ModelBox & { setting: ModelSetting })[] } {
  const heat = temperature ? temperatureBox(model, config.options, registry) : null

  return {
    temperature: heat === null ? null : { id: temperatureId(block), path: [TEMPERATURE.key], min: 0, max: heat.highest, off: heat.off },
    settings: settingsOf(model, registry)
      .map((setting) => ({ setting, id: settingId(block, setting.key), path: ['options', ...setting.path], min: setting.min, max: setting.max }))
      .filter(({ path }) => reaches(config, path)),
  }
}

/** A key the list "Also stored in this node" shows: its path, its value, and why it is not sent where one is said. */
export interface StoredEntry {
  path: string[]
  value: unknown
  why?: string
  /** Shown in the place of the path and the value: a text as it was typed, if there is one, and what its "Remove" is called. */
  typed?: { text: string | null; remove: string }
}

/** The words of the list of what a node stores that no field draws. */
export const ALSO_STORED = {
  label: 'Also stored in this node',
  nodeHelp: "Keys this node's type does not describe. Nothing of the package reads them; they are kept as they are. A key is set by a field above, in code or in a flow file, never typed here.",
  optionsHelp: 'Settings of the model that no field above describes. They are given to the model as they are. To set one here, your application names it in its config.',
}

type AlsoRegistry = Pick<Registry, 'model_efforts' | 'model_settings' | 'model_details' | 'guard_details'> | null

/**
 * What a node of the package's types stores that no field draws: a temperature that is not sent, the keys of the node
 * nobody describes, and the keys of `options` the model's block does not draw; an empty `options` holds none of them.
 * Null for an application's type.
 */
export function alsoStored(config: Config, form: readonly Field[], registry: AlsoRegistry, type: string): { temperature: StoredEntry[]; node: StoredEntry[]; options: StoredEntry[] } | null {
  if (!isBuiltInType(type)) {
    return null
  }

  const covered = new Set([...formKeys(form), ...optionKeys(config, form, registry, type)])
  const model = sentence(config.model)
  const options = config.options
  const temperature: StoredEntry[] = []
  // The paths of the options the block draws; null where it draws none of them.
  let named: string[][] | null = null

  // An empty list is how an empty object arrives: the block writes into it.
  if (drawsModelBlock(form) && (isObject(options) || (Array.isArray(options) && options.length === 0))) {
    covered.add('options')
    const effort = effortChoice([...form], config, registry?.model_efforts)
    named = [...(effort === null ? [] : [effort.path]), ...settingsOf(model, registry).map((setting) => setting.path).filter((path) => reaches(config, ['options', ...path]))]
  }

  if (takesTemperature(type, form) && has(config, 'temperature')) {
    covered.add('temperature')
    const why = notSentWords(config.temperature, model, registry?.model_details ?? [], valueAt(config, ['options', 'thinking']))

    if (why !== undefined) {
      temperature.push({ path: ['temperature'], value: config.temperature, why })
    }
  }

  return {
    temperature,
    node: Object.entries(config)
      .filter(([key]) => !covered.has(key))
      .map(([key, value]) => ({ path: [key], value })),
    options: named === null ? [] : unnamed(options, named).map((entry) => ({ path: ['options', ...entry.path], value: entry.value })),
  }
}
