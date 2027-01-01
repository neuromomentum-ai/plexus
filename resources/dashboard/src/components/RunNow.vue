<script setup lang="ts">
import { wrapClass } from '../style'
import { inertBorderedClass, primaryOnClass } from './fields/style'
import { computed, nextTick, ref, useId, watch } from 'vue'
import { failureOf, postKeyed } from '../api'
import { focusFirstInvalid } from '../navigation'
import { inputOf } from '../runInput'
import { changedPaths, formFieldsOf, inputFrom, stateFrom, untouchedAsRead, type FormState } from '../runInputForm'
import { VERSION_STATE } from '../evaluations/names'
import { alreadyAfter, creditedWords, introWords, newKey, notStarted, RUN_NOW, runOutcome, spentWords } from '../runNow'
import { keptFor, type KeptRead, startForm, startOf, UNREAD, withSource } from '../startFields'
import type { RunNowRead } from '../types'
import FillFromStart from './FillFromStart.vue'
import InputForm from './InputForm.vue'
import NothingNamed from './NothingNamed.vue'
import RunInput from './RunInput.vue'
import { useModal } from './modal'
import DialogAlert from './DialogAlert.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './dialogFoot'
import DialogForm from './DialogForm.vue'

/**
 * Runs one version of a flow once on the queue, the active one unless it is opened for another; a request keeps it open.
 * Each opening makes one `Idempotency-Key`, sent with each press and kept nowhere, so a press after a lost answer is
 * told of that run (a 200): `already` names it, and `failed` follows, for the page to read again what may have changed.
 */
const props = defineProps<{ slug: string }>()
const emit = defineEmits<{ asked: [run: number]; already: [run: number]; failed: [] }>()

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
const { foot, cancelButton } = useDialogFoot()
const alertBox = ref<InstanceType<typeof DialogAlert> | null>(null)
const statusLine = ref<HTMLElement | null>(null)
const input = ref<InstanceType<typeof RunInput> | null>(null)
const read = ref<RunNowRead | null>(null)
const kind = ref<string | null>(null)
const actor = ref<string | null>(null)
// The version the window was opened for; null on the flow's page, which runs the one that is active at the press.
const ofVersion = ref<{ state: string } | null>(null)
// Set where that version is not the active one: the heading and the first sentence are its own.
const draft = computed(() => (ofVersion.value?.state === VERSION_STATE.active ? null : ofVersion.value))
// Named though it is the active one: another may be activated while the window is open.
const versionNamed = computed(() => (ofVersion.value === null ? {} : { version: read.value!.version }))
const typed = ref('')
// A trigger at a record, an event, a flow's end or a mail, whose run is given what it caught; null for another.
const source = computed(() => startOf(read.value?.takes))
// What the flow's newest kept start of the event names, read where its registration names nothing.
const kept = ref<KeptRead>([])
// The form of the active version's list, or of what such a trigger gives; the box where it names none.
const fields = computed(() => (source.value === null ? formFieldsOf(read.value?.takes) : startForm(source.value, kept.value === UNREAD ? [] : kept.value)))
// Nothing names the fields of the event: there is no form to fill, and the button is off.
const unknown = computed(() => source.value !== null && fields.value === null)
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
// The flow the window was opened for, and which opening this is: a page can go to another under the window.
let openedFor = ''
let opening = 0

watch(
  [typed, state],
  () => {
    problems.value = {}
  },
  { deep: true },
)

