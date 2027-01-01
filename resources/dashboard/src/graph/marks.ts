import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { elapsed } from '../format'
import { useTicker } from '../poll'
import { failedNodes } from '../runs/failures'
import { mapCounts } from '../runs/items'
import { RUN_STATUS } from '../runs/names'
import { chipWords, openWaitOf, WAIT, waitOfStep } from '../runs/waits'
import type { RunDetail, RunStep } from '../types'
import { atWork, into, visits } from './live'
import { earlier, route } from './route'
import type { GraphEdge, GraphNode } from './shape'

type Graph = { nodes: GraphNode[]; edges: GraphEdge[] }

/** What a run says on a drawing of its version, as `GraphCanvas.vue` and `GraphMap.vue` take it. */
export interface RunMarks {
  lit: { nodes: Set<string>; edges: Set<string> } | null
  /** The node at work in a run being played, or the one a run waits at (`waiting`), and the words of its chip ("running 12 s"). */
  running?: { node: string; words: string; waiting?: true } | null
  /** The connection the run took into the node at work: it flows. */
  flowing?: string | null
  /** What a run says of a node: how many times it visited it when more than once, or how far a loop came. */
  visits?: Map<string, number | string>
  /** The nodes that failed, each with its triangle. */
  failed?: Set<string>
  /** The nodes of the route that only steps before the run's last going on played, drawn paler. */
  earlier?: Set<string>
}

/** No run is shown. */
export const NO_MARKS: RunMarks = { lit: null, running: null, flowing: null }

/** What a run says of one step: for its dot, its card and its row. */
export interface StepMark {
  played: boolean
  earlier: boolean
  atWork: boolean
  waits: boolean
  failed: boolean
  chip: string | null
  visits: number | string | null
}

export function markOf(id: string, marks: RunMarks): StepMark {
  const at = marks.running?.node === id ? marks.running : null

  return {
    played: marks.lit?.nodes.has(id) === true,
    earlier: marks.earlier?.has(id) === true,
    atWork: at !== null && at.waiting !== true,
    waits: at?.waiting === true,
    failed: marks.failed?.has(id) === true,
    chip: at?.words ?? null,
    visits: marks.visits?.get(id) ?? null,
  }
}

export const FAILED_WORD = 'failed'

/** A row's word for a step: its chip's words, else "failed", else "played", else null. */
export function rowWords(mark: StepMark): string | null {
  return mark.chip ?? (mark.failed ? FAILED_WORD : mark.played ? 'played' : null)
}

/** The colours and the motion of the marks, by name, for the dot and the card. */
export const MARK_CLASS: Record<'played' | 'earlier' | 'atWork' | 'halo' | 'waitHalo' | 'chip' | 'waitChip', string> = {
  played: 'border-accent',
  earlier: 'border-accent-pale',
  atWork: 'bg-fail-tint',
  halo: 'plexus-at-work bg-ring-tint',
  waitHalo: 'bg-wait-tint',
  chip: 'bg-accent text-surface',
  waitChip: 'bg-warn-ink text-surface',
}

/** The times of a reading counted on by this page's clock since it `came`, once a second while `counting`. */
function useClock(
  read: () => unknown,
  counting: () => boolean,
  came: () => number,
): { now: Ref<number>; counted: (ms: number | null | undefined, since?: number) => number | null } {
  const readAt = ref(came())
  const now = ref(Date.now())
  watch(read, () => {
    readAt.value = came()
    now.value = Date.now()
  })
  useTicker(counting, () => {
    now.value = Date.now()
  }, 1000)

  return { now, counted: (ms, since) => (ms === null || ms === undefined ? null : ms + Math.max(0, now.value - (since ?? readAt.value))) }
}

/** The marks that a passing second leaves as they are, so that a drawing of them is not made anew. */
function useRoute(run: () => RunDetail | null, graph: () => Graph | null, working: () => RunStep | null) {
  const steps = computed(() => run()?.steps ?? [])
  /** The steps whose doing stands: a going on undoes the step it goes on from and those after it. */
  const standing = computed(() => steps.value.filter((step) => !step.undone))
  const lit = computed(() => {
    const drawn = graph()

    return drawn === null ? null : route(steps.value, drawn.edges, drawn.nodes)
  })
  const paler = computed(() => (lit.value === null ? undefined : earlier(steps.value, run()?.halts ?? [], lit.value)))
  const flowing = computed(() => {
    const drawn = graph()

    return drawn === null ? null : into(steps.value, drawn.edges, drawn.nodes, working())
  })
  const counts = computed(() => {
    const read = run()

    return read === null ? undefined : mapCounts(read, visits(steps.value, graph()?.nodes ?? []))
  })
  const failed = computed(() => failedNodes(run()?.status ?? '', standing.value))

  return { steps, standing, lit, paler, flowing, counts, failed }
}

/**
 * The marks of a run on a graph, with its step at work, that step's time counted between readings, and the step that
 * waits. `stale`: the times stand still. `counting`: the clock goes on for the page's own times too. `came`: when the
 * reading of the run came.
 */
export function useRunMarks(
  run: () => RunDetail | null,
  graph: () => Graph | null,
  clock: { stale?: () => boolean; counting?: () => boolean; came?: () => number } = {},
) {
  const working: ComputedRef<RunStep | null> = computed(() => atWork(run()?.status ?? '', took.steps.value))
  const took = useRoute(run, graph, () => working.value)
  const waitingStep = computed(() => {
    const step = took.steps.value.at(-1)

    return run()?.status === RUN_STATUS.waiting && step?.port === null ? step : null
  })
  const counting = () => (working.value !== null || clock.counting?.() === true) && clock.stale?.() !== true
  const { now, counted } = useClock(run, counting, clock.came ?? (() => Date.now()))
  // The server counts a step's time from its start, a wait included: of a step that waited no time is said while it is at work.
  const workingMs = computed(() => (working.value === null || waitOfStep(run()?.waits ?? [], working.value.sequence) !== null ? null : counted(working.value.running_ms)))
  const running = computed((): RunMarks['running'] => {
    if (waitingStep.value !== null) {
      const wait = openWaitOf(run())

      return { node: waitingStep.value.node_id, words: wait === null ? WAIT.waitingMark : chipWords(wait), waiting: true }
    }

    return working.value === null ? null : { node: working.value.node_id, words: workingMs.value === null ? 'running' : `running ${elapsed(workingMs.value)}` }
  })
  const marks = computed((): RunMarks =>
    run() === null
      ? NO_MARKS
      : { lit: took.lit.value, running: running.value, flowing: took.flowing.value, visits: took.counts.value, failed: took.failed.value, earlier: took.paler.value },
  )

  return { marks, working, workingMs, waitingStep, steps: took.steps, standing: took.standing, now, counted }
}
