import { ref, type Ref } from 'vue'
import { focusAfter, removeRow } from '../../navigation'
import { keyMaker } from '../../plain'
import { invalidOnce } from './faults'
import { rowControlId } from './ids'
import { useStored } from './stored'
import { heldFrom, heldText, provideRowPlaces, rowsWith, useUnsent } from './unsent'

/**
 * A row as the page holds it. `drawn` is the value its compared controls were drawn with, made again when `epoch`
 * changes, undefined for a row of no value; `bad` holds that one of them holds no value; `fresh` that it was never touched.
 */
export interface KeyedRow<R extends { value: unknown; none?: boolean }> {
  key: number
  row: R
  drawn: R['value'] | undefined
  epoch: number
  bad: boolean
  fresh: boolean
}

/**
 * The rows of a field of compared rows, `first` as stored or null where rows cannot draw it, written by `write` on each
 * edit. `id` is the field's: the focus goes to its `{id}-add` once a row is removed or the field restarted.
 */
export function useKeyedRows<R extends { value: unknown; none?: boolean }>(
  id: string,
  first: R[] | null,
  write: (rows: R[]) => unknown,
  blank: () => R,
  update: (value: unknown) => void,
  invalid: (invalid: boolean) => void,
) {
  type Row = KeyedRow<R>

  const nextKey = keyMaker()
  const rowOf = (row: R, fresh = false): Row => ({ key: nextKey(), row, drawn: row.none === true ? undefined : row.value, epoch: 0, bad: false, fresh: fresh || row.none === true })

  const rows = ref((first ?? []).map((row) => rowOf(row))) as Ref<Row[]>
  const { stored, restart } = useStored(first === null, () => {
    edit([])
    focusAfter(`${id}-add`)
  })

  const say = invalidOnce(invalid)

  const unsent = useUnsent(() => id)
  const was = heldFrom(unsent.was(), rowsWith<R>())

  if (was !== null && !stored.value) {
    rows.value = was.map((row) => rowOf(row))
  }

  const typedIn = provideRowPlaces(() => `${id}-`, () => rows.value.map((one) => one.key))
  const typedBad = (one: Row): boolean => one.bad && typedIn(one.key, one.row, blank())
  unsent.hold(() => (rows.value.some(typedBad) ? heldText(rows.value.map((one) => one.row)) : null))

  function report(): void {
    say(rows.value.some((one) => one.bad))
  }

  function edit(next: Row[]): void {
    rows.value = next
    report()
    update(write(next.map((one) => one.row)))
  }

  /** A compared control that holds no value, or holds one again: said here, and written by `noValue` or an update. */
  function mark(key: number, bad: boolean): void {
    rows.value = rows.value.map((one) => (one.key === key ? { ...one, bad } : one))
    report()
  }

  const change = (key: number, part: Partial<R>, more: Partial<Row> = {}): void =>
    edit(rows.value.map((one) => (one.key === key ? { ...one, ...more, row: { ...one.row, ...part } } : one)))

  /** The compared control holds no value: the row is written with no way of comparing. */
  function noValue(one: Row): void {
    if (one.row.none !== true) {
      change(one.key, { none: true } as Partial<R>)
    }
  }

  function remove(index: number): void {
    removeRow(rows.value, index, edit, `${id}-add`)
  }

  const controlId = (one: Row, part: string): string => rowControlId(id, one.key, part)

  /** A row as it is added, holding `blank`. */
  const newRow = (): Row => rowOf(blank(), true)

  return { rows, stored, restart, newRow, edit, mark, change, noValue, remove, controlId }
}

/** A field as the rows hold it: `key` keeps its box, and focus, while it moves; the fields of a group are rows too. */
export type Keyed<Field extends { fields: Field[] }> = Omit<Field, 'fields'> & { key: number; fields: Keyed<Field>[] }

/** Fields as rows, each, at every level, with a key `nextKey` gives and no other row holds. */
export const keyedFields = <Field extends { fields: Field[] }>(fields: readonly Field[], nextKey: () => number): Keyed<Field>[] =>
  fields.map((field) => ({ ...field, key: nextKey(), fields: keyedFields(field.fields, nextKey) }))
