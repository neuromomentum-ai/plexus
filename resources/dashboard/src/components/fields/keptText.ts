import { pathWords } from '../../format'
import { isObject } from '../../plain'
import { fieldsOfArguments, namedBy } from '../../values/arguments'
import { fieldsOfGiven } from '../../values/given'
import type { Field, GraphNode, Registry } from '../../types'
import type { InputField } from './inputFields'
import { modelTakesTemperature, settingsOf, TEMPERATURE } from './model'
import { fieldAt, heldFrom, insideAt, isList, rowsWith, BAD_INPUT, type Unsent } from './unsent'
import { alsoStored, fieldsOfNode, guardOf, JUDGE_BLOCK, MODEL_BLOCK, OTHERS_LABEL, othersLabel, settingId, takesTemperature, temperatureId } from './values'

/** The words of the texts that no box of a form shows. */
export const KEPT_TEXT = {
  label: 'Kept text without a field',
  gone: (whose: Part['whose'], name: string): string => `${whose} no longer has the field "${name}".`,
  stands: (name: string): string => `The field "${name}" does not show this text now.`,
  typed: 'You had typed:',
  noNumber: 'You had typed something that is not a number.',
  /** `check` is the number of the check the text stands under, null under anything else. */
  remove: (name: string, order: string, check: number | null): string => `Remove the text typed for "${name}"${order}${check === null ? '' : ` in check ${check}`}`,
  removed: (name: string, order: string): string => `The text typed for "${name}"${order} is removed.`,
  /** Which of the texts of one name it is; nothing for the only one. */
  order: (at: number, count: number): string => (count > 1 ? ` (${at} of ${count})` : ''),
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

/** The fields of the arguments the tool of a node names; null where it is not known to name them. */
function namedByTool({ config }: Node, registry: Registry | null): InputField[] | null {
  const named = namedBy(registry, config.tool)

  return named === null ? null : fieldsOfArguments(named)
}

const withFields = (field: Field, fields: readonly InputField[] | null): Field => (fields === null ? field : { ...field, fields: fieldsOfGiven(fields) })

/** A node's form; `given` are the fields the version a sub-flow node calls takes, null where none is read. */
export function partOfNode(node: Node, registry: Registry | null, given: readonly InputField[] | null = null): Part {
  const { type, config } = node
  const byKind: Partial<Record<Field['kind'], () => readonly InputField[] | null>> = { given: () => given, arguments: () => namedByTool(node, registry) }
  const form = fieldsOfNode(registry, type, config).map((field) => withFields(field, byKind[field.kind]?.() ?? null))

  return {
    whose: 'This node',
    read: (path) => path,
    form,
    model: [...(takesTemperature(type, form) && modelTakesTemperature(config.model, registry) ? [TEMPERATURE] : []), ...settingsOf(config.model, registry)],
    options: guardOf(registry, type, config) !== null,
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
  read: (path) => (path === TEMPERATURE.key ? temperatureId(MODEL_BLOCK) : path.replace(settingId(JUDGE_BLOCK, ''), settingId(MODEL_BLOCK, ''))),
  form,
  model: registry === null ? null : [...(modelTakesTemperature(model, registry) ? [TEMPERATURE] : []), ...settingsOf(model, registry)],
  options: false,
  others: null,
})

/** The kinds whose fields are not known while nothing says them. */
const DRAWN_LATER: ReadonlySet<string | undefined> = new Set(['given', 'arguments'])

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

  if (path === temperatureId(MODEL_BLOCK)) {
    return { block: 'model', key: TEMPERATURE.key, ...whole }
  }

  const setting = settingId(MODEL_BLOCK, '')

  if (path.startsWith(setting)) {
    return { block: 'model', key: path.slice(setting.length), ...whole }
  }

  const option = /^guard-options--options(?:--option-(\d+)-.*)?$/.exec(path)

  if (option !== null) {
    return { block: 'options', key: 'options', row: option[1] === undefined ? null : Number(option[1]), inner: null }
  }

  // Of a field nobody describes any more, the key ends where a box inside it begins, unless a field with no such box has that key.
  const outer = insideAt(path) > 0 ? path.slice(0, insideAt(path)) : path
  const key = fieldAt(path, form)?.key ?? (form.some((field) => field.key === outer) ? path : outer)
  const rest = path.slice(key.length)
  const row = /^-(?:-row-)?(\d+)-/.exec(rest)?.[1]

  return { block: 'form', key, row: row === undefined ? null : Number(row), inner: /--field-(.+)$/.exec(rest)?.[1] ?? null }
}

/**
 * The names of the field a kept text was typed in, each by its label where the part still has it with one, and whether
 * it has them all: of what a called run is given with no version read, none is known to be gone.
 */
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

  const field: Partial<Field> | undefined = (block === 'model' ? part.model! : part.form).find((one) => one.key === key)
  const names = [field?.label || key]
  let last = field

  for (const name of inner?.split('--field-') ?? []) {
    last = last?.fields?.find((one) => one.key === name)
    names.push(last?.label || name)
  }

  return { names, stands: last !== undefined || (DRAWN_LATER.has(field?.kind) && field!.fields === undefined) }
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
