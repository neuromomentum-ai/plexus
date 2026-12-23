<script setup lang="ts">
import { wrapClass } from '../style'
import { ref, useId } from 'vue'
import { failureOf, remove } from '../api'
import { deleteBody, deleteOutcome, deleteQuestion, WRITE } from '../skills/write'
import { useModal } from './modal'
import { useDialogRun } from './dialogRun'
import DialogAlert from './DialogAlert.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './cancelButton'
import DialogForm from './DialogForm.vue'

/**
 * The question before a skill of the library is deleted. `open()` takes the name and how many versions hold it; the
 * focus starts on Cancel. While the request is in flight Cancel and Escape do nothing. A refusal is said inside; a
 * delete (or a 404) closes it and says `deleted`.
 */
const emit = defineEmits<{ deleted: [name: string] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { busy, dismiss } = modal
const { foot, cancelButton } = useDialogFoot()
const { alert, alertBox, run } = useDialogRun(modal)
const target = ref<{ name: string; versions: number | null; id: number | null }>({ name: '', versions: 0, id: null })
const words = ref(deleteQuestion('', 0))

/** `versions` is how many versions hold the skill; null for a row a file hides, of which nothing is counted. `id` is the row's id as the page read it, sent with the delete. */
async function open(name: string, versions: number | null, id: number | null = null): Promise<void> {
  target.value = { name, versions, id }
  words.value = deleteQuestion(name, versions)
  alert.value = null
  await modal.show(cancelButton)
}

async function submit(): Promise<void> {
  await run(
    async () => {
      let outcome: ReturnType<typeof deleteOutcome>

      try {
        outcome = deleteOutcome(200, await remove(`skills/${encodeURIComponent(target.value.name)}`, deleteBody(target.value.id)))
      } catch (error) {
        const fault = failureOf(error)
        outcome = deleteOutcome(fault.status, fault.body)
      }

      return { done: outcome.deleted, alert: outcome.alert }
    },
    () => emit('deleted', target.value.name),
  )
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="delete-skill"
    :labelled-by="`${ids}-heading`"
    :described-by="`${ids}-text`"
  >
    <DialogForm :ids="ids" :heading="words.heading" wrap @submit="submit">
      <p :id="`${ids}-text`" class="m-0" :class="wrapClass">{{ words.held }} {{ words.after }}</p>

      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot ref="foot" :cancel="WRITE.cancel" :disabled="busy" @cancel="dismiss">
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface">
          {{ busy ? WRITE.deleting : WRITE.deleteSkill }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
