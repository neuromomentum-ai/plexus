import { sameConfig } from '../graph/edit'
import { clone, isObject, same } from '../plain'
import { changedStill, leftOrSent } from '../runInputForm'
import { approvalsForm, writeApprovals } from './approvals'
import { filledTurn, givenOf, nextRuleKey, nextTurnKey, writeTurn, type CaseForm, type JudgeForm, type Rule, type SetForm, type TurnForm } from './form'

/** The forms of a case and of the case set as the browser keeps them: without what the server says of them, and without the keys their rows are drawn by. */

/** Raised when `KeptCase` changes, so a draft of the shape before is shown and not opened. */
export const CASE_SHAPE = 1
/** Raised when `KeptSet` or `KeptCase` changes. */
export const SET_SHAPE = 1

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

/** The keys stand in one order, however the form was made: forms are compared as JSON. */
export function keptCase(form: CaseForm): KeptCase {
  const { id, group, turns, approvals, checks, good, bad, rest } = form

  return {
    id,
    group,
    approvals,
    checks,
    good,
    bad,
    rest,
    turns: turns.map((turn) => keptTurn(turn, form)),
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

/** The kept case in the form as it is read `now`: its turns by the fields read now, its answers at the approvals asked for now. */
export function resumedCase({ turns, approvals, ...held }: KeptCase, now: CaseForm): CaseForm {
  const nodes = now.approvals.nodes.map((node) => node.id)

  return {
    ...held,
    turns: turns.map((turn, at) => resumedTurn(turn, at, now)),
    approvals: same(nodes, approvals.nodes.map((node) => node.id)) ? approvals : approvalsForm(writeApprovals(approvals), nodes),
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

/**
 * The kept set in the form as it is read `now`, its first case drawn as the case `made` for a flow with no set. A first
 * case stays though a set is stored by now: the save then says that the flow takes none.
 */
export function resumedSet({ set, first }: KeptSet, now: SetWithFirst, made: CaseForm): SetWithFirst {
  const { rules, ...judge } = set.judge

  return {
    set: { ...set, judge: { ...judge, rules: Array.isArray(rules) ? rules.map((rule) => ({ ...rule, key: nextRuleKey() })) : rules } },
    first: first === null ? now.first : resumedCase(first, made),
  }
}
