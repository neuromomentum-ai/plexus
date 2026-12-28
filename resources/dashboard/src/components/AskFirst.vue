<script setup lang="ts">
import { focusDrawn } from '../navigation'
import { monoClass, wrapClass } from '../style'
import { computed, ref, useId } from 'vue'
import { useModal } from './modal'
import DialogAlert from './DialogAlert.vue'
import LineParts from './LineParts.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './dialogFoot'
import DialogForm from './DialogForm.vue'
import SaidLine from './SaidLine.vue'

/**
 * The question before an act that is asked about first. `open()` takes the words and what it sends, which answers whether it is
 * done or the sentence to say. The focus starts on the keep button. While the send is in flight both buttons are
 * `aria-disabled` and Escape does nothing. An alert, and what the send tells of meanwhile, is said inside; done closes it and emits `done`.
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

/**
 * `says` puts a sentence of the wait in the alert's place, null takes it back. `closed` runs once the question has closed as
 * done: the page behind an open one is inert, and what is said there may not be heard.
 */
export type AskSend = (says?: (sentence: string | null) => void) => Promise<{ done: boolean; alert: string | null; closed?: () => void }>

/** `gone`: it was closed with no answer, and the button that opened it has left the page meanwhile. */
const emit = defineEmits<{ done: []; gone: [] }>()

const ids = useId()
const modal = useModal({ gone: () => emit('gone') })
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const { shown, busy } = modal
const { foot, cancelButton } = useDialogFoot()
const alertBox = ref<InstanceType<typeof DialogAlert> | null>(null)
const alert = ref<string | null>(null)
/** What the send in flight waits for, where it tells. */
const reading = ref<string | null>(null)
const words = ref<AskWords>({ heading: '', text: '', button: '', keep: '' })
let send: AskSend | null = null

async function open(asked: AskWords, sending: AskSend): Promise<void> {
  words.value = asked
  send = sending
  alert.value = null
  reading.value = null
  await modal.show(cancelButton)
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
    outcome = await sending((sentence) => {
      if (send === sending) {
        reading.value = sentence
      }
    })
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
  await focusDrawn(alertBox)
}

// `isOpen` holds the page's background reads while the question is open.
defineExpose({ open, leave, isOpen: computed(() => shown.value) })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="ask-first"
    :labelled-by="`${ids}-heading`"
    :described-by="`${ids}-text`"
  >
    <DialogForm :ids="ids" :heading="words.heading" wrap @submit="submit">
      <p :id="`${ids}-text`" class="m-0" :class="wrapClass">
        <LineParts :parts="parts" :code="monoClass" />
      </p>

      <SaidLine :said="null" :reading="reading" />
      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot ref="foot" :cancel="words.keep" :disabled="busy" @cancel="keep">
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer px-3 font-semibold"
          :class="words.tone === 'primary' ? 'primary-action' : 'rounded-lg border border-solid border-fail bg-fail text-surface'"
        >
          {{ words.button }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
