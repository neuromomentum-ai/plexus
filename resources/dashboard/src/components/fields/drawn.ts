/** What a node's form asks of the kind of a setting before it draws one. */
import type { Field, GuardDetail } from '../../types'
import { casesFrom } from '../../values/cases'
import { conditionsFrom } from '../../values/conditions'
import { goneIn, piecesOf } from '../../values/path'
import { shapedRows } from '../../values/shaped'
import { isNumbered, problemsOf, rowOfProblem, rowSaid } from './faults'
import { fieldsFrom } from './inputFields'
import { drawsStored, groupFrom, guardFields, namedTexts } from './values'

const named = (value: unknown): boolean => value === undefined || namedTexts(value) !== null

/** Whether the rows of a kind can draw a stored value; `drawsStored` answers for the kinds not named here. */
const DRAWS: Partial<Record<Field['kind'], (value: unknown) => boolean>> = {
  fields: (value) => fieldsFrom(value) !== null,
  cases: (value) => value === undefined || casesFrom(value) !== null,
  conditions: (value) => value === undefined || conditionsFrom(value) !== null,
  arguments: (value) => groupFrom(value) !== null,
  values: named,
  shaped: (value) => shapedRows(value) !== null,
  value: (value) => value === undefined || typeof value === 'string',
  given: (value) => groupFrom(value) !== null,
}

export const drawsField = (kind: Field['kind'], value: unknown): boolean =>
  (DRAWS[kind] ?? ((stored: unknown) => drawsStored(kind, stored)))(value)

/** The kinds drawn as rows, which say every problem of a stored value they cannot draw, and as rows few of them. */
const ROWS: ReadonlySet<Field['kind']> = new Set([
  'fields',
  'cases',
  'conditions',
  'arguments',
  'values',
  'shaped',
  'returns',
  'given',
] as const)

/** The names of the rows drawn for a value, of the two kinds whose rows say the problems of their own names. */
function namesIn(kind: Field['kind'], value: unknown): string[] {
  const rows = kind === 'values' ? namedTexts(value ?? {}) : kind === 'shaped' ? shapedRows(value) : null

  return (rows ?? []).map((row) => row.name)
}

/** Whether a field marks its problems itself; a text with values and a value of the run mark every one. */
const marksOwnProblems = (field: Field): boolean =>
  ROWS.has(field.kind) || field.kind === 'value' || (field.kind === 'long_text' && field.template === true)

/** Whether a field draws the form's problems where its slot stands, before its own help. */
export const placesProblems = (field: Field): boolean => ['schema', 'classes', 'returns', 'given'].includes(field.kind)

/** Whether a field says its help itself, so the form draws none under it. */
export const saysOwnHelp = (field: Field): boolean =>
  marksOwnProblems(field) || field.kind === 'schema' || field.kind === 'classes'

/** Of a step's problems, those the form says under a field: the ones its own piece, drawn for this value, does not. */
export function problemsUnder(field: Field, value: unknown, problems: readonly string[]): string[] {
  const asRows = ROWS.has(field.kind) && drawsField(field.kind, value)

  if (marksOwnProblems(field) && !asRows) {
    return []
  }

  const names = namesIn(field.kind, value)

  return problemsOf(problems, field.key, true).filter((problem) => rowOfProblem(problem, field.key, names) === '' && rowSaid(field.kind, problem) === null)
}

/** Whether a stored value reads the path: it is the bare path, or a text in it takes the path's value. */
function readsPath(value: unknown, path: string): boolean {
  if (typeof value === 'string') {
    return value === path || piecesOf(value).some((piece) => piece.path === path)
  }

  return typeof value === 'object' && value !== null && Object.values(value).some((one) => readsPath(one, path))
}

/** Whether a field, drawn for this value, says the sentence of the gone value at `path`. */
const saysGone = (field: Field, value: unknown, path: string): boolean =>
  marksOwnProblems(field) && drawsField(field.kind, value) && readsPath(value ?? field.default, path)

/**
 * The field a sentence of the check is said at: the one whose key it begins with, for a place in the field too, the
 * first that reads the gone value it names, or the one whose rows have the number it names.
 */
export function fieldOfProblem(fields: readonly Field[], sentence: string, config: Record<string, unknown>): Field | null {
  const gone = goneIn(sentence)

  return (
    fields.find((field) => problemsOf([sentence], field.key, true).length > 0) ??
    (gone === null ? undefined : fields.find((field) => saysGone(field, config[field.key], gone))) ??
    fields.find(({ kind }) => isNumbered(kind) && rowSaid(kind, sentence) !== null) ??
    null
  )
}

/**
 * Where a problem of a step leads: to one of its `own` fields or of the fields of the `guard` it uses, and there to the
 * row of this number or name, or to the option no field describes; `row` is '' where the sentence tells none.
 */
export function placeOfProblem(
  own: readonly Field[],
  sentence: string,
  config: Record<string, unknown>,
  guard: GuardDetail | null,
): { field: Field; row: number | string } | null {
  const fields = guard === null ? own : [...own, ...guardFields(guard, own.map((field) => field.key))]
  const field =
    fieldOfProblem(fields, sentence, config) ??
    fields.find((one) => rowSaid(one.kind, sentence) !== null || sentence === `${one.label} does not compile`)

  if (field !== undefined) {
    return { field, row: rowSaid(field.kind, sentence) ?? '' }
  }

  const option = [...(guard?.fields ?? []).map((one) => one.key), ...(guard?.requires ?? [])]
    .find((key) => key === rowSaid('guards', sentence))
  const described = fields.find((one) => one.key === option)
  const choice = own.find((one) => one.options === 'guards')

  if (option === undefined || (described ?? choice) === undefined) {
    return null
  }

  return described === undefined ? { field: choice!, row: option } : { field: described, row: '' }
}

/** "Given at once": the names field that offers the skills ticked under "Skills", told apart by its key. */
export const isGiven = (field: Field): boolean =>
  field.kind === 'names' && field.key === 'preload' && field.options === 'skills'
