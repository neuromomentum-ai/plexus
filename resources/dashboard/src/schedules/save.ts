import { failureOf, put } from '../api'
import { writeOutcome } from '../triggerWrite'
import { type Entry, scheduleBody } from './write'

/** Saves a flow's whole list of times with the stamp it was read at; the answer or the failure is `writeOutcome`'s. */
export async function saveTimes(slug: string, list: Entry[], stamp: string): Promise<ReturnType<typeof writeOutcome>> {
  try {
    return writeOutcome(200, await put<unknown>(`flows/${encodeURIComponent(slug)}/schedules`, scheduleBody(list, stamp)))
  } catch (error) {
    const fault = failureOf(error)

    return writeOutcome(fault.status, fault.body)
  }
}
