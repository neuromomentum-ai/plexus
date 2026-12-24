import { ref } from 'vue'
import { focusDrawn } from '../navigation'
import type { Modal } from './modal'
import type DialogAlert from './DialogAlert.vue'

/** What a request of a dialog answers: whether it is done, else the sentence to say. */
export interface DialogAnswer {
  done: boolean
  alert: string | null
}

/**
 * The run of a dialog's one request: busy while it is in flight, the alert of a refusal drawn and focused, the dialog left
 * when done. `alertBox` is the template ref of the `DialogAlert`.
 */
export function useDialogRun(modal: Pick<Modal, 'busy' | 'leave'>) {
  const alertBox = ref<InstanceType<typeof DialogAlert> | null>(null)
  const alert = ref<string | null>(null)

  async function run(send: () => Promise<DialogAnswer>, done: () => void): Promise<void> {
    if (modal.busy.value) {
      return
    }

    modal.busy.value = true
    alert.value = null
    let answer: DialogAnswer

    try {
      answer = await send()
    } finally {
      modal.busy.value = false
    }

    if (answer.done) {
      modal.leave()
      done()

      return
    }

    alert.value = answer.alert
    await focusDrawn(alertBox)
  }

  return { alert, alertBox, run }
}
