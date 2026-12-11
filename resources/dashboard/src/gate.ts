import { EVALUATION_STATUS } from './evaluations/names'
import { count, rate } from './format'
import type { Gate } from './types'

const CLOSED = 'It was closed as an error before its gate was settled, so this evaluation says nothing about the version.'

/**
 * The gate in one sentence: the only place it is put into words, for the evaluation's banner, the flow's band and
 * the versions' line. By precedence: passed, errors, outright failures, groups under their threshold. Empty while
 * the evaluation runs, without a gate, and when the gate did not pass but gives nothing to say.
 */
export function gateSentence(gate: Gate | null, status: string): string {
  if (status === EVALUATION_STATUS.running) {
    return ''
  }

  if (gate === null) {
    return status === EVALUATION_STATUS.error ? CLOSED : ''
  }

  // plexus:prune can close a running evaluation as an error and its gate is still written: that gate says nothing of the error.
  if (status === EVALUATION_STATUS.error && gate.errors === 0) {
    return CLOSED
  }

  // An evaluation closed as an error is never worded as passed, whatever its gate says.
  if (gate.passed && status !== EVALUATION_STATUS.error) {
    return 'Every group is at or above its threshold.'
  }

  if (gate.errors > 0) {
    return `${count(gate.errors, 'play', 'plays')} ended in an error, so this evaluation says nothing about the version.`
  }

  if (gate.failed > 0) {
    return `${count(gate.failed, 'play', 'plays')} failed outright: one such play fails an evaluation, whatever the rates.`
  }

  const under = gate.groups.filter((group) => !group.ok)

  if (under.length === 0) {
    return ''
  }

  const list = under.map((group) => `${group.name} ${rate(group.rate)}`).join(', ')
  const who = under.length === 1 ? 'is under its threshold' : 'are under their threshold'

  return `${under.length} of ${gate.groups.length} groups ${who}: ${list}.`
}
