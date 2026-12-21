import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal, type Modal, type ModalOptions } from './modal'
import askFirst from './AskFirst.vue?raw'
import deleteSkill from './DeleteSkill.vue?raw'
import deleteKnowledge from './DeleteKnowledge.vue?raw'
import renameKnowledge from './RenameKnowledge.vue?raw'
import activateVersion from './ActivateVersion.vue?raw'
import importFlow from './ImportFlow.vue?raw'
import newFlow from './NewFlow.vue?raw'
import uploadFiles from './UploadFiles.vue?raw'
import addModel from './AddModel.vue?raw'
import makeToken from './MakeToken.vue?raw'
import scheduleForm from './ScheduleForm.vue?raw'
import runNow from './RunNow.vue?raw'
import evaluateVersion from './EvaluateVersion.vue?raw'
import overrulePlay from './OverrulePlay.vue?raw'
import stopEvaluation from './StopEvaluation.vue?raw'
import pasteSchema from './fields/PasteSchema.vue?raw'

/** The dialogs that open and close by useModal(), with their class words. */
const MIGRATED: [string, string, string][] = [
  ['AskFirst', askFirst, 'ask-first'],
  ['DeleteSkill', deleteSkill, 'delete-skill'],
  ['DeleteKnowledge', deleteKnowledge, 'delete-knowledge'],
  ['RenameKnowledge', renameKnowledge, 'rename-knowledge'],
  ['ActivateVersion', activateVersion, 'activate-version'],
  ['ImportFlow', importFlow, 'import-flow'],
  ['NewFlow', newFlow, 'new-flow'],
  ['UploadFiles', uploadFiles, 'upload-files'],
  ['MakeToken', makeToken, 'make-token'],
  ['ScheduleForm', scheduleForm, 'schedule-form'],
  ['RunNow', runNow, 'run-now'],
  ['EvaluateVersion', evaluateVersion, 'evaluate-version'],
  ['StopEvaluation', stopEvaluation, 'stop-evaluation'],
  // Fails without: the dialog that reads a pasted schema opened and closed by useModal(), with its class word.
  ['PasteSchema', pasteSchema, 'paste-schema'],
]

// jsdom may lack the dialog's methods: a closing is heard as the browser says it, by a `close` event, and only of a dialog that is open.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  if (!this.hasAttribute('open')) {
    return
  }

  this.removeAttribute('open')
  this.dispatchEvent(new Event('close'))
}

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** Mounts a dialog that uses `useModal(options)` beside the button that opens it, and gives the focus to that button. */
function mounted(options?: ModalOptions) {
  const root = document.createElement('div')
  document.body.append(root)
  const first = ref<HTMLButtonElement | null>(null)
  let modal: Modal | null = null
  app = createApp({
    setup() {
      const made = useModal(options)
      modal = made

      return () => [
        h('button', { type: 'button', class: 'opener' }, 'Open'),
        h('dialog', { ref: made.dialog, onCancel: made.cancel, onClose: made.closed }, made.shown.value ? [h('button', { ref: first }, 'Cancel')] : []),
      ]
    },
  })
  app.mount(root)
  const opener = root.querySelector<HTMLButtonElement>('button.opener')!
  opener.focus()

  return { modal: modal!, opener, first, dialog: root.querySelector('dialog')! }
}

function escape(dialog: HTMLDialogElement): Event {
  const event = new Event('cancel', { cancelable: true })
  dialog.dispatchEvent(event)

  return event
}

