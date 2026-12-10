<script setup lang="ts">
import { nextTick, ref, useId } from 'vue'
import { ApiError, post } from '../api'
import { STOP_LIMIT_MS } from '../evaluation'

const NO_ANSWER = 'No answer came: the evaluation may have been stopped. This page reads it again.'

/**
 * The dialog that stops an evaluation being played, for the evaluation's page. `open()` takes the evaluation's id.
 * It emits `sending` with the evaluation's id as the request is sent, and every way out of it is told to the page: while
 * the request is in flight Cancel and Escape do nothing, so a stop is never lost to a dismissed dialog. The request is
 * given up after `STOP_LIMIT_MS`: a server that never answers does not hold the dialog and the page for good. On a stop
 * the dialog closes and emits `stopped` with the reason the server gives and the id of the evaluation stopped; a
 * refusal, or a request that got no answer, is said inside, as an alert, the dialog stays, and `refused` lets the page
 * read again what it shows behind (a request given up on may have been made, and that read finds it). Closed after that,
 * when the page has taken away the button that opened it, it emits `gone`, for the page to put the focus somewhere.
 */
const emit = defineEmits<{ sending: [evaluation: number]; stopped: [reason: string | null, evaluation: number]; refused: []; gone: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const cancelButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const shown = ref(false)
const busy = ref(false)
const refusal = ref<string | null>(null)
const id = ref(0)
let opener: Element | null = null

async function open(evaluation: number): Promise<void> {
  opener = document.activeElement
  id.value = evaluation
  busy.value = false
  refusal.value = null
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
  // The event of a closing comes a moment after it: a dialog opened again meanwhile is open now.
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
  } else if (opener !== null) {
    emit('gone')
  }

  opener = null
}

function dismiss(): void {
  if (!busy.value) {
    dialog.value?.close()
  }
}

/** Why a stop was refused, in the page's words; a 409 says it in the server's own sentence. */
function refusalOf(error: unknown): string {
  const status = error instanceof ApiError ? error.status : 0
  const message = error instanceof ApiError ? (error.body as { message?: unknown } | null)?.message : undefined

  if (status === 409 && typeof message === 'string' && message !== '') {
    return message
  }

  if (status === 401 || status === 419) {
    return 'Your session has ended: reload the page to stop the evaluation.'
  }

  if (status === 403) {
    return 'You may not stop an evaluation.'
  }

  return 'The evaluation could not be stopped.'
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  refusal.value = null
  // The page keeps quiet of the evaluation's end from here: the stop's reason, or what the page reads after a refusal, says it.
  emit('sending', id.value)

  // A timer and a controller of its own, not `AbortSignal.timeout`: the timer is the page's, so a test's clock runs it.
  const controller = new AbortController()
  const limit = setTimeout(() => controller.abort(), STOP_LIMIT_MS)

  try {
    const answer = await post<{ evaluation: { id: number; status: string; ended_because: string | null } }>(`evaluations/${id.value}/stop`, {}, controller.signal)

    busy.value = false
    // The page moves focus to its heading once it has read again; the button that opened the dialog is gone by then.
    opener = null
    dialog.value?.close()
    emit('stopped', answer.evaluation.ended_because ?? null, id.value)
  } catch (error) {
    busy.value = false
    refusal.value = controller.signal.aborted ? NO_ANSWER : refusalOf(error)
    emit('refused')
    await nextTick()
    alertBox.value?.focus()
  } finally {
    clearTimeout(limit)
  }
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="stop-evaluation m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    @cancel="cancel"
    @close="closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">Stop evaluation {{ id }}?</h2>
      <p class="m-0 min-w-0">What it has played stays, and what is missing can be replayed.</p>

      <p v-if="refusal !== null" ref="alertBox" role="alert" tabindex="-1" class="m-0 min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">
        {{ refusal }}
      </p>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          ref="cancelButton"
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          Cancel
        </button>
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface"
        >
          {{ busy ? 'Stopping…' : 'Stop the evaluation' }}
        </button>
      </div>
    </form>
  </dialog>
</template>
