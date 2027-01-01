import { effortOf, heldPath, valueAt } from '../components/fields/values'
import { heldBackWords, notSentWords } from '../components/fields/model'
import type { CaseChange, CaseData, CaseGroup, CasesBox, Registry } from '../types'
import { plural, rate } from '../format'
import { whenWho } from '../fences/page'
import { isObject, jsonOf, list, sentence, shown } from '../plain'

/** What the dashboard says of a flow's cases and of the changes of them, in words: the flow's box, the cases page and the history. */

export { whenWho }

type Rest = Record<string, unknown>

export const NO_CASES = 'This flow has no cases, so it cannot be evaluated.'
export const NO_READ = "Reading a flow's cases needs a permission you do not have."

/** The flow's box: `4 cases in 2 groups, each played 5 times.`, or that it has none. */
export function boxLine(box: Pick<CasesBox, 'count' | 'groups' | 'runs'>): string {
  if (box.count === 0) {
    return NO_CASES
  }

  const counted = `${plural(box.count, 'case')} in ${plural(box.groups, 'group')}`

  return box.runs === null ? `${counted}.` : `${counted}, each played ${plural(box.runs, 'time')}.`
}

/** The box's warning: the sentence of a check that threw, or else that the stored set no longer reads here; none for a set that reads. */
export const boxWarning = (box: Pick<CasesBox, 'readable' | 'threw'>): string | null => box.threw ?? (box.readable ? null : 'Its cases no longer read here.')

const WARNING = "A change here makes a new case set: the evaluations made before it no longer count for the flow's versions."

/** The page's lead: what an evaluation plays, and that a change makes the evaluations made before it stop counting. */
export const lead = (runs: number | null): string =>
  `What an evaluation plays: each case ${runs === null ? 'as often as the set says' : plural(runs, 'time')}, judged by its checks and, where the set has one, by the judge. ${WARNING}`

/** A group as "The set" says it: its kind and the share of its plays that must pass. */
export const groupLine = (name: string, group: Pick<CaseGroup, 'kind' | 'threshold'>): string => `${name}, ${group.kind}: ${rate(group.threshold)} of its plays must pass.`

/** What the judge leaves to the checks, clause by clause: an output that ends at a value, or whose key is one. */
function leftToChecks(notAsked: unknown): string[] {
  if (!isObject(notAsked)) {
    return []
  }

  return Object.entries(notAsked).flatMap(([key, values]) => {
    const said = list(values).filter((value): value is string => typeof value === 'string').join(' or ')

    return said === '' ? [] : [key === 'ended_at' ? `outputs that end at ${said}` : `outputs whose ${key} is ${said}`]
  })
}

/** What the judge is shown as each turn, where `asked` is stored: a path as the server's rule takes it, anything else as stored. */
function shownLine(asked: unknown): string[] {
  if (asked === undefined) {
    return []
  }

  const path = typeof asked === 'string' ? /^nodes\.([^.\s*]+)\.([^.\s*]+(?:\.[^.\s*]+)*)$/.exec(asked) : null

  return [path === null ? `What it is shown is stored as ${jsonOf(asked)}, which is not a path into a node's output.` : `It is shown what ${path[1]} gives as ${path[2]}.`]
}

/** What the registry says of the models, which the judge's effort and temperature are said by. */
export type ModelsSaid = Pick<Registry, 'model_efforts' | 'model_details'>

/** Why the temperature the judge stores is not sent, in the words of the model's block; nothing where it is sent or the models are not read. */
function notSentLine(judge: Rest, details: ModelsSaid['model_details']): string[] {
  if (details === undefined) {
    return []
  }

  const model = sentence(judge.model)
  const thinking = valueAt(judge, ['options', 'thinking'])
  const why = heldBackWords(judge.temperature, model, details, thinking) ?? notSentWords(judge.temperature, model, details, thinking)

  return why === undefined ? [] : [why]
}

/** The model's settings the judge stores, in the words of the model's block: max tokens, timeout, the effort, and the temperature with why it is not sent. */
function settingsLine(judge: Rest, models: ModelsSaid | null): string[] {
  const effort = effortOf(judge, models?.model_efforts ?? [])
  const said = (label: string, value: unknown): string[] => (typeof value === 'number' || sentence(value) !== null ? [`${label} ${value}`] : [])
  const temperature = said('temperature', judge.temperature)
  const parts = [...said('max tokens', judge.max_tokens), ...said('timeout', judge.timeout), ...(effort === null ? [] : said('effort', valueAt(judge, heldPath(effort)))), ...temperature]

  return parts.length === 0 ? [] : [`Its settings: ${parts.join(', ')}.`, ...(temperature.length === 0 ? [] : notSentLine(judge, models?.model_details))]
}

/** The judge as "The set" says it, without its instructions, which the page shows whole. */
export function judgeLine(judge: Rest, models: ModelsSaid | null = null): string {
  const asks = `Asks ${sentence(judge.model) ?? 'its model'} whether each answer meets the instructions below`
  const clauses = leftToChecks(judge.not_asked)
  const said = clauses.length === 1 ? clauses[0] : `${clauses.slice(0, -1).join(', ')}, and ${clauses[clauses.length - 1]}`
  const first = clauses.length === 0 ? `${asks}.` : `${asks}; ${said} are left to the checks.`
  const providerName = sentence(judge.provider)
  const provider = providerName === null ? [] : [`Its provider is ${providerName}.`]

  return [first, ...shownLine(judge.asked), ...provider, ...settingsLine(judge, models)].join(' ')
}

