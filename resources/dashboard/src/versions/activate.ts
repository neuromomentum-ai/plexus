import { ref, type Ref } from 'vue'
import { overruledWords, standsWords } from '../evaluation'
import { VERSION_STATE } from '../evaluations/names'
import { day } from '../format'
import { pageWordsOf } from '../graph/words'
import { focusHeading } from '../navigation'
import type { ActivatedVersion, DocumentsAgainst, PassedBy } from '../types'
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

  return version.state === VERSION_STATE.active ? `Version ${version.number} is already active.` : (why ?? '')
}

/** Whether the read made before the question took the Activate button away, and a keyboard's focus with it. */
export function activateGone(version: { state: string } | null, may: boolean): boolean {
  return version === null || !may || version.state === VERSION_STATE.active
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

/** What the page read again says of the version pressed; null when the page has nothing to show (its list is gone). */
export interface ActivateRead {
  version: { id: number; number: number; state: string; passed_by: PassedBy | null; documents?: DocumentsAgainst } | null
  may: boolean
  why: string | null
  flow: string
  active: number | null
}

/**
 * Activate, for the canvas and the list of versions: reads again before the dialog opens; a version by then active, or
 * no longer to be activated, opens nothing and is said; a read that failed is said; the heading takes the focus where
 * the pressed button went, and after an activation.
 */
export function useActivate(given: {
  readAgain: () => Promise<boolean>
  read: (pressed: { id: number; number: number }) => ActivateRead | null
  open: (version: NonNullable<ActivateRead['version']>, flow: string, active: number | null) => void
}): {
  /** What the page says of an activation; '' when nothing. */
  activated: Ref<string>
  /** The number of the version whose card shows those words, or null. */
  saidOn: Ref<number | null>
  reading: Ref<boolean>
  activate(pressed: { id: number; number: number }, why: string | null): Promise<void>
  wasActivated(answer: ActivatedVersion): Promise<void>
  /** Takes back what was said (another version, an edit, a file imported). */
  forget(): void
} {
  /**
   * What the page says of an activation: that a version was activated, or why the question was not asked. Another
   * activation starting takes it back, as does what the page takes it back for.
   */
  const activated = ref('')
  /**
   * The number of the version whose card shows those words to the eye, where its button was pressed; null when no card
   * does, as when the words are a reason that already stands beside the button.
   */
  const saidOn = ref<number | null>(null)
  /** Whether the page is being read for Activate: a second press meanwhile opens nothing more. */
  const reading = ref(false)

  /**
   * The page is read again first: it may be hours old, and the dialog names the version that answers now. When the
   * version is by then the active one, or may no longer be activated, nothing opens and the page says why; where that
   * took the button away, the version's card says it in the button's place and the focus it held goes to the page's
   * heading. When the page could not be read again, nothing opens and the card says so; the button stays, with its focus.
   */
  async function activate(pressed: { id: number; number: number }, why: string | null): Promise<void> {
    if (reading.value || why !== null) {
      return
    }

    // Taken back as another activation starts: a refusal must not stand under it, and the same words said again are heard again.
    activated.value = ''
    saidOn.value = null
    reading.value = true

    let came: boolean

    try {
      came = await given.readAgain()
    } finally {
      reading.value = false
    }

    // Not the page as it was left: what it shows may be hours old, so no question is asked of it.
    if (!came) {
      activated.value = VERSIONS_UNREAD
      saidOn.value = pressed.number

      return
    }

    const read = given.read(pressed)

    if (read === null) {
      return
    }

    const words = unopenedWords(read.version, read.may, read.why)

    if (read.version === null || words !== '') {
      const gone = activateGone(read.version, read.may)
      activated.value = words
      saidOn.value = gone ? pressed.number : null

      // The focus goes to the page's heading when the button that held it is gone.
      if (gone) {
        await focusHeading()
      }

      return
    }

    given.open(read.version, read.flow, read.active)
  }

  /** The page is read again, then the activation is said, and the focus goes to the page's heading. */
  async function wasActivated(answer: ActivatedVersion): Promise<void> {
    await given.readAgain()
    activated.value = activatedWords(answer.version.number, answer.notes)
    saidOn.value = answer.version.number
    await focusHeading()
  }

  function forget(): void {
    activated.value = ''
    saidOn.value = null
  }

  return { activated, saidOn, reading, activate, wasActivated, forget }
}
