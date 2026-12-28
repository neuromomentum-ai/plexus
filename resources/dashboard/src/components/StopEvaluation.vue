<script setup lang="ts">
import { focusDrawn } from '../navigation'
import { accentButtonClass, wrapClass } from '../style'
import { ref, useId } from 'vue'
import { ApiError, endedWords, messageOf, post, writeRefusal } from '../api'
import { stopLimit } from '../evaluation'
import { useModal } from './modal'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './dialogFoot'
import DialogForm from './DialogForm.vue'

const NO_ANSWER = 'No answer came: the evaluation may have been stopped. This page reads it again.'

/**
 * The dialog that stops an evaluation being played. While the request is in flight Cancel and Escape do nothing, and
 * it is given up after `STOP_LIMIT_MS`. A stop emits `stopped`; a refusal or no answer is said inside as an alert and
 * `refused` has the page read again (a given-up request may have been made). `gone`: the opening button is gone.
 */
const emit = defineEmits<{ sending: [evaluation: number]; stopped: [reason: string | null, evaluation: number]; refused: []; gone: [] }>()

const ids = useId()
const modal = useModal({ gone: () => emit('gone') })
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { busy, dismiss } = modal
const { foot, cancelButton } = useDialogFoot()
const alertBox = ref<HTMLElement | null>(null)
const refusal = ref<string | null>(null)
const id = ref(0)

async function open(evaluation: number): Promise<void> {
  id.value = evaluation
  refusal.value = null
  await modal.show(cancelButton)
}

/** Why a stop was refused, or that no answer came, in the page's words; a 409 says it in the server's own sentence. */
function refusalOf(error: unknown): string {
  const status = error instanceof ApiError ? error.status : 0
  const message = error instanceof ApiError ? messageOf(error.body) : null
  const failed = 'The evaluation could not be stopped.'

  return writeRefusal(status, {
    forbidden: 'You may not stop an evaluation.',
    ended: endedWords('stop the evaluation'),
    stale: message ?? failed,
    failed,
    lost: NO_ANSWER,
  })
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  refusal.value = null
  // The page keeps quiet of the evaluation's end from here: the stop's reason, or what the page reads after a refusal, says it.
  emit('sending', id.value)

  const { controller, end } = stopLimit()

  try {
    const answer = await post<{ evaluation: { id: number; status: string; ended_because: string | null } }>(`evaluations/${id.value}/stop`, {}, controller.signal)
    // Read first: an answer without an evaluation is said below as one that never came, in the dialog still open.
    const reason = answer.evaluation.ended_because ?? null

    busy.value = false
    // The page moves focus to its heading once it has read again; the button that opened the dialog is gone by then.
    modal.leave()
    emit('stopped', reason, id.value)
  } catch (error) {
    busy.value = false
    refusal.value = controller.signal.aborted ? NO_ANSWER : refusalOf(error)
    emit('refused')
    await focusDrawn(alertBox)
  } finally {
    end()
  }
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="stop-evaluation"
    :labelled-by="`${ids}-heading`"
  >
    <DialogForm :ids="ids" :heading="`Stop evaluation ${id}?`" @submit="submit">
      <p class="m-0 min-w-0">What it has played stays, and what is missing can be replayed.</p>

      <p v-if="refusal !== null" ref="alertBox" role="alert" tabindex="-1" class="m-0 text-[13px] text-fail-ink" :class="wrapClass">
        {{ refusal }}
      </p>

      <DialogFoot ref="foot" cancel="Cancel" :disabled="busy" @cancel="dismiss">
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          :class="accentButtonClass"
        >
          {{ busy ? 'Stopping…' : 'Stop the evaluation' }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
