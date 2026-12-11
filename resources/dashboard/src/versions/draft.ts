import { ref, type Ref } from 'vue'
import { failureOf, post } from '../api'
import { focusHeading } from '../navigation'
import type { DocumentsAgainst, DraftedVersion } from '../types'
import { announceDrafted, draftRefusal, takeDrafted } from './documents'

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
    const { status, body } = failureOf(error)

    return {
      made: false,
      sentence: draftRefusal(status, body),
      number: null,
      failed: true,
      stale: status !== 401 && status !== 419,
    }
  }
}

/** "Draft with the current documents", for the canvas and the list of versions. */
export function useDraft(given: {
  slug: () => string
  readAgain: () => Promise<boolean>
  /** Whether the version of this id still offers the press, as now read. */
  offered: (id: number) => boolean
  /** Goes to the version made; a failure (the page stayed) or nothing. */
  go: (number: number) => Promise<unknown>
  /** Before going: the canvas reads its list, so its picker knows the version made. Awaited only when given. */
  beforeGo?: () => Promise<unknown>
}): {
  /** The id of the version whose press is in flight, or null. */
  drafting: Ref<number | null>
  draftSaid: Ref<{ id: number; sentence: string; number: number | null; failed: boolean } | null>
  draft(version: { id: number; number: number; documents: DocumentsAgainst }): Promise<void>
  forget(): void
} {
  /** The version whose press is in flight; a second press meanwhile does nothing. */
  const drafting = ref<number | null>(null)
  /** What a press that made nothing said, where it was pressed: why, or the version that already holds the documents. */
  const draftSaid = ref<{ id: number; sentence: string; number: number | null; failed: boolean } | null>(null)

  async function draft(version: { id: number; number: number; documents: DocumentsAgainst }): Promise<void> {
    if (drafting.value !== null) {
      return
    }

    drafting.value = version.id
    draftSaid.value = null

    try {
      const drafted = await draftWithCurrentDocuments(version.id)

      if (drafted.made) {
        // The page of the new version says what it is, as a save from the canvas is said there.
        announceDrafted(given.slug(), drafted.number, version.number, version.documents.behind.length, (version.documents.library?.behind.length ?? 0) > 0)

        if (given.beforeGo !== undefined) {
          await given.beforeGo()
        }

        const failure = await given.go(drafted.number)

        // The page stayed: the words kept for the new version's page are not said on another.
        if (failure) {
          takeDrafted('', '')
        }

        return
      }

      // Said first, in the status region that is there while the press is offered; then the version is read again, as
      // after a refused activation, so the page never says "behind" and offers the press beside what the press answered.
      // The press stays in flight until the version has been read again: a second press meanwhile does nothing.
      draftSaid.value = { id: version.id, sentence: drafted.sentence, number: drafted.number, failed: drafted.failed }

      if (drafted.stale) {
        await given.readAgain()

        // The button that was pressed is gone: the focus it held goes to the page's heading, as after an activation.
        if (!given.offered(version.id)) {
          await focusHeading()
        }
      }
    } finally {
      drafting.value = null
    }
  }

  function forget(): void {
    draftSaid.value = null
  }

  return { drafting, draftSaid, draft, forget }
}
