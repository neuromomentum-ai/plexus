import { nextTick, watch, type Ref } from 'vue'

/**
 * Where the focus goes when a read took the box that held it: to the next box if there is one, else to the page's
 * heading, with no scroll. While steps are held it waits at the heading, and goes on to a box drawn after the last.
 */
export function useRefocus(at: { box: Ref<{ focus: () => void } | null>; heading: Ref<HTMLElement | null>; held: () => boolean }): () => Promise<void> {
  let waits = false

  async function refocus(): Promise<void> {
    await nextTick()

    if (at.box.value !== null) {
      at.box.value.focus()
    } else {
      at.heading.value?.focus({ preventScroll: true })
      waits = at.held()
    }
  }

  watch(
    at.held,
    (held) => {
      if (!held && waits && document.activeElement === at.heading.value) {
        at.box.value?.focus()
      }

      waits &&= held
    },
    { flush: 'post' },
  )

  return refocus
}