describe('useModal', () => {
  it('opens the dialog with the focus on the first, busy false, and gives the focus back to the opener on a dismiss', async () => {
    // Fails without: show() and dismiss() of modal.ts.
    const { modal, opener, first, dialog } = mounted()
    modal.busy.value = true

    await modal.show(() => first.value)

    expect(dialog.open).toBe(true)
    expect(modal.shown.value).toBe(true)
    expect(modal.busy.value).toBe(false)
    expect(document.activeElement).toBe(first.value)

    modal.dismiss()

    expect(dialog.open).toBe(false)
    expect(modal.shown.value).toBe(false)
    expect(document.activeElement).toBe(opener)
  })

  it('holds the dialog open while busy: Escape, Cancel and a closing let through do nothing, and the focus stays', async () => {
    // Fails without: the default `stays` and `reopens`, while busy.
    const { modal, first, dialog } = mounted()
    await modal.show(() => first.value)
    modal.busy.value = true

    expect(escape(dialog).defaultPrevented).toBe(true)

    modal.dismiss()

    expect(dialog.open).toBe(true)

    dialog.close()

    expect(dialog.open).toBe(true)
    expect(modal.shown.value).toBe(true)
    expect(document.activeElement).toBe(first.value)
  })

  it('leaves with no focus given back, and closes with the focus given back even while busy', async () => {
    // Fails without: leave() forgetting the opener, and close() closing whatever the dialog is doing.
    const { modal, opener, first, dialog } = mounted()
    await modal.show(() => first.value)
    modal.leave()

    expect(dialog.open).toBe(false)
    expect(modal.shown.value).toBe(false)
    expect(document.activeElement).toBe(first.value)

    await modal.show(() => first.value, opener)
    modal.busy.value = true
    modal.close()

    expect(dialog.open).toBe(false)
    expect(modal.shown.value).toBe(false)
    expect(document.activeElement).toBe(opener)
  })

  it('says gone once, and focuses nothing, when the opener left the page before the closing', async () => {
    // Fails without: the opener's `isConnected` check and `gone` of modal.ts.
    const gone = vi.fn()
    const { modal, opener, first } = mounted({ gone })
    await modal.show(() => first.value)
    const focus = vi.spyOn(HTMLElement.prototype, 'focus')
    opener.remove()
    modal.dismiss()

    expect(gone).toHaveBeenCalledTimes(1)
    expect(focus).not.toHaveBeenCalled()
    focus.mockRestore()
  })

  it('does nothing on the event of a closing that comes when the dialog is open again', async () => {
    // Fails without: the `open` check at the top of closed().
    const closing = vi.fn()
    const { modal, first, dialog } = mounted({ closing })
    await modal.show(() => first.value)
    dialog.dispatchEvent(new Event('close'))

    expect(closing).not.toHaveBeenCalled()
    expect(modal.shown.value).toBe(true)
    expect(dialog.open).toBe(true)
  })

  it('holds Escape but lets a closing through when it stays and does not reopen, and says held each time it holds', async () => {
    // Fails without: `stays`, `reopens`, `held`, `escape` and `closing` heard as ModalOptions says (EvaluateVersion after a start).
    const held = vi.fn()
    const escaped = vi.fn()
    const shownAtClosing: boolean[] = []
    let shown = () => false
    const { modal, first, dialog } = mounted({ stays: () => true, reopens: () => false, held, escape: escaped, closing: () => shownAtClosing.push(shown()) })
    shown = () => modal.shown.value
    await modal.show(() => first.value)

    expect(escape(dialog).defaultPrevented).toBe(true)
    expect(held).toHaveBeenCalledTimes(1)
    expect(escaped).not.toHaveBeenCalled()

    dialog.close()

    expect(dialog.open).toBe(false)
    expect(shownAtClosing).toEqual([true])
    expect(modal.shown.value).toBe(false)
  })

  it('says held on a closing undone, and asks escape only when it does not stay', async () => {
    // Fails without: `held` in closed() and `escape` in cancel() of modal.ts.
    const held = vi.fn()
    const escaped = vi.fn()
    let staying = false
    const { modal, first, dialog } = mounted({ stays: () => staying, reopens: () => true, held, escape: escaped })
    await modal.show(() => first.value)
    const event = escape(dialog)

    expect(escaped).toHaveBeenCalledWith(event)
    expect(held).not.toHaveBeenCalled()

    dialog.close()

    expect(dialog.open).toBe(true)
    expect(held).toHaveBeenCalledTimes(1)

    staying = true
    escape(dialog)

    expect(escaped).toHaveBeenCalledTimes(1)
    expect(held).toHaveBeenCalledTimes(2)
  })

  it('does not remember a leave() asked before the dialog is open: a closing let through while busy is undone', async () => {
    // Fails without: `forced` set only for a dialog that is open, in leave() and close() of modal.ts.
    const { modal, first, dialog } = mounted()
    const showing = modal.show(() => first.value)
    modal.leave()
    await showing
    modal.busy.value = true
    dialog.removeAttribute('open')
    dialog.dispatchEvent(new Event('close'))

    expect(dialog.open).toBe(true)
    expect(modal.shown.value).toBe(true)
  })

  it('gives the focus back to `from`, not to what had it when show was called', async () => {
    // Fails without: the `from` of show().
    const { modal, opener, first } = mounted()
    const other = document.createElement('button')
    document.body.append(other)
    await modal.show(() => first.value, other)
    modal.dismiss()

    expect(document.activeElement).toBe(other)
    expect(document.activeElement).not.toBe(opener)
  })

  it('has one class for every dialog, and the width of most', () => {
    // Fails without: the dialog's own height and scroll; at 375 px a long dialog scrolls inside while the page behind does not.
    expect(DIALOG_CLASS).toBe('m-auto box-border max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]')
    expect(DIALOG_WIDTH).toBe('w-[min(calc(100vw-2rem),480px)]')
  })

  it.each(MIGRATED)('has %s open and close by useModal() and keep its class word', (_, source, word) => {
    // Fails without: the dialog's lifecycle written once; the class word is what the browser specs and the styles may select on.
    expect(source).toContain('useModal(')
    expect(source).toContain('DIALOG_CLASS')
    expect(source).not.toContain('second Escape through')
    expect(source).not.toContain('let opener')
    expect(source).toMatch(new RegExp(`<dialog[^>]*\\sclass="${word}"`))
  })

  it('has AddModel open and close by useModal(), with its own width and the backdrop of the others', () => {
    // Fails without: AddModel's lifecycle written once and DIALOG_CLASS in place of its own class, whose backdrop was 0.45.
    expect(addModel).toContain('useModal(')
    expect(addModel).toContain('DIALOG_CLASS')
    expect(addModel).not.toContain('let opener')
    expect(addModel).toContain('w-[min(calc(100vw-2rem),512px)]')
    expect(addModel).not.toContain('0.45')
  })

  it('has OverrulePlay open and close its withdrawal dialog by useModal(), with no class word and the width of most', () => {
    // Fails without: the withdrawal dialog's lifecycle written once and DIALOG_CLASS with DIALOG_WIDTH in place of its own class.
    expect(overrulePlay).toContain('useModal(')
    expect(overrulePlay).toContain('DIALOG_CLASS')
    expect(overrulePlay).toContain('DIALOG_WIDTH')
    expect(overrulePlay).not.toContain('second Escape through')
    expect(overrulePlay).not.toContain('let opener')
  })

  it('has StopEvaluation keep its own reading of a stop given up on', () => {
    // Fails without: StopEvaluation's own reading of a stop given up on, the branch for an aborted request, kept before any shared reading of a failure.
    expect(stopEvaluation).toContain('signal.aborted')
    expect(stopEvaluation).toContain('STOP_LIMIT_MS')
    expect(stopEvaluation).not.toContain('failureOf(')
  })

  it('has MakeToken say that the token is shown only now from one place, its held option', () => {
    // Fails without: the held Escape and the undone closing say it by the one `held` of useModal, not each by its own line.
    expect(makeToken.split('TOKEN.onlyNow').length - 1).toBe(1)
  })
})
