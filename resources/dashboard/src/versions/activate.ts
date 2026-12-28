import { ref, type Ref } from 'vue'
import { overruledWords, standsWords } from '../evaluation'
import { VERSION_STATE } from '../evaluations/names'
import { day, figure } from '../format'
import { sameConfig } from '../graph/edit'
import { pageWordsOf } from '../graph/words'
import { joinedParts, type LinePart } from '../lineParts'
import { focusHeading } from '../navigation'
import type { ActivatedVersion, Callers, DocumentsAgainst, GraphNode, PassedBy, VersionDetail } from '../types'
import { afterActivation } from './calls'
import { behindLibraryWords, behindWords, wouldAnswerWords } from './documents'
import { endedWords, gotNoAnswer, isSessionEnded, messageOf, namesVersion } from '../api'
import { isObject, sentences } from '../plain'

const FAILED = 'The version could not be activated.'
const UNANSWERED = "No answer came: the version may have been activated. Look at the flow's versions before activating it again."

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
 * What the dialog says of the pass the version's mark rests on when it stands on overrules: a play each, with who set the
 * judge's flag aside and when (UTC), and the note unquoted. The API gives the first 50; `more` counts the rest; `stands` says
 * whether the pass would hold without them. Null when no pass or no overrule.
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
    more: more > 0 ? `and ${figure(more)} more.` : null,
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

/** What the dialog says where activating the version turns its trigger on; the queue's reason where it starts none. */
export function triggerOnParagraph(version: { trigger_on?: boolean; trigger_queue?: string | null }): string | null {
  if (version.trigger_on !== true) {
    return null
  }

  const queue = version.trigger_queue ?? null

  return queue === null ? "This version's trigger was turned on before: it starts runs as soon as the version is active." : `This version's trigger was turned on before. ${queue}`
}

/** What the dialog says of each of the flow's times whose input the version does not take, as the server words it. */
export function timesMisfitLines(version: { times_misfit?: string[] }): string[] {
  return version.times_misfit ?? []
}

/** A field's dot path as the server begins a problem with it: names of letters, digits and _, and places in a list. */
const PATH = /^[A-Za-z_]\w*(?:\.\w+)*$/

/**
 * A sentence of times_misfit in pieces, the time's name and the field each of its problems begins with in code type,
 * read by the server's fixed frame for version `number`; a sentence of another frame stays one piece of words.
 */
export function misfitParts(line: string, number: number): LinePart[] {
  const frame = new RegExp(`^The time (.+?) gives an input that version ${number} does not take: (.+)(\\. Its runs are refused until the time is changed\\.)$`, 's')
  const found = frame.exec(line)

  if (found === null) {
    return [line]
  }

  const [name, problems, end] = [found[1]!, found[2]!.split('; '), found[3]!]

  const said = problems.flatMap((problem, at): LinePart[] => {
    const space = problem.indexOf(' ')
    const first = space === -1 ? problem : problem.slice(0, space)
    const path = PATH.test(first) ? first : ''

    return [...(path === '' ? [] : [{ code: path }]), `${problem.slice(path.length)}${at < problems.length - 1 ? '; ' : ''}`]
  })

  return joinedParts(['The time ', { code: name }, ` gives an input that version ${number} does not take: `, ...said, end])
}

/** Whether the node is the version's trigger as it stores it, by whatever id: its type and its settings. */
const storedAs = (version: Pick<VersionDetail, 'graph'>, node: Pick<GraphNode, 'type' | 'config'>): boolean =>
  version.graph.nodes.some((one) => one.type === node.type && sameConfig(one.config, node.config))

/**
 * The same sentence for the line beside a node of the canvas: for the trigger as the version stores it, by whatever id.
 * Null once its type or its settings are edited, since `trigger_on` says nothing of the trigger they make.
 */
export function triggerOnLine(version: Pick<VersionDetail, 'trigger_on' | 'trigger_queue' | 'graph'> | null, node: Pick<GraphNode, 'type' | 'config'>): string | null {
  return version !== null && storedAs(version, node) ? triggerOnParagraph(version) : null
}

