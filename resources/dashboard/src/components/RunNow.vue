<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { failureOf, postKeyed } from '../api'
import { inputOf, type InputMode } from '../runInput'
import { alreadyAfter, creditedWords, introWords, newKey, notStarted, RUN_NOW, runOutcome, spentWords } from '../runNow'
import type { RunNowRead } from '../types'
import RunInput from './RunInput.vue'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

/**
 * The dialog through which a flow's active version is run once on the queue, in the pattern of EvaluateVersion and
 * DeleteKnowledge. `open()` takes what the flow's page read now (the version, whether it calls a model, why nothing can
 * be run, the day's spend), the kind of the flow's trigger and who is credited. It says what is run, the day's spend and
 * who is credited, and takes the input as a text or a JSON object; when nothing can be run it says why in place of the
 * buttons. One press at a time: while the request is in flight both buttons are aria-disabled and Escape does nothing,
 * so a second press sends nothing. Each opening makes one key and sends it as `Idempotency-Key` with every press, then
 * empties it when the dialog closes: a press sent again after a lost answer is told of the run the first one asked for,
 * in a 200, and the dialog says so with a link to that run (and that it did not start, when it is held failed or
 * expired), moving the focus to that line. The key is in no address, no storage, no event and no message. A run asked
 * for closes the dialog and says `asked` with its number; a refusal stays in it. After any failure, and after a 200,
 * it says `failed`, so the page reads again what a run may have changed (the box and the flow's runs): a refusal that
 * takes the button away is read in the box, and a lost answer may have queued a run. The parent only re-reads on it.
 */
const props = defineProps<{ slug: string }>()
const emit = defineEmits<{ asked: [run: number]; failed: [] }>()

const ids = useId()
const modal = useModal({
  closing: () => {
    key = null
    earlier.value = null
    said.value = false
  },
})
// The contents exist only while the dialog is open, so each opening starts from what the page read.
const { dialog, shown, busy, dismiss } = modal
const cancelButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const statusLine = ref<HTMLElement | null>(null)
const input = ref<InstanceType<typeof RunInput> | null>(null)
const read = ref<RunNowRead | null>(null)
const kind = ref<string | null>(null)
const actor = ref<string | null>(null)
const typed = ref<{ mode: InputMode; text: string }>({ mode: 'text', text: '' })
const problem = ref<string | null>(null)
const alert = ref<string | null>(null)
// A press the server refused in a way that takes the button away: it is not drawn again until the dialog is opened anew.
const refusedPress = ref(false)
// The key of this opening, and the run an earlier press of it asked for when a press was told of it; neither outlives the dialog.
let key: string | null = null
const earlier = ref<number | null>(null)
// The held run did not start (failed or expired); the sentence says so.
const held = ref(false)
// The live region of the line about the held run is rendered empty first, so that its text is announced when it is set.
const said = ref(false)

// A problem of the input is said until the input is changed.
watch(typed, () => {
  problem.value = null
})

async function open(what: RunNowRead, flowKind: string | null, who: string | null): Promise<void> {
  read.value = what
  kind.value = flowKind
  actor.value = who
  typed.value = { mode: 'text', text: '' }
  problem.value = null
  alert.value = null
  refusedPress.value = false
  earlier.value = null
  held.value = false
  said.value = false
  key = newKey()
  await modal.show(() => (what.refusal === null ? input.value : cancelButton.value))
}

async function submit(): Promise<void> {
  if (busy.value || read.value === null || read.value.refusal !== null || refusedPress.value || earlier.value !== null || key === null) {
    return
  }

  const given = inputOf(typed.value.mode, typed.value.text)

  if ('problem' in given) {
    problem.value = given.problem

    return
  }

  busy.value = true
  alert.value = null
  let outcome: ReturnType<typeof runOutcome>
  let stopped = false

  try {
    const answer = await postKeyed<unknown>(`flows/${encodeURIComponent(props.slug)}/runs`, given, key)

    outcome = runOutcome(answer.status, answer.body)
    stopped = notStarted(answer.status, answer.body)
  } catch (error) {
    const fault = failureOf(error)
    outcome = runOutcome(fault.status, fault.body)
  }

  busy.value = false

  if (outcome.run !== null && outcome.again) {
    // Told of the run the first press asked for: it is shown as the 202 shows it, a link to it, and nothing more is asked.
    earlier.value = outcome.run
    held.value = stopped
    emit('failed')
    await nextTick()
    said.value = true
    statusLine.value?.focus()

    return
  }

  if (outcome.run !== null) {
    modal.leave()
    emit('asked', outcome.run)

    return
  }

  alert.value = outcome.alert

  if (outcome.refused) {
    refusedPress.value = true
  }

  emit('failed')

  await nextTick()
  alertBox.value?.focus()
}

// `isOpen` keeps the dialog mounted while it is open, whatever the page reads of the ability meanwhile.
defineExpose({ open, isOpen: computed(() => shown.value) })
</script>

<template>
  <dialog
    ref="dialog"
    class="run-now"
    :class="[DIALOG_CLASS, DIALOG_WIDTH]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="`${ids}-intro`"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown && read" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ RUN_NOW.heading(slug) }}</h2>
      <p :id="`${ids}-intro`" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ introWords(read, kind) }}</p>

      <dl class="m-0 flex min-w-0 flex-col gap-2">
        <div class="flex min-w-0 flex-col gap-0.5">
          <dt class="text-[13px] font-medium text-muted">{{ RUN_NOW.spentTerm }}</dt>
          <dd class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ spentWords(read.spent) }}</dd>
        </div>
        <div class="flex min-w-0 flex-col gap-0.5">
          <dt class="text-[13px] font-medium text-muted">{{ RUN_NOW.creditedTerm }}</dt>
          <dd class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ creditedWords(actor) }}</dd>
        </div>
      </dl>

      <RunInput :id="ids" ref="input" v-model="typed" :problem="problem" />

      <p v-if="earlier !== null" ref="statusLine" role="status" tabindex="-1" class="m-0 min-w-0 [overflow-wrap:anywhere]">
        <template v-if="said">{{ RUN_NOW.alreadyBefore }}<RouterLink :to="`/runs/${earlier}`" class="font-medium text-ink underline">run {{ earlier }}</RouterLink>{{ alreadyAfter(held) }}</template>
      </p>

      <div v-if="read.refusal !== null || alert !== null" ref="alertBox" role="alert" tabindex="-1" class="min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">
        {{ read.refusal ?? alert }}
      </div>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          ref="cancelButton"
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          {{ earlier === null ? RUN_NOW.cancel : RUN_NOW.close }}
        </button>
        <button v-if="read.refusal === null && !refusedPress && earlier === null" type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3">
          {{ busy ? RUN_NOW.asking : RUN_NOW.button }}
        </button>
      </div>
    </form>
  </dialog>
</template>
