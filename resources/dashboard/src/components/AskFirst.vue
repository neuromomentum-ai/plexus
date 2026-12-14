<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

/**
 * The question before an act that is asked about first. `open()` takes the words and what it sends, which answers whether it is
 * done or the sentence to say. The focus starts on the keep button. While the send is in flight both buttons are
 * `aria-disabled` and Escape does nothing. An alert is said inside; done closes it and emits `done`.
 */
export interface AskWords {
  heading: string
  /** A part with `code` is drawn in the mono face. */
  text: string | readonly (string | { code: string })[]
  button: string
  keep: string
  /** `primary` draws the act in ink; without it the act is the red of a delete. */
  tone?: 'primary'
}

/** `closed` runs once the question has closed as done: the page behind an open one is inert, and what is said there may not be heard. */
export type AskSend = () => Promise<{ done: boolean; alert: string | null; closed?: () => void }>

/** `gone`: it was closed with no answer, and the button that opened it has left the page meanwhile. */
const emit = defineEmits<{ done: []; gone: [] }>()

const ids = useId()
const modal = useModal({ gone: () => emit('gone') })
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

const parts = computed(() => (typeof words.value.text === 'string' ? [words.value.text] : words.value.text))

const keep = modal.dismiss

/** Closes the question for a page that goes on to something else: whatever its send answers is dropped. */
function leave(): void {
  send = null
  modal.leave()
}

async function submit(): Promise<void> {
  if (busy.value || send === null) {
    return
  }

  busy.value = true
  alert.value = null
  const sending = send
  let outcome: Awaited<ReturnType<AskSend>>

  try {
    outcome = await sending()
  } catch {
    outcome = { done: false, alert: null }
  }

  // The page left the question meanwhile, and may have opened another.
  if (send !== sending) {
    return
  }

  busy.value = false

  if (outcome.done) {
    modal.leave()
    outcome.closed?.()
    emit('done')

    return
  }

  alert.value = outcome.alert
  await nextTick()
  alertBox.value?.focus()
}

// `isOpen` holds the page's background reads while the question is open.
defineExpose({ open, leave, isOpen: computed(() => shown.value) })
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
      <p :id="`${ids}-text`" class="m-0 min-w-0 [overflow-wrap:anywhere]">
        <template v-for="(part, i) in parts" :key="i"
          ><code v-if="typeof part !== 'string'" class="font-mono text-[13px]">{{ part.code }}</code
          ><template v-else>{{ part }}</template></template
        >
      </p>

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
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer px-3 font-semibold"
          :class="words.tone === 'primary' ? 'primary-action' : 'rounded-lg border border-solid border-fail bg-fail text-surface'"
        >
          {{ words.button }}
        </button>
      </div>
    </form>
  </dialog>
</template>
