import { pathWords } from '../../format'
import { isObject } from '../../plain'
import type { Field, GraphNode, Registry } from '../../types'
import { modelTakesTemperature, settingsOf, TEMPERATURE } from './model'
import { fieldAt, heldFrom, insideAt, isList, rowsWith, BAD_INPUT, type Unsent } from './unsent'
import { alsoStored, fieldsOfNode, OTHERS_LABEL, othersLabel, takesTemperature } from './values'

/** The words of the texts that no box of a form shows. */
export const KEPT_TEXT = {
  label: 'Kept text without a field',
  gone: (whose: Part['whose'], name: string): string => `${whose} no longer has the field "${name}".`,
  stands: (name: string): string => `The field "${name}" does not show this text now.`,
  typed: 'You had typed:',
  noNumber: 'You had typed something that is not a number.',
  remove: (name: string): string => `Remove the text typed for "${name}"`,
  removed: (name: string): string => `The text typed for "${name}" is removed.`,
}

/** The key a form marks the fault of these texts by: it is no field's key. */
export const KEPT_FAULT = '\u0000kept'

type Node = Pick<GraphNode, 'type' | 'config'>

/** The part of a form whose texts are listed: the fields it draws now. */
export interface Part {
  whose: 'This node' | 'This check' | 'The judge'
  /** A box's path in the part as the path of a like box in a node. */
  read: (path: string) => string
  form: readonly Field[]
  /** The settings of its model, the temperature with them; null while the models are not read. */
  model: readonly Pick<Field, 'key' | 'label'>[] | null
  /** Whether its rows of options are drawn. */
  options: boolean
  /** The label of the JSON of the rest; null where there is none. */
  others: string | null
}

const OPTIONS = 'guard-options--options'

export function partOfNode({ type, config }: Node, registry: Registry | null): Part {
  const form = fieldsOfNode(registry, type, config)

  return {
    whose: 'This node',
    read: (path) => path,
    form,
    model: [...(takesTemperature(type, form) && modelTakesTemperature(config.model, registry) ? [TEMPERATURE] : []), ...settingsOf(config.model, registry)],
    options: type === 'guard' && registry?.guard_details?.some((one) => one.name === config.use) === true,
    others: alsoStored(config, form, registry, type) !== null ? null : othersLabel(form),
  }
}

/** A check of a case, whose fields its kind names; `options` says whether its rows of options are drawn. */
export const partOfCheck = (form: readonly Field[], options: boolean): Part => ({
  whose: 'This check',
  read: (path) => path.replace(/^-options/, OPTIONS).replace(/^-field-/, ''),
  form,
  model: [],
  options,
  others: null,
})

/** The model of a case set's judge, which takes a temperature by itself. */
export const partOfJudge = (form: readonly Field[], model: unknown, registry: Registry | null): Part => ({
  whose: 'The judge',
  read: (path) => path.replace(/^settings--/, 'model-settings--').replace(/^temperature$/, 'model-settings--setting-temperature'),
  form,
  model: registry === null ? null : [...(modelTakesTemperature(model, registry) ? [TEMPERATURE] : []), ...settingsOf(model, registry)],
  options: false,
  others: null,
})

/** The keys a path of a box leads by, and the place of its row where it is in one. */
interface Place {
  /** The block that draws the box: the form with a guard's fields, the model's settings, the rows of options, or the JSON of the rest. */
  block: 'form' | 'model' | 'options' | 'others'
  key: string
  row: number | null
  inner: string | null
}

