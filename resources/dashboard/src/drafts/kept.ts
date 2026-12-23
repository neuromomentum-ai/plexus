import { onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { clock, when } from '../format'
import { clone, same } from '../plain'
import { KEPT } from './offer'
import { keeps, read, remove, watch as watchStorage, write, type Entry, type Place } from './store'

/** What a place says of itself so that its edits can be kept and found again. */
export interface Keeping<T> {
  place: Place
  /** Null: nothing is open yet. */
  id: () => string | null
  shape: number
  name: () => string
  of: () => string | null
  to: () => string
  against: () => unknown
  /** What the page holds now, or null when it holds no edit. */
  held: () => T | null
  /** True while the edits on the page are the person's own doing and not the page's (not while it reads or forgets). */
  mine: () => boolean
}

/** What a page held as its save was pressed, and the id of what it held it for. */
export interface Sent<T> {
  id: string | null
  held: T | null
}

/** What the page knows of its kept edits, and what it does with them. */
export interface Kept<T> {
  /** The draft that waits for the person's answer. */
  found: Ref<Entry<T> | null>
  answered: Ref<boolean>
  keptAt: Ref<string | null>
  /** The storage refused the last write. */
  failed: Ref<boolean>
  elsewhere: Ref<null | { did: 'wrote' | 'removed'; at: string }>
  /** Hands the draft over to be continued; it stays kept. */
  take: () => T
  /** Gives the page's edits up unasked: their draft goes, one another tab has kept since stays and is offered. */
  drop: () => void
  /** When the page's own draft was written; undefined while none is kept, or the one kept is another tab's. */
  written: () => string | undefined
  /** Asks whether to give the page's edits up, and on a yes does; `question` in place of the usual one. */
  giveUp: (question?: string) => boolean
  /** What the page holds, taken as a save is pressed. */
  sending: () => Sent<T>
  /** What was sent is stored: a draft that holds just that goes, wherever the page is by now. */
  saved: (sent: Sent<unknown>) => void
  /** Reads the draft again, for a page that has let its edits go by itself: it read its thing again, or is on its way elsewhere. */
  again: () => void
  /** The page's edits stand on what `against` gives now: their draft says so too, unless it is another tab's. */
  restamp: () => void
  /** Writes now what waits for its two seconds, so that `asks` tells of it too. */
  flush: () => void
  asks: () => boolean
}

const WRITE_AFTER_MS = 2000

/** The pages open in this tab, each told of a save before the draft of what was sent goes. */
const pages = new Set<(place: Place, sent: Sent<unknown>) => void>()

function saved(place: Place, sent: Sent<unknown>): void {
  pages.forEach((tell) => tell(place, sent))

  if (sent.id !== null && same(read(place, sent.id)?.held, sent.held)) {
    remove(place, sent.id)
  }
}

/** Whether the person, asked, gives up the edits written at `written`; where none are kept yet they are of now. */
export const givenUp = (written?: string, question?: string): boolean => window.confirm(question ?? KEPT.discardQuestion(when(written ?? new Date().toISOString(), new Date())))

/**
 * Asks as `givenUp` does and on a yes removes the draft written at `written`: one written while the question stood stays.
 * `gone` where that draft is there no more, also by another tab's doing.
 */
export function discarded(place: Place, id: string | null, written?: string, question?: string): { yes: boolean; gone: boolean } {
  const yes = givenUp(written, question)

  if (id === null || written === undefined) {
    return { yes, gone: false }
  }

  const stored = read(place, id)
  const gone = stored === null || (yes && stored.written === written)

  if (gone) {
    remove(place, id)
  }

  return { yes, gone }
}

/** Keeps a page's edits. Called before `useLeaving`, so what is not written yet is written before leaving asks. */
export function useKept<T>(keeping: Keeping<T>): Kept<T> {
  const found = ref<Entry<T> | null>(null) as Ref<Entry<T> | null>
  const answered = ref(true)
  const keptAt = ref<string | null>(null)
  const failed = ref(false)
  const elsewhere = ref<null | { did: 'wrote' | 'removed'; at: string }>(null)

  let timer: ReturnType<typeof setTimeout> | null = null
  /** The last edit, as it was, until it is written: the page may take it away before then. */
  let waiting: Omit<Entry<T>, 'written'> | null = null
  /** The id whose draft was read last. */
  let opened: string | null = null
  /** Whether the storage holds its draft, as far as this page was told. */
  let stands = false
  let blocked = false
  let ownDoing = false

  function offer(entry: Entry<T> | null): void {
    found.value = entry
    answered.value = entry === null
  }

  function open(): void {
    opened = keeping.id()
    blocked = false
    keptAt.value = null
    failed.value = false
    elsewhere.value = null
    offer(opened === null ? null : (read(keeping.place, opened) as Entry<T> | null))
    stands = found.value !== null
  }

  function stopTimer(): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  /** Runs what this page does to the storage, which it is not to hear as another tab's doing. */
  function own<R>(doing: () => R): R {
    ownDoing = true

    try {
      return doing()
    } finally {
      ownDoing = false
    }
  }

  function flush(): void {
    stopTimer()

    const entry = waiting

    waiting = null

    if (entry === null || !keeps()) {
      return
    }

    failed.value = !own(() => write({ ...entry, written: new Date().toISOString() }))

    if (!failed.value) {
      keptAt.value = clock(new Date())
      elsewhere.value = null
      stands = true
    }
  }

  function forget(): void {
    stopTimer()
    waiting = null
  }

  /** Removes the page's own draft: what another tab has kept since is that tab's. */
  function erase(): void {
    if (opened !== null && elsewhere.value?.did !== 'wrote' && read(keeping.place, opened) !== null) {
      own(() => remove(keeping.place, opened!))
      stands = false
    }
  }

  const written = (): string | undefined => (opened === null || elsewhere.value !== null ? undefined : read(keeping.place, opened)?.written)

  function drop(): void {
    forget()
    erase()
    open()
  }

  /** A page that holds just what was saved gives it up; one that holds more writes it now, so that its draft is no longer of what was saved. */
  function told(place: Place, sent: Sent<unknown>): void {
    if (place !== keeping.place || sent.id !== opened) {
      return
    }

    if (answered.value && same(keeping.held(), sent.held)) {
      drop()
    } else {
      flush()
    }
  }

  watch(
    keeping.held,
    (held) => {
      const id = keeping.id()

      if (id === null || id !== opened || !answered.value || !keeping.mine()) {
        flush()

        return
      }

      forget()
      blocked = false

      if (held === null) {
        failed.value = false
        keptAt.value = null
        erase()

        return
      }

      waiting = {
        place: keeping.place,
        id,
        shape: keeping.shape,
        name: keeping.name(),
        of: keeping.of(),
        to: keeping.to(),
        against: keeping.against(),
        held: clone(held),
      }
      timer = setTimeout(flush, WRITE_AFTER_MS)
    },
    { deep: true },
  )

  watch(keeping.id, () => {
    flush()
    open()
  })

  const stopListening = watchStorage((place, id, entry) => {
    if (ownDoing || (place === null ? !stands : place !== keeping.place || id !== opened)) {
      return
    }

    stands = entry !== null

    if (!answered.value || keeping.held() === null) {
      offer(entry as Entry<T> | null)

      return
    }

    forget()
    blocked = true
    elsewhere.value = { did: entry === null ? 'removed' : 'wrote', at: clock(new Date()) }
  })

  const hidden = (): void => {
    if (document.visibilityState === 'hidden') {
      flush()
    }
  }

  onBeforeRouteLeave(() => {
    flush()
  })
  onBeforeRouteUpdate(() => {
    flush()
  })
  pages.add(told)
  window.addEventListener('beforeunload', flush)
  window.addEventListener('pagehide', flush)
  document.addEventListener('visibilitychange', hidden)
  onBeforeUnmount(() => {
    flush()
    pages.delete(told)
    window.removeEventListener('beforeunload', flush)
    window.removeEventListener('pagehide', flush)
    document.removeEventListener('visibilitychange', hidden)
    stopListening()
  })

  open()

  return {
    found,
    answered,
    keptAt,
    failed,
    elsewhere,
    take: () => {
      const entry = found.value

      offer(null)

      return entry!.held
    },
    drop,
    written,
    giveUp: (question) => {
      if (!discarded(keeping.place, opened, written(), question).yes) {
        return false
      }

      forget()
      open()

      return true
    },
    sending: () => ({ id: keeping.id(), held: clone(keeping.held()) }),
    saved: (sent) => saved(keeping.place, sent),
    again: () => {
      flush()

      // Edits still on the page that the storage does not hold stand before a draft: they are not kept, and leaving asks.
      if (keeping.id() !== opened || keeping.held() === null || !(failed.value || blocked)) {
        open()
      }
    },
    restamp: () => {
      const against = keeping.against()

      if (waiting !== null) {
        waiting = { ...waiting, against }

        return
      }

      const entry = opened === null || blocked || !answered.value ? null : read(keeping.place, opened)

      if (entry !== null) {
        own(() => write({ ...entry, against }))
      }
    },
    flush,
    asks: () => !keeps() || failed.value || (keeping.held() !== null && (blocked || !answered.value)),
  }
}
