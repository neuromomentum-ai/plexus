import { readonly, ref, type Ref } from 'vue'

export type ValueSide = 'fields' | 'json'

export const VALUE_SIDE_KEY = 'plexus:value-view'

const side = ref<ValueSide>('fields')

/** Whether the storage refused the last choice: what it holds is then older than what the page shows. */
let unwritten = false

/** The view every value is shown in, and the way to turn it. One choice for the page, kept in `localStorage`. */
export function useValueSide(storage: () => Storage = () => window.localStorage): { side: Readonly<Ref<ValueSide>>; turn: (side: ValueSide) => void } {
  if (!unwritten) {
    try {
      side.value = storage().getItem(VALUE_SIDE_KEY) === 'json' ? 'json' : 'fields'
    } catch {
      // A blocked storage: the view stays as the page has it.
    }
  }

  function turn(chosen: ValueSide): void {
    side.value = chosen

    try {
      storage().setItem(VALUE_SIDE_KEY, chosen)
      unwritten = false
    } catch {
      // A storage that is full or blocked: the choice stays in the page's memory, and nothing is said.
      unwritten = true
    }
  }

  return { side: readonly(side), turn }
}
