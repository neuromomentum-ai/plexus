import { statusWord } from '../format'
import type { RunDetail, RunWait } from '../types'
import { closedWords, latestWait, nowWaitingWords } from './waits'

/** What of a run a screen reader was last told against. */
export interface Told {
  id: number
  word: string
  wait: RunWait | null
  halts: number
}

/**
 * What a screen reader is told when a read finds the run in another status than the one shown, at another wait, or its
 * wait answered. `told` is '' for a run newly shown and null where what was told stands.
 */
export function toldOf(shown: Told | null, read: RunDetail): { told: string | null; shown: Told; changed: boolean } {
  const word = statusWord(read.status, read.expired)
  const latest = latestWait(read)
  // A run sent on that has failed again reads the same word as before.
  const halts = read.halts?.length ?? 0
  const next = { id: read.id, word, wait: latest, halts }

  if (shown === null || shown.id !== read.id) {
    return { told: '', shown: next, changed: false }
  }

  if (shown.word !== word || halts > shown.halts) {
    return { told: `Run ${read.id} is now ${word}.`, shown: next, changed: true }
  }

  if (latest !== null && (shown.wait?.id !== latest.id || shown.wait.answer !== latest.answer)) {
    return { told: latest.answer === null ? nowWaitingWords(latest, { sequence: latest.step, node_id: latest.node_id }) : closedWords(latest), shown: next, changed: true }
  }

  return { told: null, shown: next, changed: false }
}
