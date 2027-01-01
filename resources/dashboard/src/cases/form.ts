import { withoutAt } from '../graph/edit'
import type { InputField } from '../components/fields/inputFields'
import { changedPaths, inputFrom, ownOf, placed, put, stateFrom, unshown, untouchedAsRead, type FormState } from '../runInputForm'
import { sourceKey } from '../graph/listens'
import { withSource, type StartSource } from '../startFields'
import type { CaseData, CaseSetData } from '../types'
import { approvalsForm, writeApprovals, type ApprovalNode, type ApprovalsForm } from './approvals'
import { checkForm, writeCheck, type CheckForm } from './checks'
import { exampleForm, writeExample, type ExampleForm } from './examples'
import type { RunFill } from './fromRun'
import { subflowsForm, writeSubflows, type SubflowNode, type SubflowsForm } from './subflows'
import { has, isObject, isStrings, keyMaker, list, sentence, shownText, textOrStored, typedNumber, without } from '../plain'

/**
 * The form of a case and of the set's own fields (runs, groups, judge), read from the stored shapes and written back.
 * The server holds the rules. The form keeps every key it does not show, so a case read and written unchanged is the
 * case that was stored.
 */

export type Rest = Record<string, unknown>

/** A key whose value is text: absent when empty and not read; as read when unchanged. `always`: a key the rules ask for is sent, empty or not. */
function textKey(text: string, read: Rest, key: string, always: boolean): { send: boolean; value: unknown } {
  if (has(read, key) && text === shownText(read[key])) {
    return { send: true, value: read[key] }
  }

  return { send: always || text !== '' || (has(read, key) && key === 'text'), value: text }
}

// ---- Turns ----

export interface TurnForm {
  /** What the text box holds, where the newest version names no field. */
  text: string
  /** Whether it was read as an object: written as one, with `rest` beside its text. */
  object: boolean
  /** Whether it was read with a text: one read without and left empty is written without. */
  texted: boolean
  /** The keys of the turn that neither the box nor a field shows, as read. */
  rest: Rest
  /** What the fields hold, where the newest version names fields. */
  state: FormState
  /** The turn as read or filled; none for a new one. A field the person has not touched is written as it holds it. */
  stored?: unknown
  /** The fields whose state the person has changed. */
  touched: string[]
  /** The turn's own key while the form is open, which stays with it when the turns above it move. */
  key: number
}

export const nextTurnKey = keyMaker()

export const newTurn = (fields: readonly InputField[] | null = null): TurnForm => ({
  text: '',
  object: false,
  texted: true,
  rest: {},
  state: fields === null ? {} : stateFrom(fields, {}),
  touched: [],
  key: nextTurnKey(),
})

/** A turn given as an object, its text in the box or its keys in the fields, and what neither shows in `rest`. */
export function filledTurn(input: Rest, fields: readonly InputField[] | null): TurnForm {
  const texted = typeof input.text === 'string'

  if (fields !== null) {
    return { text: '', object: true, texted, rest: without(input, fields.map((field) => field.name)), state: stateFrom(fields, input), stored: input, touched: [], key: nextTurnKey() }
  }

  return { text: texted ? (input.text as string) : '', object: true, texted, rest: without(input, texted ? ['text'] : []), state: {}, stored: input, touched: [], key: nextTurnKey() }
}

function turnForm(turn: unknown, fields: readonly InputField[] | null): TurnForm {
  if (isObject(turn)) {
    return filledTurn(turn, fields)
  }

  return fields === null ? { ...newTurn(), text: shownText(turn), stored: turn } : { ...filledTurn(givenOf(turn), fields), object: false, stored: turn }
}

/** What a turn gives by name: a turn that is no object gives its `text`, as a box shows it. */
export const givenOf = (turn: unknown): Rest => (isObject(turn) ? turn : shownText(turn) === '' ? {} : { text: shownText(turn) })

/** The turn with the fields' new state, each path whose state changed marked as the person's. */
export function turnEdited(turn: TurnForm, state: FormState): TurnForm {
  return { ...turn, state, touched: [...new Set([...turn.touched, ...changedPaths(turn.state, state)])] }
}

/**
 * A turn as it is written: by its text, or by its fields, where a field the person has not touched keeps the value it
 * was read with, so that the save's check refuses one the list no longer takes. As an object when it was read as one or
 * holds more than its text; with the name of the record, the event, the flow or the mailbox it starts at, where it does.
 */
