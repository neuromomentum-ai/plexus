import { computed, onScopeDispose, shallowRef, watch, type ComputedRef } from 'vue'
import type { RunAnswer, RunDetail } from '../types'
import { RUN_STATUS, unended } from './names'

/** How long a step is shown before the next: about a third of a second. */
export const STEP_MS = 333

/** The page never shows a reading later than this after it came. */
export const BEHIND_MS = 2_000

/** How long each of `held` steps waits for the one before it. */
export function stepMs(held: number): number {
  return Math.floor(Math.min(STEP_MS, BEHIND_MS / held))
}

/** The run's time so far is a clock and no result: it is the new reading's, or else the old one counted up to it. */
function soFar(before: RunAnswer, read: RunAnswer, between: number): number | null | undefined {
  const old = before.run.running_ms

  return read.run.running_ms ?? (old == null ? old : old + between)
}

/**
 * A reading while only `count` of its steps are shown: the reading before it, with those steps, and said to be played.
 * `between`: how much later the reading came than the one before it.
 */
export function partOf(before: RunAnswer, read: RunAnswer, count: number, between = 0): RunAnswer {
  const steps = read.run.steps.slice(0, count)
  const last = steps.at(-1)?.sequence ?? 0
  const waits = read.run.waits?.filter((wait) => wait.step <= last)

  return { ...before, run: { ...before.run, steps, halts: read.run.halts, waits, running_ms: soFar(before, read, between), status: RUN_STATUS.running, go_on: null } }
}

/** What is shown of each reading: the first whole, a later one step by step unless `still`. */
export function useInOrder(
  read: () => RunAnswer | null,
  still: () => boolean,
): { shown: ComputedRef<RunAnswer | null>; chainCame: ComputedRef<number>; behind: ComputedRef<RunAnswer | null>; told: ComputedRef<RunDetail | null> } {
  const shown = shallowRef<RunAnswer | null>(null)
  /** While steps are held: the reading shown before them, the one aimed at and how many of its steps are shown. */
  let held: { before: RunAnswer; beforeCame: number; aim: RunAnswer; count: number; wait: number } | null = null
  // When the reading shown whole came, and when the one whose chain is shown did.
  let shownCame = Date.now()
  const chainCame = shallowRef(shownCame)
  const behind = shallowRef<RunAnswer | null>(null)
  let timer: ReturnType<typeof setTimeout> | undefined

  function whole(next: RunAnswer | null, came: number): void {
    held = null
    shownCame = came
    chainCame.value = came
    behind.value = null
    shown.value = next
  }

  function show(at: { before: RunAnswer; beforeCame: number; aim: RunAnswer; count: number; wait: number }, aimCame: number): void {
    const { before, beforeCame, aim, count, wait } = at
    held = at
    chainCame.value = beforeCame
    behind.value = before
    shown.value = partOf(before, aim, count, aimCame - beforeCame)
    timer = setTimeout(() => (count + 1 >= aim.run.steps.length ? whole(aim, aimCame) : show({ ...at, count: count + 1 }, aimCame)), wait)
  }

  watch(
    read,
    (next) => {
      clearTimeout(timer)
      const came = Date.now()
      const now = shown.value
      const count = held?.count ?? now?.run.steps.length ?? 0
      const more = next === null ? 0 : next.run.steps.length - count

      if (next === null || now === null || now.run.id !== next.run.id || still() || !unended(now.run.status) || more < 2) {
        whole(next, came)
      } else {
        // A first new step is shown at once; while steps are held, the next one waits its turn.
        const { before, beforeCame, wait } = held ?? { before: now, beforeCame: shownCame, wait: STEP_MS }
        // The pace never slows while steps are held: an older step would wait at the newer one.
        show({ before, beforeCame, aim: next, count: held === null ? count + 1 : count, wait: Math.min(wait, stepMs(more)) }, came)
      }
    },
    { immediate: true, flush: 'sync' },
  )

  onScopeDispose(() => clearTimeout(timer))

  const told = computed(() => (behind.value ?? shown.value)?.run ?? null)

  return { shown: computed(() => shown.value), chainCame: computed(() => chainCame.value), behind: computed(() => behind.value), told }
}
