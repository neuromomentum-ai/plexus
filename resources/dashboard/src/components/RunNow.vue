<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { failureOf, postKeyed } from '../api'
import { inputOf } from '../runInput'
import { changedPaths, formFieldsOf, inputFrom, stateFrom, untouchedAsRead, type FormState } from '../runInputForm'
import { alreadyAfter, creditedWords, introWords, newKey, notStarted, RUN_NOW, runOutcome, spentWords } from '../runNow'
import { KEPT_UNREAD, keptFor, type KeptRead, NOTHING_NAMED, startForm, startOf, UNREAD, withSource } from '../startFields'
import type { RunNowRead } from '../types'
import FillFromStart from './FillFromStart.vue'
import InputForm from './InputForm.vue'
import RunInput from './RunInput.vue'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

/**
 * The dialog that runs a flow's active version once on the queue; nothing closes it while a request is in flight. Each
 * opening makes one `Idempotency-Key`, sent with every press and kept nowhere else, so a press after a lost answer is
 * told of the first run (a 200). `failed` follows that 200 too, for the page to read again what may have changed.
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
const typed = ref('')
// A record's or an event's trigger, whose run is given what it caught; null for another.
const source = computed(() => startOf(read.value?.takes))
// What the flow's newest kept start of the event names, read where its registration names nothing.
const kept = ref<KeptRead>([])
// The form of the active version's list, or of what a record or an event gives; the box where it names none.
const fields = computed(() => (source.value === null ? formFieldsOf(read.value?.takes) : startForm(source.value, kept.value === UNREAD ? [] : kept.value)))
// Nothing names the fields of the event: there is no form to fill, and the button is off.
const unknown = computed(() => source.value !== null && fields.value === null)
// What is said in the place of the form then: that nothing names them, or that the read of them failed.
const unsaid = computed(() => (kept.value === UNREAD ? KEPT_UNREAD : NOTHING_NAMED))
// What a firing chosen to fill the form held: its keys the form does not show go with the run, and so does each field
// the person has not touched since, as the firing held it. Null until a firing is chosen.
const filled = ref<Record<string, unknown> | null>(null)
const form = ref<InstanceType<typeof InputForm> | null>(null)
const state = ref<FormState>({})
// The paths of the fields the person changed since the form was filled.
const touched = ref<string[]>([])
// The server's sentences of the fields, by their paths: each is said until what is given is changed.
const problems = ref<Record<string, string[]>>({})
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

watch(
  [typed, state],
  () => {
    problems.value = {}
  },
  { deep: true },
)

async function open(what: RunNowRead, flowKind: string | null, who: string | null): Promise<void> {
  read.value = what
  kept.value = await keptFor(props.slug, what.takes)
  filled.value = null
  touched.value = []
  kind.value = flowKind
  actor.value = who
  typed.value = ''
  state.value = fields.value === null ? {} : stateFrom(fields.value, {})
  problems.value = {}
  alert.value = null
  refusedPress.value = false
  earlier.value = null
  held.value = false
  said.value = false
  key = newKey()
  await modal.show(() => (what.refusal !== null || unknown.value ? cancelButton.value : fields.value !== null ? form.value : input.value))
}

function fill(input: Record<string, unknown>): void {
  filled.value = input
  touched.value = []
  state.value = stateFrom(fields.value ?? [], input)
}

/** The form's state as the person changed it, each path whose state changed marked as theirs. */
function stateEdited(next: FormState): void {
  touched.value = [...new Set([...touched.value, ...changedPaths(state.value, next)])]
  state.value = next
}

/** What the run is given: the box's text, the form's input, or what a record or an event gives with its name. */
function givenInput(): Record<string, unknown> {
  if (fields.value === null) {
    return inputOf(typed.value)
  }

  const input = inputFrom(fields.value, state.value, filled.value ?? {})

  if (filled.value !== null) {
    untouchedAsRead(fields.value, input, filled.value, touched.value)
  }

  return source.value === null ? input : withSource(source.value, input)
}

async function submit(): Promise<void> {
  if (busy.value || unknown.value || read.value === null || read.value.refusal !== null || refusedPress.value || earlier.value !== null || key === null) {
    return
  }

  const given = { input: givenInput() }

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

  const named = outcome.fields ?? {}
  // The box draws no field: the sentences of the fields are said in the alert.
  alert.value = fields.value === null && Object.keys(named).length > 0 ? [outcome.alert, ...Object.values(named).flat()].filter((line) => line !== null).join(' ') : outcome.alert
  problems.value = fields.value === null ? {} : named

  if (outcome.refused) {
    refusedPress.value = true
  }

  emit('failed')

  await nextTick()

  if (alert.value !== null) {
    alertBox.value?.focus()
  } else {
    // A refused path the form does not draw is said below it: the focus goes into the form.
    ;(dialog.value?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? form.value)?.focus()
  }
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

      <FillFromStart v-if="source !== null && fields !== null" :id="`${ids}-fill`" :slug="slug" kind="firing" @fill="fill" />
      <p v-if="unknown" class="m-0 min-w-0 rounded-lg border border-line bg-ground px-3 py-2.5 text-[13px] leading-5 [overflow-wrap:anywhere]">
        {{ unsaid.before }}<code class="font-mono text-[13px]">{{ source!.name }}</code>{{ unsaid.after }}
      </p>
      <InputForm v-else-if="fields !== null" :id="`${ids}-input`" ref="form" :model-value="state" :fields="fields" :problems="problems" @update:model-value="stateEdited" />
      <RunInput v-else :id="ids" ref="input" v-model="typed" :problem="null" />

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
        <button v-if="read.refusal === null && !refusedPress && earlier === null" type="submit" :aria-disabled="busy || unknown ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface aria-disabled:cursor-not-allowed aria-disabled:border-line-strong aria-disabled:bg-badge aria-disabled:text-muted">
          {{ busy ? RUN_NOW.asking : RUN_NOW.button }}
        </button>
      </div>
    </form>
  </dialog>
</template>
