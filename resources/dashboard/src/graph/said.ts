/** What is set on a step, said in words: the lines of its card, each group of its panel by type, and the two shared groups. */
import { listed } from '../components/fields/answer'
import { stopsOf } from '../components/fields/classes'
import { CHAT_TRIGGER, INPUT_TRIGGERS } from '../components/fields/inputFields'
import {
  blank, FAILURE_LABEL, failureShown, ON_FAILURE, readWords, TRY_AGAIN, wordsOf,
} from '../components/fields/values'
import { count } from '../format'
import { stringValues } from '../knowledge/words'
import { wordsOf as partsWords } from '../lineParts'
import {
  compare, emptyQuoted, has, isObject, isStrings, NOT_SET, phpTrim, phpTrimStart, sentence, strings,
} from '../plain'
import { fieldsOf, FIXED_WORDS_CONTEXT, optionsOf } from '../registry'
import type { Field, GraphEdge, GraphNode, Registry, Section } from '../types'
import { caseFrom, COMPARE_WORDS, comparedValues, plainWords, type CaseRow } from '../values/cases'
import { pathWords } from '../values/path'
import { shapedNames } from '../values/shaped'
import { ENDS_FAILED, FAILURE_PORT, FOR_EACH, TRANSFORM } from './builtIn'
import { callLine, SUBFLOW } from './calls'
import { listensTo } from './listens'
import { PLACEHOLDER } from './reads'
import { LEADS_NOWHERE, portRows } from './panelWords'

type Config = Record<string, unknown>
/** What holds when the field of a key is left empty; null where the registry does not say. */
type Empty = (key: string) => string | number | null
/** The line of one group of a built type; `otherwise` is the group's own words for nothing set. */
type Line = (config: Config, empty: Empty, otherwise: string | null) => string | null

/** One line of a card: its words, and whether it warns, as a sub-flow's call line does. */
export interface CardLine { words: string; warns?: boolean }

/** What a card needs of its step. */
export type CardStep = Pick<GraphNode, 'type' | 'known' | 'calls_model' | 'config' | 'call'>

/** What a built type says of a step: the lines of its card, a null one left out, and the line of each of its groups. */
interface Says {
  card?: (step: CardStep, empty: Empty) => (CardLine | null)[]
  groups?: Record<string, Line>
}

/** The words of the two shared groups: their titles and their sentences. */
export const SHARED_GROUPS: Record<'failure' | 'connections', { title: string; says: string }> = {
  failure: { title: FAILURE_LABEL, says: 'What the run does when this step cannot finish.' },
  connections: {
    title: 'Name and connections',
    says: "The step's name in the flow, where each port leads, and which values of the run it reads.",
  },
}

const HISTORY: Record<string, { first: string; after: string }> = {
  thread: { first: 'The thread', after: 'the thread' },
  none: { first: 'No history', after: 'no history' },
}

/** More of a line than any card can show: what stands past it is cut and ended with an ellipsis. */
const CARD_WORDS = 120

// A cut through a pair of surrogates drops the first half of it.
const cut = (words: string): string =>
  words.length > CARD_WORDS ? `${words.slice(0, CARD_WORDS).replace(/[\uD800-\uDBFF]$/, '')}…` : words

/** A stored value with each long text cut, after the white space before it, so a line costs no more than it shows. */
function shortened(value: unknown): unknown {
  if (typeof value === 'string') {
    return value.length > CARD_WORDS ? cut(phpTrimStart(value)) : value
  }

  if (Array.isArray(value)) {
    return value.map(shortened)
  }

  return isObject(value) ? Object.fromEntries(Object.entries(value).map(([key, one]) => [key, shortened(one)])) : value
}

const isSet = (value: unknown): boolean => !blank(typeof value === 'string' ? phpTrim(value) : value)
const setWords = (value: unknown): string | null => (isSet(value) ? phpTrim(readWords(value)) : null)
const wholeNumber = (value: unknown): number | null =>
  typeof value === 'number' && Number.isInteger(value) && value >= 0 ? value : null
const times = (n: number): string => (n === 1 ? 'once' : n === 2 ? 'twice' : `${n} times`)

const instructionsWords = (config: Config): string => setWords(config.instructions) ?? 'No instructions yet'
const modelWords = (config: Config): string => setWords(config.model) ?? "The provider's default model"
const rubricWords = (config: Config): string => setWords(config.rubric) ?? 'No rubric yet'

