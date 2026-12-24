import { computed, nextTick, ref, watch, type ComputedRef, type Ref } from 'vue'
import { pagePath, provideUnsent, type Unsent } from '../components/fields/unsent'
import { useLeaving } from '../leaving'
import { focusHeading } from '../navigation'
import { clone, same } from '../plain'
import type { ResourceState } from '../resource'
import { givenUp, useKept, type Kept, type Sent } from './kept'
import { isNewDraft, KEPT, offered, standsForPage, type Offer } from './offer'
import type { Entry, Place } from './store'

/** What a form holds that is kept: the form as it is written down, and the texts its boxes show and cannot send. */
export interface HeldForm<T> {
  form: T
  unsent: [string, string][]
}

/** What a form says of itself so that its edits are kept. `T` is what is written down of it, with nothing the server says. */
export interface FormKeeping<T> {
  place: Place
  /** Raised when `T` changes, so a draft of the shape before is shown and not opened. */
  shape: number
  /** Null: no form is open. */
  id: () => string | null
  /** Where the page stands: `missing` is a thing that is gone, `forbidden` one that is not the person's to change. */
  state: () => ResourceState
  /** Whether the thing, as it was read, may be changed; it may where this is left out. */
  mayChange?: () => boolean
  /** Null where a new thing has no name typed. */
  name: () => string | null
  of: () => string | null
  to: () => string
  against: () => unknown
  opened: () => T
  now: () => T
  /** Puts a kept form into the form as it is read now. */
  put: (form: T) => void
  /** What leaving asks where the edits are not kept. */
  question: string
  /** The id the form's ids begin with. */
  ids: string
  /** The form's boxes are drawn anew: what they had said of themselves goes. */
  redrawn?: () => void
  /** The page stays open after a save, with what was typed since: leaving goes on asking. */
  stays?: boolean
  /** Moves the focus once the line is answered; to the page's heading where left out. */
  focus?: () => void
}

export interface KeptForm<T> {
  place: Place
  kept: Kept<HeldForm<T>>
  /** The edits the page holds; null with none. */
  held: ComputedRef<HeldForm<T> | null>
  /** The kept edits offered, and the line that says them. */
  line: ComputedRef<{ entry: Entry; offer: Offer } | null>
  /** The line itself says that the thing is gone or not to be changed: it stands in the place of the page's words. */
  lineSays: ComputedRef<boolean>
  /** Kept edits wait for an answer: until then the form is not to be typed in. */
  waits: ComputedRef<boolean>
  /** Those of a new thing wait: it has nothing to show, and the line stands alone. */
  alone: ComputedRef<boolean>
  /** Leaving asks: the edits are not kept. */
  asks: ComputedRef<boolean>
  /** The key the form is drawn by. */
  drawn: Ref<number>
  /** The form was begun from what the page read. */
  begun: () => void
  /** "Continue". */
  resume: () => void
  /** "Discard", once the draft is gone. */
  discard: () => void
  /** "Cancel" and Escape: closes, after the question where the form holds edits that no save has stored. False when the answer was no. */
  cancel: (close: () => unknown) => boolean
  /** "Read them again": reads, after the question where the form holds edits that are not kept. On a no the page stays as it is. */
  readAgain: (reread: () => Promise<unknown>) => Promise<void>
  /** What the form holds, taken as a save is pressed. */
  sending: () => Sent<HeldForm<T>>
  /** A save of `sent` was stored: leaving then asks nothing, unless the page stays or is open for another thing by now. */
  saved: (sent: Sent<unknown>) => void
  /** The page goes on by itself: leaving asks nothing until the form begins again. */
  leave: () => void
}

