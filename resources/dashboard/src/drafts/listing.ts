import { onScopeDispose, shallowRef, type ShallowRef } from 'vue'
import { listed, watch, type Entry } from './store'

/** The person's drafts, the latest written first, as this tab and the others keep and remove them. */
export function useListed(): Readonly<ShallowRef<Entry[]>> {
  const entries = shallowRef(listed())

  onScopeDispose(
    watch(() => {
      entries.value = listed()
    }),
  )

  return entries
}
