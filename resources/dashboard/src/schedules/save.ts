import { outcomeOfSend, put } from '../api'
import { timesOutcome } from '../triggerWrite'
import { type Entry, scheduleBody } from './write'

/** Saves a flow's whole list of times with the stamp it was read at; the answer or the failure is `timesOutcome`'s. */
export function saveTimes(slug: string, list: Entry[], stamp: string): Promise<ReturnType<typeof timesOutcome>> {
  return outcomeOfSend(() => put<unknown>(`flows/${encodeURIComponent(slug)}/schedules`, scheduleBody(list, stamp)), timesOutcome)
}