/** The ticked names of the fields of these keys, in their order. */
const ticked = (...keys: string[]): Line => (config, _empty, otherwise) =>
  keys.flatMap((key) => stringValues(config[key])).join(', ') || otherwise

/** The history read, as stored or as left empty; null where neither says. */
function historyName(config: Config, empty: Empty): string | null {
  return sentence(config.history ?? empty('history'))
}

/** A history's words where a line begins with them or goes on to them; a builder's name is itself. */
const historyWords = (name: string, place: 'first' | 'after'): string =>
  has(HISTORY, name) ? HISTORY[name]![place] : name

const turns: Line = (config, empty) => {
  const history = historyName(config, empty)
  const steps = wholeNumber(config.max_steps ?? empty('max_steps'))

  return history === null || steps === null ? null : `${historyWords(history, 'first')}, ${count(steps, 'turn')}`
}

/** The names of a structured answer's fields, in the order the form draws them. */
function answerWords(output: unknown): string | null {
  const read = listed(output)
  const properties = isObject(output) && isObject(output.properties) ? Object.keys(output.properties) : []
  const names = 'reason' in read ? properties : read.fields.map((field) => field.name)

  return names.length === 0 ? null : `Fields: ${names.join(', ')}`
}

const answer: Line = (config, _empty, otherwise) => {
  const form = isSet(config.output) ? answerWords(config.output) : otherwise
  const ports = stopsOf(config.stops).map((stop) => `a port for ${stop}`)

  return form === null || ports.length === 0 ? form : `${form}, ${ports.join(' and ')}`
}

const reply: Line = (config, empty) => {
  const retries = wholeNumber(config.retries ?? empty('retries'))

  if (retries === null) {
    return null
  }

  const goes = retries === 0 ? 'Never goes back' : `Goes back ${times(retries)}`

  // A judge tells its agent only while a retry is left.
  const told = retries === 0 ? null : setWords(config.feedback_for)

  return `${goes}, ${told ?? 'no agent'} is told`
}

const sorts: Line = (config) => {
  const names = isObject(config.classes) ? Object.keys(config.classes).sort(compare) : []

  return names.length === 0 ? 'No class yet' : `Sorts by: ${names.join(', ')}`
}

const told: Line = (config, empty) => {
  const words = setWords(config.instructions) ?? 'No instructions of your own'
  const history = historyName(config, empty)

  return history === null ? words : `${words.replace(/\.+$/, '')}, ${historyWords(history, 'after')}`
}

export function modelOf(node: Pick<GraphNode, 'calls_model' | 'config'>): string | null {
  const model = node.config.model

  return node.calls_model === true && typeof model === 'string' ? setWords(model) : null
}

/** A line that is there only where it has words. */
const line = (words: string | null): CardLine | null => (words === null ? null : { words })

/** A stored template with each value it reads from the run said as the form says it. */
const inPaths = (words: string): string => words.replace(PLACEHOLDER, (_, path: string) => pathWords(path))
const said = (value: unknown): string | null => {
  const words = setWords(value)

  return words === null ? null : inPaths(words)
}

/** A list of names after its words; no line for an empty one. */
const namesLine = (lead: string, names: readonly string[]): CardLine | null =>
  line(names.length === 0 ? null : `${lead}: ${names.join(', ')}`)

/** The names a stored map holds its values under. */
const keysOf = (value: unknown): string[] => (isObject(value) ? Object.keys(value) : [])

const toolLines = (config: Config): (CardLine | null)[] => [
  { words: setWords(config.tool) ?? 'No tool chosen' },
  ...Object.entries(isObject(config.arguments) ? config.arguments : {})
    .slice(0, 2)
    .map(([name, value]) => ({ words: `${name}: ${inPaths(readWords(value))}` })),
]

/** What a case compares with, after the words of how; nothing for "is there" and "is not there". */
const comparedWith = (row: CaseRow): string[] =>
  row.compare === 'exists' || row.compare === 'missing'
    ? []
    : [comparedValues(row).map((value) => emptyQuoted(plainWords(value))).join(', ') || NOT_SET]

const caseWords = (row: CaseRow): string =>
  [`${row.port}:`, row.path === '' ? NOT_SET : pathWords(row.path), COMPARE_WORDS[row.compare], ...comparedWith(row)]
    .join(' ')

/** The first three stored cases, each read alone: one the form cannot read leaves the others their lines. */
const caseLines = ({ cases }: Config): CardLine[] =>
  (Array.isArray(cases) || isObject(cases) ? Object.values(cases) : []).slice(0, 3).flatMap((stored) => {
    const row = caseFrom(stored)

    return row === null ? [] : [{ words: caseWords(row) }]
  })

