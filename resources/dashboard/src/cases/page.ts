import type { ChangeLine } from '../components/LastChanges.vue'
import { VALUE } from '../output'
import type { CaseChange, CaseData, CasesAnswer } from '../types'
import { JUDGE_KEYS } from './form'
import { CASE_WORDS, refusalList, type OptionLabel, type TryOutcome } from './outcome'
import { NO_READ, recentLine, whenWho } from './words'
import { capital, oneShot } from '../plain'

/** What the pages of a flow's cases say: the box, the cases, a case, the runs, groups and judge, and the history. */
export const CASES = {
  heading: 'Its cases',
  open: 'Open the cases',
  add: 'Add a case',
  editSet: 'Edit runs, groups and judge',
  unread: 'Its cases could not be read.',
  unreadable:
    "The flow's stored cases no longer read here, so none can be saved from this page: register the checks they use again, or set them right with php artisan plexus:cases.",

  pageHeading: (name: string): string => `The cases of ${name}`,
  breadcrumb: 'Its cases',
  theSet: 'The set',
  groups: 'Groups',
  judge: 'The judge',
  hash: 'Its hash',
  instructions: 'Its instructions',
  noJudge: 'No judge: its checks alone decide each answer.',
  noSet: 'No set is stored yet.',
  group: 'Group',
  everyGroup: 'Every group',
  caseColumn: 'Case',
  saidColumn: 'What is said',
  checksColumn: 'Checks',
  examplesColumn: 'Good / bad',
  noneInGroup: 'No case of this group.',
  all: 'All changes of its cases',
  noChange: 'No change of its cases is recorded.',

  caseHeading: (id: string): string => `The case ${id}`,
  newHeading: 'A new case',
  newBreadcrumb: 'A new case',
  caseLead:
    '"Try the checks" plays its good and bad examples through its checks here and stores nothing. "Save the case" makes a new case set: the evaluations made before it no longer count for the flow\'s versions.',
  readLead: 'What an evaluation plays of this case, how each answer is checked, and the examples that prove its checks.',
  theCase: 'The case',
  id: 'Its id',
  idHelp: 'Letters, digits, ., _ and -; unique in the set, whatever the case of its letters.',
  groupLabel: 'Its group',
  said: 'Turns',
  saidHelp: 'One turn after another, on one thread.',
  turn: (number: number): string => `Turn ${number}`,
  turnHelp: 'The run is given this as its text.',
  keptInCase: "A case keeps what these fields hold, and goes with the flow's export. Change what should not be kept.",
  addTurn: 'Add a turn',
  removeTurn: (number: number): string => `Remove turn ${number}`,
  checks: 'Its checks',
  checksHelp: 'Each is one of the checks the application registers, with the options that check takes.',
  check: (number: number): string => `Check ${number}`,
  checkLabel: 'Check',
  chooseCheck: 'Choose a check',
  notRegistered: (use: string): string => `${use}, not registered`,
  noOptions: 'This check asks for no options.',
  portStored: (node: string): string => `Press "Start with rows" and choose a port of ${node}, or remove the check.`,
  alsoInCheck: 'Also stored in this check',
  removeCheck: (number: number, use: string): string => (use === '' ? `Remove check ${number}` : `Remove check ${number}, ${use}`),
  addCheck: 'Add a check',
  examples: 'Its examples',
  examplesHelp: 'Outputs that prove the checks work: every good one must pass them, every bad one must fail.',
  example: (kind: 'good' | 'bad', number: number): string => `${kind === 'good' ? 'Good' : 'Bad'} example ${number}`,
  text: 'Its text',
  fixed: "The flow's own fixed text",
  ended: 'Ended at',
  notSaid: 'Not said',
  inThisExample: 'Stored in this example',
  notNodeOf: (number: number | null): string => (number === null ? 'in no version' : `gone from version ${number}`),
  portLack: (port: string, node: string): string => `${port} is not a port of ${node}.`,
  nodeLack: (node: string, number: number | null): string => `${node} is ${CASES.notNodeOf(number)}.`,
  way: 'The way the run went',
  wayHelp: 'A node and the port it left by, in the order the run passed them, the node it ended at last. Read by the check left_by.',
  wayWhy: 'It is not a list of steps, each a node and the port it left by.',
  addStep: 'Add a step',
  stepNode: (number: number): string => `Node of step ${number}`,
  ruleNode: (number: number, rule: number): string => `Node ${number} of rule ${rule}`,
  stepPort: (number: number): string => `Port of step ${number}`,
  choosePort: 'Choose a port',
  noNodeStep: (number: number): string => `Step ${number} has no node. Choose one or remove the step.`,
  halfStep: (node: string): string => `Choose the port ${node} was left by, or remove the step.`,
  removeStep: (number: number): string => `Remove step ${number}`,
  holds: 'What the answer also holds',
  holdsHelp: 'The values the output node it ended at names in its data. A check of your application may read them.',
  addValue: 'Add a value',
  valueName: (number: number): string => `Name of value ${number}`,
  valueText: (number: number): string => `Text of value ${number}`,
  chooseName: 'Choose a name',
  notNamedBy: (node: string): string => `not named by ${node === '' ? 'any output node' : node}`,
  nameLack: (name: string, node: string): string => `${name} is ${CASES.notNamedBy(node)}.`,
  removeValue: (number: number): string => `Remove value ${number}`,
  alsoExample: 'Also stored in this example',
  earlier: 'What the earlier turns answered',
  earlierHelp: 'For a case of more than one turn: the outputs before the last, oldest first. A check of your application may read them.',
  earlierWhy: 'It is not a list of outputs.',
  earlierN: (number: number): string => `Earlier answer ${number}`,
  addEarlier: 'Add an earlier answer',
  removeEarlier: (number: number): string => `Remove earlier answer ${number}`,
  removeExample: (kind: 'good' | 'bad', number: number): string => `Remove ${kind} example ${number}`,
  addGood: 'Add a good example',
  addBad: 'Add a bad example',
  try: 'Try the checks',
  trying: 'Trying…',
  save: 'Save the case',
  saving: 'Saving…',
  cancel: 'Cancel',
  delete: 'Delete the case',
  notSaved: 'The case was not saved',
  setNotSaved: 'The set was not saved',
  notTried: 'The checks were not tried',
  notDeleted: 'The case was not deleted',
  hasProblems: 'The case has problems',
  noCase: (id: string): string => `There is no case ${id} in this flow's set.`,
  noSetYet: 'This flow has no case set yet: give it runs and groups first.',
  setThese: 'Nothing was changed. Set these right and save again:',
  readAgain: 'Read them again',
  leaveCase: 'Leave without saving? Your changes to the case are not stored.',
  leaveSet: 'Leave without saving? Your changes to the runs, groups and judge are not stored.',
  newIsAddress: '"new" is the address of this form: choose another id.',
  options: 'Its options',
  noTurn: 'No turn.',
  noCheck: 'No check.',
  noExample: 'None.',
  yes: VALUE.yes,
  no: VALUE.no,

  setHeading: (name: string): string => `Runs, groups and judge of ${name}'s cases`,
  setBreadcrumb: 'Runs, groups and judge',
  setLead: "Saved together. A save makes a new case set: the evaluations made before it no longer count for the flow's versions.",
  firstLead: "A flow's first set is saved with its first case: a set needs at least one.",
  runs: 'Runs',
  runsLabel: 'Each case is played',
  runsHelp: 'From 1 to 20 times.',
  groupsHelp: 'A safety group fails the evaluation when it falls under its share; a quality group too. A group that a case uses cannot be removed.',
  groupN: (number: number): string => `Group ${number}`,
  name: 'Name',
  kind: 'Kind',
  threshold: 'Share that must pass',
  thresholdHelp: 'From 0 to 1: 0.9 is nine plays in ten.',
  removeGroup: (name: string, number: number): string => (name.trim() === '' ? `Remove group ${number}` : `Remove the group ${name}`),
  remove: 'Remove',
  addGroup: 'Add a group',
  judgeOn: 'A model judges each answer as well as its checks',
  asked: 'What the flow asked, from',
  askedHelp: "What the judge is shown as each turn. Left at \"The turn's text\", the text the run was given.",
  notAsked: 'Outputs it is not asked about',
  notAskedHelp: 'An output that holds one of these is left to the checks, and the judge is not asked.',
  judgeAlso: 'Also stored in the judge',
  judgeAlsoHelp: 'The judge does not read this key. A setting of the model is one of the fields above.',
  firstCase: 'Its first case',
  saveSet: 'Save runs, groups and judge',

  historyHeading: (name: string): string => `Changes of the cases of ${name}`,
  historyBreadcrumb: 'Changes of its cases',
  historyLead:
    "Every save of the flow's cases, newest first, from this page, the console or the application's code, with the set's hash before and after: an evaluation counts only for the set it was made on.",
  what: 'What',
  was: 'Was',
  became: 'Became',
  asItWas: 'Show the case as it was',
  asItWasHint: 'The cases as they were are in the change: "Show the case as it was" opens it read-only.',
  beforeHeading: 'The cases as they were',
  beforeLead: (when: string): string => `The set as it stood before the change of ${when}, read-only.`,
  noBefore: 'There was no set before this change.',
  backToChanges: 'All changes of its cases',
  older: 'Older changes',
  newer: 'Newer changes',
} as const

