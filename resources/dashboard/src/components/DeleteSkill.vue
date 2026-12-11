<script setup lang="ts">
import { nextTick, ref, useId } from 'vue'
import { failureOf, remove } from '../api'
import { deleteBody, deleteOutcome, deleteQuestion, WRITE } from '../skills/write'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

/**
 * The question before a skill of the library is deleted, in the pattern ActivateVersion has: used by a skill's page and
 * by the library's row of a skill a file hides. `open()` takes the name and how many versions hold it; the focus starts
 * on Cancel. While the request is in flight Cancel and Escape do nothing, so a delete is never lost to a dismissed
 * dialog. A refusal is said inside and the dialog stays; a delete closes it and says `deleted`, and the page moves the
 * focus where it goes on (the dialog gives none back). A skill another deleted meanwhile (a 404) counts as deleted.
 */
const emit = defineEmits<{ deleted: [name: string] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { dialog, shown, busy, dismiss } = modal
const cancelButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const alert = ref<string | null>(null)
const target = ref<{ name: string; versions: number | null; id: number | null }>({ name: '', versions: 0, id: null })
const words = ref(deleteQuestion('', 0))

/** `versions` is how many versions hold the skill; null for a row a file hides, of which nothing is counted. `id` is the row's id as the page read it, sent with the delete. */
async function open(name: string, versions: number | null, id: number | null = null): Promise<void> {
  target.value = { name, versions, id }
  words.value = deleteQuestion(name, versions)
  alert.value = null
  await modal.show(() => cancelButton.value)
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  alert.value = null
  let outcome: ReturnType<typeof deleteOutcome>

  try {
    outcome = deleteOutcome(200, await remove(`skills/${encodeURIComponent(target.value.name)}`, deleteBody(target.value.id)))
  } catch (error) {
    const fault = failureOf(error)
    outcome = deleteOutcome(fault.status, fault.body)
  }

  busy.value = false

  if (outcome.deleted) {
    modal.leave()
    emit('deleted', target.value.name)

    return
  }

  alert.value = outcome.alert
  await nextTick()
  alertBox.value?.focus()
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="delete-skill"
    :class="[DIALOG_CLASS, DIALOG_WIDTH]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="`${ids}-text`"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ words.heading }}</h2>
      <p :id="`${ids}-text`" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ words.held }} {{ words.after }}</p>

      <div v-if="alert !== null" ref="alertBox" role="alert" tabindex="-1" class="min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">{{ alert }}</div>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          ref="cancelButton"
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          {{ WRITE.cancel }}
        </button>
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface">
          {{ busy ? WRITE.deleting : WRITE.deleteSkill }}
        </button>
      </div>
    </form>
  </dialog>
</template>