function approvalLines(config: Config, empty: Empty): CardLine[] {
  const limit = setWords(config.limit) ?? empty('limit')

  return [{ words: setWords(config.question) ?? 'No question yet' }, { words: `Waits ${limit === null ? '' : `up to ${limit} `}for an answer` }]
}

function subflowLines(step: CardStep): (CardLine | null)[] {
  const call = callLine(step)

  return [
    call === null ? null : { words: partsWords(call.parts), ...(call.warns ? { warns: true } : {}) },
    namesLine('Given', keysOf(step.config.input)),
  ]
}

function loopLines(config: Config, empty: Empty): CardLine[] {
  const list = sentence(config.list)
  const bound = wholeNumber(config.at_most) ?? empty('at_most')
  const skipped = config.item_fails === 'skip' ? ', a failed item is skipped' : ''

  return [
    { words: `For each of ${list === null ? 'a list not chosen yet' : pathWords(list)}` },
    { words: `${bound === null ? 'One item at a time' : `At most ${bound}`}${skipped}` },
  ]
}

const inputNames = (config: Config): string[] =>
  (Array.isArray(config.input) ? config.input : []).flatMap((field) => (isObject(field) ? strings([field.name]) : []))

const takes: Says = {
  card: ({ type, config }) => {
    const names = inputNames(config)
    // A chat's run takes its text whatever fields are named beside it.
    const taken = type === CHAT_TRIGGER ? ['text', ...names] : names

    return [{ words: names.length === 0 ? 'Takes a text' : `Takes: ${taken.join(', ')}` }]
  },
}

/** What a trigger that listens says: its source, with its events where it has them; null for any other type. */
function heardLine({ type, config }: CardStep): string | null {
  const heard = listensTo(type, config)

  if (heard === null) {
    return null
  }

  const source = setWords(heard.source) ?? NOT_SET

  return heard.events.length === 0 ? source : `${source}: ${heard.events.join(', ')}`
}

const BUILT: Record<string, Says> = {
  agent: {
    card: ({ config }) => [
      { words: instructionsWords(config) },
      { words: modelWords(config) },
      namesLine('Can use', [...stringValues(config.tools), ...stringValues(config.skills)]),
    ],
    groups: {
      asked: instructionsWords,
      model: modelWords,
      sources: ticked('knowledge', 'tools', 'skills'),
      turns,
      answer,
    },
  },
  judge: {
    card: ({ config }) => [{ words: rubricWords(config) }, { words: modelWords(config) }],
    groups: { checks: rubricWords, reply, model: modelWords, knowledge: ticked('knowledge') },
  },
  classify: {
    card: ({ config }, empty) => [line(sorts(config, empty, null)), { words: modelWords(config) }],
    groups: { sorts, instructions: told, model: modelWords, knowledge: ticked('knowledge') },
  },
  tool: { card: ({ config }) => toolLines(config) },
  condition: { card: ({ config }) => caseLines(config) },
  guard: { card: ({ config }) => [{ words: setWords(config.use) ?? 'No guard chosen' }, line(said(config.text))] },
  approval: { card: ({ config }, empty) => approvalLines(config, empty) },
  delay: {
    card: ({ config }) => {
      const time = setWords(config.for)

      return [line(time === null ? null : `Waits ${time}`)]
    },
  },
  [SUBFLOW]: { card: (step) => subflowLines(step) },
  [TRANSFORM]: { card: ({ config }) => [namesLine('Gives', shapedNames(config.values))] },
  [FOR_EACH]: { card: ({ config }, empty) => loopLines(config, empty) },
  output: { card: ({ config }) => [line(said(config.text)), namesLine('Also gives', keysOf(config.data))] },
  fail: { card: ({ config }) => [{ words: said(config.message) ?? 'No message yet' }] },
  ...Object.fromEntries(INPUT_TRIGGERS.map((type) => [type, takes])),
}

/** The lines of a step whose type has no card of its own: a listening trigger's source, else the model it calls. */
const otherLines = (step: CardStep): (CardLine | null)[] => [line(heardLine(step) ?? modelOf(step))]

function builtLines(step: CardStep, registry: Registry | null): (CardLine | null)[] {
  if (!step.known) {
    return [{ words: 'not registered here' }]
  }

  const card = has(BUILT, step.type) ? BUILT[step.type]!.card : undefined
  const empty: Empty = (key) => fieldsOf(registry, step.type).find((field) => field.key === key)?.when_empty ?? null

  return card === undefined ? otherLines(step) : card(step, empty)
}