/** The one case id the page of a new case stands at: such a case is listed without a link, and the form refuses it. */
export const NEW_ID = 'new'

export const hasCasePage = (id: string): boolean => id !== NEW_ID

/** What the form says of an id it refuses before any save: the address of the form of a new case. */
export const idRefusal = (id: string): string | null => (id.trim() === NEW_ID ? CASES.newIsAddress : null)

/** How many cases use a group: such a group cannot be removed, and its name is not edited. */
export const usedBy = (cases: Pick<CaseData, 'group'>[], group: string): number => cases.filter((one) => one.group === group).length

/** Whether the stored set can be read here: it has no problem, or there is no answer yet. */
export const readableSet = (answer: Pick<CasesAnswer, 'problems'> | null): boolean => (answer?.problems.length ?? 0) === 0

/** Whether the reader may change the set as read: one who may change it, a set that can be read here. */
export const mayChange = (answer: Pick<CasesAnswer, 'problems' | 'can_change'> | null): boolean => answer !== null && answer.can_change && readableSet(answer)

/** Whether kept edits wait unspoken: the reader may change the set, and it cannot be read here as it is stored. */
export const waitsUnread = (answer: Pick<CasesAnswer, 'problems' | 'can_change'> | null): boolean => answer !== null && answer.can_change && !readableSet(answer)

