import { FAILURE_PORT } from '../graph/shape'
import type { LinePart } from '../lineParts'
import { has } from '../plain'
import type { RunStep } from '../types'
import { RUN_STATUS } from './names'

/** The failure code of a run a person stopped, and of the step it was stopped at. */
export const STOPPED = 'stopped'

/** The codes of a call that the chain of runs refused. */
export const CHAIN_REFUSALS: readonly string[] = ['chain', 'chain_budget']

/** What a run's or a step's stored failure code says in words: the codes of a failed run and the reasons of a refused one. */
const WORDS: Readonly<Record<string, string>> = Object.freeze({
  provider: "the model's provider",
  structure: 'an answer not in the shape asked for',
  size: 'too much to send to the model',
  node: 'an error in a node',
  limit: 'a limit of steps or time',
  queue: 'the queue did not take it',
  expired: 'it waited too long on the queue',
  rate: 'a limit of runs',
  budget: 'its budget was spent',
  resting: "the provider's rest",
  unpriced: 'a model with no price',
  overlap: 'the run before it had not ended',
  chain: 'the chain of runs reached its depth',
  chain_budget: "the chain's budget was spent",
  input: 'its input did not fit',
  ended: 'a step of the flow ended it',
  [STOPPED]: 'stopped',
})

/** A failure in words. A code the dashboard does not know is returned as stored, never hidden; null and empty say nothing. */
export function failureWords(code: string | null | undefined): string {
  if (code === null || code === undefined || code === '') {
    return ''
  }

  return has(WORDS, code) ? WORDS[code]! : code
}

/** The reason that stands beside a status, of a run that failed or was refused; empty of any other, and of one that expired, whose status says it. */
export function reasonWords(status: string, failure: string | null | undefined, expired = false): string {
  return status === RUN_STATUS.refused || (status === RUN_STATUS.failed && !expired) ? failureWords(failure) : ''
}

/** The code a failure band shows in brackets: null when there is none, or when its words are the code itself. */
export function bracketedCode(code: string | null | undefined): string | null {
  if (code === null || code === undefined || code === '') {
    return null
  }

  return failureWords(code) === code ? null : code
}

/** A stored error without the class name that the runner writes before it; empty of none. */
export function failureReason(error: string | null): string {
  return (error ?? '').replace(/^[A-Za-z_]\w*(\\[A-Za-z_]\w*)*: /, '')
}

/** A reason for a step's row: past 120 characters it is cut at a space, else at 120, and ends with `…`. */
export function shortReason(reason: string): string {
  if (reason.length <= 120) {
    return reason
  }

  const head = reason.slice(0, 120)
  const space = head.lastIndexOf(' ')
  const cut = space > 0 ? head.slice(0, space).trimEnd() : head.replace(/[\uD800-\uDBFF]$/, '')

  return `${cut}…`
}

/** What tells how a step ended. */
export type FailedStep = Pick<RunStep, 'node_id' | 'port' | 'failure' | 'skipped'>

/** The ids of the steps whose failure the run went on from by the port `error`, each once, in the order of the run; none that its loop skipped. */
export function handledNodes(steps: readonly FailedStep[]): string[] {
  return [...new Set(steps.filter((step) => step.failure !== null && step.port === FAILURE_PORT && step.skipped !== true).map((step) => step.node_id))]
}

/** The nodes whose failure a run went on from, of its standing steps; a run that ended failed has none. */
export function wentOnFrom(status: string, standing: readonly FailedStep[]): string[] {
  return status === RUN_STATUS.failed ? [] : handledNodes(standing)
}

/** Whether a step failed, and no person stopped the run there. */
export const failedItself = (step: FailedStep): boolean => step.failure !== null && step.failure !== STOPPED

/** The ids a map marks as failed: those gone on from, those a loop skipped, and the one a failed run failed at, unless a person stopped it there. */
export function failedNodes(status: string, steps: readonly FailedStep[]): Set<string> {
  const last = steps.at(-1)
  const at = status === RUN_STATUS.failed && last !== undefined && failedItself(last) ? [last.node_id] : []

  const skipped = steps.filter((step) => step.skipped === true).map((step) => step.node_id)

  return new Set([...handledNodes(steps), ...skipped, ...at])
}

/** The sentence of a step the run went on from, opened by the caller's words and naming the step and the port. */
export const wentOnParts = (opening: string, node: string): LinePart[] => [opening, { code: node }, ' failed and the run went on by its port ', { code: FAILURE_PORT }, '.']
