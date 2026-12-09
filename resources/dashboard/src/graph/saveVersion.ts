import { onScopeDispose, ref, shallowRef, watch } from 'vue'
import { ApiError, post } from '../api'
import type { SavedVersion } from '../types'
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

/**
 * What the page says of each state. `answer` is the version the server answered, which for `same` may be another than
 * the one the page is on; `sentence` is the server's own, for the states that carry it. `problems` has no words of its
 * own: they are shown where the check's are.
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
      return 'Your session has ended: reload the page to save. Your edits are still here.'
    case 'again':
      return sentence ?? AGAIN
    case 'failed':
      return sentence ?? 'The version could not be saved.'
    default:
      return ''
  }
}

/** Whether a node of the graph calls a model: the version made of it then needs an evaluation before it is activated. */
export function callsModel(graph: Graph): boolean {
  return graph.nodes.some((node) => node.calls_model === true)
}

/** What the page of a version a save has just made says: what the version is, and what it needs before it answers anyone. */
export function savedWords(number: number, calls: boolean): string {
  return `Saved as version ${number}. It is a draft: it answers nobody until it is ${calls ? 'evaluated and activated' : 'activated'}.`
}

/**
 * The save of version N is said by the page the save leads to, which is the same component with other parameters. It is
 * carried in this one place, not in the history's state: that state comes back on a reload and on a return, and the
 * sentence must be heard once. The first page to ask takes it, or forgets it. Only the number is carried: whether the
 * version calls a model is read from the graph that page shows.
 */
let announced: { slug: string; number: number } | null = null

export function announce(slug: string, number: number): void {
  announced = { slug, number }
}

/** The number of the version this page was made by a save of, when one was announced for this flow and number; null otherwise. Asking ends the announcement. */
export function takeAnnouncement(slug: string, number: string): number | null {
  const found = announced
  announced = null

  return found !== null && found.slug === slug && String(found.number) === number ? found.number : null
}

const isList =(value: unknown): value is string[] => Array.isArray(value) && value.every((item) => typeof item === 'string')

/** The sentence of a refusal's body, when it has one. */
function messageOf(body: unknown): string | null {
  const message = (body as { message?: unknown } | null)?.message

  return typeof message === 'string' && message !== '' ? message : null
}

/** The problems a 422 named, in the page's words, or null when it named none (the body has no list of problems). */
function problemsOf(body: unknown): { problems: string[]; nodes: Map<string, string[]> } | null {
  const found = body as { problems?: unknown; nodes?: unknown } | null

  if (found === null || typeof found !== 'object' || !isList(found.problems)) {
    return null
  }

  const nodes = new Map<string, string[]>()

  if (typeof found.nodes === 'object' && found.nodes !== null) {
    for (const [id, list] of Object.entries(found.nodes)) {
      if (isList(list) && list.length > 0) {
        nodes.set(id, pageWordsOf(list))
      }
    }
  }

  // A refusal that lists nothing has nothing to show where the problems go: it is a failure with its own sentence.
  return found.problems.length === 0 && nodes.size === 0 ? null : { problems: pageWordsOf(found.problems), nodes }
}

function answered(reply: unknown): reply is SavedVersion {
  const found = reply as SavedVersion | null

  return typeof found?.created === 'boolean' && typeof found.version?.number === 'number'
}

/**
 * Saves the edited graph as a new version of the flow. One save is in flight at a time: a second `save()` does nothing.
 * `save()` resolves to the server's answer when one came, else to null. The answer of a save is dropped, and the state
 * goes back to idle, when the page moves to another version; and nothing changes once the scope is disposed.
 * The note is read once, at the `save()`: a note typed after the click is not in that version. A blank note (only
 * white space) is sent as `null`, any other as typed.
 */
export function useVersionSave(options: { slug: () => string; from: () => number | null; graph: () => Graph | null; positions: () => Positions; note: () => string }) {
  const state = ref<SaveState>('idle')
  /** The server's sentence of a refusal that gave one. */
  const sentence = ref<string | null>(null)
  const answer = shallowRef<SavedVersion | null>(null)
  const refusal = shallowRef<Refusal | null>(null)

  /** Counts the versions the page has shown; an answer counts only for the one it was asked on. */
  let epoch = 0
  let live = true

  function forget(): void {
    state.value = 'idle'
    sentence.value = null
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

  async function save(): Promise<SavedVersion | null> {
    const graph = options.graph()
    const from = options.from()

    if (!live || state.value === 'saving' || graph === null || from === null) {
      return null
    }

    const typed = options.note()
    const mine = epoch
    state.value = 'saving'
    sentence.value = null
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

    if (!live || mine !== epoch) {
      return null
    }

    if (failure === null && answered(reply)) {
      answer.value = reply
      state.value = reply.created ? 'created' : 'same'

      return reply
    }

    if (!(failure instanceof ApiError)) {
      state.value = 'failed'

      return null
    }

    const named = failure.status === 422 ? problemsOf(failure.body) : null

    if (named !== null) {
      refusal.value = { ...named, of: graph }
      state.value = 'problems'
    } else if (failure.status === 403) {
      state.value = 'refused'
    } else if (failure.status === 401 || failure.status === 419) {
      state.value = 'ended'
    } else if (failure.status === 409) {
      sentence.value = messageOf(failure.body)
      state.value = 'again'
    } else {
      sentence.value = failure.status === 422 ? failure.sentence : null
      state.value = 'failed'
    }

    return null
  }

  return { state, sentence, answer, refusal, save, clear }
}
