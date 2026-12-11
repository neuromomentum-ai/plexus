import { EVALUATION_STATUS } from './evaluations/names'

export interface MovedCase {
  id: string
  before: string
  after: string
}

export interface Compared {
  /** The evaluation compared with. */
  withId: number | null
  casesHash: string | null
  better: MovedCase[]
  worse: MovedCase[]
}

function lines(stored: unknown): MovedCase[] {
  if (!Array.isArray(stored)) {
    return []
  }

  const moved: MovedCase[] = []

  for (const line of stored) {
    if (typeof line !== 'object' || line === null) {
      continue
    }

    const { id, before, after } = line as Record<string, unknown>
    const text = (value: unknown) => (typeof value === 'string' || typeof value === 'number' ? String(value) : null)

    if (text(id) !== null && text(before) !== null && text(after) !== null) {
      moved.push({ id: text(id)!, before: text(before)!, after: text(after)! })
    }
  }

  return moved
}

/**
 * The stored comparison, which the engine writes as {with, cases_hash, drawn_at, better, worse} or null (`drawn_at`, the moment it was drawn, is read by the server only). Anything else, or an
 * object with neither list, is read as no comparison: it never raises.
 */
export function readCompared(stored: unknown): Compared | null {
  if (typeof stored !== 'object' || stored === null || Array.isArray(stored)) {
    return null
  }

  const found = stored as Record<string, unknown>

  if (!Array.isArray(found.better) && !Array.isArray(found.worse)) {
    return null
  }

  return {
    withId: typeof found.with === 'number' ? found.with : null,
    casesHash: typeof found.cases_hash === 'string' ? found.cases_hash : null,
    better: lines(found.better),
    worse: lines(found.worse),
  }
}

/**
 * What the "Against the active version" section says: the comparison, or why there is none, and a warning about the
 * case set. The engine writes the comparison when the evaluation ends, so before that there is none to read.
 */
export function compareWords(
  stored: unknown,
  ownCasesHash: string | null,
  flowName: string,
  status: string,
): { empty: string | null; compared: Compared | null; differentSet: string | null } {
  if (status === EVALUATION_STATUS.running) {
    return { empty: 'The comparison is made when the evaluation ends.', compared: null, differentSet: null }
  }

  const compared = readCompared(stored)

  if (compared === null) {
    return {
      empty:
        status === EVALUATION_STATUS.error
          ? 'No comparison was made: the evaluation was closed as an error.'
          : `Nothing to compare with: when this was played, ${flowName} had no active version with a finished evaluation of its own.`,
      compared: null,
      differentSet: null,
    }
  }

  const differs = compared.casesHash !== null && ownCasesHash !== null && compared.casesHash !== ownCasesHash

  return {
    empty: null,
    compared,
    differentSet: differs ? 'It was played with a different case set, so this compares different questions.' : null,
  }
}

/** The judge of "What was played": the one asked, else that none was asked; while nothing has been played, it is not known yet. */
export function judgeLine(model: string | null, results: number, status: string): string {
  if (model !== null) {
    return model
  }

  return results === 0 && status === EVALUATION_STATUS.running ? 'Not known yet' : 'No judge was asked'
}
