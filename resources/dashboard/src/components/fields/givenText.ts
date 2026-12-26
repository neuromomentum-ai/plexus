/** The text a control of a given field keeps while it cannot be sent: a number's as it is typed, a list's as rows of its items. */
import { isObject } from '../../plain'
import { inputFrom, kindOf, ownOf, stateFrom, unshown, type FieldState } from '../../runInputForm'
import type { InputField } from './inputFields'
import { heldFrom, heldText, rowsWith } from './unsent'

type Item = { item: unknown }

/** A blank item keeps its place among the others. */
export function textOfState(field: InputField, state: FieldState): string {
  if ('text' in state) {
    return state.text
  }

  const items: unknown[] = 'items' in state ? state.items.map((item) => inputFrom(field.fields, item)) : 'values' in state ? state.values : []

  return heldText(items.map((item): Item => ({ item })))
}

/** The state a kept text was made of; undefined for none, and for one kept for a field of another shape. */
export function stateOfText(field: InputField, text: string | undefined): FieldState | undefined {
  if (text === undefined) {
    return undefined
  }

  const rows = heldFrom(text, rowsWith<Item>())
  const items = rows !== null && rows.length > 0 && rows.every((row) => 'item' in row) ? rows.map((row) => row.item) : null
  const kind = kindOf(field)

  if (kind === 'number') {
    return items === null ? { text } : undefined
  }

  const stored = { [field.name]: items }
  const fits = items !== null && (kind === 'values' ? items.every((item) => typeof item === 'string') : kind === 'items' && items.every(isObject) && unshown([field], stored).length === 0)

  return fits ? ownOf(stateFrom([field], stored), field.name) : undefined
}