async function open(what: RunNowRead, flowKind: string | null, who: string | null, named: { state: string } | null = null): Promise<void> {
  read.value = what
  ofVersion.value = named
  openedFor = props.slug
  const mine = ++opening
  const starts = await keptFor(openedFor, what.takes)

  if (mine !== opening) {
    return
  }

  kept.value = starts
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
  await modal.show(() => (what.refusal !== null || unknown.value ? cancelButton() : fields.value !== null ? form.value : input.value))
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

/** What the run is given: the box's text, the form's input, or what a record, an event, a flow's end or a mail gives with its name. */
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

/** What the server makes of a press, and whether the run it tells of was never started. */
async function answerTo(given: Record<string, unknown>, pressed: string): Promise<{ outcome: ReturnType<typeof runOutcome>; stopped: boolean }> {
  try {
    const { status, body } = await postKeyed<unknown>(`flows/${encodeURIComponent(openedFor)}/runs`, given, pressed)

    return { outcome: runOutcome(status, body), stopped: notStarted(status, body) }
  } catch (error) {
    const { status, body } = failureOf(error)

    return { outcome: runOutcome(status, body), stopped: false }
  }
}

async function submit(): Promise<void> {
  if (busy.value || unknown.value || read.value === null || read.value.refusal !== null || refusedPress.value || earlier.value !== null || key === null) {
    return
  }

  const given = { input: givenInput(), ...versionNamed.value }
  const mine = opening

  busy.value = true
  alert.value = null
  const { outcome, stopped } = await answerTo(given, key)

  // The window this press was made in was left: its answer is not the next window's.
  if (mine !== opening) {
    return
  }

  busy.value = false

  if (outcome.run !== null && outcome.again) {
    // Told of the run the first press asked for: it is shown as the 202 shows it, a link to it, and nothing more is asked.
    earlier.value = outcome.run
    held.value = stopped
    emit('already', outcome.run)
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
    focusFirstInvalid(dialog.value, form.value)
  }
}

/** Closes the window whatever it is doing, and drops one still being opened. */
function leave(): void {
  opening++
  busy.value = false
  modal.leave()
}

// `isOpen` keeps the dialog mounted while it is open, whatever the page reads of the ability meanwhile.
defineExpose({ open, leave, isOpen: computed(() => shown.value) })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="run-now"
    :labelled-by="`${ids}-heading`"
    :described-by="`${ids}-intro`"
  >
    <DialogForm v-if="read" :ids="ids" :heading="draft === null ? RUN_NOW.heading(slug) : RUN_NOW.versionHeading(slug, read.version!)" wrap @submit="submit">
      <p :id="`${ids}-intro`" class="m-0" :class="wrapClass">{{ introWords(read, kind, draft) }}</p>

      <dl class="m-0 flex min-w-0 flex-col gap-2">
        <div class="flex min-w-0 flex-col gap-0.5">
          <dt class="text-[13px] font-medium text-muted">{{ RUN_NOW.spentTerm }}</dt>
          <dd class="m-0" :class="wrapClass">{{ spentWords(read.spent) }}</dd>
        </div>
        <div class="flex min-w-0 flex-col gap-0.5">
          <dt class="text-[13px] font-medium text-muted">{{ RUN_NOW.creditedTerm }}</dt>
          <dd class="m-0" :class="wrapClass">{{ creditedWords(actor) }}</dd>
        </div>
      </dl>

      <FillFromStart v-if="source !== null && fields !== null" :id="`${ids}-fill`" :slug="slug" kind="firing" :source="source" @fill="fill" />
      <NothingNamed v-if="unknown" :name="source!.name" :unread="kept === UNREAD" />
      <InputForm v-else-if="fields !== null" :id="`${ids}-input`" ref="form" :model-value="state" :fields="fields" :problems="problems" @update:model-value="stateEdited" />
      <RunInput v-else :id="ids" ref="input" v-model="typed" :problem="null" />

      <p v-if="earlier !== null" ref="statusLine" role="status" tabindex="-1" class="m-0" :class="wrapClass">
        <template v-if="said">{{ RUN_NOW.alreadyBefore }}<RouterLink :to="`/runs/${earlier}`" class="font-medium text-ink underline">run {{ earlier }}</RouterLink>{{ alreadyAfter(held) }}</template>
      </p>

      <DialogAlert v-if="read.refusal !== null || alert !== null" ref="alertBox">{{ read.refusal ?? alert }}</DialogAlert>

      <DialogFoot ref="foot" :cancel="earlier === null ? RUN_NOW.cancel : RUN_NOW.close" :disabled="busy" @cancel="dismiss">
        <button v-if="read.refusal === null && !refusedPress && earlier === null" type="submit" :aria-disabled="busy || unknown ? 'true' : undefined" :class="['h-8 rounded-lg border border-solid px-3 font-semibold', primaryOnClass, inertBorderedClass]">
          {{ busy ? RUN_NOW.asking : RUN_NOW.button }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
