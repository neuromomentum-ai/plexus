import { count, size } from '../format'
import type { OptionLine } from '../skills/words'
import type { HeldBase, RegistryBase } from '../types'

/** What a node's form says of a knowledge base: after its name, and under its box. */

/** Stands after the name of a base that is the library's, held or not. */
export const FROM_LIBRARY = '(from the library)'

/** Stands after the name of a held copy the library no longer has. */
export const GONE_FROM_LIBRARY = '(no longer in the library)'

/** The string values of a list or of a plain object, as the server reads a `knowledge` value; none of anything else. */
export function stringValues(value: unknown): string[] {
  if (typeof value !== 'object' || value === null) {
    return []
  }

  return Object.values(value).filter((item): item is string => typeof item === 'string')
}

/** How many documents and how much of them: `3 documents, 12 KiB`. */
export function holdsWords(documents: number, bytes: number): string {
  return `${count(documents, 'document', 'documents')}, ${size(bytes)}`
}

const line = (text: string, warn = false, link = false): OptionLine => ({ parts: [{ text, code: false }], warn, link, clamp: false })

export const READ_THE_BASE = 'Read the base'

/** Said, in the muted ink, under a copy of the library's that a save would leave out of the version. */
export const LEFT_OUT = 'A save that leaves it unticked leaves it out of the version.'

/** The same, of a copy the library has no longer: it could not be taken again. */
export const LEFT_OUT_AND_GONE = 'A save that leaves it unticked leaves it out of the version, and the library has none to take again.'

/**
 * What the form says under a knowledge base it offers, ticked or not. A copy of the library's that the version holds:
 * what it holds, and when the library has moved on, that a draft with the current documents brings them, with the way to
 * the base's page. Such a copy unticked, and named by no other node of the graph as it is being edited
 * (`namedElsewhere`), is left out by a save: it says so, and when the library has none to take again, that too. A base
 * the version holds that is not the library's, or that the library no longer has, is said to be the version's, and one
 * that is not the library's is kept whatever is ticked. A base of the library not yet held says what a save takes of
 * it: a copy, whatever is ticked here when another node names it. A name neither holds gets nothing.
 */
export function knowledgeOptionLines(option: {
  held: HeldBase | null
  offered: RegistryBase | null
  number: number
  ticked: boolean
  namedElsewhere: boolean
}): OptionLine[] {
  const { held, offered, number, ticked } = option

  if (held !== null) {
    const holds = holdsWords(held.documents, held.bytes)
    const leftOut = held.library !== null && !ticked && !option.namedElsewhere

    if (held.library === 'same' || held.library === 'behind') {
      return [
        line(`${holds}.`),
        ...(held.library === 'behind'
          ? [line('Its documents have changed in the library since this copy was taken. "Draft with the current documents" makes a draft with them.', true, true)]
          : []),
        ...(leftOut ? [line(LEFT_OUT)] : []),
      ]
    }

    return [line(`Version ${number} holds it: ${holds}.`), ...(leftOut ? [line(LEFT_OUT_AND_GONE)] : [])]
  }

  if (offered === null) {
    return []
  }

  return [line(`${holdsWords(offered.documents, offered.bytes)}. ${ticked || option.namedElsewhere ? 'Saving takes a copy of it.' : 'Ticked, a save takes a copy of it.'}`)]
}

/** The read-only panel's sentence of a held copy that differs from the library's: nothing is drafted there. */
export const CHANGED_SINCE_TAKEN = 'Its documents have changed in the library since this copy was taken.'

/**
 * What the read-only panel says under a node's stored `knowledge`, for one who may not edit or a version this application
 * cannot run, from what the open version holds alone (the registry is not read there): for each name the node lists that
 * the version holds as a copy of the library's, in the order listed and once, what the copy holds, and when the library
 * has moved on, that it has (in the warning ink, with the way to the base's page, and not the press a reader cannot make);
 * a copy the library no longer has is named so and said to be held. Nothing of a name the version does not hold, of a base
 * that is not the library's, of an item that is no name, or of a value that is neither a list nor a map (a map's string values are its names, as the server counts them).
 */
export function storedKnowledgeLines(
  names: unknown,
  held: readonly HeldBase[] | null | undefined,
  number: number,
): { name: string; aside: string | null; lines: OptionLine[] }[] {
  if (held === null || held === undefined) {
    return []
  }

  const listed = [...new Set(stringValues(names))]

  return listed.flatMap((name): { name: string; aside: string | null; lines: OptionLine[] }[] => {
    const copy = held.find((base) => base.name === name)

    if (copy === undefined || copy.library === null) {
      return []
    }

    const holds = holdsWords(copy.documents, copy.bytes)

    if (copy.library === 'gone') {
      return [{ name, aside: GONE_FROM_LIBRARY, lines: [line(`Version ${number} holds it: ${holds}.`)] }]
    }

    return [{ name, aside: null, lines: [line(`${holds}.`), ...(copy.library === 'behind' ? [line(CHANGED_SINCE_TAKEN, true, true)] : [])] }]
  })
}
