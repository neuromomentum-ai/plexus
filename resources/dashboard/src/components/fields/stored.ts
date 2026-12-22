import { ref, type Ref } from 'vue'

/**
 * Whether a field shows its value as stored, because it cannot draw it; `restart` draws the field again, emptied by `empty`.
 * The stored value is emptied in one edit, so one Undo brings it back.
 */
export function useStored(initially: boolean, empty: () => void): { stored: Ref<boolean>; restart: () => void } {
  const stored = ref(initially)

  function restart(): void {
    stored.value = false
    empty()
  }

  return { stored, restart }
}
