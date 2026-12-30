import type { LinePart } from '../lineParts'
import { shortDate } from '../format'
import { removedAt, same } from '../plain'
import { wentOnFrom, wentOnParts } from '../runs/failures'
import { skippedLines, type PlayedStep } from '../runs/items'
import { RUN_STATUS } from '../runs/names'
import { approvalsForm } from './approvals'
import { exampleForm, type ExampleForm } from './examples'
import { filledTurn, newExample, type CaseForm, type Rest } from './form'
import { subflowsForm } from './subflows'

/** The form of a case made from a run: its words, how it is filled, and the choice of what the run's answer is. */

/** What opens the note's sentence of a step the run went on from. */
const OPENING = 'In this run the step '

export const FROM_RUN = {
  /** A line of the note for a step the run went on from by its port. */
  wentOn: (node: string): LinePart[] => wentOnParts(OPENING, node),
  legend: (id: number): string => `The answer of run ${id}`,
  good: 'A good example',
  bad: 'A bad example',
  choice: (id: number): string => `What the answer of run ${id} is`,
  unmarked: (id: number): string => `Say whether the answer of run ${id} is a good or a bad example.`,
  /** In place of the box and the choice, by why the run has no answer. */
  none: {
    failed: (id: number): string => `Run ${id} failed, so it has no answer to mark. Write both examples.`,
    unended: (id: number): string => `Run ${id} has not ended, so it has no answer to mark. Write both examples.`,
    refused: (id: number): string => `Run ${id} was refused, so it has no answer to mark. Write both examples.`,
  },
  approvals: (id: number): string => `Filled with the answers given in run ${id}. Change them if the case should answer otherwise.`,
  subflows: (id: number): string => `Filled with the calls that were refused or failed in run ${id}. Change them if the case should answer otherwise.`,
  /** `id` as the address names it. */
  noRun: (id: number | string): string => `There is no run ${id} of this flow.`,
} as const

/** What a case takes from a run, as `api/flows/{slug}/runs/{id}/case` answers. */
export interface RunCase {
  run: { id: number; started_at: string | null; version: number | null; status: string }
  turns: Record<string, unknown>[]
  earlier: Record<string, unknown>[]
  answer: Record<string, unknown> | null
  approvals: Record<string, unknown>
  subflows: Record<string, unknown>
  /** Those a going on did not undo. */
  steps: PlayedStep[]
}

/** Why a run has no answer to mark. */
export type NoAnswer = keyof typeof FROM_RUN.none

/** What a form filled from a run draws of that run. It is kept with the form's edits and never written to the case. */
export interface RunFill {
  run: { id: number; started_at: string | null; version: number | null }
  /** How many turns before the run's own the form was given. */
  before: number
  /** The nodes whose failure the run went on from by the port `error`. */
  handled: string[]
  /** The sentence of each step that its loop skipped; absent of a run that skipped none. */
  skipped?: LinePart[][]
  /** Why the run has no answer to mark; null where it has one. */
  none: NoAnswer | null
  /** The run's answer while neither side is chosen; null once it stands in an example, and where the run has none. */
  answer: ExampleForm | null
  /** Where the answer stands, as the first example of that list; null while neither is chosen; `gone` once that example was removed. */
  side: 'good' | 'bad' | 'gone' | null
  /** Whether the run gave the form an answer of a person, and a called result. */
  approvals: boolean
  subflows: boolean
}

function noAnswer(status: string): NoAnswer | null {
  if (status === RUN_STATUS.done) {
    return null
  }

  return status === RUN_STATUS.failed || status === RUN_STATUS.refused ? status : 'unended'
}

/** The read's entries of the nodes the form draws; undefined when there are none, so that a save writes no key. */
function drawn(entries: Rest, nodes: readonly { id: string }[]): Rest | undefined {
  const kept = Object.entries(entries).filter(([id]) => nodes.some((node) => node.id === id))

  return kept.length > 0 ? Object.fromEntries(kept) : undefined
}

/** The case `made` for the flow, filled from the run: its turns, its answers and its called results at the nodes the form draws. */
export function caseFromRun(read: RunCase, made: CaseForm): CaseForm {
  const approvalNodes = made.approvals.nodes.map(({ rows: _rows, ...node }) => node)
  const subflowNodes = made.subflows.nodes.map(({ rows: _rows, ...node }) => node)
  const approvals = approvalsForm(drawn(read.approvals, approvalNodes), approvalNodes)
  const subflows = subflowsForm(drawn(read.subflows, subflowNodes), subflowNodes)
  const answer = read.answer === null ? null : { ...read.answer, ...(read.earlier.length > 0 ? { earlier: read.earlier } : {}) }
  const { id, started_at, version, status } = read.run
  const skipped = skippedLines(status, read.steps, OPENING)

  return {
    ...made,
    turns: read.turns.map((input) => filledTurn(input, made.fields)),
    approvals,
    subflows,
    from: {
      run: { id, started_at, version },
      before: read.turns.length - 1,
      handled: wentOnFrom(status, read.steps),
      ...(skipped.length > 0 ? { skipped } : {}),
      none: noAnswer(status),
      answer: answer === null ? null : exampleForm(answer),
      side: null,
      approvals: approvals.nodes.some((node) => node.rows.length > 0),
      subflows: subflows.nodes.some((node) => node.rows.length > 0),
    },
  }
}

/** The first sentence of the note. `first`: in the set's form. */
export function noteLead({ run, before }: RunFill, first: boolean): string {
  const turns = before === 1 ? 'the turn' : `the ${before} turns`
  const earlier = before === 0 ? '' : `, and ${turns} before it in its conversation`
  const rest = `${run.id} of ${shortDate(run.started_at, false)}, version ${run.version ?? ''}${earlier}. Nothing is saved until you save`

  return first ? `Its first case is filled from run ${rest} runs, groups and judge.` : `Filled from run ${rest} the case.`
}

/** Whether the form still owes the choice of a side. */
export function owesChoice(form: CaseForm | null): boolean {
  return form?.from !== undefined && form.from.none === null && form.from.side === null
}

/** The form's lists and its `from` with the run's answer as the first example of the list `to`. */
export function marked(form: CaseForm, to: 'good' | 'bad'): Pick<CaseForm, 'good' | 'bad' | 'from'> {
  const unchanged = { good: form.good, bad: form.bad, from: form.from }
  const { from } = form

  if (from === undefined || from.side === 'gone' || from.side === to) {
    return unchanged
  }

  const lists = { good: form.good, bad: form.bad }
  let answer: ExampleForm | null | undefined = from.answer

  if (from.side !== null) {
    answer = lists[from.side][0]
    const left = removedAt(lists[from.side], 0)
    lists[from.side] = left.length > 0 ? left : [newExample()]
  }

  if (answer === null || answer === undefined) {
    return unchanged
  }

  const [top] = lists[to]
  const blank = top !== undefined && same(top, newExample())
  lists[to] = [answer, ...lists[to].slice(blank ? 1 : 0)]

  return { ...lists, from: { ...from, side: to, answer: null } }
}

/** `from` after the example at `kind`, `at` was removed. */
export function afterRemoved(form: CaseForm, kind: 'good' | 'bad', at: number): CaseForm['from'] {
  return form.from !== undefined && kind === form.from.side && at === 0 ? { ...form.from, side: 'gone' } : form.from
}
