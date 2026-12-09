<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'

/**
 * The question before a delete, in the pattern DeleteKnowledge has, of any thing. `open()` takes the words (heading, text,
 * the button that does it and the one that keeps) and what it sends: that answers whether it is done, or the sentence to say.
 * The focus starts on the keep button. While the send is in flight both buttons are `aria-disabled` and Escape does nothing,
 * so a delete is never lost to a dismissed dialog. An alert is said inside, focused, and the dialog stays; done closes it and
 * emits `done`, and the page moves the focus where it goes on. Keeping it gives the focus back to what opened it.
 */
export interface AskWords {
  heading: string
  text: string
  button: string
  keep: string
}

export type AskSend = () => Promise<{ done: boolean; alert: string | null }>

const emit = defineEmits<{ done: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const keepButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const shown = ref(false)
const busy = ref(false)
const alert = ref<string | null>(null)
const words = ref<AskWords>({ heading: '', text: '', button: '', keep: '' })
let send: AskSend | null = null
let opener: Element | null = null

async function open(asked: AskWords, sending: AskSend): Promise<void> {
  opener = document.activeElement
  words.value = asked
  send = sending
  busy.value = false
  alert.value = null
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  keepButton.value?.focus()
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

function keep(): void {
  if (!busy.value) {
    dialog.value?.close()
  }
}

async function submit(): Promise<void> {
  if (busy.value || send === null) {
    return
  }

  busy.value = true
  alert.value = null
  let outcome: { done: boolean; alert: string | null }

  try {
    outcome = await send()
  } catch {
    outcome = { done: false, alert: null }
  }

  busy.value = false

  if (outcome.done) {
    opener = null
    dialog.value?.close()
    emit('done')

    return
  }

  alert.value = outcome.alert
  await nextTick()
  alertBox.value?.focus()
}

// `isOpen` holds the page's background reads while the question is open.
defineExpose({ open, isOpen: computed(() => shown.value) })
</script>

<template>
  <dialog
    ref="dialog"
    class="ask-first m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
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
          ref="keepButton"
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="keep"
        >
          {{ words.keep }}
        </button>
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-fail bg-fail px-3 font-semibold text-surface">
          {{ words.button }}
        </button>
      </div>
    </form>
  </dialog>
</template>