function placeOf(path: string, form: readonly Field[]): Place {
  const whole = { row: null, inner: null }

  if (path === 'others') {
    return { block: 'others', key: OTHERS_LABEL, ...whole }
  }

  const setting = /^model-settings--(?:setting-(.+)|field-\d+)$/.exec(path)

  if (setting !== null) {
    return { block: 'model', key: setting[1] ?? 'temperature', ...whole }
  }

  const option = /^guard-options--options(?:--option-(\d+)-.*)?$/.exec(path)

  if (option !== null) {
    return { block: 'options', key: 'options', row: option[1] === undefined ? null : Number(option[1]), inner: null }
  }

  // Of a field nobody describes any more, the key ends where a box inside it begins.
  const key = fieldAt(path, form)?.key ?? (insideAt(path) > 0 ? path.slice(0, insideAt(path)) : path)
  const rest = path.slice(key.length)
  const row = /^-(?:-row-)?(\d+)-/.exec(rest)?.[1]

  return { block: 'form', key, row: row === undefined ? null : Number(row), inner: /--field-(.+)$/.exec(rest)?.[1] ?? null }
}

/** The names of the field a kept text was typed in, each by its label where the part still has it with one, and whether it has them all. */
function named({ block, key, inner }: Place, part: Part): { names: string[]; stands: boolean } {
  if (block === 'options') {
    return { names: [key], stands: part.options }
  }

  if (block === 'others') {
    return { names: [part.others ?? key], stands: part.others !== null }
  }

  if (block === 'model' && part.model === null) {
    return { names: [key === TEMPERATURE.key ? TEMPERATURE.label : key], stands: true }
  }

  const field = (block === 'model' ? part.model! : part.form).find((one) => one.key === key)
  const within = inner === null ? undefined : (field as Field | undefined)?.fields?.find((one) => one.key === inner)

  return { names: [field?.label || key, ...(inner === null ? [] : [within?.label || inner])], stands: field !== undefined && (inner === null || within !== undefined) }
}

/** What the page keeps beside what a person typed in a row. */
const MARKS = ['key', 'added', 'read', 'last', 'back']

const rowTyped = (row: unknown): unknown =>
  isObject(row)
    ? 'item' in row
      ? row.item
      : 'first' in row
        ? (isObject(row.held) ? row.held.value : row.first)
        : Object.fromEntries(
            Object.entries(row)
              .filter(([key]) => !MARKS.includes(key))
              .map(([key, value]) => [key, (key === 'fields' || key === 'labels') && Array.isArray(value) ? value.map(rowTyped) : value]),
          )
    : Array.isArray(row)
      ? row.map(rowTyped)
      : row

const isTexts = (held: readonly unknown[]): held is string[] => held.every((one) => typeof one === 'string')

/** What a person typed, of the text a box held; null for what its browser read as no number, whose text it does not give. */
function typedOf(block: Place['block'], text: string): string | null {
  const held = block === 'others' ? null : heldFrom(text, isList)

  if (held === null) {
    return text === BAD_INPUT ? null : text
  }

  // A length of time holds its number and its unit; a value compared with holds its kind, its text, its choice and a mark.
  if (held.length === 2 && isTexts(held)) {
    return held[0] === BAD_INPUT ? null : held.join(' ')
  }

  if (held.length === 4 && isTexts(held.slice(0, 3)) && typeof held[3] === 'boolean') {
    return String(held[1] === '' ? held[2] : held[1])
  }

  return JSON.stringify(held.map(rowTyped), null, 2)
}

/** What a text no box shows is said as: its field by the names a person knows it by, the sentence before it, and the text itself. */
export function keptText(path: string, text: string, beside: Unsent, part: Part): { name: string; sentence: string; typed: string | null } {
  const place = placeOf(part.read(path), part.form)
  const typed = typedOf(place.block, text)
  const { names, stands } = named(place, part)
  let name = pathWords([names[0]!, ...(place.row === null ? [] : [`item ${place.row + 1}`]), ...names.slice(1)])

  if (place.block === 'options' && place.row !== null) {
    const rows = [...beside].find(([other]) => part.read(other) === OPTIONS)?.[1]
    const option = heldFrom(rows, rowsWith<{ name: string }>('name'))?.[place.row]?.name ?? ''

    name = option === '' ? `option ${place.row + 1}` : option
  }

  return { name, typed, sentence: `${stands ? KEPT_TEXT.stands(name) : KEPT_TEXT.gone(part.whose, name)} ${typed === null ? KEPT_TEXT.noNumber : KEPT_TEXT.typed}` }
}
