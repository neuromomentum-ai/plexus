import { computed, onScopeDispose, ref, watch, type ComputedRef, type Ref } from 'vue'
import { usePoll } from '../poll'
import { useResource, type ResourceState } from '../resource'
import { FAST_FOR_MS, pollMs, readsAgain } from '../runs'
import type { RunAnswer, RunDetail } from '../types'
import { useInOrder } from './inOrder'
import { RUN_STATUS } from './names'
import { useShownWait } from './waitCount'

/** Whether a run is still played or waits, or a run of its chain does. */
const goesOn = ({ run, chain }: RunAnswer): boolean => readsAgain(run) || (chain?.unended ?? null) !== null

/** Whether a run of the chain ended under a minute before the server read it. */
const justEnded = ({ chain }: RunAnswer): boolean => chain?.rows.some((row) => Date.parse(chain.read_at ?? '') - Date.parse(row.finished_at ?? '') < 60_000) ?? false

/** A run read as its page reads it. `read` is the latest answer, `shown` what the page draws of it. A null id reads nothing. */
export function useWatchedRun(
  id: () => string | null,
  still: () => boolean,
): {
  read: Ref<RunAnswer | null>
  shown: ComputedRef<RunAnswer | null>
  state: Ref<ResourceState>
  quietFailedAt: Ref<Date | null>
  readAt: Ref<Date | null>
  reload: (quiet?: boolean) => Promise<boolean>
  /** When the reading came whose chain `shown` holds. */
  chainCame: ComputedRef<number>
  /** The reading before, while steps of a newer one are held; else null. */
  behind: ComputedRef<RunAnswer | null>
  /** The run as a screen reader is told of it: while steps are held, as it was before them. */
  told: ComputedRef<RunDetail | null>
  /** Whether the first minute still runs. */
  fast: Ref<boolean>
  /** A person started something on the page: the first minute starts anew. */
  pressed: () => void
} {
  const { data, state, quietFailedAt, readAt, reload } = useResource<RunAnswer>(() => {
    const run = id()

    return run === null ? null : `runs/${encodeURIComponent(run)}`
  })

  // The run is read again, quietly, while it or its chain goes on; a wait can last for days, so it is read in a visible
  // tab alone. A run's end is stored before the runs that it starts: the page looks once more after it finds that nothing
  // goes on, and after it is opened on a chain that has just ended.
  const lastLook = ref(false)
  watch(data, (read, before) => {
    lastLook.value = read !== null && !goesOn(read) && (before?.run.id === read.run.id ? goesOn(before) : justEnded(read))
  })
  const fast = ref(true)
  let minute: ReturnType<typeof setTimeout> | undefined
  // A press can be answered after the page is gone: nothing is then started.
  let gone = false
  function startMinute(): void {
    if (gone) {
      return
    }

    clearTimeout(minute)
    fast.value = true
    minute = setTimeout(() => (fast.value = false), FAST_FOR_MS)
  }
  watch(id, startMinute, { immediate: true })
  onScopeDispose(() => {
    gone = true
    clearTimeout(minute)
  })

  const played = computed(() => data.value !== null && readsAgain(data.value.run))
  useShownWait(() => data.value?.run ?? null)
  usePoll(
    () => data.value !== null && (goesOn(data.value) || lastLook.value),
    () => reload(true),
    () => (data.value === null ? 0 : pollMs(data.value.run, fast.value, data.value.chain?.unended ?? null)),
    () => data.value?.run.status === RUN_STATUS.waiting || (!played.value && data.value?.chain?.unended === RUN_STATUS.waiting),
  )

  return { read: data, ...useInOrder(() => data.value, still), state, quietFailedAt, readAt, reload, fast, pressed: startMinute }
}
