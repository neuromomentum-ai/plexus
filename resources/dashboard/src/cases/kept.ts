import { sameConfig } from '../graph/edit'
import { clone, isObject, same, without } from '../plain'
import { changedStill, leftOrSent } from '../runInputForm'
import { approvalsForm, writeApprovals } from './approvals'
import type { ByNodeForm } from './byNode'
import { writeCheck } from './checks'
import { writeExample, type ExampleForm } from './examples'
import { filledTurn, givenOf, nextRuleKey, nextTurnKey, plainRules, toSetPayload, writeTurn, type CaseForm, type JudgeForm, type Rule, type SetForm, type TurnForm } from './form'
import { subflowsForm, writeSubflows } from './subflows'

/** The forms of a case and of the case set as the browser keeps them: without what the server says of them, and without the keys their rows are drawn by. */

/** Raised when `KeptCase` changes, so a draft of the shape before is shown and not opened. */
export const CASE_SHAPE = 2
/** Raised when `KeptSet` or `KeptCase` changes. */
export const SET_SHAPE = 2

/** A turn with what a save would send of it, which is read again where the newest version names other fields. */
type KeptTurn = Omit<TurnForm, 'key'> & { written: unknown }
export type KeptCase = Omit<CaseForm, 'fields' | 'source' | 'turns'> & { turns: KeptTurn[] }

type KeptRules = Omit<Rule, 'key'>[] | { stored: unknown }
export interface KeptSet {
  set: Omit<SetForm, 'judge'> & { judge: Omit<JudgeForm, 'rules'> & { rules: KeptRules } }
  first: KeptCase | null
}

function keptTurn(turn: TurnForm, { fields, source }: CaseForm): KeptTurn {
  const { key: _key, ...held } = turn
  const written = writeTurn(turn, fields, source)

  return { ...held, touched: changedStill(held.touched, written, writeTurn({ ...turn, touched: [] }, fields, source)), written }
}

/** The part of a form as it was `left`, or the one `read` now where that writes and shows the same: it is no edit then. */
const leftOrRead = <T>(left: T, read: T | undefined, written: (part: T) => unknown, shown: (part: T) => unknown = written): T =>
  read !== undefined && sameConfig(written(left), written(read)) && sameConfig(shown(left), shown(read)) ? clone(read) : left

/** How many values each output of an example holds: one without a name, or named as another, is not written. */
const heldCounts = (example: ExampleForm): number[] => [example, ...(Array.isArray(example.earlier) ? example.earlier : [])].map((output) => output.holds.length)

/** The keys stand in one order, however the form was made: forms are compared as JSON. */
export function keptCase(form: CaseForm): KeptCase {
  const { id, group, turns, approvals, subflows, checks, good, bad, rest, from } = form

  return {
    id,
    group,
    approvals,
    subflows,
    checks,
    good,
    bad,
    rest,
    turns: turns.map((turn) => keptTurn(turn, form)),
    ...(from === undefined ? {} : { from }),
  }
}

/**
 * The turn as it was left, or filled with what it would have sent, as a stored turn is. Where the turn read `now` at its
 * place gives the same, it is that one.
 */
function resumedTurn({ written, ...held }: KeptTurn, at: number, now: CaseForm): TurnForm {
  const { fields } = now
  const read = now.turns[at]

  if (read !== undefined && sameConfig(written, keptTurn(read, now).written) && same(held.state, read.state)) {
    return clone(read)
  }

  return leftOrSent<TurnForm>(
    fields,
    held.state,
    () => ({ ...held, key: nextTurnKey() }),
    () => {
      const given = givenOf(written)
      const stored = givenOf(held.stored)

      return {
        ...filledTurn(given, fields),
        object: isObject(held.stored) || Object.keys(given).some((name) => name !== 'text'),
        stored: held.stored,
        touched: Object.keys({ ...stored, ...given }).filter((name) => !same(given[name], stored[name])),
      }
    },
  )
}

/** A part by nodes as it was `left`, at the nodes asked for `now`, or the one read now where that is no edit. */
function resumedByNode<Node extends { id: string }, Row>(
  left: ByNodeForm<Node, Row>,
  now: ByNodeForm<Node, Row>,
  form: (read: unknown, nodes: readonly Node[]) => ByNodeForm<Node, Row>,
  write: (part: ByNodeForm<Node, Row>) => unknown,
): ByNodeForm<Node, Row> {
  const asked = (part: ByNodeForm<Node, Row>) => part.nodes.map((node) => without(node, ['rows']))

  return leftOrRead(same(asked(left), asked(now)) ? left : form(write(left), now.nodes), now, write)
}

/**
 * The kept case in the form as it is read `now`: its turns by the fields read now, its answers and results at the nodes
 * asked for now. A check, an example or a part by nodes that is by now what it was left as is the one read.
 */
export function resumedCase({ turns, approvals, subflows, ...held }: KeptCase, now: CaseForm): CaseForm {
  const examples = (kind: 'good' | 'bad'): ExampleForm[] => held[kind].map((example, at) => leftOrRead(example, now[kind][at], writeExample, heldCounts))

  return {
    ...held,
    turns: turns.map((turn, at) => resumedTurn(turn, at, now)),
    approvals: resumedByNode(approvals, now.approvals, approvalsForm, writeApprovals),
    subflows: resumedByNode(subflows, now.subflows, subflowsForm, writeSubflows),
    checks: held.checks.map((check, at) => leftOrRead(check, now.checks[at], writeCheck)),
    good: examples('good'),
    bad: examples('bad'),
    fields: now.fields,
    source: now.source,
  }
}

export interface SetWithFirst {
  set: SetForm
  first: CaseForm | null
}

export function keptSet({ set, first }: SetWithFirst): KeptSet {
  const { rules, ...judge } = set.judge

  return {
    set: { ...set, judge: { ...judge, rules: Array.isArray(rules) ? rules.map(({ key: _key, ...rule }) => rule) : rules } },
    first: first === null ? null : keptCase(first),
  }
}

/** What the set's form shows, without what it was read from. */
const shownOf = ({ runs, groups, judge }: SetForm) => ({
  runs,
  groups: groups.map(({ name, kind, threshold }) => [name, kind, threshold]),
  judge: { ...judge, read: null, rules: plainRules(judge.rules) },
})

/**
 * The kept set in the form as it is read `now`, or the set read where it shows and sends the same. A first case, drawn
 * as the case `made` for a flow with no set, stays though a set is stored by now: the save then says the flow takes none.
 */
export function resumedSet({ set: kept, first }: KeptSet, now: SetWithFirst, made: CaseForm): SetWithFirst {
  const { rules, ...judge } = kept.judge
  const set: SetForm = { ...kept, judge: { ...judge, rules: Array.isArray(rules) ? rules.map((rule) => ({ ...rule, key: nextRuleKey() })) : rules } }

  return { set: leftOrRead(set, now.set, toSetPayload, shownOf), first: first === null ? now.first : resumedCase(first, made) }
}
