import { nextTick, ref, type Ref } from 'vue'

/** What every modal dialog of the dashboard is, but its width and its own class word: centred, as high as the window allows less 1rem each side, scrolling inside when taller. */
export const DIALOG_CLASS = 'm-auto box-border max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]'
/** The width of most: the window less 1rem each side, up to 480 px. */
export const DIALOG_WIDTH = 'w-[min(calc(100vw-2rem),480px)]'
/** The width of the wider two, MakeToken's and a schedule's form: up to 496 px. */
export const DIALOG_WIDTH_WIDE = 'w-[min(calc(100vw-2rem),496px)]'

export interface ModalOptions {
  /** Escape and Cancel do nothing while this holds. Default: while busy. */
  stays?: () => boolean
  /** A closing a browser lets through (a second Escape) is undone while this holds. Default: while busy. */
  reopens?: () => boolean
  /** Said when an Escape is held or a closing undone (MakeToken's `onlyNow`). */
  held?: () => void
  /** Escape when the dialog does not stay: the dialog's own question, which may keep it with `event.preventDefault()` (ScheduleForm). */
  escape?: (event: Event) => void
  /** Run as the dialog closes for good, before `shown` is false and the focus is given back: what an opening must not outlive. */
  closing?: () => void
  /** The dialog closed for good and what opened it has left the page. */
  gone?: () => void
}

export interface Modal {
  dialog: Ref<HTMLDialogElement | null>
  /** The contents exist only while the dialog is open. */
  shown: Ref<boolean>
  busy: Ref<boolean>
  /** Opens it: remembers `from` (by default what has the focus now) to give the focus back to, sets busy false and shown true, waits a tick, calls showModal() and focuses what `first` gives. */
  show(first: () => { focus(): void } | null | undefined, from?: Element | null): Promise<void>
  /** The dialog's `@cancel`. */
  cancel(event: Event): void
  /** The dialog's `@close`. */
  closed(): void
  /** Cancel, Keep, "Read it again": closes it and gives the focus back, unless it stays. */
  dismiss(): void
  /** After a refusal that only reading mends, and unless busy: calls `read` to ask the page to read again, then dismisses. */
  readAgain(read: () => void): void
  /** Closes it and gives no focus back: the page moves the focus (done, followed, left). Whatever it is doing. */
  leave(): void
  /** Closes it and gives the focus back, whatever it is doing (a success that returns the focus; a dialog's own Cancel). */
  close(): void
}

/**
 * The opening, closing and focus of a modal dialog, written once. The component keeps its contents and resets them before
 * `show()`; it draws its dialog with `<ModalDialog :modal="modal">`.
 */
export function useModal(options: ModalOptions = {}): Modal {
  const dialog = ref<HTMLDialogElement | null>(null)
  const shown = ref(false)
  const busy = ref(false)
  const stays = options.stays ?? (() => busy.value)
  const reopens = options.reopens ?? (() => busy.value)
  let opener: Element | null = null
  // A closing asked by leave() or close() of an open dialog, which no `reopens` undoes. A dialog that is not open hears no
  // closing, so nothing would clear it before the next opening.
  let forced = false

  async function show(first: () => { focus(): void } | null | undefined, from: Element | null = document.activeElement): Promise<void> {
    opener = from
    forced = false
    busy.value = false
    shown.value = true
    await nextTick()
    dialog.value?.showModal()
    first()?.focus()
  }

  function cancel(event: Event): void {
    // Escape while the request is in flight: the answer decides what happens next.
    if (stays()) {
      event.preventDefault()
      options.held?.()

      return
    }

    options.escape?.(event)
  }

  function closed(): void {
    // The event of a closing comes a moment after it: a dialog opened again meanwhile is open now, and has nothing to do.
    if (dialog.value?.open === true) {
      return
    }

    if (!forced && reopens()) {
      options.held?.()
      // A browser that lets a second Escape through: the dialog is held open until the answer comes.
      dialog.value?.showModal()

      return
    }

    forced = false
    options.closing?.()
    shown.value = false

    if (opener instanceof HTMLElement && opener.isConnected) {
      opener.focus()
    } else if (opener !== null) {
      options.gone?.()
    }

    opener = null
  }

  function dismiss(): void {
    if (!stays()) {
      dialog.value?.close()
    }
  }

  function readAgain(read: () => void): void {
    if (!busy.value) {
      read()
      dismiss()
    }
  }

  function leave(): void {
    opener = null

    if (dialog.value?.open === true) {
      forced = true
    }

    dialog.value?.close()
  }

  function close(): void {
    if (dialog.value?.open === true) {
      forced = true
    }

    dialog.value?.close()
  }

  return { dialog, shown, busy, show, cancel, closed, dismiss, readAgain, leave, close }
}
