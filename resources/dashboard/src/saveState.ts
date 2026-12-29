import { ref } from 'vue'
import { ApiError, failureOf } from './api'

/** The words of a writing form's foot. */
export type SaveWords = { saving: string; save: string; cancel: string }

/** The words of the row after a save refused because another saved meanwhile. */
export type StaleWords = { readNow: string; newTab: string; saving: string; saveOver: string }

/**
 * The state of a library form's save: the alert it says, whether a request is in flight or the save goes over another's, and
 * whether the stale refusal's two ways (read it again, save over it) stand.
 */
export function useSaveState() {
  const alert = ref<string | null>(null)
  const busy = ref(false)
  const stale = ref(false)
  const overwriting = ref(false)

  /** After the read an overwrite makes was refused: frees the form, takes the two ways away only for a 404, and gives the answer. */
  function readRefused(error: unknown): { status: number; body: unknown } {
    busy.value = false
    overwriting.value = false

    if (error instanceof ApiError && error.status === 404) {
      stale.value = false
    }

    return failureOf(error)
  }

  /** After a save has answered: frees the form; `isStale` is whether the answer was the stale refusal. */
  function settled(isStale: boolean): void {
    stale.value = isStale
    busy.value = false
    overwriting.value = false
  }

  return { alert, busy, stale, overwriting, readRefused, settled }
}
