import { nextTick, onBeforeUnmount, onMounted, ref, type Ref } from 'vue'
import { rowsAfter } from './values'

/** The nearest ancestor that scrolls on its own (the node's panel on a wide screen), or none. */
function scroller(element: HTMLElement): HTMLElement | null {
  for (let up = element.parentElement; up !== null; up = up.parentElement) {
    if (/auto|scroll/.test(getComputedStyle(up).overflowY)) {
      return up
    }
  }

  return null
}

/**
 * Gives a text area as many rows as its text needs, from four to sixteen, now and whenever its width changes. It starts
 * from the rows it has and adds or takes away one at a time, so it never collapses to one row (which would shorten the
 * panel and move what the reader is looking at); the scroll position of the panel is put back if it moved anyway.
 */
export function useGrowing(area: Ref<HTMLTextAreaElement | null>) {
  let observer: ResizeObserver | null = null
  // While the wide view is open the text is not measured: the field behind it is not seen, and a long text is costly to measure on each keystroke.
  const measured = ref(true)

  function fit(): void {
    const element = area.value

    if (element === null) {
      return
    }

    const parent = scroller(element)
    const top = parent?.scrollTop ?? 0

    element.rows = rowsAfter(element.rows, (rows) => {
      element.rows = rows

      return element.scrollHeight <= element.clientHeight + 1
    })

    if (parent !== null && parent.scrollTop !== top) {
      parent.scrollTop = top
    }
  }

  onMounted(() => {
    fit()

    if (typeof ResizeObserver === 'function' && area.value !== null) {
      // Only a change of width regrows it: its own change of height is no reason to measure again.
      let width = area.value.clientWidth

      observer = new ResizeObserver(() => {
        if (area.value !== null && area.value.clientWidth !== width) {
          width = area.value.clientWidth
          fit()
        }
      })
      observer.observe(area.value)
    }
  })
  onBeforeUnmount(() => observer?.disconnect())

  /** Measures the text again after its value changed, unless the wide view holds it. */
  function refit(): void {
    if (measured.value) {
      void nextTick(fit)
    }
  }

  const opened = (): void => {
    measured.value = false
  }

  function closed(): void {
    measured.value = true
    void nextTick(fit)
  }

  return { fit, refit, opened, closed }
}
