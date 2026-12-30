/** The three kinds of a Transform's value, and what a row being edited holds and stores. */
import type { Action, ShapedRow } from '../../values/shaped'

export type SourceKind = 'path' | 'text' | 'fixed'

export const SOURCE_KINDS: readonly { value: SourceKind; label: string }[] = [
  { value: 'path', label: 'A value from an earlier step' },
  { value: 'text', label: 'A text' },
  { value: 'fixed', label: 'A fixed value' },
]

const BLANK: Record<SourceKind, ShapedRow['from']> = { path: { path: '' }, text: '', fixed: { value: '' } }

export interface EditedRow {
  key: number
  name: string
  /** As stored, but for its name. */
  row: ShapedRow
  /** The row as it was when a kind was last left. */
  kept: Partial<Record<SourceKind, ShapedRow>>
}

export const editedRow = (key: number, row: ShapedRow = { name: '', from: BLANK.path }): EditedRow => ({
  key,
  name: row.name,
  row,
  kept: {},
})

export const storedRow = ({ name, row }: EditedRow): ShapedRow => ({ ...row, name })

export function sourceKind({ from }: ShapedRow): SourceKind {
  return typeof from === 'string' ? 'text' : 'path' in from ? 'path' : 'fixed'
}

/** The row with these actions, and with no key for none. */
export function withActions({ then: _, ...row }: ShapedRow, then: Action[]): ShapedRow {
  return then.length === 0 ? row : { ...row, then }
}

/** The row turned to another kind: with what that kind held last, else blank. */
export function turned({ row, kept }: EditedRow, kind: SourceKind): Pick<EditedRow, 'row' | 'kept'> {
  return {
    row: kept[kind] ?? { ...withActions(row, []), from: BLANK[kind] },
    kept: { ...kept, [sourceKind(row)]: row },
  }
}