/** A hash as the pages show it: its first six characters and its last four; none for no hash. */
export const hashShort = (hash: string | null): string => (hash === null ? 'none' : hash.length > 12 ? `${hash.slice(0, 6)}…${hash.slice(-4)}` : hash)

/** Which set the active version's passing evaluation was made on: this one, or an earlier; null when no evaluation of it is known to have passed. */
export function hashLine(version: number | null, current: boolean | null): string | null {
  if (version === null || current === null) {
    return null
  }

  return `Version ${version}'s passing evaluation was made ${current ? 'on this set' : 'on an earlier set'}.`
}

/** Whether a stored turn gives nothing: an object with no key. */
export const givesNothing = (turn: unknown): boolean => isObject(turn) && Object.keys(turn).length === 0

/** The name of what a turn gave beside its text, `label` naming the turn. */
export const inputOf = (label: string): string => `${label}, the input`

/** What a turn that gives nothing says in the place of its text. */
export const NO_TEXT = 'No text.'

/** The text of a turn as it is stored; a turn that gives nothing says so. */
export function turnText(turn: unknown): string {
  if (!isObject(turn)) {
    return shown(turn)
  }

  return givesNothing(turn) ? NO_TEXT : shown(turn.text ?? '')
}

const turnsOf = (one: CaseData): unknown[] => list(one.turns)
const count = (list: unknown): number => (Array.isArray(list) ? list.length : 0)

export const caseSaid = (one: CaseData): string => turnsOf(one).map(turnText).join(' · ')

export const caseChecks = (one: CaseData): string =>
  list(one.checks).map((check) => (isObject(check) && typeof check.use === 'string' ? check.use : '')).join(', ')

export const caseCounts = (one: CaseData): string => `${count(one.good)} / ${count(one.bad)}`

/** A case as the phone's list says it: its group, what is said (or how many turns), and its examples. */
export function casePhone(one: CaseData): string {
  const turns = turnsOf(one)

  return `${one.group} · ${turns.length === 1 ? turnText(turns[0]) : plural(turns.length, 'turn')} · ${count(one.good)} good, ${count(one.bad)} bad`
}

export const casesIn = (cases: CaseData[], group: string | null): CaseData[] => (group === null || group === '' ? cases : cases.filter((one) => one.group === group))

/** What the page says once a save or a delete is done: `set` for the set's own fields, with the id of the first case when the save made the set. */
export function savedWords(id: string | null, kind: 'case' | 'deleted' | 'set'): string {
  if (kind === 'set') {
    return id === null ? 'The runs, groups and judge are saved.' : `The runs, groups and judge are saved, with the case ${id}.`
  }

  return `The case ${id} is ${kind === 'case' ? 'saved' : 'deleted'}.`
}

export const confirmDelete = (id: string): string => `Delete the case ${id}? The evaluations made before it no longer count for the flow's versions.`

export const setLegend = (used: number): string => `Used by ${plural(used, 'case')}`

/** A change as a table: what, was and became, with the set's hash before and after as its last row. */
export function changeTable(change: CaseChange): { what: string; was: string; became: string }[] {
  return [...change.changes, { what: "The set's hash", was: hashShort(change.hash_before), became: hashShort(change.hash_after) }]
}

const NOUNS: Record<string, string> = { turns: 'turn', checks: 'check', 'good examples': 'good example', 'bad examples': 'bad example' }
const article = (noun: string): string => `${/^[aeiou]/.test(noun) ? 'an' : 'a'} ${noun}`

function phrase({ what, was, became }: CaseChange['changes'][number]): string {
  const parts = /^The case (.+?), its (turns|checks|good examples|bad examples)$/.exec(what)

  if (parts !== null) {
    const [, id, kind] = parts as unknown as [string, string, string]
    const before = Number(was)
    const after = Number.parseInt(became, 10)

    if (Number.isInteger(before) && Number.isInteger(after) && before !== after && !became.includes('worded')) {
      const noun = NOUNS[kind]!
      const diff = Math.abs(after - before)
      const things = diff === 1 ? article(noun) : `${diff} ${noun}s`

      return `changed the case ${id}: ${things} ${after > before ? 'added' : 'removed'}`
    }

    return `changed the case ${id}: its ${kind} worded otherwise`
  }

  const group = /^The case (.+?), its group$/.exec(what)

  if (group !== null) {
    return `changed the case ${group[1]}: its group, ${was} → ${became}`
  }

  const added = /^The case (.+)$/.exec(what)

  if (added !== null && (became === 'added' || became === 'removed')) {
    return `${became} the case ${added[1]}`
  }

  if (what === 'The whole set') {
    return was.startsWith('0 ') ? `the set made, ${became}` : became.startsWith('0 ') ? 'the set taken away' : `the whole set replaced, ${became}`
  }

  if (what === 'The runs') {
    return `the runs, ${was} → ${became}`
  }

  const named = /^The (group|judge)(?: (.+))?$/.exec(what)

  if (named !== null) {
    const thing = named[1] === 'judge' ? 'the judge' : `the group ${named[2]}`

    return was === 'none' ? `added ${thing}` : became === 'none' ? `removed ${thing}` : `changed ${thing}`
  }

  return `${what}: ${was} → ${became}`
}

/** A change as one line for the box of a flow's last changes: when and by whom, then a phrase for each thing changed, joined by "; ". */
export function recentLine(change: CaseChange): string {
  const said = change.changes.length === 0 ? 'the set was saved' : change.changes.map(phrase).join('; ')

  return `${whenWho(change)} ${said}.`
}
