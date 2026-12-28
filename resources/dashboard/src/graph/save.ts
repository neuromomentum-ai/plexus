import { onScopeDispose, ref, watch } from 'vue'
import { endedWords, failureOf, gotNoAnswer, put, stateOf } from '../api'
import type { Positions } from './shape'

export type LayoutState = 'idle' | 'saving' | 'saved' | 'refused' | 'ended' | 'failed' | 'lost'

/** What the page's status region says of each state; nothing before the first save. */
export const layoutWords: Record<LayoutState, string> = {
  idle: '',
  saving: 'Saving the layout…',
  saved: 'Layout saved.',
  refused: 'You may not save a layout: it is shown as you arranged it, and not stored.',
  ended: endedWords('save a layout'),
  failed: 'The layout could not be saved.',
  lost: 'No answer came: the layout may have been saved. Reload the page before saving it again.',
}

/** Whether the layout is not known to be stored: its sentence is in the failing tone. */
export const layoutTroubled = (state: LayoutState): boolean => ['refused', 'ended', 'failed', 'lost'].includes(state)

interface Flight {
  waiting: Positions | null
}

/**
 * Saves a version's arrangement. One request is in flight at a time; only the latest of what is asked meanwhile is sent. The
 * answer's positions are not applied. What was waiting when the reader left is still sent to that version, changing no state.
 */
export function useLayoutSave(versionId: () => number | null) {
  const state = ref<LayoutState>('idle')
  /** The shown version's request in flight, holding the latest arrangement asked for meanwhile. */
  let flight: Flight | null = null
  let live = true

  // A request of the version left keeps going on its own: it sends what waits for it, and nobody hears its answers.
  watch(
    versionId,
    () => {
      flight = null
      state.value = 'idle'
    },
    { flush: 'sync' },
  )

  onScopeDispose(() => {
    live = false
    flight = null
  })

  async function send(id: number, positions: Positions, heard: boolean): Promise<void> {
    const mine: Flight = { waiting: null }

    if (heard) {
      flight = mine
      state.value = 'saving'
    }

    let next: LayoutState = 'saved'

    try {
      await put(`versions/${id}/layout`, { positions })
    } catch (error) {
      next = gotNoAnswer(failureOf(error).status) ? 'lost' : stateOf(error)
    }

    const shown = live && flight === mine

    if (shown) {
      flight = null
    }

    if (mine.waiting !== null) {
      void send(id, mine.waiting, shown)

      return
    }

    if (shown) {
      state.value = next
    }
  }

  function save(positions: Positions): void {
    const id = versionId()

    if (id === null || !live) {
      return
    }

    if (flight !== null) {
      flight.waiting = positions
      state.value = 'saving'

      return
    }

    void send(id, positions, true)
  }

  return { state, save }
}
