import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { ApiError, post } from '../api'
import type { GraphCheck } from '../types'
import { graphToSend, type Graph } from './edit'
import { pageWordsOf } from './words'

export type CheckState = 'idle' | 'checking' | 'checked' | 'ended' | 'refused' | 'failed'

/** How long after the last edit the graph is sent to be checked. */
export const CHECK_DELAY = 400

/**
 * The graph with what the check answered about each node: its problems, ports, what it reads, whether its type is known,
 * whether it is a trigger and whether it calls a model. A node's config is never taken from the answer, since the person may have
 * typed more since the graph was sent; a node the answer does not hold keeps what it had; the edges are as they were.
 */
export function withChecked(graph: Graph, answer: GraphCheck): Graph {
  const answered = new Map(answer.graph.nodes.map((node) => [node.id, node]))

  return {
    nodes: graph.nodes.map((node) => {
      const found = answered.get(node.id)

      return found === undefined
        ? node
        : { ...node, ports: found.ports, known: found.known, trigger: found.trigger, calls_model: found.calls_model, reads: found.reads, problems: found.problems }
    }),
    edges: graph.edges,
  }
}

/** The answer with every problem in the page's words: "connection" where the engine says "edge". */
function inPageWords(answer: GraphCheck): GraphCheck {
  return {
    ...answer,
    graph: { ...answer.graph, nodes: answer.graph.nodes.map((node) => ({ ...node, problems: pageWordsOf(node.problems) })) },
    problems: pageWordsOf(answer.problems),
  }
}

/** A host's own middleware may answer an ended session with 401 rather than Laravel's 419: both are an ended session. */
const stateOf = (error: unknown): CheckState =>
  error instanceof ApiError && error.status === 403
    ? 'refused'
    : error instanceof ApiError && (error.status === 401 || error.status === 419)
      ? 'ended'
      : 'failed'

/**
 * Asks the server to check the edited graph. Nothing is asked of a graph that is not edited. After each change of an
 * edited graph it waits 400 ms from the last change, then sends it; only the answer to the latest graph is kept, so an
 * answer that comes after a newer edit, after the graph went back to what is stored, or after another version was
 * opened is dropped.
 */
export function useGraphCheck(options: { graph: () => Graph | null; from: () => number | null; edited: () => boolean }) {
  const state = ref<CheckState>('idle')
  const answer = shallowRef<GraphCheck | null>(null)
  /** What the server said was wrong with a graph it refused to read (a 422), when it said. */
  const sentence = ref<string | null>(null)
  /** True from a check that settled without an answer until one answers or the graph is no longer edited, also while the next check is on its way. */
  const unanswered = ref(false)

  let timer: ReturnType<typeof setTimeout> | null = null
  /** Counts the graphs asked for; an answer is kept only while it is the latest's. */
  let latest = 0
  let live = true

  const nodes = computed(() => {
    const found = new Map<string, string[]>()

    for (const node of answer.value?.graph.nodes ?? []) {
      if (node.problems.length > 0) {
        found.set(node.id, node.problems)
      }
    }

    return found
  })
  const problems = computed(() => answer.value?.problems ?? [])
  const valid = computed(() => answer.value?.valid === true)

  function stop(): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }

    latest++
  }

  async function ask(graph: Graph, from: number, mine: number): Promise<void> {
    let reply: GraphCheck | null = null
    let failure: unknown = null

    try {
      reply = await post<GraphCheck>('graphs/check', { graph: graphToSend(graph, {}), from })
    } catch (error) {
      failure = error
    }

    if (!live || mine !== latest) {
      return
    }

    if (reply !== null) {
      answer.value = inPageWords(reply)
      state.value = 'checked'
      unanswered.value = false

      return
    }

    answer.value = null
    state.value = stateOf(failure)
    unanswered.value = true
    sentence.value = failure instanceof ApiError ? failure.sentence : null
  }

  // Sync, so that an edit and the state that says it is being checked are one step.
  watch(
    () => (options.edited() && options.from() !== null ? options.graph() : null),
    (graph) => {
      stop()
      sentence.value = null

      if (graph === null) {
        answer.value = null
        state.value = 'idle'
        unanswered.value = false

        return
      }

      state.value = 'checking'
      const mine = latest
      timer = setTimeout(() => {
        timer = null
        const from = options.from()

        if (from !== null) {
          void ask(graph, from, mine)
        }
      }, CHECK_DELAY)
    },
    { flush: 'sync' },
  )

  watch(
    options.from,
    () => {
      stop()
      answer.value = null
      sentence.value = null
      state.value = 'idle'
      unanswered.value = false
    },
    { flush: 'sync' },
  )

  onScopeDispose(() => {
    live = false
    stop()
  })

  return { state, answer, nodes, problems, valid, sentence, unanswered }
}
