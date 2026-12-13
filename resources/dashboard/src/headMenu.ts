import { ref, watch, type Ref } from 'vue'

/** Whether the head's sections are unfolded, which a narrow window alone shows: any change of address folds them. */
export function useHeadMenu(route: { fullPath: string }): {
  open: Ref<boolean>
  toggle: () => void
  close: () => void
  onKeydown: (event: KeyboardEvent, button: HTMLElement | null) => void
} {
  const open = ref(false)

  function toggle(): void {
    open.value = !open.value
  }

  function close(): void {
    open.value = false
  }

  function onKeydown(event: KeyboardEvent, button: HTMLElement | null): void {
    if (event.key !== 'Escape' || !open.value) {
      return
    }

    close()
    button?.focus()
  }

  watch(() => route.fullPath, close)

  return { open, toggle, close, onKeydown }
}