export function writeTurn(turn: TurnForm, fields: readonly InputField[] | null, source: StartSource | null): unknown {
  if (fields === null) {
    return turn.object ? { ...turn.rest, ...(turn.text === '' && !turn.texted ? {} : { text: turn.text }) } : textOrStored(turn.text, turn.stored)
  }

  if (turn.stored !== undefined && turn.touched.length === 0) {
    return turn.stored
  }

  const written = inputFrom(fields, turn.state, turn.rest)

  if (turn.stored !== undefined) {
    untouchedAsRead(fields, written, givenOf(turn.stored), turn.touched)
  }

  if (source !== null) {
    return withSource(source, written)
  }

  const keys = Object.keys(written)

  const text = typeof written.text === 'string' || (written.text === undefined && fields.some((field) => field.name === 'text'))

  return !turn.object && keys.every((key) => key === 'text') && text ? (written.text ?? '') : written
}

/**
 * A turn's refused sentences parted by the paths they name: each problem whose path the drawn `fields` place goes
 * under its field, and the rest stay in the turn, still headed by their case and turn.
 */
export function turnFaults(lines: readonly string[], fields: readonly InputField[], state: FormState): { problems: Record<string, string[]>; left: string[] } {
  const problems: Record<string, string[]> = {}
  const left: string[] = []

  for (const line of lines) {
    const found = /^(.*? does not fit the input of version \d+: )(.+)$/s.exec(line)

    if (found === null || fields.length === 0) {
      left.push(line)
      continue
    }

    const unplaced = found[2]!.split('; ').filter((problem) => {
      const path = problem.split(' ')[0]!

      if (!placed(fields, state, path)) {
        return true
      }

      put(problems, path, [...(ownOf(problems, path) ?? []), problem])

      return false
    })

    if (unplaced.length > 0) {
      left.push(`${found[1]}${unplaced.join('; ')}`)
    }
  }

  return { problems, left }
}

/** The keys a turn is also given that its box or its fields do not show, as the line under it names them; never the name of the record, the event, the flow or the mailbox it starts at. */
export function turnUnshown(turn: TurnForm, fields: readonly InputField[] | null, source: StartSource | null = null): string[] {
  const keys = fields === null ? Object.keys(turn.rest) : unshown(fields, inputFrom(fields, turn.state, turn.rest))

  return source === null ? keys : keys.filter((key) => key !== sourceKey(source.kind))
}

// ---- Examples ----

export const newExample = (): ExampleForm => exampleForm('')

// ---- The case ----

/** The nodes a case is asked at: where a person answers, and where another flow is called. */
export interface CaseNodes {
  approvals: readonly ApprovalNode[]
  subflows: readonly SubflowNode[]
}

export const NO_NODES: CaseNodes = { approvals: [], subflows: [] }

export interface CaseForm {
  id: string
  group: string
  turns: TurnForm[]
  approvals: ApprovalsForm
  subflows: SubflowsForm
  checks: CheckForm[]
  good: ExampleForm[]
  bad: ExampleForm[]
  /** The keys of the case the form does not show, as read. */
  rest: Rest
  /** The fields of the newest version its turns are drawn by; null where it names none, and a turn is a text box. */
  fields: InputField[] | null
  /** The record, the event, the flow's end or the mailbox the flow starts at, whose name a turn written from the fields is given; null for another trigger. */
  source: StartSource | null
  /** What the form draws of the run it was filled from; absent in every other form. */
  from?: RunFill
}

const CASE_KEYS = ['id', 'group', 'turns', 'approvals', 'subflows', 'checks', 'good', 'bad']

/** The form of a case as read; `nodes` are those the flow's versions ask it at. */
export function toForm(
  read: CaseData,
  nodes: CaseNodes = NO_NODES,
  fields: InputField[] | null = null,
  source: StartSource | null = null,
): CaseForm {
  return {
    id: shownText(read.id),
    group: shownText(read.group),
    turns: list(read.turns).map((turn) => turnForm(turn, fields)),
    approvals: approvalsForm(read.approvals, nodes.approvals),
    subflows: subflowsForm(read.subflows, nodes.subflows),
    checks: list(read.checks).map((check) => checkForm(isObject(check) ? check : {})),
    good: list(read.good).map(exampleForm),
    bad: list(read.bad).map(exampleForm),
    rest: without(read, CASE_KEYS),
    fields,
    source,
  }
}

/** A case to make: one turn, one good and one bad example, no check, the first group, and nothing yet at the `nodes` it is asked at. */
export const newCase = (groups: string[], nodes: CaseNodes = NO_NODES, fields: InputField[] | null = null, source: StartSource | null = null): CaseForm => ({
  id: '',
  group: groups[0] ?? '',
  turns: [newTurn(fields)],
  approvals: approvalsForm(undefined, nodes.approvals),
  subflows: subflowsForm(undefined, nodes.subflows),
  checks: [],
  good: [newExample()],
  bad: [newExample()],
  rest: {},
  fields,
  source,
})

/**
 * The group of a set's first case as the set's first named group changes from `was` to `now`: it follows while the case
 * has none, or has the one it followed; a group chosen otherwise is kept.
 */
