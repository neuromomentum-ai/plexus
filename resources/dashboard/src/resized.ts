import { watch, type Ref } from 'vue'

/**
 * Calls `told` once the element is drawn and whenever its size changes, while it is on the page. A change of what
 * `redraw` gives watches it anew, so `told` is called again. Where the browser has no observer of sizes, never.
 */
export function onResize(element: Readonly<Ref<HTMLElement | null>>, told: () => void, redraw: () => unknown = () => null): void {
  watch(
    [element, redraw],
    ([found], _, onCleanup) => {
      if (found === null || typeof ResizeObserver === 'undefined') {
        return
      }

      const observer = new ResizeObserver(told)
      observer.observe(found)
      onCleanup(() => observer.disconnect())
    },
    { flush: 'post' },
  )
}
