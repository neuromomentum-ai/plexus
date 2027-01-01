import { andList, count, duration, elapsed, money, millionths } from '../format'
import { atWork } from '../graph/live'
import type { LinePart } from '../lineParts'
import { same } from '../plain'
import type { RunDetail, RunStep, RunWait } from '../types'
import { callsModel } from './called'
import { failedItself, failureWords, wentOnFrom, wentOnParts, type FailedStep } from './failures'
import { RUN_STATUS } from './names'
import { nothingYetWords, timeOfStep } from './waits'

/** The items of the loops a run passed: its route in groups, and the words of an item wherever its page names one. */

/** An item of a loop: the loop's id, the item's number counted from 1, and how many the list holds. */
export interface RunItem {
  loop: string
  number: number
  of: number
}

/** How far a loop came at its last pass. */
export interface RunLoop {
  number: number
  of: number
  skipped: number
  ended: boolean
}

/** A piece of a route: the steps next to each other of one item, or one step of none. */
export interface RoutePart {
  item: RunItem | null
  steps: RunStep[]
}

/** A piece of a route that is an item's group. */
export type ItemGroup = RoutePart & { item: RunItem }

/** The items at which a loop skipped one of its steps, by their numbers, of a list of `of`. */
interface SkippedStep {
  node: string
  loop: string
  items: number[]
  of: number
}

/** What a sentence of a handled failure reads of a step. */
export type PlayedStep = FailedStep & Pick<RunStep, 'item'>

/** What the head of a group says; `cost` is empty where no model was called, `said` null where nothing failed. */
interface HeadWords {
  title: string
  steps: string
  cost: string
  said: { tone: 'skipped' | 'failed'; parts: LinePart[] } | null
}

const placeOf = ({ number, of }: Pick<RunItem, 'number' | 'of'>): string => `${number} of ${of}`

/** `Item 7 of 12`, where it opens a line. */
export const itemTitle = (item: Pick<RunItem, 'number' | 'of'>): string => `Item ${placeOf(item)}`

/** `item 7 of 12`. */
export const itemWords = (item: Pick<RunItem, 'number' | 'of'>): string => `item ${placeOf(item)}`

/** The route as it is drawn: a group for each item, every step of no item alone. */
export function grouped(steps: readonly RunStep[]): RoutePart[] {
  const parts: RoutePart[] = []

  for (const step of steps) {
    const last = parts.at(-1)

    if (step.item && last?.item && same(last.item, step.item)) {
      last.steps.push(step)
    } else {
      parts.push({ item: step.item ?? null, steps: [step] })
    }
  }

  return parts
}

/** The last step of a run that failed or waits, where it stands; null of any other run. */
const lastStep = ({ status, steps }: RunDetail): RunStep | null =>
  status === RUN_STATUS.failed || status === RUN_STATUS.waiting ? (steps.at(-1) ?? null) : null

/** The item a run failed or waits in; null of a run that stands in none. */
export const standsAt = (run: RunDetail): RunItem | null => lastStep(run)?.item ?? null

const holds = (part: RoutePart, step: RunStep | null): boolean =>
  step !== null && part.steps.some((one) => one.sequence === step.sequence)

/** The step by which the loop left the item, unless a going on undid it. */
const skippedIn = (part: RoutePart): RunStep | undefined =>
  part.steps.find((step) => step.skipped === true && !step.undone)

/** The step a run stands failed at in the item; none where a person stopped the run there. */
function failedIn(part: RoutePart, run: RunDetail): RunStep | undefined {
  const last = lastStep(run)

  return last !== null && failedItself(last) && holds(part, last) ? last : undefined
}

/** What the steps cost, those with no price left out as in a run's cost; empty where none called a model. */
function costOf(steps: readonly RunStep[]): string {
  const costs = steps.flatMap((step) => (step.cost_usd === null ? [] : [millionths(step.cost_usd)]))

  if (costs.length === 0) {
    return steps.some(callsModel) ? money(null) : ''
  }

  return money(costs.reduce((sum, cost) => sum + cost, 0) / 1_000_000)
}

/** Which step failed and why, opened by `opening`. */
const failedParts = (opening: string, { node_id, failure }: RunStep): LinePart[] => [
  `${opening}the step `,
  { code: node_id },
  ` failed (${failureWords(failure)})`,
]

/** The words of the head of an item's group. */
export function headWords(group: ItemGroup, run: RunDetail): HeadWords {
  const skipped = skippedIn(group)
  const step = skipped ?? failedIn(group, run)
  const tone = skipped ? 'skipped' : 'failed'

  return {
    title: itemTitle(group.item),
    steps: count(group.steps.length, 'step'),
    cost: costOf(group.steps),
    said: step === undefined ? null : { tone, parts: failedParts(tone === 'skipped' ? 'skipped: ' : '', step) },
  }
}

/** The step whose item is shown: the one shown, or the one before it while it is a loop's own row at work, of no item yet. */
function shownIn({ status, steps }: RunDetail, shown: RunStep | null): RunStep | null {
  const before = steps.at(-2)
  const takesNext = shown !== null && atWork(status, steps) === shown && before?.item?.loop === shown.node_id

  return takesNext ? before : shown
}

/** Whether a group is open until it is pressed: its item was skipped, or the run or the step shown stands in it. */
export const opened = (part: RoutePart, run: RunDetail, shown: RunStep | null): boolean =>
  skippedIn(part) !== undefined || holds(part, lastStep(run)) || holds(part, shownIn(run, shown))

