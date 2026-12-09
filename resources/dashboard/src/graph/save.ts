import { onScopeDispose, ref, watch } from 'vue'
import { ApiError, put } from '../api'
import type { Positions } from './shape'

export type LayoutState = 'idle' | 'saving' | 'saved' | 'refused' | 'ended' | 'failed'

/** What the page's status region says of each state; nothing before the first save. */
export const layoutWords: Record<LayoutState, string> = {
  idle: '',
  saving: 'Saving the layout…',
  saved: 'Layout saved.',
  refused: 'You may not save a layout: it is shown as you arranged it, and not stored.',
  ended: 'Your session has ended: reload the page to save a layout.',
  failed: 'The layout could not be saved.',
}

interface Flight {
  waiting: Positions | null
}

/** A host's own middleware may answer an ended session with 401 rather than Laravel's 419: both are an ended session. */
const stateOf = (error: unknown): LayoutState =>
  error instanceof ApiError && error.status === 403
    ? 'refused'
    : error instanceof ApiError && (error.status === 401 || error.status === 419)
      ? 'ended'
      : 'failed'

/**
 * Saves a version's arrangement. One request is in flight at a time; what is asked meanwhile waits, and only the
 * latest of it is sent, since each arrangement is whole. The answer's positions are not applied: the cards stay where
 * the reader put them. When the reader leaves the version or the page, what was waiting is still sent to that version
 * once its request answers, so the last arrangement is never lost; those answers change no state.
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
      next = stateOf(error)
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
