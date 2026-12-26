import { isObject } from '../plain'
import { byNodeForm, readByNode, rowLegend, writeByNode, type ByNodeForm, type RowKind } from './byNode'

/** What a case says the person answers at each approval node: the part's words, its form, and what the form writes back. */

const OPTIONS = [
  ['yes', 'Yes'],
  ['no', 'No'],
  ['none', 'No answer'],
] as const

export const APPROVALS = {
  heading: 'What the person answers',
  /** What an approval with no answer does, for these nodes: another thing in a called flow than in the flow's own version. */
  intro: (nodes: readonly ApprovalNode[]): string =>
    `An evaluation has nobody to ask, so the case says what the person answers at each approval, in order. ${
      nodes.some((node) => node.flow !== null)
        ? 'An approval of this flow the case gives no answer for is an error. One of a called flow fails that call, and the node that calls leaves by failed.'
        : 'An approval the case gives no answer for is an error.'
    }`,
  /** `flow`: the name of the called flow the approval stands in, null for one of the flow's own. */
  type: (flow: string | null): string => (flow === null ? 'Approval' : `Approval in ${flow}`),
  answer: 'Answer',
  note: 'Note',
  options: OPTIONS,
  legend: (n: number, answer: string): string => rowLegend(OPTIONS, n, answer),
  place: (n: number, node: string): string => `Answer ${n} for ${node}`,
  remove: 'Remove',
  removeLabel: (n: number, node: string): string => `Remove answer ${n} for ${node}`,
  add: 'Add an answer',
} as const

type Rest = Record<string, unknown>

/** An approval node a case is asked at, with the name of the called flow it stands in; null for one of the flow's own. */
export interface ApprovalNode {
  id: string
  flow: string | null
}

export interface AnswerRow {
  answer: string
  note: string
  /** The answer as read; null for a row added in the form. */
  read: Rest | null
}

export type ApprovalsForm = ByNodeForm<ApprovalNode, AnswerRow>

/** The ids of the graph's `approval` nodes, in the graph's order. */
export const approvalNodes = (graph: { nodes: readonly { id: string; type: string }[] } | null): string[] =>
  (graph?.nodes ?? []).filter((node) => node.type === 'approval').map((node) => node.id)

/** Whether a row can show the whole of an answer: one of the three, with a text as its note at most. */
const drawable = (answer: unknown): answer is Rest =>
  isObject(answer) &&
  OPTIONS.some(([value]) => value === answer.answer) &&
  (answer.note === undefined || typeof answer.note === 'string') &&
  Object.keys(answer).every((key) => key === 'answer' || key === 'note')

const noteOf = (read: Rest): string => (typeof read.note === 'string' ? read.note : '')

function writeRow(row: AnswerRow): Rest {
  if (row.read !== null && row.answer === row.read.answer && row.note === noteOf(row.read)) {
    return row.read
  }

  return { answer: row.answer, ...(row.note.trim() === '' ? {} : { note: row.note }) }
}

const ANSWERS: RowKind<AnswerRow> = {
  read: (answer) => (drawable(answer) ? { answer: String(answer.answer), note: noteOf(answer), read: answer } : null),
  write: writeRow,
}

/** The form of a case's `approvals` for the nodes a version asks a person at. */
export const approvalsForm = (read: unknown, nodes: readonly ApprovalNode[]): ApprovalsForm => byNodeForm(ANSWERS, read, nodes)

/** The `approvals` a save sends; undefined when no answer is left. */
export const writeApprovals = (form: ApprovalsForm): unknown => writeByNode(ANSWERS, form)

/** A node's answers as a reader reads them; `other` is what is in a shape the form does not draw, as JSON. */
export interface AnswersRead {
  node: string
  answers: { legend: string; note: string }[]
  other: string
}

/** What a case says the person answers, node by node as the case holds them; one line without a node when it is no object. */
export const answersRead = (read: unknown): AnswersRead[] =>
  readByNode(ANSWERS, read).map(({ node, rows, other }) => ({ node, answers: rows.map((row, at) => ({ legend: APPROVALS.legend(at + 1, row.answer), note: row.note })), other }))
