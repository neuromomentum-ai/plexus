import { onScopeDispose, watch } from 'vue'
import { earliestNext, rereadDelay } from '../trigger'
import type { ScheduleEntry } from '../types'

/** How old the last answer may be before a tab that is seen again reads the flow once more. */
export const REREAD_AFTER_MS = 5 * 60_000

type Timed = Pick<ScheduleEntry, 'on' | 'fault' | 'next'>

/**
 * Keeps the box "How this flow is started" true on a page left open: one timer reads the flow quietly after
 * `rereadDelay`, reset only when the earliest next time changes, so it cannot spin, and a tab seen again reads after
 * `REREAD_AFTER_MS`. While `held` says so nothing reads; a read due is made once when the hold ends.
 */
export function useRefresh(options: {
  entries: () => Timed[]
  read: () => void | Promise<unknown>
  answeredAt: () => number | null
  held?: () => boolean
}): void {
  let timer: ReturnType<typeof setTimeout> | null = null
  let due = false
  // A read the timer or the tab would have made while held.
  let waiting = false
  const held = (): boolean => options.held?.() ?? false

  function readOrWait(): void {
    if (held()) {
      waiting = true

      return
    }

    void options.read()
  }

  function clear(): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  function fire(): void {
    timer = null

    if (document.visibilityState === 'hidden') {
      due = true

      return
    }

    readOrWait()
  }

  watch(
    () => earliestNext(options.entries()),
    () => {
      clear()
      due = false
      const delay = rereadDelay(options.entries(), Date.now())

      if (delay !== null) {
        timer = setTimeout(fire, delay)
      }
    },
    { immediate: true },
  )

  function seen(): void {
    if (document.visibilityState !== 'visible') {
      return
    }

    const answered = options.answeredAt()

    if (due || (answered !== null && Date.now() - answered > REREAD_AFTER_MS)) {
      due = false
      readOrWait()
    }
  }

  // The hold ends: a read held is made, or left to a hidden tab for when it is seen again.
  watch(held, (now) => {
    if (now || !waiting) {
      return
    }

    waiting = false

    if (document.visibilityState === 'hidden') {
      due = true

      return
    }

    void options.read()
  })

  document.addEventListener('visibilitychange', seen)
  onScopeDispose(() => {
    clear()
    document.removeEventListener('visibilitychange', seen)
  })
}
