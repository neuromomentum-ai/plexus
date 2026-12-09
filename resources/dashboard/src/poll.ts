import { onScopeDispose, watch } from 'vue'

/** How long a read may be in flight before the next tick reads again: a read that never settles must not stop the polling for good. */
export const READ_LIMIT_MS = 30_000

/**
 * Calls `tick` every `ms` while `active` is true: one timer at most, gone when it is not wanted or the scope ends; an
 * interval that changes while it is active starts the timer again at the new one. For a tick that reads nothing: one
 * that reads uses `usePoll`.
 */
export function useTicker(active: () => boolean, tick: () => void, ms: number | (() => number)): void {
  let timer: ReturnType<typeof setInterval> | null = null

  function stop(): void {
    if (timer !== null) {
      clearInterval(timer)
      timer = null
    }
  }

  const every = typeof ms === 'number' ? () => ms : ms

  watch(
    [active, every],
    ([wanted, interval]) => {
      stop()

      if (wanted) {
        timer = setInterval(tick, interval)
      }
    },
    { immediate: true },
  )

  onScopeDispose(stop)
}

/**
 * Ticks like `useTicker`, for a tick that must return its read: it is not called again until the promise has settled, so
 * a slow answer never piles reads up; a read still in flight after `READ_LIMIT_MS` is given up for the next tick's, and
 * its late settling releases nothing. A tick that drops its read would never be waited for, so its type refuses it.
 */
export function usePoll(active: () => boolean, tick: () => Promise<unknown>, ms: number | (() => number)): void {
  let reading = 0
  let since = 0
  let issued = 0

  useTicker(active, () => {
    if (reading !== 0 && Date.now() - since < READ_LIMIT_MS) {
      return
    }

    const read = tick()
    const mine = ++issued
    reading = mine
    since = Date.now()
    void read.catch(() => undefined).finally(() => {
      if (reading === mine) {
        reading = 0
      }
    })
  }, ms)
}
