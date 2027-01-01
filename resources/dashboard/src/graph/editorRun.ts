import { computed, nextTick, ref, watch, type ComputedRef } from 'vue'
import { usePoll } from '../poll'
import type { ResourceState } from '../resource'
import { pollMs } from '../runs'
import { RUN_STATUS } from '../runs/names'
import { lastPlay, noValueWords, stepLine } from '../runs/items'
import { openWaitOf } from '../runs/waits'
import { useWatchedRun } from '../runs/watched'
import type { RunDetail, RunStep } from '../types'
import { useRunMarks, type RunMarks } from './marks'
import type { GraphEdge, GraphNode } from './shape'

/** Why the run asked for is not read, held while it is read again; null once it is read. It is read again where that failed. */
function useUnread(id: () => string | null, read: Pick<ReturnType<typeof useWatchedRun>, 'state' | 'reload' | 'fast'>) {
  const unread = ref<ResourceState | null>(null)
  watch(id, () => (unread.value = null))
  watch(read.state, (state) => {
    if (state !== 'loading') {
      unread.value = state === 'ready' ? null : state
    }
  })
  usePoll(
    () => unread.value === 'failed',
    () => read.reload(true),
    () => pollMs({ status: RUN_STATUS.queued }, read.fast.value),
  )

  return unread
}

/** What the panel's box says of the node's last play in `read`; null where it played none. */
function boxIn(
  read: RunDetail | null,
  node: string | null,
  at: { working: RunStep | null; waiting: RunStep | null; workingMs: number | null; failed: ReadonlySet<string> },
) {
  const found = read === null || node === null ? null : lastPlay(read.steps, node)

  if (read === null || found === null) {
    return null
  }

  return {
    run: read.id,
    ...found,
    line: stepLine(found.step, { working: at.working, workingMs: at.workingMs, last: read.steps.at(-1) ?? null, failed: at.failed, waits: read.waits ?? [] }),
    none: noValueWords(found.step, { working: at.working, waiting: at.waiting, unended: at.working ?? at.waiting, wait: openWaitOf(read) }),
  }
}

/** The run the editor watches: none until one is asked for here. Nothing of it is stored. */
export function useEditorRun(options: {
  graph: () => { nodes: GraphNode[]; edges: GraphEdge[] } | null
  /** The id of the version that is open; another one takes the marks away. */
  version: () => number | null
  /** Whether the graph holds edits that are not saved; the first edit takes the marks away. */
  edited: () => boolean
  still: () => boolean
  /** Called once the line has gone after "Clear the marks", so that the focus does not fall to the page. */
  cleared?: () => void
}): {
  run: ComputedRef<RunDetail | null>
  /** What the line over the drawing says of the run asked for; null where none is. */
  line: ComputedRef<{ asked: { run: number; number: number }; run: RunDetail | null; told: RunDetail | null; unread: ResourceState | null; failedAt: Date | null; readAt: Date | null } | null>
  marks: ComputedRef<RunMarks>
  working: ComputedRef<RunStep | null>
  workingMs: ComputedRef<number | null>
  waitingStep: ComputedRef<RunStep | null>
  /** What the panel's box says of the node's last play in the run shown; null where it played none. */
  boxOf: (node: string | null) => { run: number; step: RunStep; plays: number; line: string | null; none: { given: string; returned: string } } | null
  /** A run asked for from the editor, of version `of`: watched from now, in place of any other, while `of` is the open one. */
  start: (run: number, of: { id: number; number: number }) => void
  clear: () => void
  /** "Clear the marks": the line goes, and with it its button. */
  dismiss: () => void
} {
  const asked = ref<{ run: number; number: number } | null>(null)
  const id = computed(() => (asked.value === null ? null : String(asked.value.run)))
  const watched = useWatchedRun(() => id.value, options.still)
  const { shown, quietFailedAt, readAt } = watched
  const unread = useUnread(() => id.value, watched)
  /** The run asked for as read, of whatever version it turns out to be. */
  const read = computed(() => (String(shown.value?.run.id) === id.value ? shown.value!.run : null))
  const run = computed(() => (read.value?.version.id === options.version() && !options.edited() ? read.value : null))
  const line = computed(() => (asked.value === null ? null : { asked: asked.value, run: read.value, told: read.value && watched.told.value, unread: unread.value, failedAt: quietFailedAt.value, readAt: readAt.value }))
  const { marks, working, workingMs, waitingStep } = useRunMarks(() => run.value, options.graph, { stale: () => quietFailedAt.value !== null, came: () => readAt.value?.getTime() ?? Date.now() })

  function clear(): void {
    asked.value = null
  }

  const boxOf = (node: string | null) =>
    boxIn(run.value, node, { working: working.value, waiting: waitingStep.value, workingMs: workingMs.value, failed: marks.value.failed ?? new Set() })

  watch(options.version, clear)
  watch(options.edited, (edited) => {
    if (edited) {
      clear()
    }
  })

  function dismiss(): void {
    clear()
    void nextTick(() => options.cleared?.())
  }

  function start(run: number, of: { id: number; number: number }): void {
    if (of.id === options.version() && !options.edited()) {
      asked.value = { run, number: of.number }
    }
  }

  return { run, line, marks, working, workingMs, waitingStep, boxOf, start, clear, dismiss }
}
