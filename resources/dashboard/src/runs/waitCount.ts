import { computed, onScopeDispose, readonly, ref, shallowRef, watch, type Ref } from 'vue'
import { ApiError, get, UnreadAnswer } from '../api'
import { READ_LIMIT_MS } from '../poll'
import type { RunDetail, WaitListed, WaitsPage } from '../types'
import { latestWait } from './waits'

/** How old the last read may grow in a tab that is seen before the count is read again. */
export const WAIT_POLL_MS = 30_000

// One state for the whole application: the head shows the count, a card tells of what is new, and a run's page asks the
// count again.
const count = ref<number | null>(null)

/**
 * The id of the newest open wait, whoever may answer it: another one by the same count says that what waits has
 * changed.
 */
const newest = ref<number | null>(null)

/** The open waits the last read gave, newest first, when the reader may answer them; none otherwise. */
const open = shallowRef<readonly WaitListed[]>([])

/** A wait with a greater id is new: the first read of a tab sets the mark, so a page just loaded tells of nothing. */
const mark = ref<number | null>(null)

/** The ids of the waits whose run's page has been opened, which a mark would miss while an older one is not seen. */
const met = shallowRef<ReadonlySet<number>>(new Set())

const fresh = computed(() => open.value.filter((wait) => mark.value !== null && wait.id > mark.value && !met.value.has(wait.id)))

/** The run whose page is open. */
let looked: number | null = null

/**
 * The read in flight, if one is, when the last one was sent, and whether its answer says that the next would fare no
 * better.
 */
let reading: { since: number; controller: AbortController; ended: Promise<void> } | null = null
let sentAt: number | null = null
let refused = false

let paced = false
let timer: ReturnType<typeof setTimeout> | undefined

/**
 * Reads what waits for a person. A call joins the read in flight until that is READ_LIMIT_MS old; `anew` ends it and
 * sends another, for one who knows that what waits has changed since it was sent.
 */
function refresh(anew = false): Promise<void> {
  if (!anew && reading !== null && Date.now() - reading.since < READ_LIMIT_MS) {
    return reading.ended
  }

  reading?.controller.abort()
  const mine = { since: Date.now(), controller: new AbortController(), ended: Promise.resolve() }
  reading = mine
  sentAt = mine.since
  refused = false
  mine.ended = read(mine.controller.signal).finally(() => {
    if (reading === mine) {
      reading = null
    }
  })
  pace()

  return mine.ended
}

async function read(signal: AbortSignal): Promise<void> {
  try {
    const answer = await get<WaitsPage>('waits?kind=person', signal)

    if (!signal.aborted) {
      take(answer)
    }
  } catch (error) {
    // Nothing is shown of a read that cannot succeed, and nothing sent by itself after it: a 4xx, or a page that is not the
    // API's, as a sign-in page answered as a success. A read that failed otherwise, as an answer cut off, changes nothing.
    if (!signal.aborted && ((error instanceof UnreadAnswer && !error.cut) || (error instanceof ApiError && error.status < 500))) {
      count.value = null
      newest.value = null
      open.value = []
      refused = true
      pace()
    }
  }
}

function take(answer: WaitsPage): void {
  const { newest: last, waits } = answer
  const listed = last === null || waits.some((wait) => wait.id === last.id) ? [...waits] : [last, ...waits]
  listed.sort((a, b) => b.id - a.id)

  count.value = answer.total
  newest.value = last?.id ?? null
  mark.value ??= listed[0]?.id ?? 0
  open.value = answer.can.approve ? listed : []
  meet()
}

/** The open waits of the run whose page is open are seen there, the rounds that begin meanwhile too. */
function meet(): void {
  const here = open.value.filter((wait) => wait.run_id === looked && !met.value.has(wait.id))

  if (here.length > 0) {
    met.value = new Set([...met.value, ...here.map((wait) => wait.id)])
  }
}

/** The run whose page is open, or null on any other page. */
function lookAt(run: number | null): void {
  looked = run
  meet()
}

/**
 * A run's page shows this open wait for a person. Where the last read is older than the wait, the count is read again:
 * a page first read with its run already waiting would else say a wait that the head does not count until its time.
 */
function shows(wait: number): void {
  // Not after a refused read: it would be refused again, once for every such page opened.
  if (!refused && (newest.value === null || wait > newest.value)) {
    void refresh(true)
  }
}

/**
 * For what watches a run: a run first read as waiting is told as no change, so the open wait for a person it is first
 * shown with is given to `shows` here.
 */
export function useShownWait(run: () => RunDetail | null): void {
  watch(
    () => run()?.id ?? null,
    () => {
      const shown = run()
      const last = shown === null ? null : latestWait(shown)

      if (last !== null && last.kind === 'person' && last.answer === null) {
        shows(last.id)
      }
    },
    { immediate: true },
  )
}

/** Every wait read so far is seen. */
function seen(): void {
  mark.value = Math.max(mark.value ?? 0, open.value[0]?.id ?? 0)
}

/**
 * Reads once the last read is WAIT_POLL_MS old, and looks again at each read sent and each time the tab is hidden or
 * shown.
 */
function pace(): void {
  clearTimeout(timer)

  if (!paced || refused || document.visibilityState === 'hidden') {
    return
  }

  const left = (sentAt ?? Date.now()) + WAIT_POLL_MS - Date.now()

  if (left > 0) {
    timer = setTimeout(pace, left)
  } else {
    void refresh()
  }
}

/** Keeps the count read while the scope lives and the tab is seen: for the one component that stands on every page. */
export function useWaitPace(): void {
  paced = true
  document.addEventListener('visibilitychange', pace)
  pace()
  onScopeDispose(() => {
    paced = false
    document.removeEventListener('visibilitychange', pace)
    clearTimeout(timer)
  })
}

/**
 * How many runs wait for a person, null while it is not known, the newest wait's id, and the waits that are new to this
 * tab, newest first.
 */
export function useWaitCount(): {
  count: Readonly<Ref<number | null>>
  newest: Readonly<Ref<number | null>>
  fresh: Readonly<Ref<readonly WaitListed[]>>
  refresh: (anew?: boolean) => Promise<void>
  seen: () => void
  lookAt: (run: number | null) => void
  shows: (wait: number) => void
} {
  return { count: readonly(count), newest: readonly(newest), fresh, refresh, seen, lookAt, shows }
}

/** For tests only: nothing has been read or seen. */
export function resetWaitCount(): void {
  reading?.controller.abort()
  reading = null
  sentAt = null
  refused = false
  looked = null
  count.value = null
  newest.value = null
  open.value = []
  mark.value = null
  met.value = new Set()
}
