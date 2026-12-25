import { has } from '../plain'
import { RUN_STATUS } from './names'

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
  stopped: 'stopped',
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
