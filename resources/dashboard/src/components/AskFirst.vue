<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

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
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { dialog, shown, busy } = modal
const keepButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const alert = ref<string | null>(null)
const words = ref<AskWords>({ heading: '', text: '', button: '', keep: '' })
let send: AskSend | null = null

async function open(asked: AskWords, sending: AskSend): Promise<void> {
  words.value = asked
  send = sending
  alert.value = null
  await modal.show(() => keepButton.value)
}

const keep = modal.dismiss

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
    modal.leave()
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
    class="ask-first"
    :class="[DIALOG_CLASS, DIALOG_WIDTH]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="`${ids}-text`"
    @cancel="modal.cancel"
    @close="modal.closed"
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
