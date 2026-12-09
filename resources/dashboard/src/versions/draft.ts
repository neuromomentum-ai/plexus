import { ApiError, post } from '../api'
import type { DraftedVersion } from '../types'
import { draftRefusal } from './documents'

/**
 * What a press of "Draft with the current documents" came to: a version made, or none, with why (and the version that
 * holds the documents, when another does). `failed` is a refusal; `stale` says the page should read the version again,
 * as it should after any answer but an ended session, whose page cannot read anything more.
 */
export type Drafted =
  | { made: true; number: number }
  | { made: false; sentence: string; number: number | null; failed: boolean; stale: boolean }

/**
 * Drafts version `id` again with the documents its sources give now. The server's note says why nothing was made; a
 * version other than the one pressed that already holds those documents is named, so the page can lead to it.
 */
export async function draftWithCurrentDocuments(id: number): Promise<Drafted> {
  try {
    const answer = await post<DraftedVersion>(`versions/${id}/documents`, {})

    if (answer.created) {
      return { made: true, number: answer.version.number }
    }

    const sentence = answer.notes?.find((note) => typeof note === 'string' && note !== '') ?? 'No version was made.'

    return { made: false, sentence, number: answer.version.id === id ? null : answer.version.number, failed: false, stale: true }
  } catch (error) {
    const status = error instanceof ApiError ? error.status : 0

    return {
      made: false,
      sentence: draftRefusal(status, error instanceof ApiError ? error.body : null),
      number: null,
      failed: true,
      stale: status !== 401 && status !== 419,
    }
  }
}