/** What a form of the cases says in place of itself to one who may not use it: nothing read, or no right to change. */
export const forbiddenWords = (answer: Pick<CasesAnswer, 'can_change'> | null): string => (answer === null ? NO_READ : CASE_WORDS.notAllowed)

/** A change in the box's last changes: when and by whom, as the muted words begin it, and what it changed. */
export function recentParts(change: CaseChange): { who: string; said: string } {
  const line = recentLine(change)
  const who = whenWho(change)

  return line.startsWith(`${who} `) ? { who, said: line.slice(who.length + 1) } : { who: '', said: line }
}

/** The lines of "Its last changes" over these changes of the cases. */
export const caseLines = (changes: CaseChange[]): ChangeLine[] => changes.map((change) => ({ key: change.id, ...recentParts(change) }))

const GROUP_FIELDS = ['name', 'kind', 'threshold']

/**
 * The field a fault the server names stands under, by the form's own paths: one of all the answers at their part, of
 * one answer at its row, of a whole check, or of an option the form does not draw, at its choice, of an option it draws
 * at that option, of an example at the example. Null for a fault of no field. `drawn` are the options each check draws,
 * by its place.
 */
export function fieldFor(path: string, drawn: (at: number) => readonly string[] = () => []): string | null {
  const parts = path.split('.')
  const [head = '', second = '', third] = parts

  switch (head) {
    case 'id':
    case 'group':
    case 'runs':
      return parts.length === 1 ? head : null
    case 'turns':
      return second === '' ? null : `turns.${second}`
    case 'approvals':
    case 'subflows':
      return third === undefined ? head : `${head}.${second}.${third}`
    case 'checks':
      if (second === '') {
        return null
      }

      return third === undefined || third === 'use' ? `checks.${second}.use` : drawn(Number(second)).includes(third) ? `checks.${second}.${third}` : `checks.${second}.use`
    case 'good':
    case 'bad':
      return second === '' ? null : `${head}.${second}`
    case 'groups': {
      if (parts.length < 2) {
        return null
      }

      const last = parts[parts.length - 1]!
      const named = parts.length > 2 && GROUP_FIELDS.includes(last)
      const name = parts.slice(1, named ? -1 : undefined).join('.')

      return `groups.${name}.${named ? last : 'name'}`
    }
    case 'judge':
      return second === '' ? 'judge.model' : JUDGE_KEYS.includes(second) ? `judge.${second}` : null
    default:
      return null
  }
}

