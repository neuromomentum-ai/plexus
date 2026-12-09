import { onBeforeUnmount } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'

/**
 * The three askings of a form with edits not saved: a link to another page, the browser's back (both of the router, the
 * second also when the same form is opened for another thing), and the tab closed. `question` is what to ask, or null when
 * nothing is to be asked: no edit, or the form goes on by itself after a save.
 */
export function useLeaving(question: () => string | null): void {
  const asked = (): boolean => {
    const text = question()

    return text === null || window.confirm(text)
  }

  onBeforeRouteLeave(() => asked())
  onBeforeRouteUpdate(() => asked())

  function warnOnUnload(event: BeforeUnloadEvent): void {
    if (question() !== null) {
      event.preventDefault()
      event.returnValue = ''
    }
  }

  window.addEventListener('beforeunload', warnOnUnload)
  onBeforeUnmount(() => window.removeEventListener('beforeunload', warnOnUnload))
}