/** What the line beside a node says where the version's trigger was turned off before; null as triggerOnLine() is. */
export function triggerOffLine(version: Pick<VersionDetail, 'trigger_off' | 'graph'> | null, node: Pick<GraphNode, 'type' | 'config'>): string | null {
  return version !== null && version.trigger_off === true && storedAs(version, node)
    ? "This version's trigger was turned off before: it is off as soon as the version is active, and records nothing until it is turned on."
    : null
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

/**
 * The lines a refusal is said in: the server's message, then each of its notes, then each of its problems (the graph's,
 * in the page's words). An ended session and a lost answer are said in the page's own; a refusal is never silent.
 */
export function refusalLines(status: number, body: unknown): string[] {
  if (isSessionEnded(status)) {
    return [endedWords('activate')]
  }

  if (gotNoAnswer(status)) {
    return [UNANSWERED]
  }

  const found = isObject(body) ? body : {}

  return [messageOf(body) ?? FAILED, ...sentences(found.notes), ...pageWordsOf(sentences(found.problems))]
}

/** Whether a success holds what the page says of an activation. Any other answer leaves open whether the version is active. */
export const isActivation = (value: unknown): value is ActivatedVersion => namesVersion(value) && Array.isArray((value as Partial<ActivatedVersion>).notes)

/** What the page read again says of the version pressed; null when the page has nothing to show (its list is gone). */
export interface ActivateRead {
  version: { id: number; number: number; state: string; passed_by: PassedBy | null; documents?: DocumentsAgainst; trigger_on?: boolean; trigger_queue?: string | null; times_misfit?: string[] } | null
  may: boolean
  why: string | null
  flow: string
  active: number | null
  callers: Callers | null
}

/**
 * Activate, for the canvas and the list of versions: reads again before the dialog opens; a version by then active, or
 * no longer to be activated, opens nothing and is said; a read that failed is said; the heading takes the focus where
 * the pressed button went, and after an activation.
 */
export function useActivate(given: {
  readAgain: () => Promise<boolean>
  read: (pressed: { id: number; number: number }) => ActivateRead | null
  open: (version: NonNullable<ActivateRead['version']>, flow: string, active: number | null, callers: Callers | null) => void
}): {
  activated: Ref<string>
  /** What is said under those words of the versions that call this flow, or null. */
  activatedAfter: Ref<string | null>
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
  const activatedAfter = ref<string | null>(null)
  /**
   * The number of the version whose card shows those words to the eye, where its button was pressed; null when no card
   * does, as when the words are a reason that already stands beside the button.
   */
  const saidOn = ref<number | null>(null)
  /** Whether the page is being read for Activate: a second press meanwhile opens nothing more. */
  const reading = ref(false)

  /**
   * The page is read again first, since it may be hours old: if the version is by then active or not activatable, nothing opens
   * and the page says why; if the read failed, nothing opens and the card says so. The button keeps its focus where it stays.
   */
  async function activate(pressed: { id: number; number: number }, why: string | null): Promise<void> {
    if (reading.value || why !== null) {
      return
    }

    // Taken back as another activation starts: a refusal must not stand under it, and the same words said again are heard again.
    forget()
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

    given.open(read.version, read.flow, read.active, read.callers)
  }

  /** The page is read again, then the activation is said, and the focus goes to the page's heading. */
  async function wasActivated(answer: ActivatedVersion): Promise<void> {
    await given.readAgain()
    activated.value = activatedWords(answer.version.number, answer.notes)
    activatedAfter.value = afterActivation(answer.callers)
    saidOn.value = answer.version.number
    await focusHeading()
  }

  function forget(): void {
    activated.value = ''
    activatedAfter.value = null
    saidOn.value = null
  }

  return { activated, activatedAfter, saidOn, reading, activate, wasActivated, forget }
}
