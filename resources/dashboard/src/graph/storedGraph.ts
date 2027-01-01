import { shallowRef, watch, type Ref } from 'vue'
import type { VersionDetail } from '../types'

/**
 * The stored graph of the version shown. It stays the same object while the same version is read again and nothing is
 * unsaved, so that what is held against it, the choice and the history of the edits, stays too.
 */
export function useStoredGraph(version: () => VersionDetail | null, edited: () => boolean): Readonly<Ref<VersionDetail['graph'] | null>> {
  const stored = shallowRef<VersionDetail['graph'] | null>(null)
  let last: VersionDetail | null = null

  watch(
    version,
    (next) => {
      const again = next !== null && last !== null && next.id === last.id && next.hash === last.hash && !edited()
      last = next

      if (!again) {
        stored.value = next?.graph ?? null
      }
    },
    { immediate: true, flush: 'sync' },
  )

  return stored
}
