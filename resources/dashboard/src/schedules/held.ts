import { shallowRef } from 'vue'

/**
 * What an open form of a time saves from: what `read` gave when it was opened. A later read of the page does not move
 * it, so a change made meanwhile is refused as stale; only the opening that was refused so takes what is read after.
 */
export function useHeld<T extends object>(read: (last: T | null) => T, reread: () => Promise<unknown>) {
  const held = shallowRef<T | null>(null)

  /** Holds what the page has now, for a form that opens. Each `read` gives a new object, by which openings differ. */
  function hold(): void {
    held.value = read(null)
  }

  /**
   * After a save refused as stale: reads again, and holds that unless a form was opened since. `done` is the form's: it is
   * called once the read is over, also where it failed, so the form sends nothing from the old list meanwhile.
   */
  async function holdAgain(done?: () => void): Promise<void> {
    const opening = held.value

    try {
      await reread()

      if (held.value === opening) {
        held.value = read(opening)
      }
    } finally {
      done?.()
    }
  }

  return { held, hold, holdAgain }
}
