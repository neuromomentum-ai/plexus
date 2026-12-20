import type { InputField } from '../components/fields/inputFields'
import { changedPaths, inputFrom, ownOf, placed, put, stateFrom, unshown, untouchedAsRead, type FormState } from '../runInputForm'
import { withSource, type StartSource } from '../startFields'
import type { CaseData, CaseSetData } from '../types'
import { approvalsForm, writeApprovals, type ApprovalsForm } from './approvals'

/**
 * The form of a case and of the set's own fields (runs, groups, judge), read from the stored shapes and written back.
 * The server holds the rules. The form keeps every key it does not show, so a case read and written unchanged is the
 * case that was stored.
 */

type Rest = Record<string, unknown>

const isObject = (value: unknown): value is Rest => typeof value === 'object' && value !== null && !Array.isArray(value)

const without = (object: Rest, keys: readonly string[]): Rest => Object.fromEntries(Object.entries(object).filter(([key]) => !keys.includes(key)))

/** A value as a field of JSON shows it: a string as it is, anything else as its JSON. */
const shown = (value: unknown): string => (typeof value === 'string' ? value : (JSON.stringify(value) ?? ''))

/** A value as a field of plain text shows it: nothing (an absent or null value) as empty. */
const shownText = (value: unknown): string => (value === undefined || value === null ? '' : shown(value))

/** An object as the field of "the rest" shows it: its JSON, and nothing for an object holding nothing. */
const restText = (rest: Rest): string => (Object.keys(rest).length === 0 ? '' : JSON.stringify(rest))

const has = (object: Rest, key: string): boolean => Object.prototype.hasOwnProperty.call(object, key)

type Parsed = { ok: true; value: unknown } | { ok: false }

const parse = (text: string): Parsed => {
  try {
    return { ok: true, value: JSON.parse(text) }
  } catch {
    return { ok: false }
  }
}

/** The object a field of "the rest" holds: none for an empty field or a text that is not a JSON object. */
const restOf = (text: string): Rest => {
  const parsed = text.trim() === '' ? null : parse(text)

  return parsed !== null && parsed.ok && isObject(parsed.value) ? parsed.value : {}
}

const JSON_FAULT = 'This is not JSON.'
const OBJECT_FAULT = 'This must be a JSON object.'

/** What is wrong with a field of "the rest", in the words of the page; null when it is a JSON object or empty. */
const restFault = (text: string): string | null => {
  if (text.trim() === '') {
    return null
  }

  const parsed = parse(text)

  return !parsed.ok ? JSON_FAULT : isObject(parsed.value) ? null : OBJECT_FAULT
}

/**
 * The value of an option as typed: the value read when the text is what the value showed; otherwise the text, as the JSON it
 * is when it is JSON (a list, a number) and as typed when it is not; an option that was read as a plain string stays text.
 */
function optionValue(text: string, read: Rest, name: string): unknown {
  if (has(read, name) && text === shown(read[name])) {
    return read[name]
  }

  if (has(read, name) && typeof read[name] === 'string') {
    return text
  }

  const parsed = parse(text)

  return parsed.ok ? parsed.value : text
}

/** A key whose value is text: absent when empty and not read; as read when unchanged. `always`: a key the rules ask for is sent, empty or not. */
function textKey(text: string, read: Rest, key: string, always: boolean): { send: boolean; value: unknown } {
  if (has(read, key) && text === shownText(read[key])) {
    return { send: true, value: read[key] }
  }

  return { send: always || text !== '' || (has(read, key) && key === 'text'), value: text }
}

