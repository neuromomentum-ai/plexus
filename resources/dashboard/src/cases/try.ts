import { failureOf, post } from '../api'
import { tryOutcome, type TryOutcome } from './outcome'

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
