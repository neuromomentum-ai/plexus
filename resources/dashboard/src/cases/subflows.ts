import { byNodeForm, readByNode, rowLegend, writeByNode, type ByNodeForm, type RowKind } from './byNode'

/** What a case says a called flow answers at each sub-flow node: the part's words, its form, and what the form writes back. */

const OPTIONS = [
  ['refused', 'Refused'],
  ['failed', 'Failed'],
] as const

export const SUBFLOWS = {
  heading: 'What a called flow answers',
  intro:
    'An evaluation plays a called flow for real. To prove what the flow does when a call is refused or fails, the case can say so for a call, in order: that call is then not played, and the node leaves by that port. A call the case names no result for is played.',
  type: (name: string): string => `Sub-flow, calls ${name}`,
  result: 'Result',
  options: OPTIONS,
  legend: (n: number, result: string): string => rowLegend(OPTIONS, n, result),
  place: (n: number, node: string): string => `Result ${n} for ${node}`,
  remove: 'Remove',
  removeLabel: (n: number, node: string): string => `Remove result ${n} for ${node}`,
  add: 'Add a result',
} as const

/** A sub-flow node a case is asked at, with the name of the flow it calls. */
export interface SubflowNode {
  id: string
  name: string
}

export interface ResultRow {
  result: string
}

export type SubflowsForm = ByNodeForm<SubflowNode, ResultRow>

const RESULTS: RowKind<ResultRow> = {
  read: (result) => (typeof result === 'string' && OPTIONS.some(([value]) => value === result) ? { result } : null),
  write: (row) => row.result,
}

/** The form of a case's `subflows` for the nodes that call another flow. */
export const subflowsForm = (read: unknown, nodes: readonly SubflowNode[]): SubflowsForm => byNodeForm(RESULTS, read, nodes)

/** The `subflows` a save sends; undefined when no result is left. */
export const writeSubflows = (form: SubflowsForm): unknown => writeByNode(RESULTS, form)

/** What a case says a called flow answers, node by node as the case holds it; `other` is what is in a shape the form does not draw, as JSON. */
export const resultsRead = (read: unknown): { node: string; results: string[]; other: string }[] =>
  readByNode(RESULTS, read).map(({ node, rows, other }) => ({ node, results: rows.map((row, at) => SUBFLOWS.legend(at + 1, row.result)), other }))
