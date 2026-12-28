import { outcomeOfSend, post } from '../api'
import { tryOutcome, type TryOutcome } from './outcome'

/** Sends a try of the flow's case and reads the answer, or the failure, as tryOutcome does. */
export function sendTry(slug: string, body: unknown): Promise<TryOutcome> {
  return outcomeOfSend(() => post(`flows/${encodeURIComponent(slug)}/cases/try`, body), tryOutcome)
}

/** Whether a try was refused above the form (an alert and no line), so the page moves to its summary. */
export function triedAbove(tried: TryOutcome): boolean {
  return tried.line === null && tried.alert !== null
}
