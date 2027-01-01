import { sentences } from '../../plain'
import type { Field } from '../../types'

/** The id of the field at a dotted path of a form whose ids begin with `ids`: every dot is a dash, so it is no selector. */
export const pathId = (ids: string, path: string): string => `${ids}-${path.replace(/\./g, '-')}`

/** What a control is described by: the ids that are set, as one string, and none when none is. */
export function ariaDescribedBy(...ids: (string | null | undefined)[]): string | undefined {
  return sentences(ids).join(' ') || undefined
}

/** A control is marked invalid while sentences stand under it. */
export const ariaInvalid = (errors: readonly string[]): 'true' | undefined => (errors.length > 0 ? 'true' : undefined)

/** The id of a path's error sentences, its mark as invalid, and what describes it: its own ids, then the error's while there is one. */
export function faultAria<Path extends string = string>(
  idOf: (path: Path) => string,
  errorsOf: (path: Path) => readonly string[],
): { errorId: (path: Path) => string; invalid: (path: Path) => 'true' | undefined; described: (path: Path, ...before: (string | null | undefined)[]) => string | undefined } {
  const errorId = (path: Path): string => `${idOf(path)}-error`

  return {
    errorId,
    invalid: (path) => ariaInvalid(errorsOf(path)),
    described: (path, ...before) => ariaDescribedBy(...before, errorsOf(path).length > 0 ? errorId(path) : null),
  }
}

/** The id of a part of one row of a field of rows: the field's id, the row's key, then the part. */
export const rowControlId = (id: string, key: number | string, part: string): string => `${id}-${key}-${part}`

/** The id of a field of a step's form: the form's own id, then the field's place in the form. */
export const fieldId = (ids: string, form: readonly Field[], field: Field): string =>
  `${ids}-field-${form.indexOf(field)}`

/** A path in a step's form that begins with a field's place, as {@see fieldId} has it, begun with the field's key. */
export const byFieldKey = (path: string, form: readonly Field[]): string =>
  path.replace(/^field-(\d+)/, (slotted: string, at: string) => form[Number(at)]?.key ?? slotted)