/** What the map says under a loop: how far it came, or the item a run stands in. */
export function mapLine(loop: RunLoop): string {
  if (!loop.ended) {
    return itemWords(loop)
  }

  return `${placeOf(loop)}${loop.skipped > 0 ? `, ${loop.skipped} skipped` : ''}`
}

/** What the map says of each node: how many times the run visited it, or a loop's line once the run is not played. */
export function mapCounts(run: RunDetail, visits: ReadonlyMap<string, number>): Map<string, number | string> {
  const played = run.status === RUN_STATUS.queued || run.status === RUN_STATUS.running
  const lines = Object.entries(run.loops ?? {}).map(([loop, came]): [string, string] => [loop, mapLine(came)])

  return new Map<string, number | string>([...visits, ...(played ? [] : lines)])
}

/** The skipped steps of a run, once for each step and each length of its loop's list, in the run's order. */
function skippedSteps(steps: readonly PlayedStep[]): SkippedStep[] {
  const found: SkippedStep[] = []

  for (const { node_id, item, skipped } of steps) {
    if (skipped !== true || !item) {
      continue
    }

    const before = found.find((one) => one.node === node_id && one.loop === item.loop && one.of === item.of)

    if (before === undefined) {
      found.push({ node: node_id, loop: item.loop, items: [item.number], of: item.of })
    } else if (!before.items.includes(item.number)) {
      before.items.push(item.number)
    }
  }

  return found
}

/** The numbers of the items as the sentence names them, up to three, else how many they are. */
function atItems(items: readonly number[], of: number): string {
  if (items.length === 1) {
    return itemWords({ number: items[0]!, of })
  }

  return items.length > 3 ? `${items.length} of ${of} items` : `items ${andList(items.map(String))} of ${of}`
}

/** The sentence of a step that its loop skipped, opened by the caller's words. */
function skippedParts(opening: string, { node, loop, items, of }: SkippedStep): LinePart[] {
  const skipped = items.length === 1 ? ' skipped it.' : ' skipped them.'

  return [opening, { code: node }, ` failed at ${atItems(items, of)} and the loop `, { code: loop }, skipped]
}

/** A sentence for each step that its loop skipped; none of a failed run. */
export const skippedLines = (status: string, standing: readonly PlayedStep[], opening: string): LinePart[][] =>
  status === RUN_STATUS.failed ? [] : skippedSteps(standing).map((step) => skippedParts(opening, step))

/** A sentence for each step whose failure the run went on from, by its port or its loop; none of a failed run. */
export function wentOnLines(status: string, standing: readonly PlayedStep[], opening: string): LinePart[][] {
  return [
    ...wentOnFrom(status, standing).map((node) => wentOnParts(opening, node)),
    ...skippedLines(status, standing, opening),
  ]
}

/** The line of the item a run failed or waits in, for the band of its failure and under its wait. */
export const atItemParts = (item: RunItem): LinePart[] => [
  `At ${itemWords(item)} of the loop `,
  { code: item.loop },
  '.',
]

/** What the band of a failed run says under the error: the step of the type `fail` that ended it, and its item. */
export function bandLines(run: RunDetail): LinePart[][] {
  const ended = run.failure === 'ended' ? run.steps.filter((step) => step.type === 'fail').at(-1) : undefined
  const item = standsAt(run)

  return [
    ...(ended === undefined ? [] : [['Ended by the step ', { code: ended.node_id }, '.']]),
    ...(item === null ? [] : [atItemParts(item)]),
  ]
}

/** The word of the column "Left by" for the output step that ends the run. */
export const ENDS_THE_RUN = 'ends the run'

/** The output step that is the run's last ends it. */
export const endsRun = (step: RunStep, last: RunStep | null | undefined): boolean => step === last && step.type === 'output'

/** The last step that played a node and how many did; null of a node no step played. */
export function lastPlay(steps: readonly RunStep[], nodeId: string): { step: RunStep; plays: number } | null {
  const played = steps.filter((step) => step.node_id === nodeId)
  const step = played.at(-1)

  return step === undefined ? null : { step, plays: played.length }
}

/** The sentence that stands for a value a step does not hold: at work, waiting for `wait` or ended. */
export function noValueWords(
  step: RunStep,
  at: { working: RunStep | null; unended: RunStep | null; waiting: RunStep | null; wait: RunWait | null },
): { given: string; returned: string } {
  const given = step === at.working ? 'Written when the step ends.' : 'Nothing recorded.'

  if (step !== at.waiting || at.wait === null) {
    return { given, returned: step === at.unended ? 'Nothing yet.' : 'Nothing recorded.' }
  }

  return { given, returned: nothingYetWords(at.wait) }
}

/** How a step left, that it failed or that it is at work, as the editor's box says it; null of a step that waits. */
export function stepLine(
  step: RunStep,
  at: { working: RunStep | null; workingMs: number | null; last: RunStep | null; failed: ReadonlySet<string>; waits: readonly RunWait[] },
): string | null {
  const name = `Step ${step.sequence}`

  if (step === at.working) {
    return `${name}, running${at.workingMs === null ? '' : ` for ${elapsed(at.workingMs)}`}`
  }

  const { ms } = timeOfStep(step, at.waits)
  const after = ms === null ? '' : ` after ${duration(ms)}`

  if (step.skipped === true || (step.failure !== null && at.failed.has(step.node_id))) {
    return `${name}, failed${after}`
  }

  if (endsRun(step, at.last)) {
    return `${name}, ${ENDS_THE_RUN}${after}`
  }

  return step.port === null ? null : `${name}, left by ${step.port}${after}`
}
