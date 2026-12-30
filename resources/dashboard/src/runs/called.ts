import { duration, shortDate, spentSum } from '../format'
import { SUBFLOW } from '../graph/calls'
import type { LinePart } from '../lineParts'
import { isObject, sentence } from '../plain'
import type { CalledRun, RunStep } from '../types'
import { CHAIN_REFUSALS, failureWords } from './failures'
import { RUN_STATUS, unended } from './names'

const nameOf = (run: CalledRun): string => run.flow?.name ?? ''

/** The page of a run. */
const placeOf = (run: CalledRun): string => `/runs/${run.id}`

/** The called run by its number and its flow, the way to its page. */
export const calledLink = (run: CalledRun) => ({ text: `Run ${run.id} of ${nameOf(run)}`, to: placeOf(run) })

const numberLink = (run: CalledRun): LinePart => ({ text: `Run ${run.id}`, to: placeOf(run) })

/** ` after 1.84 s`; nothing of a run that was never played. */
const after = (run: CalledRun): string => (run.duration_ms === null ? '' : ` after ${duration(run.duration_ms)}`)

const because = (failure: string | null): string => (failure === null ? '' : `: ${failureWords(failure)}`)

/** Of a run with no cost that called a model; nothing where the answer does not say whether it called one. */
const notKnown = (run: CalledRun): string => (run.cost_usd === null && run.called_model ? ' Its cost is not known: a model it called has no price.' : '')

/** How a done run's sentence ends: what it cost, or that this is not known. */
function doneCost(run: CalledRun, ownCost: number | null): string {
  if (run.cost_usd) {
    const own = ownCost === null ? "this run's cost" : `this run's ${spentSum(ownCost)} USD`

    return ` and cost ${spentSum(run.cost_usd)} USD. That cost is the called run's own: it is not in ${own}. The chain's box adds them.`
  }

  return run.cost_usd === 0 || run.called_model === false ? ' and cost nothing.' : `.${notKnown(run)}`
}

function doneWords(run: CalledRun, ownCost: number | null): LinePart[] {
  return ['It called ', calledLink(run), `, version ${run.version}, which ended done${after(run)}${doneCost(run, ownCost)}`]
}

function failedWords(run: CalledRun, failure: string | null): LinePart[] {
  const cost = run.cost_usd ? ` It cost ${spentSum(run.cost_usd)} USD of its own.` : notKnown(run)

  return ['It called ', calledLink(run), `, version ${run.version}, which failed${after(run)}${because(failure)}.${cost} The node left by failed.`]
}

function refusedWords(run: CalledRun, failure: string | null, error: string | null): LinePart[] {
  if (failure === 'input') {
    return [`The call was refused: its input did not fit version ${run.version} of ${nameOf(run)}. ${error === null ? '' : `${error}. `}`, numberLink(run), ' keeps the input it would have had. The node left by refused.']
  }

  // A refusal of any other code but `input` is the called flow's fences'.
  const by = CHAIN_REFUSALS.includes(failure ?? '') ? 'it was refused' : "that flow's fences refused it"

  return [`It asked for a run of ${nameOf(run)}, and ${by}${because(failure)}. `, numberLink(run), ' is stored as refused; nothing was played or paid. The node left by refused.']
}

/**
 * What a step of a sub-flow node called, how that ended and what it cost, `ownCost` being what this run cost. Null for a
 * step of another node, one that still waits, and one that called nothing.
 */
export function calledWords(step: RunStep, ownCost: number | null): { parts: LinePart[] } | null {
  if (step.type !== SUBFLOW) {
    return null
  }

  if (step.said) {
    return { parts: [`The case answered for this call, so the called flow was not played. The node left by ${step.port}.`] }
  }

  const run = step.called

  if (step.port === null || !run) {
    return null
  }

  if (!run.stored) {
    return { parts: [`It called run ${run.id}, which is no longer stored.`] }
  }

  const output = isObject(step.output) ? step.output : {}
  const failure = sentence(output.failure)

  switch (step.port) {
    case 'failed':
      return { parts: failedWords(run, failure) }
    case 'refused':
      return { parts: refusedWords(run, failure, sentence(output.error)) }
    default:
      return { parts: doneWords(run, ownCost) }
  }
}

/** Whether a step called a model. */
export const callsModel = (step: RunStep): boolean => step.model !== null

/** Under USD, the run that holds the cost of a call; null of a step that called none. */
export const usdCell = (step: RunStep): string | null => (step.called ? `in run ${step.called.id}` : null)

/** What the awaited run does now once its own wait is over; one that no job has taken on yet is not played. */
function goingOn(run: CalledRun): string {
  if (run.status === RUN_STATUS.running) {
    return ' is being played'
  }

  if (run.status === null || !unended(run.status)) {
    return ' has ended'
  }

  return run.answer === 'yes' || run.answer === 'no' ? ' was answered and goes on soon' : ' goes on soon'
}

/** What the awaited run does now, after its link: what it waits for itself, how it goes on, or that it has ended or is gone. */
export function awaitedWords(run: CalledRun): string {
  if (!run.stored) {
    return ' is no longer stored'
  }

  switch (run.wait?.kind) {
    case undefined:
      return goingOn(run)
    case 'time':
      return ` waits until ${shortDate(run.wait!.due_at)}`
    case 'run':
      return ' waits for a run'
    default:
      return ' waits for a person'
  }
}

/** Of a run that a flow called, how the run that waits for it goes on. */
export const endsWords = (awaitedBy: number): string => `When this run ends, run ${awaitedBy} goes on: by out when it ended done, by failed when it was stopped or failed.`
