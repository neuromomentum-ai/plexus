<script setup lang="ts">
import { wrapClass } from '../style'
import { ref, useId } from 'vue'
import { remove } from '../api'
import { deleteBody, deleteFailure, deleteOutcome, deletePath, deleteQuestion, WRITE, type DeleteTarget } from '../knowledge/write'
import { useModal } from './modal'
import { useDialogRun } from './dialogRun'
import DialogAlert from './DialogAlert.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './cancelButton'
import DialogForm from './DialogForm.vue'

/**
 * The question before a base of the library, or one of its documents, is deleted. `open()` takes what is deleted and
 * the stamp the page read; the focus starts on Cancel. While the request is in flight Cancel and Escape do nothing.
 * A delete (or a 404) says `deleted`; a stale refusal offers "Read it again", which says `reread`.
 */
const emit = defineEmits<{ deleted: [target: DeleteTarget]; reread: [] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { busy, dismiss } = modal
const { foot, cancelButton } = useDialogFoot()
const { alert, alertBox, run } = useDialogRun(modal)
const stale = ref(false)
const target = ref<DeleteTarget>({ kind: 'base', name: '', documents: 0, versions: 0, stamp: null })
const words = ref(deleteQuestion(target.value))

async function open(what: DeleteTarget): Promise<void> {
  target.value = what
  words.value = deleteQuestion(what)
  alert.value = null
  stale.value = false
  await modal.show(cancelButton)
}

/** After a stale refusal: the dialog closes, giving the focus back, and the page reads what it shows again. */
function readAgain(): void {
  modal.readAgain(() => emit('reread'))
}

async function submit(): Promise<void> {
  await run(
    async () => {
      stale.value = false
      let outcome: ReturnType<typeof deleteOutcome>

      try {
        const at = target.value

        outcome = deleteOutcome(200, await remove<unknown>(deletePath(at), deleteBody(at)))
      } catch (error) {
        outcome = deleteFailure(error)
      }

      stale.value = outcome.stale

      return { done: outcome.deleted, alert: outcome.alert }
    },
    () => emit('deleted', target.value),
  )
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="delete-knowledge"
    :labelled-by="`${ids}-heading`"
    :described-by="`${ids}-text`"
  >
    <DialogForm :ids="ids" :heading="words.heading" wrap @submit="submit">
      <p :id="`${ids}-text`" class="m-0" :class="wrapClass">{{ words.text }}</p>

      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot ref="foot" :cancel="WRITE.cancel" :disabled="busy" @cancel="dismiss">
        <button v-if="stale" type="button" class="primary-action h-8 px-3 font-semibold" @click="readAgain">{{ WRITE.readAgain }}</button>
        <button v-else type="submit" :aria-disabled="busy ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface">
          {{ busy ? WRITE.deleting : words.button }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
