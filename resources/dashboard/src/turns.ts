import type { StepTurns } from './types'
import { plural } from './format'

/**
 * What a run's step says of the model turns its agent took. Nothing of a step that recorded none, and nothing of an
 * agent allowed one turn, which always takes it. A warning when the last turn it was allowed called a tool: no turn
 * was left to run it, so the node's `max_steps` is too low for what the model set out to do.
 */
export function turnsWords(turns: StepTurns | null | undefined): { text: string; warn: boolean } | null {
  if (turns === null || turns === undefined || turns.allowed === 1) {
    return null
  }

  if (turns.allowed === null) {
    return { text: `Took ${plural(turns.taken, 'model turn')}.`, warn: false }
  }

  return turns.at_limit
    ? { text: `Took all ${turns.allowed} model turns it is allowed, and the last called a tool that no turn was left to run.`, warn: true }
    : { text: `Took ${turns.taken} of the ${turns.allowed} model turns it is allowed.`, warn: false }
}