export const firstGroup = (group: string, was: string, now: string): string => (group === '' || group === was ? now : group)

/** The case the form says, as the body of a try or a save holds it. */
export function toCase(form: CaseForm): CaseData {
  const approvals = writeApprovals(form.approvals)
  const subflows = writeSubflows(form.subflows)

  return {
    ...form.rest,
    ...(approvals === undefined ? {} : { approvals }),
    ...(subflows === undefined ? {} : { subflows }),
    id: form.id,
    group: form.group,
    turns: form.turns.map((turn) => writeTurn(turn, form.fields, form.source)),
    checks: form.checks.map(writeCheck),
    good: form.good.map(writeExample),
    bad: form.bad.map(writeExample),
  }
}

// ---- The set's own fields ----

export interface GroupForm {
  name: string
  kind: string
  threshold: string
  /** The keys of the group other than its kind and threshold, as read. */
  rest: Rest
  read: Rest
}

/** A rule of "Outputs it is not asked about": `of` is `ended_at`, `text` or a name an output's data holds. */
export interface Rule {
  key: number
  of: string
  values: string[]
}

export interface JudgeForm {
  on: boolean
  /** `model`, `provider`, `max_tokens`, `timeout`, `temperature` and `options`, as the model's block holds them. */
  model: Record<string, unknown>
  instructions: string
  /** The path the flow's wording is read from; empty for the turn's text. */
  asked: string
  /** The rules, or `not_asked` as stored where it is no map of lists of texts. */
  rules: Rule[] | { stored: unknown }
  /** The keys the judge does not read. */
  also: Record<string, unknown>
  read: Rest
}

export interface SetForm {
  runs: string
  groups: GroupForm[]
  judge: JudgeForm
  readRuns: unknown
}

export const newGroup = (): GroupForm => ({ name: '', kind: 'quality', threshold: '', rest: {}, read: {} })

const noJudge = (): JudgeForm => ({ on: false, model: {}, instructions: '', asked: '', rules: [], also: {}, read: {} })

/** The judge's keys that name its model. */
export const JUDGE_MODEL_KEYS = ['model', 'provider', 'max_tokens', 'timeout', 'temperature', 'options'] as const
/** Every key the judge holds as its own; the rest of what it stores is carried as it was read. */
export const JUDGE_KEYS: readonly string[] = [...JUDGE_MODEL_KEYS, 'instructions', 'asked', 'not_asked']

export const nextRuleKey = keyMaker()

export const newRule = (of: string): Rule => ({ key: nextRuleKey(), of, values: [] })

function rulesOf(notAsked: unknown): JudgeForm['rules'] {
  if (!isObject(notAsked) || !Object.values(notAsked).every(isStrings)) {
    return { stored: notAsked }
  }

  return Object.entries(notAsked).map(([of, values]) => ({ key: nextRuleKey(), of, values: values as string[] }))
}

export function judgeForm(judge: unknown): JudgeForm {
  if (!isObject(judge)) {
    return noJudge()
  }

  return {
    on: true,
    model: Object.fromEntries(JUDGE_MODEL_KEYS.filter((key) => has(judge, key)).map((key) => [key, judge[key]])),
    instructions: shownText(judge.instructions),
    asked: shownText(judge.asked),
    rules: has(judge, 'not_asked') ? rulesOf(judge.not_asked) : [],
    also: without(judge, JUDGE_KEYS),
    read: judge,
  }
}

/** The form of the set's runs, groups and judge as read; none (a flow with no set yet) is the form to start one. */
export function toSetForm(set: CaseSetData | null): SetForm {
  if (set === null) {
    return { runs: '5', groups: [newGroup()], judge: noJudge(), readRuns: undefined }
  }

  return {
    runs: shownText(set.runs),
    groups: Object.entries(isObject(set.groups) ? set.groups : {}).map(([name, group]) => {
      const one: Rest = isObject(group) ? group : {}

      return { name, kind: shownText(one.kind), threshold: shownText(one.threshold), rest: without(one, ['kind', 'threshold']), read: one }
    }),
    judge: judgeForm(set.judge),
    readRuns: set.runs,
  }
}

function writeGroup(group: GroupForm): Rest {
  if (!has(group.read, 'threshold') && group.threshold === '') {
    return { ...group.rest, kind: group.kind }
  }

  const threshold = has(group.read, 'threshold') && group.threshold === shownText(group.read.threshold) ? group.read.threshold : typedNumber(group.threshold, false)

  return { ...group.rest, kind: group.kind, threshold }
}

/** The groups as the set holds them: an object by name. */
export const groupsOf = (groups: GroupForm[]): Record<string, Rest> => Object.fromEntries(groups.map((group) => [group.name, writeGroup(group)]))

/** The values a rule sends: each text but an empty one. */
export const sentOf = (rule: Rule): string[] => rule.values.filter((value) => value !== '')

