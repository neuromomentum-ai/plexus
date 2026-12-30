/** What a node's form asks of the kind of a setting before it draws one. */
import type { Field } from '../../types'
import { casesFrom } from '../../values/cases'
import { conditionsFrom } from '../../values/conditions'
import { shapedRows } from '../../values/shaped'
import { fieldsFrom } from './inputFields'
import { drawsStored, groupFrom, namedTexts } from './values'

const named = (value: unknown): boolean => value === undefined || namedTexts(value) !== null

/** Whether the rows of a kind can draw a stored value; `drawsStored` answers for the kinds not named here. */
const DRAWS: Partial<Record<Field['kind'], (value: unknown) => boolean>> = {
  fields: (value) => fieldsFrom(value) !== null,
  cases: (value) => value === undefined || casesFrom(value) !== null,
  conditions: (value) => value === undefined || conditionsFrom(value) !== null,
  arguments: named,
  values: named,
  shaped: (value) => shapedRows(value) !== null,
  value: (value) => value === undefined || typeof value === 'string',
  given: (value) => groupFrom(value) !== null,
}

export const drawsField = (kind: Field['kind'], value: unknown): boolean =>
  (DRAWS[kind] ?? ((stored: unknown) => drawsStored(kind, stored)))(value)

const SAYS_HELP: ReadonlySet<Field['kind']> = new Set([
  'fields',
  'schema',
  'cases',
  'conditions',
  'arguments',
  'values',
  'shaped',
  'classes',
  'returns',
  'given',
  'value',
] as const)

/** Whether a field says its help itself, so the form draws none under it; a text with values does. */
export const saysOwnHelp = (field: Field): boolean =>
  SAYS_HELP.has(field.kind) || (field.kind === 'long_text' && field.template === true)
