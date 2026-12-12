/** What a case says the person answers at each approval node: the part's words, its form, and what the form writes back. */

const OPTIONS = [
  ['yes', 'Yes'],
  ['no', 'No'],
  ['none', 'No answer'],
] as const

const answerWords = (answer: string): string => OPTIONS.find(([value]) => value === answer)?.[1] ?? answer

export const APPROVALS = {
  heading: 'What the person answers',
  intro:
    'An evaluation has nobody to ask, so the case says what the person answers at each approval, in order. An approval the case gives no answer for is an error.',
  type: 'Approval',
  answer: 'Answer',
  note: 'Note',
  options: OPTIONS,
  legend: (n: number, answer: string): string => `${n}. ${answerWords(answer)}`,
  place: (n: number, node: string): string => `Answer ${n} for ${node}`,
  remove: 'Remove',
  removeLabel: (n: number, node: string): string => `Remove answer ${n} for ${node}`,
  add: 'Add an answer',
} as const

type Rest = Record<string, unknown>

const isObject = (value: unknown): value is Rest => typeof value === 'object' && value !== null && !Array.isArray(value)

export interface AnswerRow {
  answer: string
  note: string
  /** The answer as read; null for a row added in the form. */
  read: Rest | null
}

export interface ApprovalsForm {
  /** The nodes the form draws, each with its answers in turn. */
  nodes: { id: string; rows: AnswerRow[] }[]
  /** The case's whole `approvals` as read, of any shape; undefined when the case has none. */
  kept?: unknown
}

/** The ids of the graph's `approval` nodes, in the graph's order. */
export const approvalNodes = (graph: { nodes: readonly { id: string; type: string }[] } | null): string[] =>
  (graph?.nodes ?? []).filter((node) => node.type === 'approval').map((node) => node.id)

/** Whether a row can show the whole of an answer: one of the three, with a text as its note at most. */
const drawable = (answer: unknown): answer is Rest =>
  isObject(answer) &&
  OPTIONS.some(([value]) => value === answer.answer) &&
  (answer.note === undefined || typeof answer.note === 'string') &&
  Object.keys(answer).every((key) => key === 'answer' || key === 'note')

/** The rows of a node's answers: none when any of them is in a shape a row cannot show whole. */
const rowsOf = (answers: unknown): AnswerRow[] =>
  Array.isArray(answers) && answers.every(drawable) ? answers.map((read) => ({ answer: String(read.answer), note: noteOf(read), read })) : []

const noteOf = (read: Rest): string => (typeof read.note === 'string' ? read.note : '')

/** The form of a case's `approvals` for the nodes a version asks a person at. */
export function approvalsForm(read: unknown, nodes: readonly string[]): ApprovalsForm {
  const answers = new Map(isObject(read) ? Object.entries(read) : [])

  return { nodes: nodes.map((id) => ({ id, rows: rowsOf(answers.get(id)) })), kept: read }
}

function writeRow(row: AnswerRow): Rest {
  if (row.read !== null && row.answer === row.read.answer && row.note === noteOf(row.read)) {
    return row.read
  }

  return { answer: row.answer, ...(row.note.trim() === '' ? {} : { note: row.note }) }
}

/**
 * The `approvals` a save sends: as read but for the nodes whose rows were changed, each in its place, and those answered
 * for the first time after them. Undefined when no answer is left, so that the case is stored without the key.
 */
export function writeApprovals(form: ApprovalsForm): unknown {
  const read = isObject(form.kept) ? Object.entries(form.kept) : []
  const drawn = new Map(form.nodes.map((node) => [node.id, node.rows]))
  const written = read.flatMap(([id, answers]): [string, unknown][] => {
    const rows = drawn.get(id) ?? []

    if (rows.length > 0) {
      return [[id, rows.map(writeRow)]]
    }

    // Its rows were all removed in the form.
    if (drawn.has(id) && rowsOf(answers).length > 0) {
      return []
    }

    return [[id, answers]]
  })
  const added = form.nodes.filter((node) => node.rows.length > 0 && !read.some(([id]) => id === node.id)).map((node): [string, unknown] => [node.id, node.rows.map(writeRow)])
  const entries = [...written, ...added]

  if (entries.length > 0) {
    return Object.fromEntries(entries)
  }

  return read.length > 0 ? undefined : form.kept
}

/** A node's answers as a reader reads them; `other` is what is in a shape the form does not draw, as JSON. */
export interface AnswersRead {
  node: string
  answers: { legend: string; note: string }[]
  other: string
}

/** What a case says the person answers, node by node as the case holds them; one line without a node when it is no object. */
export function answersRead(read: unknown): AnswersRead[] {
  const json = (value: unknown): string => JSON.stringify(value) ?? ''

  if (read === undefined) {
    return []
  }

  return isObject(read)
    ? Object.entries(read).map(([node, answers]) => {
        const rows = rowsOf(answers)

        return { node, answers: rows.map((row, at) => ({ legend: APPROVALS.legend(at + 1, row.answer), note: row.note })), other: rows.length > 0 ? '' : json(answers) }
      })
    : [{ node: '', answers: [], other: json(read) }]
}