/** The judge's rules without the keys their rows are drawn by, or what is stored where it is no list of rules. */
export const plainRules = (rules: JudgeForm['rules']): [string, string[]][] | { stored: unknown } => (Array.isArray(rules) ? rules.map(({ of, values }) => [of, values]) : rules)

/** The judge as its parts hold it, for telling whether any was changed. */
const partsOf = (judge: JudgeForm): string =>
  JSON.stringify([judge.model, judge.instructions, judge.asked, plainRules(judge.rules), judge.also])

function buildJudge(judge: JudgeForm): Rest {
  const written: Rest = { ...judge.also }

  for (const key of JUDGE_MODEL_KEYS) {
    if (has(judge.model, key)) {
      written[key] = judge.model[key]
    }
  }

  written.instructions = textKey(judge.instructions, judge.read, 'instructions', true).value

  const asked = textKey(judge.asked, judge.read, 'asked', false)

  if (asked.send && (asked.value !== '' || has(judge.read, 'asked'))) {
    written.asked = asked.value
  }

  if (!Array.isArray(judge.rules)) {
    written.not_asked = judge.rules.stored
  } else if (judge.rules.length > 0) {
    written.not_asked = Object.fromEntries(judge.rules.map((rule) => [rule.of, sentOf(rule)]))
  }

  return written
}

/** What the judge waits for before it can be sent: a model, and a value for each rule. Nothing for a judge that is off. */
export function judgeWaits(judge: JudgeForm): string[] {
  if (!judge.on) {
    return []
  }

  const model = judge.model.model

  return [
    ...(sentence(model) !== null ? [] : ['judge.model']),
    ...(Array.isArray(judge.rules) ? judge.rules.filter((rule) => sentOf(rule).length === 0).map((rule) => `judge.not_asked.${rule.of}`) : []),
  ]
}

/** The judge as the set holds it: `read` itself where no part was changed, null while it waits for something. `toSetPayload` falls back to `buildJudge` on null, which relies on the save being locked by `judgeWaits`. */
export function writeJudge(judge: JudgeForm): Rest | null {
  if (judgeWaits({ ...judge, on: true }).length > 0) {
    return null
  }

  return Object.keys(judge.read).length > 0 && partsOf(judge) === partsOf(judgeForm(judge.read)) ? judge.read : buildJudge(judge)
}

/** A stored key no field draws, taken out of the part of the judge that holds it. */
export function withoutStored(judge: JudgeForm, path: readonly string[]): JudgeForm {
  const key = path[0]!

  return (JUDGE_MODEL_KEYS as readonly string[]).includes(key) ? { ...judge, model: withoutAt(judge.model, path) } : { ...judge, also: without(judge.also, [key]) }
}

/** The set's own fields as a save sends them, without its stamp: `judge` null removes the judge, and runs left empty are the rules' own. */
export function toSetPayload(form: SetForm): { runs?: number | string; groups: Record<string, Rest>; judge: Rest | null } {
  const runs = form.runs.trim() === '' ? null : form.readRuns !== undefined && form.runs === shownText(form.readRuns) ? (form.readRuns as number) : typedNumber(form.runs, true)

  return { ...(runs === null ? {} : { runs }), groups: groupsOf(form.groups), judge: form.judge.on ? (writeJudge(form.judge) ?? buildJudge(form.judge)) : null }
}

/** What is wrong with the set form's own fields, by place: a group named twice. */
export function setFaults(form: SetForm): Record<string, string[]> {
  const faults: Record<string, string[]> = {}
  const seen = new Set<string>()

  for (const group of form.groups) {
    if (seen.has(group.name)) {
      faults[`groups.${group.name}.name`] = ['This name is used twice.']
    }

    seen.add(group.name)
  }

  return faults
}

// ---- The bodies ----

/** A save of a case: the case and the stamp the page read it from. */
export const caseBody = (form: CaseForm, stamp: string | null) => ({ case: toCase(form), stamp })

/** A try of a case: the id the case had when read (it is set aside among the stored cases), and the groups of a set not yet stored. */
export function tryBody(form: CaseForm, given: { originalId?: string | null; groups?: GroupForm[] }): { case: CaseData; original_id?: string; groups?: Record<string, Rest> } {
  return {
    case: toCase(form),
    ...(given.originalId !== undefined && given.originalId !== null ? { original_id: given.originalId } : {}),
    ...(given.groups !== undefined ? { groups: groupsOf(given.groups) } : {}),
  }
}

/** A save of the set's own fields: with the first case when the flow has no set yet. */
export function setBody(form: SetForm, stamp: string | null, first?: CaseForm) {
  return { ...toSetPayload(form), stamp, ...(first === undefined ? {} : { case: toCase(first) }) }
}
