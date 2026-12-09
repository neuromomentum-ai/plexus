<script setup lang="ts">
import { nextTick, ref, useId } from 'vue'
import { remove } from '../api'
import { deleteBody, deleteFailure, deleteOutcome, deletePath, deleteQuestion, WRITE, type DeleteTarget } from '../knowledge/write'

/**
 * The question before a base of the library, or one of its documents, is deleted, in the pattern DeleteSkill has. `open()`
 * takes what is deleted (a base with how many documents and versions it has, a document with its id and its base) and the
 * stamp the page read of it, which the delete sends; the focus starts on Cancel. While the request is in flight Cancel and
 * Escape do nothing, so a delete is never lost to a dismissed dialog. A refusal is said inside and the dialog stays; a
 * delete closes it and says `deleted` (the answer carries no base: the page reads what it shows again), and the page moves
 * the focus where it goes on (the dialog gives none back). What
 * another deleted meanwhile (a 404) counts as deleted. A delete refused as stale offers "Read it again" in place of the
 * delete: it closes the dialog, giving the focus back, and says `reread`, and the page reads what it shows again.
 */
const emit = defineEmits<{ deleted: [target: DeleteTarget]; reread: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const cancelButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const shown = ref(false)
const busy = ref(false)
const alert = ref<string | null>(null)
const stale = ref(false)
const target = ref<DeleteTarget>({ kind: 'base', name: '', documents: 0, versions: 0, stamp: null })
const words = ref(deleteQuestion(target.value))
let opener: Element | null = null

async function open(what: DeleteTarget): Promise<void> {
  opener = document.activeElement
  target.value = what
  words.value = deleteQuestion(what)
  busy.value = false
  alert.value = null
  stale.value = false
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  cancelButton.value?.focus()
}

function cancel(event: Event): void {
  // Escape while the request is in flight: the answer decides what happens next.
  if (busy.value) {
    event.preventDefault()
  }
}

function closed(): void {
  // The event of a closing comes a moment after it: a dialog opened again meanwhile is open now, and has nothing to do.
  if (dialog.value?.open === true) {
    return
  }

  if (busy.value) {
    // A browser that lets a second Escape through: the dialog is held open until the answer comes.
    dialog.value?.showModal()

    return
  }

  shown.value = false

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  }

  opener = null
}

function dismiss(): void {
  if (!busy.value) {
    dialog.value?.close()
  }
}

/** After a stale refusal: the dialog closes, giving the focus back, and the page reads what it shows again. */
function readAgain(): void {
  if (!busy.value) {
    emit('reread')
    dialog.value?.close()
  }
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  alert.value = null
  stale.value = false
  let outcome: ReturnType<typeof deleteOutcome>

  try {
    const at = target.value

    outcome = deleteOutcome(200, await remove<unknown>(deletePath(at), deleteBody(at)))
  } catch (error) {
    outcome = deleteFailure(error)
  }

  busy.value = false

  if (outcome.deleted) {
    opener = null
    dialog.value?.close()
    emit('deleted', target.value)

    return
  }

  alert.value = outcome.alert
  stale.value = outcome.stale
  await nextTick()
  alertBox.value?.focus()
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="delete-knowledge m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="`${ids}-text`"
    @cancel="cancel"
    @close="closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ words.heading }}</h2>
      <p :id="`${ids}-text`" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ words.text }}</p>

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
        <button v-if="stale" type="button" class="primary-action h-8 px-3 font-semibold" @click="readAgain">{{ WRITE.readAgain }}</button>
        <button v-else type="submit" :aria-disabled="busy ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface">
          {{ busy ? WRITE.deleting : words.button }}
        </button>
      </div>
    </form>
  </dialog>
</template>
