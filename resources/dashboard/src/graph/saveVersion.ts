import { onScopeDispose, ref, shallowRef, watch } from 'vue'
import { ApiError, endedWords, gotNoAnswer, messageOf, namesVersion, post, stateOf } from '../api'
import type { SavedVersion } from '../types'
import { isStrings, oneShot } from '../plain'
import { graphToSend, type Graph } from './edit'
import type { Positions } from './shape'
import { pageWordsOf } from './words'

export type SaveState = 'idle' | 'saving' | 'created' | 'same' | 'problems' | 'refused' | 'ended' | 'again' | 'failed'

/** What a 422 with problems said: the graph's own problems and each node's (a Map, since an id may be `__proto__`), and the graph it was about. */
export interface Refusal {
  problems: string[]
  nodes: Map<string, string[]>
  /** The edited graph that was sent: the refusal speaks of that one, and of no later one. */
  of: Graph
}

const AGAIN = 'Another version was saved at the same moment: save again.'
const UNANSWERED = "No answer came: the version may have been saved. Look at the flow's versions before saving it again."

/**
 * What the page says of each state. `answer` is the version the server answered, which for `same` may be another than
 * the one the page is on; `sentence` is the server's own under `again`, and under `failed` the server's or the page's of no
 * answer; null where there is none. `problems` has no words of its own: they are shown where the check's are.
 */
export function saveWords(state: SaveState, answer: SavedVersion | null, sentence: string | null): string {
  switch (state) {
    case 'created':
      return answer === null ? '' : `Saved as version ${answer.version.number}.`
    case 'same':
      return answer === null ? '' : `Nothing differs from version ${answer.version.number}: no version was made.`
    case 'problems':
      return 'The graph has problems: they are listed under the graph.'
    case 'refused':
      return 'You may not save a version.'
    case 'ended':
      return `${endedWords('save')} Your edits are still here.`
    case 'again':
      return sentence ?? AGAIN
    case 'failed':
      return sentence ?? 'The version could not be saved.'
    default:
      return ''
  }
}

/** What the page of a version a save has just made says: what the version is, and what it needs before it answers anyone. */
export function savedWords(number: number, calls: boolean): string {
  return `Saved as version ${number}. It is a draft: it answers nobody until it is ${calls ? 'evaluated and activated' : 'activated'}.`
}

/**
 * The save of version N is said by the page the save leads to, the same component with other parameters. It is carried here,
 * not in the history's state, which comes back on a reload: the sentence must be heard once. Only the number is carried.
 */
const announcement = oneShot<{ slug: string; number: number }>()

export function announce(slug: string, number: number): void {
  announcement.announce({ slug, number })
}

/** The number of the version this page was made by a save of, when one was announced for this flow and number; null otherwise. Asking ends the announcement. */
export function takeAnnouncement(slug: string, number: string): number | null {
  return announcement.take((found) => found.slug === slug && String(found.number) === number)?.number ?? null
}

/** The problems a 422 named, in the page's words, or null when it named none (the body has no list of problems). */
function problemsOf(body: unknown): { problems: string[]; nodes: Map<string, string[]> } | null {
  const found = body as { problems?: unknown; nodes?: unknown } | null

  if (found === null || typeof found !== 'object' || !isStrings(found.problems)) {
    return null
  }

  const nodes = new Map<string, string[]>()

  if (typeof found.nodes === 'object' && found.nodes !== null) {
    for (const [id, list] of Object.entries(found.nodes)) {
      if (isStrings(list) && list.length > 0) {
        nodes.set(id, pageWordsOf(list))
      }
    }
  }

  // A refusal that lists nothing has nothing to show where the problems go: it is a failure with its own sentence.
  return found.problems.length === 0 && nodes.size === 0 ? null : { problems: pageWordsOf(found.problems), nodes }
}

function answered(reply: unknown): reply is SavedVersion {
  return namesVersion(reply) && typeof (reply as Partial<SavedVersion>).created === 'boolean'
}

/**
 * Saves the edited graph as a new version. One save is in flight at a time; `save()` resolves to the server's answer or null.
 * The answer is dropped when the page moves to another version. The note is read once, at `save()`; a blank one is sent as `null`.
 */
export function useVersionSave(options: { slug: () => string; from: () => number | null; graph: () => Graph | null; positions: () => Positions; note: () => string }) {
  const state = ref<SaveState>('idle')
  const sentence = ref<string | null>(null)
  /** Whether the save that failed got no answer: its version may have been saved all the same. */
  const lost = ref(false)
  const answer = shallowRef<SavedVersion | null>(null)
  const refusal = shallowRef<Refusal | null>(null)

  /** Counts the versions the page has shown; an answer counts only for the one it was asked on. */
  let epoch = 0
  let live = true

  function forget(): void {
    state.value = 'idle'
    sentence.value = null
    lost.value = false
    answer.value = null
    refusal.value = null
  }

  watch(
    options.from,
    () => {
      epoch++
      forget()
    },
    { flush: 'sync' },
  )

  onScopeDispose(() => {
    live = false
  })

  /** Takes back what the page said of an earlier save; a save in flight is left to say its own. */
  function clear(): void {
    if (state.value !== 'saving') {
      forget()
    }
  }

  /** `accepted` is given the server's answer at once, also where the page has gone elsewhere since. */
  async function save(accepted: (answer: SavedVersion) => void = () => {}): Promise<SavedVersion | null> {
    const graph = options.graph()
    const from = options.from()

    if (!live || state.value === 'saving' || graph === null || from === null) {
      return null
    }

    const typed = options.note()
    const mine = epoch
    state.value = 'saving'
    sentence.value = null
    lost.value = false
    answer.value = null
    refusal.value = null

    let reply: unknown = null
    let failure: unknown = null

    try {
      reply = await post<SavedVersion>(`flows/${encodeURIComponent(options.slug())}/versions`, {
        graph: graphToSend(graph, options.positions()),
        from,
        note: typed.trim() === '' ? null : typed,
      })
    } catch (error) {
      failure = error
    }

    const stored = failure === null && answered(reply) ? reply : null

    if (stored !== null) {
      accepted(stored)
    }

    if (!live || mine !== epoch) {
      return null
    }

    if (stored !== null) {
      answer.value = stored
      state.value = stored.created ? 'created' : 'same'

      return stored
    }

    // A success that names no version leaves as much open as no answer.
    if (!(failure instanceof ApiError) || gotNoAnswer(failure.status)) {
      sentence.value = UNANSWERED
      lost.value = true
      state.value = 'failed'

      return null
    }

    const named = failure.status === 422 ? problemsOf(failure.body) : null

    if (named !== null) {
      refusal.value = { ...named, of: graph }
      state.value = 'problems'
    } else if (failure.status === 409) {
      sentence.value = messageOf(failure.body)
      state.value = 'again'
    } else {
      sentence.value = failure.status === 422 ? failure.sentence : null
      state.value = stateOf(failure)
    }

    return null
  }

  return { state, sentence, lost, answer, refusal, save, clear }
}