/** A sentence as it ends: with its own stop, or a full stop. */
const ended = (text: string): string => (/[.!?]$/.test(text) ? text : `${text}.`)

/** A fault in the list: the words of its link (none for a fault of no field), its sentence, and its field. */
export interface PlacedFault {
  label: string | null
  text: string
  target: string | null
}

/**
 * The server's faults as the form says them: the list in the form's order, each linked to the field it is of, and each
 * field's sentences under it, by the form's own paths ({@see fieldFor}).
 */
export function placed(fields: Record<string, string[]>, drawn: (at: number) => readonly string[] = () => [], optionLabel?: OptionLabel): { items: PlacedFault[]; byField: Record<string, string[]> } {
  const byField: Record<string, string[]> = {}
  const items = refusalList(fields, optionLabel).map((item) => {
    const target = fieldFor(item.path, drawn)
    const text = ended(item.text)

    if (target !== null) {
      byField[target] = [...(byField[target] ?? []), capital(text)]
    }

    return { label: target === null ? null : item.label, text, target }
  })

  return { items, byField }
}

/** The ids of the places the form says a fault under, as `placed` gives them. */
export const refusedIds = (byField: Record<string, string[]>, idOf: (path: string) => string): string[] => Object.keys(byField).map(idOf)

/** The refusal's own sentence above the list: not that the case or the set has problems while the list says which. */
export function alertShown(alert: string | null, listed: number): string | null {
  const general = alert === CASE_WORDS.caseProblems || alert === CASE_WORDS.setProblems

  return general && listed > 0 ? null : alert
}

/** What a refused save, delete or try says above a case or set form. */
export interface Summary {
  /** None over a change that may have been made. */
  heading: string | null
  intro: string | null
  alert: string | null
  stale: boolean
}

/** The box for a try that found a problem: null when the last try has no alert. */
export function triedSummary(tried: TryOutcome | null, listed: number): Summary | null {
  if (tried === null || tried.alert === null) {
    return null
  }

  return { heading: tried.line === null && listed === 0 ? CASES.notTried : CASES.hasProblems, intro: null, alert: alertShown(tried.alert, listed), stale: false }
}

// The cases page says a save or a delete once, when it is opened by it: carried here, as the fences' save is.
const announcement = oneShot<{ slug: string; words: string }>()

export function announceCases(slug: string, words: string): void {
  announcement.announce({ slug, words })
}

/** What a save or a delete that led here said, for this flow; asking ends it. */
export function takeCasesSaid(slug: string): string | null {
  return announcement.take((found) => found.slug === slug)?.words ?? null
}
