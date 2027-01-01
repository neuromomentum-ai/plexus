import { VERSION_STATE } from '../evaluations/names'
import { count, figure } from '../format'
import { keepsNameRule } from '../skills/write'
import type { BaseHeld } from '../types'
import { holdsWords } from './words'

/** What the dashboard says of the library of knowledge and of one base: the section's two pages. The form's words stay in `words.ts`. */

export const LIBRARY_LEAD =
  'Documents an agent is given whole, with its instructions, on every call. A version keeps its own copy of each base it uses, so nothing here goes live until a new version is drafted and evaluated.'

export const EMPTY_LIBRARY = 'There are no knowledge bases yet.'

export const NO_DESCRIPTION = 'No description.'

/** Said of a base that holds no document, on its card and on its page. */
export const NO_DOCUMENT = 'This base has no document yet. No node is offered it until it has one.'

/** Under the list: the documents that are not the library's. */
export const SOURCES_NOTE =
  "Documents can also come from the application's own code, as a source it registers. Those are listed on Components and are not edited here."

export const UNKNOWN_BASE = 'There is no knowledge base of that name in the library.'

/** The headings and leads of one base's page, and what it says when it is held by none. */
export const BASE_PAGE = {
  documents: 'Documents',
  text: 'Its text',
} as const

/** What HoldersPanel says of a base, on its page and beside its form. */
export const BASE_HOLDERS = {
  lead:
    'Each keeps the documents it was made with. Changing them here changes none of them: "Draft with the current documents", on a version, makes a draft with these.',
  words: holderWords,
}

/** What a card says of a base's documents: `None`, else their number and size. */
export function documentsWords(documents: number, bytes: number): string {
  return documents === 0 ? 'None' : holdsWords(documents, bytes)
}

/** Which versions hold a copy of the base, of which flows, and how many of them are behind the library. */
export function heldByWords(held: BaseHeld): string {
  if (held.versions === 0) {
    return 'No version yet'
  }

  const of = held.flows === 1 && held.flow !== null ? held.flow : count(held.flows, 'flow')
  const behind = held.behind === 0 ? '' : held.behind === 1 ? ', one behind the library' : `, ${figure(held.behind)} behind the library`

  return `${count(held.versions, 'version')} of ${of}${behind}`
}

/** What a node given the base is sent, as the page of the base says it of its documents. */
export function sentWords(documents: number, bytes: number): string {
  return `A node given this base is sent all of it, in this order, with every call: ${holdsWords(documents, bytes)}.`
}

/**
 * What a holder's copy comes to beside the library's. Only the active version answers with documents that are not the
 * library's, so only its sentence is in the warning ink; a word this does not know is read as behind.
 */
export function holderWords(holder: { state: string; library: string }): { text: string; warn: boolean } {
  const active = holder.state === VERSION_STATE.active

  if (holder.library === 'same') {
    return { text: 'Holds the documents as the library has them.', warn: false }
  }

  if (holder.library === 'gone') {
    return active
      ? { text: 'Keeps the documents it was made with, and answers with them; the library has none now.', warn: true }
      : { text: 'Keeps the documents it was made with; the library has none now.', warn: false }
  }

  return active
    ? { text: "Its documents are not the library's any more, and it answers with them.", warn: true }
    : { text: "Its documents are not the library's any more.", warn: false }
}

/** The route of a base's page; the router writes the name into the address, encoded. */
export function basePageRoute(name: string): { name: 'knowledge-base'; params: { name: string } } {
  return { name: 'knowledge-base', params: { name } }
}

/**
 * The way to a held copy's base, for the form and the read-only panel: none for a name that breaks the library's rule, whose
 * page would only say there is no such base, and none for `new`, the new base form's address.
 */
export function basePageOf(name: string): { name: 'knowledge-base'; params: { name: string } } | null {
  return keepsNameRule(name) && name !== 'new' ? basePageRoute(name) : null
}