const oneRow = (words: string): string => words.replace(/\s+/g, ' ').trim()

/** The lines a card has, at most three, their words as its type says them. */
const presentLines = (step: CardStep, registry: Registry | null): CardLine[] =>
  builtLines(step, registry)
    .filter((one): one is CardLine => one !== null)
    .slice(0, 3)

/** A step with each long text of its settings cut. */
const shortStep = (step: CardStep): CardStep => ({ ...step, config: shortened(step.config) as Config })

/** The lines of a card with all their words, as a row's title has them. */
export function wholeCardLines(step: CardStep, registry: Registry | null): CardLine[] {
  return presentLines(step, registry).map((one) => ({ ...one, words: oneRow(one.words) }))
}

/**
 * The lines under a card's head, at most three. With no registry a line that needs `when_empty` says what holds
 * without it.
 */
export function cardLines(step: CardStep, registry: Registry | null): CardLine[] {
  return wholeCardLines(shortStep(step), registry).map((one) => ({ ...one, words: cut(one.words) }))
}

/** How many lines the card of a step has, from its type and its stored settings alone. */
export function cardRows(step: CardStep): number {
  return presentLines(shortStep(step), null).length
}

/** A field's label up to its first comma, as a line of several names has it. */
const nameOf = (field: Field): string => field.label.split(',')[0]!

/** A set value of a host's field in words: a choice by its label, a list on one line, one with no words by its name. */
function fieldWords(field: Field, value: unknown): string {
  const options = optionsOf(field, FIXED_WORDS_CONTEXT)
  const words = (one: unknown): string => (one === true ? null : wordsOf(one)) ?? nameOf(field)
  const said = (one: unknown): string => options.find((option) => option.value === one)?.label ?? words(one)

  return isStrings(value) ? value.map(said).join(', ') : said(value)
}

const setFields = (config: Config, fields: readonly Field[]): string => {
  // A toggle that is off holds nothing to say.
  const set = fields.filter((field) => config[field.key] !== false && isSet(config[field.key]))

  return set.map((field) => fieldWords(field, config[field.key])).join(', ')
}

/** The line of a closed group: the built type's own, else its set fields' words, else the group's own words. */
export function groupLine(
  step: { type: string; config: Config },
  section: Section,
  fields: readonly Field[],
): string | null {
  const groups = (has(BUILT, step.type) ? BUILT[step.type]!.groups : undefined) ?? {}
  const built = has(groups, section.name) ? groups[section.name] : undefined
  const empty: Empty = (key) => fields.find((field) => field.key === key)?.when_empty ?? null
  const otherwise = section.when_empty ?? null
  const words = built === undefined ? setFields(step.config, fields) || otherwise : built(step.config, empty, otherwise)

  return words === null ? null : oneRow(words)
}

/** The fields of an open group that hold nothing, each by its label up to its first comma; null where none is empty. */
export function leftEmptyLine(config: Config, fields: readonly Field[]): string | null {
  const names = fields.filter((field) => !has(config, field.key)).map(nameOf)

  return names.length === 0 ? null : `Left empty: ${names.join(', ')}.`
}

/** The line of "When this step fails"; null for a type that shows neither of the two settings. */
export function failureLine(config: Config, failure: readonly Field[]): string | null {
  const then = failure.find((field) => field.key === ON_FAILURE)
  const leaves = then !== undefined && failureShown(then, config) === FAILURE_PORT

  const again = failure.find((field) => field.key === TRY_AGAIN)

  if (again === undefined) {
    return then === undefined ? null : leaves ? 'Leaves by error' : ENDS_FAILED
  }

  // The place of the stored number's word among the field's own choices; the first is no further try.
  const shown = failureShown(again, config)
  const tries = optionsOf(again, FIXED_WORDS_CONTEXT).findIndex((option) => option.value === shown)
  const tried = tries > 0 ? `Tried ${times(tries)} more` : 'Not tried again'

  return `${tried}, ${leaves ? 'then leaves by error' : 'ends the run as failed'}`
}

/** The line of "Name and connections": each port and where it leads; null for a step with no port. */
export function connectionsLine(
  node: { id: string; ports: readonly string[] },
  edges: readonly GraphEdge[],
): string | null {
  const leads = portRows(node, edges).map(({ port, to }) => `${port} ${to === '' ? LEADS_NOWHERE : `to ${to}`}`)

  return leads.join(', ') || null
}
