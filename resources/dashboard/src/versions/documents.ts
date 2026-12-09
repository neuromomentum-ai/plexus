import type { DocumentsAgainst } from '../types'

/**
 * What the dashboard says of a version's documents against what their source gives now, and of the press that drafts
 * the version again with them. A base is named in double quotes; "source" and "its" follow the number of bases.
 */

/** Base names as a sentence names them: `"a"`, `"a" and "b"`, `"a", "b" and "c"`. */
export function named(bases: readonly string[]): string {
  const quoted = bases.map((base) => `"${base}"`)
  const last = quoted.pop() ?? ''

  return quoted.length === 0 ? last : `${quoted.join(', ')} and ${last}`
}

const several = (bases: readonly string[]): boolean => bases.length > 1

/** The bases whose documents differ from what their source gives now. */
export function behindWords(bases: readonly string[]): string {
  return `The documents of ${named(bases)} have changed at ${several(bases) ? 'their sources' : 'their source'} since this version was made.`
}

/** The bases whose source cannot be read here: whether they have changed cannot be told. */
export function unreadableWords(bases: readonly string[]): string {
  return several(bases)
    ? `The sources of ${named(bases)} cannot be read here, so it cannot be told whether their documents have changed.`
    : `The source of ${named(bases)} cannot be read here, so it cannot be told whether its documents have changed.`
}

/** The bases of the library whose documents have changed there since the version took its copy. */
export function behindLibraryWords(bases: readonly string[]): string {
  return `The documents of ${named(bases)} have changed in the library since this version was made.`
}

/** The bases the library no longer holds: the version keeps the documents it was made with. */
export function goneWords(bases: readonly string[]): string {
  return `${named(bases)} ${several(bases) ? 'are' : 'is'} no longer in the library: this version keeps the documents it was made with.`
}

/**
 * What a version's card and canvas say of its documents: what is behind its source, what is behind the library, what
 * cannot be read, what the library no longer holds; nothing when none. An answer without the library says what it did.
 */
export function documentsLines(documents: DocumentsAgainst | null | undefined): string[] {
  if (documents === null || documents === undefined) {
    return []
  }

  const library = documents.library

  return [
    ...(documents.behind.length > 0 ? [behindWords(documents.behind)] : []),
    ...(library !== undefined && library.behind.length > 0 ? [behindLibraryWords(library.behind)] : []),
    ...(documents.unreadable.length > 0 ? [unreadableWords(documents.unreadable)] : []),
    ...(library !== undefined && library.gone.length > 0 ? [goneWords(library.gone)] : []),
  ]
}

/**
 * Whether "Draft with the current documents" is worth offering: some base is behind, in its source or in the library,
 * and every source can be read (else the press would only be refused). A base the library no longer holds is left as it is.
 */
export function mayDraft(documents: DocumentsAgainst | null | undefined): boolean {
  return documents !== null && documents !== undefined && (documents.behind.length > 0 || (documents.library?.behind.length ?? 0) > 0) && documents.unreadable.length === 0
}

/** What the flows page says under "Active version" when the version that answers now is behind its source. */
export function activeBehindWords(number: number, bases: readonly string[]): string {
  return `Version ${number} answers with the documents it was made with; those of ${named(bases)} have changed at ${several(bases) ? 'their sources' : 'their source'} since.`
}

/** What the flows page says when the version that answers now is behind the library. */
export function activeBehindLibraryWords(number: number, bases: readonly string[]): string {
  return `Version ${number} answers with the documents it was made with; those of ${named(bases)} have changed in the library since.`
}

/** The same when it is behind a source and the library at once: one sentence, not two. */
export function activeBehindBothWords(number: number, sources: readonly string[], library: readonly string[]): string {
  return `Version ${number} answers with the documents it was made with; those of ${named(sources)} have changed at ${several(sources) ? 'their sources' : 'their source'} and those of ${named(library)} in the library since.`
}

/**
 * The flows page's sentence of the active version's documents, with the number of the version to open; null when nothing
 * is behind. A base the library no longer holds is not said, as a source that cannot be read is not.
 */
export function activeBehind(flow: {
  active_version: { id: number; number: number; documents?: DocumentsAgainst } | null
}): { sentence: string; number: number } | null {
  const active = flow.active_version
  const sources = active?.documents?.behind ?? []
  const library = active?.documents?.library?.behind ?? []

  if (active === null || (sources.length === 0 && library.length === 0)) {
    return null
  }

  const sentence =
    library.length === 0
      ? activeBehindWords(active.number, sources)
      : sources.length === 0
        ? activeBehindLibraryWords(active.number, library)
        : activeBehindBothWords(active.number, sources, library)

  return { sentence, number: active.number }
}

/** What the dialog before activating says after the documents' sentence: what the version would answer with. */
export function wouldAnswerWords(number: number): string {
  return `Version ${number} would answer with the documents it was made with.`
}

export const DRAFT_BUTTON = 'Draft with the current documents'

/** Why the press is inert on a canvas whose edits are not saved: what would be drafted is the stored version. */
export const draftEditsReason = 'Save or discard your edits to draft with the current documents.'

/** Who gives the documents a press puts in, as the server's note says it: how many sources, and whether the library. */
export function asNowWords(sources: number, library: boolean): string {
  const source = sources > 1 ? 'as their sources give' : 'as their source gives'

  if (!library) {
    return `${source} them now`
  }

  return sources === 0 ? 'as the library holds them now' : `${source} and the library holds them now`
}

/** What the page of the version the press made says of it: `sources` is how many bases of a source were behind, `library` whether one of the library was. */
export function draftedWords(number: number, from: number, sources: number, library = false): string {
  return `Version ${number} is version ${from} with the documents ${asNowWords(sources, library)}.`
}

/** What a refused press says where it was pressed: an ended session in the page's own words, else the server's sentence. */
export function draftRefusal(status: number, body: unknown): string {
  if (status === 401 || status === 419) {
    return 'Your session has ended: reload the page to draft with the current documents.'
  }

  if (status === 403) {
    return 'You may not draft a version.'
  }

  const message = (body as { message?: unknown } | null)?.message

  return typeof message === 'string' && message !== '' && status !== 0 && status < 500 ? message : 'No draft could be made.'
}

/**
 * The press of the version a page shows or lists is said by the page it leads to, which may be the same component with
 * other parameters: carried here once, as a save's announcement is, and taken by the first page to ask.
 */
let drafted: { slug: string; number: number; from: number; sources: number; library: boolean } | null = null

export function announceDrafted(slug: string, number: number, from: number, sources: number, library = false): void {
  drafted = { slug, number, from, sources, library }
}

/** The words of the press that made this page's version, when one was announced for this flow and number; null otherwise. Asking ends the announcement. */
export function takeDrafted(slug: string, number: string): string | null {
  const found = drafted
  drafted = null

  return found !== null && found.slug === slug && String(found.number) === number ? draftedWords(found.number, found.from, found.sources, found.library) : null
}