/** Keeps a form's edits, offers them, and asks before they are lost. The form's page calls `begun` each time it fills the form from what it read. */
export function useKeptForm<T>(keeping: FormKeeping<T>): KeptForm<T> {
  const unsent = ref<Unsent>(new Map())
  const drawn = ref(0)
  /** The id the form was last begun for. */
  const begunFor = ref<string | null>(null)
  let going = false
  /** What the last save stored of the form, until the form begins again. */
  let stored: unknown = null
  /** False from a reading until its form is drawn: an edit that goes meanwhile goes by the reading. */
  let settled = false
  let round = 0
  let reading = false

  provideUnsent(unsent, pagePath(keeping.ids))

  const held = computed((was: HeldForm<T> | null | undefined): HeldForm<T> | null => {
    if (keeping.id() === null || (same(keeping.opened(), keeping.now()) && unsent.value.size === 0)) {
      return null
    }

    const now = clone({ form: keeping.now(), unsent: [...unsent.value] })

    return was && same(was, now) ? was : now
  })
  const mayChange = (): boolean => keeping.mayChange?.() !== false

  const kept = useKept<HeldForm<T>>({
    place: keeping.place,
    id: keeping.id,
    shape: keeping.shape,
    name: () => keeping.name() ?? KEPT.newThing(keeping.place),
    of: keeping.of,
    to: keeping.to,
    against: keeping.against,
    held: () => held.value,
    mine: () => settled && begunFor.value === keeping.id() && keeping.state() === 'ready' && mayChange(),
  })

  const asking = (): boolean => held.value !== null && mayChange() && kept.asks()

  useLeaving(() => (!going && asking() ? keeping.question : null))

  function settle(): void {
    const mine = ++round

    settled = false
    // The first tick is there for a change that has not asked for a drawing yet, the second for that drawing.
    void nextTick(() => nextTick()).then(() => {
      settled ||= mine === round
    })
  }

  // A page may be ready after its form was begun: its boxes are drawn only then.
  watch(
    () => keeping.state() === 'ready',
    () => settle(),
    { flush: 'sync' },
  )

  /** Boxes drawn anew take up the texts of a map of their own; those drawn before let go of theirs. */
  function redraw(texts: Unsent): void {
    unsent.value = texts
    drawn.value++
    keeping.redrawn?.()
  }

  /** The pressed button goes with its line. */
  function answered(): void {
    if (keeping.focus === undefined) {
      void focusHeading()
    } else {
      keeping.focus()
    }
  }

  const line = computed(() => {
    const entry = kept.found.value
    const state = keeping.state()

    if (entry === null || state === 'loading' || state === 'failed' || (state === 'ready' && begunFor.value !== keeping.id())) {
      return null
    }

    return {
      entry,
      offer: offered(entry, { shape: keeping.shape, exists: state !== 'missing', mayChange: state !== 'forbidden' && mayChange(), against: keeping.against() }),
    }
  })

  return {
    place: keeping.place,
    kept,
    held,
    line,
    lineSays: computed(() => keeping.state() !== 'ready' && line.value !== null && standsForPage(line.value.offer)),
    waits: computed(() => !kept.answered.value),
    alone: computed(() => kept.found.value !== null && isNewDraft(kept.found.value)),
    asks: computed(() => {
      // What another tab did changes the answer too, and `asks` reads it from no ref.
      void kept.elsewhere.value

      return asking()
    }),
    drawn,
    begun: () => {
      going = false
      stored = null
      begunFor.value = keeping.id()
      settle()
      redraw(new Map())
      kept.again()
    },
    resume: () => {
      const back = kept.take()

      redraw(new Map(back.unsent))
      keeping.put(back.form)

      // What was kept may be what is stored by now.
      if (held.value === null) {
        kept.drop()
      }

      answered()
    },
    discard: answered,
    cancel: (close) => {
      if (held.value !== null && same(held.value, stored)) {
        // What the form holds is stored; a draft that waits for an answer is another tab's.
        if (kept.answered.value) {
          kept.drop()
        }
      } else if (held.value !== null && !kept.giveUp()) {
        return false
      }

      going = true
      close()

      return true
    },
    readAgain: async (reread) => {
      if (reading) {
        return
      }

      kept.flush()

      if (asking() && !givenUp(kept.written())) {
        return
      }

      reading = true

      try {
        await reread()
      } finally {
        reading = false
      }
    },
    sending: kept.sending,
    saved: (sent) => {
      kept.saved(sent)

      if (sent.id === keeping.id()) {
        going = keeping.stays !== true
        stored = sent.held
      }
    },
    leave: () => {
      going = true
    },
  }
}
