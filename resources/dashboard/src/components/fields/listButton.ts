import { nextTick, ref } from 'vue'

/**
 * A button that opens the list of values `listId` and takes a row chosen there: whether the list is open, the button's
 * element, and the focus given back to it when the list closes from inside.
 */
export function useListButton(listId: string, chosen: (path: string) => void) {
  const open = ref(false)
  const button = ref<HTMLButtonElement | null>(null)

  /** Whether the list was open at the press: the press closes it by taking the focus, and the click must not open it. */
  let pressedOpen: boolean | null = null

  function pressed(): void {
    pressedOpen = open.value
  }

  function toggle(): void {
    const was = pressedOpen ?? open.value

    pressedOpen = null
    open.value = !was
  }

  function choose(path: string): void {
    open.value = false
    chosen(path)
    void nextTick(() => button.value?.focus())
  }

  /** Closed with nothing chosen: the focus comes back to the button where it was in the list. */
  function closed(): void {
    const inside = document.getElementById(listId)?.contains(document.activeElement) === true

    open.value = false

    if (inside) {
      void nextTick(() => button.value?.focus())
    }
  }

  return { open, button, pressed, toggle, choose, closed }
}
