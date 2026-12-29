import { nextTick, ref, watch } from 'vue'
import { useSay } from './knowledge/write'
import { focusFell, focusHeading } from './navigation'

/** What a list of rows gives of itself: the focus on its own box, false when that takes none, and whether it has it. */
interface FocusedList {
  focusList: (how?: FocusOptions) => boolean
  holdsFocus: () => boolean
}

interface ListPage<Written> {
  list: () => FocusedList | null
  /** What the page read last: a new one draws the list anew. */
  data: () => unknown
  reread: () => Promise<boolean>
  /** Whether something is open that holds the reads: a read is owed when it closes. */
  open: () => boolean
  /** Whether that is open whose closing places the focus; `open` when it is left out. */
  asking?: () => boolean
  /** Where the focus goes after a write, tried in order until one says that it took it: after the alert, before the heading. */
  places: ((written: Written) => boolean)[]
  /** Places a focus that fell when nothing was written. */
  nothingWritten: () => void
  /** Asked of the focused element before a new reading is drawn; what it gives places the focus when the element is gone. */
  vanished: (on: HTMLElement) => () => void
  /** Whether the focus may be placed now: until it may, what was written is kept. */
  mayLand?: () => boolean
  /** Whether the owed read may be made as `open` ends. */
  mayReread?: () => boolean
  /** Whether a new reading leaves the focus alone, as it does after a write until `land`. */
  leaves?: () => boolean
}

/** Gives the focus to the list, or to the page's heading when no list takes it. */
export function focusList(list: Pick<FocusedList, 'focusList'> | null, how?: FocusOptions): void {
  if (list?.focusList(how) !== true) {
    void focusHeading()
  }
}

/** The keyboard's focus on a page of one list, through its writes and each new reading, and the line of what was done last. */
export function useKeptFocus<Written>(page: ListPage<Written>) {
  /** What was done last, said in a line of the page's own. */
  const said = ref<string | null>(null)
  const alertBox = ref<HTMLElement | null>(null)
  /** The button pressed for what is being done. */
  let pressed: Element | null = null
  /** What a write that has been answered was of, until land() has placed the focus. */
  let written: Written | null = null
  /** Whether a read is to be made when what is open closes. */
  let owed = false

  /** Remembers what has the focus as what was pressed. */
  function press(): void {
    pressed = document.activeElement
  }

  /** Reads again after a write, for land() to place the focus by. */
  function readWritten(of: Written): Promise<boolean> {
    written = of
    owed = false

    return page.reread()
  }

  /** The question stands with a refusal: it is as if nothing had been pressed. */
  function refused(): void {
    written = null
    owed = true
  }

  /** The list has the focus since a width hid what was pressed, not since the reader pressed the list. */
  const handed = (): boolean => page.list()?.holdsFocus() === true && pressed?.getClientRects().length === 0

  /**
   * After a write, of `of` or of what was read again for, the focus goes to the alert, or the first of the page's places,
   * or the heading, unless the reader has gone on. With nothing written only a focus that fell is placed.
   */
  async function land(of?: Written): Promise<void> {
    written = of ?? written
    await nextTick()

    if (page.mayLand?.() === false) {
      return
    }

    const now = written
    written = null

    if (!focusFell() && document.activeElement !== pressed && !handed()) {
      return
    }

    if (now === null) {
      if (focusFell()) {
        page.nothingWritten()
      }
    } else if (alertBox.value !== null) {
      alertBox.value.focus()
    } else if (!page.places.some((place) => place(now))) {
      void focusHeading()
    }
  }

  watch(page.open, (is) => {
    if (is) {
      owed = true
    } else if (owed && page.mayReread?.() !== false) {
      void page.reread()
    }
  })

  watch(page.asking ?? page.open, (is) => {
    if (!is) {
      void land()
    }
  })

  // A new reading that moves what has the focus gives it back; one that takes it away has the page place it.
  watch(page.data, async () => {
    const on = document.activeElement

    if (page.leaves?.() === true || written !== null || !(on instanceof HTMLElement) || on === document.body) {
      return
    }

    const place = page.vanished(on)
    await nextTick()

    if (!focusFell()) {
      return
    }

    if (on.isConnected) {
      on.focus({ preventScroll: true })
    } else {
      place()
    }
  })

  return { said, say: useSay(said), alertBox, press, readWritten, refused, land }
}
