import { overruledWords, standsWords } from '../evaluation'
import { day } from '../format'
import { pageWordsOf } from '../graph/words'
import type { DocumentsAgainst, PassedBy } from '../types'
import { behindLibraryWords, behindWords, wouldAnswerWords } from './documents'

const FAILED = 'The version could not be activated.'

/** What the Versions page's card and the canvas's bar say when the versions could not be read again before the dialog: nothing opens, and Activate stays. */
export const VERSIONS_UNREAD = 'The versions could not be read again: try once more, or reload the page.'

/**
 * Why Activate cannot act, in a sentence; null when it can. Edits that are not saved come first: what would be activated
 * is the stored version, not the edited copy. Otherwise it is the sentence the server gave for the version.
 */
export function activateReason(version: { why_not_activatable: string | null }, edited: boolean): string | null {
  return edited ? 'Save or discard your edits to activate.' : version.why_not_activatable
}

/** What the dialog asks: `flow` is the flow's name, `number` the version to activate, `active` the number of the one that answers now, or null. */
export function activateQuestion(flow: string, number: number, active: number | null): string {
  return active === null
    ? `No version of ${flow} answers yet: version ${number} will be the first.`
    : `Version ${active} answers now: version ${number} of ${flow} will answer in its place, and version ${active} is retired.`
}

/**
 * What the dialog says, under its question, of the pass the version's mark rests on when it stands on overrules: a
 * heading, then a play each, its line with who set the judge's flag aside and on which day (UTC), and apart from it why,
 * the note as written and never quoted (a note may begin with a quotation mark of its own), null when there is none. The
 * API gives the first 50; any more are counted apart, after the lines (`more`, else null); then whether the pass would
 * have held without them all (`stands`). Null when the version rests on no pass (the API names one only when it
 * passed), or on one with no overrule.
 */
export function overruleLines(
  evaluation: PassedBy | null,
): { heading: string; plays: { line: string; note: string | null }[]; more: string | null; stands: string } | null {
  if (evaluation === null || evaluation.overruled <= 0) {
    return null
  }

  const plays = evaluation.overrules.map((overrule) => {
    const who = overrule.by === null || overrule.by === '' ? 'someone not named' : overrule.by
    const when = day(overrule.at)
    const line = [`${overrule.case_id}, play ${overrule.run_index}: ${who}`, when, evaluation.imported ? 'made elsewhere' : '']
      .filter((part) => part !== '')
      .join(', ')

    return { line, note: overrule.note === null || overrule.note === '' ? null : overrule.note }
  })
  const more = evaluation.overruled - plays.length

  return {
    heading: `Its evaluation passed with ${overruledWords(evaluation.overruled)}:`,
    plays,
    more: more > 0 ? `and ${more.toLocaleString('en-US')} more.` : null,
    stands: standsWords(evaluation.overruled, evaluation.stands_without_overrules) ?? '',
  }
}

/**
 * What the dialog says of the version's documents, as one paragraph: that they are behind their source, that they are
 * behind the library, then once what the version would answer with. Null when nothing is behind: activating is refused
 * nothing either way.
 */
export function documentsParagraph(version: { number: number; documents?: DocumentsAgainst }): string | null {
  const sources = version.documents?.behind ?? []
  const library = version.documents?.library?.behind ?? []
  const sentences = [...(sources.length > 0 ? [behindWords(sources)] : []), ...(library.length > 0 ? [behindLibraryWords(library)] : [])]

  return sentences.length === 0 ? null : `${sentences.join(' ')} ${wouldAnswerWords(version.number)}`
}

/** What the page says once a version is active: the fact, then each note the server added. */
export function activatedWords(number: number, notes: string[]): string {
  return [`Version ${number} is active.`, ...notes].join(' ')
}

/**
 * What the page says when the read made before the question finds that it cannot be asked: `version` is the version as
 * read again (null when it could not be read: the page says that itself), `may` whether the reader may still activate,
 * `why` the reason Activate cannot act. Empty when the question can be asked.
 */
export function unopenedWords(version: { number: number; state: string } | null, may: boolean, why: string | null): string {
  if (version === null) {
    return ''
  }

  if (!may) {
    return 'You may no longer activate a version.'
  }

  return version.state === 'active' ? `Version ${version.number} is already active.` : (why ?? '')
}

/** Whether the read made before the question took the Activate button away, and a keyboard's focus with it. */
export function activateGone(version: { state: string } | null, may: boolean): boolean {
  return version === null || !may || version.state === 'active'
}

const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

/**
 * The lines a refusal is said in: the server's message, then each of its notes, then each of its problems (the graph's,
 * in the page's words). An ended session is said in the page's own words; a refusal with no message is never silent.
 */
export function refusalLines(status: number, body: unknown): string[] {
  if (status === 401 || status === 419) {
    return ['Your session has ended: reload the page to activate.']
  }

  const found = typeof body === 'object' && body !== null ? (body as { message?: unknown; notes?: unknown; problems?: unknown }) : {}
  const message = typeof found.message === 'string' && found.message !== '' ? found.message : FAILED

  return [message, ...sentences(found.notes), ...pageWordsOf(sentences(found.problems))]
}
