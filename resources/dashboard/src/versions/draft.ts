import { ref, type Ref } from 'vue'
import { failureOf, isSessionEnded, post } from '../api'
import { focusHeading } from '../navigation'
import { sentences } from '../plain'
import type { DocumentsAgainst, DraftedVersion, NodeCall } from '../types'
import { callsBehind, DRAFT_WITH_ACTIVE, draftedWithCallsWords } from './calls'
import { announceDrafted, DRAFT_BUTTON, draftedWords, draftRefusal, mayDraft, takeDrafted } from './documents'

/**
 * What a press that drafts a version again came to: a version made, or none, with why (and the version that is already
 * what the press would make, when another is). `failed` is a refusal; `stale` says the page should read the version again,
 * as it should after any answer but an ended session, whose page cannot read anything more.
 */
export type Drafted =
  | { made: true; number: number }
  | { made: false; sentence: string; number: number | null; failed: boolean; stale: boolean }

/** What a version is drafted anew with: the documents as they are now, or the versions active now in the flows it calls. */
export type DraftKind = 'documents' | 'calls'

/** The version a press drafts again, as the page shows it. */
interface DraftedFrom {
  id: number
  number: number
  documents: DocumentsAgainst
}

/**
 * Drafts version `id` again at the press's own `address`. The server's note says why nothing was made; a version other
 * than the one pressed that is already what the press would make is named, so the page can lead to it.
 */
async function sendDraft(id: number, address: string, button: string): Promise<Drafted> {
  try {
    const answer = await post<DraftedVersion>(`versions/${id}/${address}`, {})

    if (answer.created) {
      return { made: true, number: answer.version.number }
    }

    const sentence = sentences(answer.notes)[0] ?? 'No version was made.'

    return { made: false, sentence, number: answer.version.id === id ? null : answer.version.number, failed: false, stale: true }
  } catch (error) {
    const { status, body } = failureOf(error)

    return {
      made: false,
      sentence: draftRefusal(status, body, button),
      number: null,
      failed: true,
      stale: !isSessionEnded(status),
    }
  }
}

/** Drafts version `id` again with the documents its sources and the library give now. */
export const draftWithCurrentDocuments = (id: number): Promise<Drafted> => sendDraft(id, 'documents', DRAFT_BUTTON)

/** Drafts version `id` again, each flow it calls by the version that is active there now. */
export const draftWithActiveVersions = (id: number): Promise<Drafted> => sendDraft(id, 'calls', DRAFT_WITH_ACTIVE)

/** What differs between the presses: the button's words, what is sent, and what the new version's page says of itself. */
export const DRAFTS: Record<DraftKind, { button: string; send: (id: number) => Promise<Drafted>; words: (made: number, from: DraftedFrom) => string }> = {
  documents: {
    button: DRAFT_BUTTON,
    send: draftWithCurrentDocuments,
    words: (made, { number, documents }) => draftedWords(made, number, documents.behind.length, (documents.library?.behind.length ?? 0) > 0),
  },
  calls: { button: DRAFT_WITH_ACTIVE, send: draftWithActiveVersions, words: (made, { number }) => draftedWithCallsWords(made, number) },
}

/** The presses worth offering on a version this application can run, in the order their buttons stand. */
export function offeredDrafts(version: { readable: boolean; documents: DocumentsAgainst; calls?: NodeCall[] }): DraftKind[] {
  if (!version.readable) {
    return []
  }

  return [...(mayDraft(version.documents) ? (['documents'] as const) : []), ...(callsBehind(version.calls) ? (['calls'] as const) : [])]
}

/** The buttons that draft a version again, for the canvas and the list of versions. */
export function useDraft(given: {
  slug: () => string
  readAgain: () => Promise<boolean>
  /** Whether the version of this id still offers this press, as now read. */
  offered: (id: number, kind: DraftKind) => boolean
  /** Goes to the version made; a failure (the page stayed) or nothing. */
  go: (number: number) => Promise<unknown>
  /** Before going: the canvas reads its list, so its picker knows the version made. Awaited only when given. */
  beforeGo?: () => Promise<unknown>
}): {
  /** The press in flight: the version it drafts again and with what. */
  drafting: Ref<{ id: number; kind: DraftKind } | null>
  /** Whether that press is this one. */
  isDrafting(id: number, kind: DraftKind): boolean
  draftSaid: Ref<{ id: number; sentence: string; number: number | null; failed: boolean } | null>
  draft(version: DraftedFrom, kind: DraftKind): Promise<void>
  forget(): void
} {
  const drafting = ref<{ id: number; kind: DraftKind } | null>(null)
  /** What a press that made nothing said, where it was pressed: why, or the version that is already what it would make. */
  const draftSaid = ref<{ id: number; sentence: string; number: number | null; failed: boolean } | null>(null)

  async function draft(version: DraftedFrom, kind: DraftKind): Promise<void> {
    if (drafting.value !== null) {
      return
    }

    drafting.value = { id: version.id, kind }
    draftSaid.value = null

    try {
      const drafted = await DRAFTS[kind].send(version.id)

      if (drafted.made) {
        // The page of the new version says what it is, as a save from the canvas is said there.
        announceDrafted(given.slug(), drafted.number, DRAFTS[kind].words(drafted.number, version))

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
        if (!given.offered(version.id, kind)) {
          await focusHeading()
        }
      }
    } finally {
      drafting.value = null
    }
  }

  const isDrafting = (id: number, kind: DraftKind): boolean => drafting.value?.id === id && drafting.value.kind === kind

  function forget(): void {
    draftSaid.value = null
  }

  return { drafting, isDrafting, draftSaid, draft, forget }
}