/** A number when the text is one, otherwise the text as typed, so that the server's sentence names it. */
const number = (typed: string, whole: boolean): number | string => {
  const trimmed = typed.trim()

  return (whole ? /^-?\d+$/ : /^-?\d+(\.\d+)?$/).test(trimmed) ? Number(trimmed) : typed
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

let turnKeys = 0

export const newTurn = (fields: readonly InputField[] | null = null): TurnForm => ({
  text: '',
  object: false,
  texted: true,
  rest: {},
  state: fields === null ? {} : stateFrom(fields, {}),
  touched: [],
  key: turnKeys++,
})

/** A turn given as an object, its text in the box or its keys in the fields, and what neither shows in `rest`. */
export function filledTurn(input: Rest, fields: readonly InputField[] | null): TurnForm {
  const texted = typeof input.text === 'string'

  if (fields !== null) {
    return { text: '', object: true, texted, rest: without(input, fields.map((field) => field.name)), state: stateFrom(fields, input), stored: input, touched: [], key: turnKeys++ }
  }

  return { text: texted ? (input.text as string) : '', object: true, texted, rest: without(input, texted ? ['text'] : []), state: {}, stored: input, touched: [], key: turnKeys++ }
}

function turnForm(turn: unknown, fields: readonly InputField[] | null): TurnForm {
  if (isObject(turn)) {
    return filledTurn(turn, fields)
  }

  const text = shownText(turn)

  return fields === null ? { ...newTurn(), text } : { ...filledTurn(text === '' ? {} : { text }, fields), object: false, stored: turn }
}

/** The turn with the fields' new state, each path whose state changed marked as the person's. */
export function turnEdited(turn: TurnForm, state: FormState): TurnForm {
  return { ...turn, state, touched: [...new Set([...turn.touched, ...changedPaths(turn.state, state)])] }
}

/**
 * A turn as it is written: by its text, or by its fields, where a field the person has not touched keeps the value it
 * was read with, so that the save's check refuses one the list no longer takes. As an object when it was read as one or
 * holds more than its text; with the record's or the event's name where the flow starts at one.
 */
function writeTurn(turn: TurnForm, fields: readonly InputField[] | null, source: StartSource | null): unknown {
  if (fields === null) {
    return turn.object ? { ...turn.rest, ...(turn.text === '' && !turn.texted ? {} : { text: turn.text }) } : turn.text
  }

  if (turn.stored !== undefined && turn.touched.length === 0) {
    return turn.stored
  }

  const written = inputFrom(fields, turn.state, turn.rest)

  if (turn.stored !== undefined) {
    const read: Rest = isObject(turn.stored) ? turn.stored : typeof turn.stored === 'string' && turn.stored !== '' ? { text: turn.stored } : {}

    untouchedAsRead(fields, written, read, turn.touched)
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

/** The keys a turn is also given that its box or its fields do not show, as the line under it names them; never the record's or the event's name. */
export function turnUnshown(turn: TurnForm, fields: readonly InputField[] | null, source: StartSource | null = null): string[] {
  const keys = fields === null ? Object.keys(turn.rest) : unshown(fields, inputFrom(fields, turn.state, turn.rest))

  return source === null ? keys : keys.filter((key) => key !== source.kind)
}

// ---- Checks ----

export interface CheckForm {
  use: string
  /** The options the check requires, each as text: a plain string as it is, anything else as JSON. */
  fields: Record<string, string>
  /** The other options, as one JSON object; empty when there are none. */
  others: string
  /** Every option as read, so that a value the text still shows is written back as it was (a string "5" is no 5). */
  read: Rest
}

export const newCheck = (use = ''): CheckForm => ({ use, fields: {}, others: '', read: {} })

/** The options split into the fields the check requires and the rest, which stay as JSON. */
function split(use: string, options: Rest, read: Rest, requires: readonly string[]): CheckForm {
  return {
    use,
    fields: Object.fromEntries(requires.map((name) => [name, has(options, name) ? shown(options[name]) : ''])),
    others: restText(without(options, requires)),
    read,
  }
}

function checkForm(check: unknown, registry: Record<string, string[]>): CheckForm {
  const options = isObject(check) ? without(check, ['use']) : {}
  const use = isObject(check) && typeof check.use === 'string' ? check.use : ''

  return split(use, options, options, registry[use] ?? [])
}

/** The options a check form says, without its `use`: the other options, then each field of the required ones. */
export function checkOptions(check: CheckForm): Rest {
  const options: Rest = { ...restOf(check.others) }

  for (const [name, text] of Object.entries(check.fields)) {
    if (text !== '' || (has(check.read, name) && shown(check.read[name]) === '')) {
      options[name] = optionValue(text, check.read, name)
    }
  }

  return options
}

/** The check chosen anew: its options carried over, those the new check requires as its fields and the rest as JSON. */
export function setCheck(check: CheckForm, use: string, requires: readonly string[]): CheckForm {
  const moved = restFault(check.others) === null ? checkOptions(check) : null

  if (moved === null) {
    // Other options that are no JSON stay as typed, and so do the fields, which are all that can be told.
    return { use, fields: Object.fromEntries(requires.map((name) => [name, check.fields[name] ?? ''])), others: check.others, read: check.read }
  }

  return split(use, moved, check.read, requires)
}

// ---- Examples ----

export interface ExampleForm {
  /** Whether it was read as a string: written as one while nothing but its text is said. */
  shape: 'string' | 'object'
  text: string
  fixed: boolean
  ended_at: string
  /** The rest of the output (`route`, `earlier`, a host's keys) as one JSON object, as read. */
  more: string
  read: Rest
}

export const newExample = (): ExampleForm => ({ shape: 'string', text: '', fixed: false, ended_at: '', more: '', read: {} })

function exampleForm(example: unknown): ExampleForm {
  if (isObject(example)) {
    return {
      shape: 'object',
      text: shownText(example.text),
      fixed: example.fixed === true,
      ended_at: shownText(example.ended_at),
      more: restText(without(example, ['text', 'fixed', 'ended_at'])),
      read: example,
    }
  }

  return { ...newExample(), text: shownText(example) }
}

function writeExample(example: ExampleForm): unknown {
  if (example.shape === 'string' && !example.fixed && example.ended_at === '' && example.more.trim() === '') {
    return example.text
  }

  const output: Rest = { ...restOf(example.more) }
  const text = textKey(example.text, example.read, 'text', false)
  const ended = textKey(example.ended_at, example.read, 'ended_at', false)
  const fixed = has(example.read, 'fixed') && example.fixed === (example.read.fixed === true) ? example.read.fixed : example.fixed

  if (text.send) {
    output.text = text.value
  }

  if (has(example.read, 'fixed') || example.fixed) {
    output.fixed = fixed
  }

  if (ended.send && (ended.value !== '' || has(example.read, 'ended_at'))) {
    output.ended_at = ended.value
  }

  return output
}

// ---- The case ----

export interface CaseForm {
  id: string
  group: string
  turns: TurnForm[]
  approvals: ApprovalsForm
  checks: CheckForm[]
  good: ExampleForm[]
  bad: ExampleForm[]
  /** The keys of the case the form does not show, as read. */
  rest: Rest
  /** The fields of the newest version its turns are drawn by; null where it names none, and a turn is a text box. */
  fields: InputField[] | null
  /** The record or the event the flow starts at, whose name a turn written from the fields is given; null for another trigger. */
  source: StartSource | null
}

const CASE_KEYS = ['id', 'group', 'turns', 'approvals', 'checks', 'good', 'bad']

const list = (value: unknown): unknown[] => (Array.isArray(value) ? value : [])

/** The form of a case as read; `registry` is each registered check's name with the options it requires, `nodes` the version's approval nodes. */
export function toForm(
  read: CaseData,
  registry: Record<string, string[]> = {},
  nodes: readonly string[] = [],
  fields: InputField[] | null = null,
  source: StartSource | null = null,
): CaseForm {
  return {
    id: shownText(read.id),
    group: shownText(read.group),
    turns: list(read.turns).map((turn) => turnForm(turn, fields)),
    approvals: approvalsForm(read.approvals, nodes),
    checks: list(read.checks).map((check) => checkForm(check, registry)),
    good: list(read.good).map(exampleForm),
    bad: list(read.bad).map(exampleForm),
    rest: without(read, CASE_KEYS),
    fields,
    source,
  }
}

/** A case to make: one turn, one good and one bad example, no check, the first group, and no answer yet at the approval `nodes`. */
export const newCase = (groups: string[], nodes: readonly string[] = [], fields: InputField[] | null = null, source: StartSource | null = null): CaseForm => ({
  id: '',
  group: groups[0] ?? '',
  turns: [newTurn(fields)],
  approvals: approvalsForm(undefined, nodes),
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

  return {
    ...form.rest,
    ...(approvals === undefined ? {} : { approvals }),
    id: form.id,
    group: form.group,
    turns: form.turns.map((turn) => writeTurn(turn, form.fields, form.source)),
    checks: form.checks.map((check) => ({ use: check.use, ...checkOptions(check) })),
    good: form.good.map(writeExample),
    bad: form.bad.map(writeExample),
  }
}

/** What is wrong with the form's JSON fields, by place (`checks.1.others`, `good.2.more`): a text that is no JSON object. */
export function formFaults(form: CaseForm): Record<string, string[]> {
  const faults: Record<string, string[]> = {}

  form.checks.forEach((check, index) => {
    const fault = restFault(check.others)

    if (fault !== null) {
      faults[`checks.${index}.others`] = [fault]
    }
  })

  for (const kind of ['good', 'bad'] as const) {
    form[kind].forEach((example, index) => {
      const fault = restFault(example.more)

      if (fault !== null) {
        faults[`${kind}.${index}.more`] = [fault]
      }
    })
  }

  return faults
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

export interface JudgeForm {
  on: boolean
  model: string
  instructions: string
  asked: string
  /** An output's key to the values left to the checks, as JSON; empty when there is none. */
  not_asked: string
  /** The model's other fields (temperature and the like), as one JSON object. */
  others: string
  read: Rest
}

export interface SetForm {
  runs: string
  groups: GroupForm[]
  judge: JudgeForm
  readRuns: unknown
}

export const newGroup = (): GroupForm => ({ name: '', kind: 'quality', threshold: '', rest: {}, read: {} })

const noJudge = (): JudgeForm => ({ on: false, model: '', instructions: '', asked: '', not_asked: '', others: '', read: {} })

function judgeForm(judge: unknown): JudgeForm {
  if (!isObject(judge)) {
    return noJudge()
  }

  return {
    on: true,
    model: shownText(judge.model),
    instructions: shownText(judge.instructions),
    asked: shownText(judge.asked),
    not_asked: has(judge, 'not_asked') ? shown(judge.not_asked) : '',
    others: restText(without(judge, ['model', 'instructions', 'asked', 'not_asked'])),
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
  const threshold = has(group.read, 'threshold') && group.threshold === shownText(group.read.threshold) ? group.read.threshold : number(group.threshold, false)

  return { ...group.rest, kind: group.kind, threshold }
}

/** The groups as the set holds them: an object by name. */
export const groupsOf = (groups: GroupForm[]): Record<string, Rest> => Object.fromEntries(groups.map((group) => [group.name, writeGroup(group)]))

function writeJudge(judge: JudgeForm): Rest {
  const written: Rest = { ...restOf(judge.others) }
  const model = textKey(judge.model, judge.read, 'model', true)
  const instructions = textKey(judge.instructions, judge.read, 'instructions', true)
  const asked = textKey(judge.asked, judge.read, 'asked', false)

  written.model = model.value
  written.instructions = instructions.value

  if (asked.send && (asked.value !== '' || has(judge.read, 'asked'))) {
    written.asked = asked.value
  }

  if (judge.not_asked.trim() !== '') {
    written.not_asked = has(judge.read, 'not_asked') && judge.not_asked === shown(judge.read.not_asked) ? judge.read.not_asked : optionValue(judge.not_asked, {}, 'not_asked')
  }

  return written
}

/** The set's own fields as a save sends them, without its stamp: `judge` null removes the judge, and runs left empty are the rules' own. */
export function toSetPayload(form: SetForm): { runs?: number | string; groups: Record<string, Rest>; judge: Rest | null } {
  const runs = form.runs.trim() === '' ? null : form.readRuns !== undefined && form.runs === shownText(form.readRuns) ? (form.readRuns as number) : number(form.runs, true)

  return { ...(runs === null ? {} : { runs }), groups: groupsOf(form.groups), judge: form.judge.on ? writeJudge(form.judge) : null }
}

/** What is wrong with the set form's own fields, by place: a text that is no JSON object, and a group named twice. */
export function setFaults(form: SetForm): Record<string, string[]> {
  const faults: Record<string, string[]> = {}
  const seen = new Set<string>()

  for (const group of form.groups) {
    if (seen.has(group.name)) {
      faults[`groups.${group.name}.name`] = ['This name is used twice.']
    }

    seen.add(group.name)
  }

  if (form.judge.on) {
    if (form.judge.not_asked.trim() !== '' && !parse(form.judge.not_asked).ok) {
      faults['judge.not_asked'] = [JSON_FAULT]
    }

    const others = restFault(form.judge.others)

    if (others !== null) {
      faults['judge.others'] = [others]
    }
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
