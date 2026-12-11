import { failureOf, post } from '../api'
import { CASE_WORDS, tryOutcome, type TryOutcome } from './outcome'

/** The try said without sending when the form has faults of its own (the alert CASE_WORDS.caseProblems and those fields); null when it has none. */
export function faultsTried(faults: TryOutcome['fields']): TryOutcome | null {
  if (Object.keys(faults).length === 0) {
    return null
  }

  return { ok: false, alert: CASE_WORDS.caseProblems, line: null, fields: faults, examples: {} }
}

/** Sends a try of the flow's case and reads the answer, or the failure (through failureOf), as tryOutcome does. */
export async function sendTry(slug: string, body: unknown): Promise<TryOutcome> {
  try {
    return tryOutcome(200, await post(`flows/${encodeURIComponent(slug)}/cases/try`, body))
  } catch (error) {
    const fault = failureOf(error)

    return tryOutcome(fault.status, fault.body)
  }
}

/** Whether a try was refused above the form (an alert and no line), so the page moves to its summary. */
export function triedAbove(tried: TryOutcome): boolean {
  return tried.line === null && tried.alert !== null
}
