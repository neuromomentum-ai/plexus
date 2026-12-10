<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { ApiError, get, post } from '../api'
import {
  dialogHeading,
  elsewhereLine,
  estimateFailure,
  estimateLine,
  limitProblem,
  limitToSend,
  monthLines,
  NO_WORKER,
  playButton,
  playsLine,
  spentLine,
  startRefusal,
  type EvaluateTarget,
} from '../evaluations/evaluate'
import { STORED } from '../evaluation'
import { pageWordsOf } from '../graph/words'
import type { EvaluationEstimate, StartedEvaluation } from '../types'
import { controlClass, errorClass, labelClass, noteClass } from './fields/style'

/**
 * The dialog through which a version is evaluated, or an evaluation that ended in an error replayed: nothing is played
 * without it. `open()` takes the version (its id and number) or the evaluation (its id, with its version's number), and
 * the flow's slug. It reads the estimate as it opens, and shows what would be played and cost, what evaluations have cost
 * this month, and the spending limit to agree to; a refusal is said instead, with no button to play, and so is an
 * application with no queue worker, under what would be played and cost, since its reader goes to the console next. The limit is judged as the server judges it when "Play" is pressed, and nothing is sent while
 * it would be refused. While the start is in flight Cancel and Escape do nothing. The dialog does not close on a start:
 * it emits `started` with the evaluation's id and whether what was sent was a settle, and the page that opened it goes there
 * (or calls `close()`). A replay whose estimate says no play is missing says so ("Every play is stored") in place of the
 * plays, the estimate and the plays played elsewhere, and its button settles the evaluation; its heading says "Settle"
 * then too, as the target says `settle` until the estimate is read.
 */
const emit = defineEmits<{ started: [id: number, settled: boolean] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const cancelButton = ref<HTMLButtonElement | null>(null)
const limitInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const stateBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts from the estimate it reads.
const shown = ref(false)
const target = ref<EvaluateTarget | null>(null)
const reading = ref(false)
/** Why the estimate could not be read, and whether reading it again could help; null when it was read or is being read. */
const failure = ref<{ message: string; again: boolean } | null>(null)
const estimate = ref<EvaluationEstimate | null>(null)
const limitText = ref('')
/** Whether the person has written in the field: a new estimate then leaves what they wrote. */
const typed = ref(false)
const fieldProblem = ref<string | null>(null)
/**
 * Counts the presses that ended in a problem with the limit. The problem is an alert keyed by it, so each such press
 * makes it anew and a screen reader says it again, though the focus, already on the field after Enter, does not move.
 */
const problemPresses = ref(0)
/** What a start's refusal said, with the evaluation a 503 names; null when nothing was refused. */
const notice = ref<{ message: string; open: number | null } | null>(null)
/** Whether the refusal or the no-worker sentence shown came from a refused start: it is then said as an alert. */
const stateSaid = ref(false)
const busy = ref(false)
/** Set once a start succeeded: nothing more is sent, and the page that opened the dialog moves on. */
const started = ref(false)
let opener: Element | null = null
// Each reading counts, so that the answer of one made before the dialog was closed, or read again, is let go.
let readings = 0

const replay = computed(() => target.value !== null && 'evaluation' in target.value)
const title = computed(() => (target.value === null ? '' : dialogHeading(target.value, estimate.value)))
/** A replay whose estimate says no play is missing: the dialog says it plays nothing and spends nothing, and settles it. */
const stored = computed(() => replay.value && estimate.value !== null && estimate.value.plays === 0)
/** What the dialog shows once the estimate is read: a refusal, no worker, or what may be played. */
const stage = computed(() => {
  const read = estimate.value

  if (read === null) {
    return null
  }

  return read.refusal !== null ? 'refused' : read.worker ? 'ready' : 'console'
})
const plays = computed(() => {
  const read = estimate.value

  return read === null || read.plays === null || read.cases === null || read.runs === null ? null : playsLine(read.cases, read.runs, read.plays)
})
const spent = computed(() => (replay.value && estimate.value !== null ? spentLine(estimate.value.limit.spent) : null))
const elsewhere = computed(() => (estimate.value !== null && estimate.value.estimate === null ? elsewhereLine(estimate.value.elsewhere) : null))
/**
 * The month's lines. With no queue worker only what evaluations have cost: the ceiling binds a start from the dashboard
 * and not the console, where this reader goes next.
 */
const month = computed(() => {
  const lines = estimate.value === null ? [] : monthLines(estimate.value.month)

  return stage.value === 'console' ? lines.slice(0, 1) : lines
})
const listed = computed(() => {
  const read = estimate.value

  if (read === null || read.refusal === null) {
    return null
  }

  if (read.unpriced.length > 0) {
    return { label: `Models without a price (${read.unpriced.length})`, items: read.unpriced }
  }

  // A version's problems are the graph's, said in the page's words; the cases' are left as they are.
  const problems = pageWordsOf(read.problems ?? [])

  return problems.length > 0 ? { label: `Problems (${problems.length})`, items: problems } : null
})
// The problem first, so that it is read before the note.
const described = computed(() => [fieldProblem.value !== null ? `${ids}-problem` : '', `${ids}-help`].filter((part) => part !== '').join(' '))
const inert = computed(() => busy.value || started.value)

async function open(at: EvaluateTarget): Promise<void> {
  opener = document.activeElement
  target.value = at
  busy.value = false
  started.value = false
  notice.value = null
  stateSaid.value = false
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  cancelButton.value?.focus()
  await read()
}

/** Reads the estimate, and fills the field with its suggestion; the field is empty, and required, without one. */
async function read(): Promise<void> {
  const at = target.value

  if (at === null) {
    return
  }

  const mine = ++readings
  reading.value = true
  failure.value = null
  estimate.value = null
  fieldProblem.value = null
  notice.value = null
  stateSaid.value = false
  typed.value = false
  limitText.value = ''

  try {
    const answer = await get<EvaluationEstimate>('evaluation' in at ? `evaluations/${at.evaluation.id}/replay-estimate` : `versions/${at.version.id}/evaluation-estimate`)

    if (mine !== readings) {
      return
    }

    estimate.value = answer
    limitText.value = answer.limit.suggested ?? ''
  } catch (error) {
    if (mine !== readings) {
      return
    }

    failure.value = estimateFailure(error instanceof ApiError ? error.status : 0)
  } finally {
    if (mine === readings) {
      reading.value = false
    }
  }

  // Focus stays on Cancel, where the dialog put it; a refusal of the read is said where a screen reader hears it.
  if (failure.value !== null) {
    await nextTick()
    alertBox.value?.focus()
  }
}

function cancel(event: Event): void {
  // Escape while the start is in flight, or once it started: the answer, or the page, decides what happens next.
  if (inert.value) {
    event.preventDefault()
  }
}

function closed(): void {
  // The event of a closing comes a moment after it: a dialog opened again meanwhile (Escape, then Enter at once) is
  // open now, and the closing before has nothing left to do.
  if (dialog.value?.open === true) {
    return
  }

  if (busy.value) {
    // A browser that lets a second Escape through: the dialog is held open until the answer comes.
    dialog.value?.showModal()

    return
  }

  // A reading still in flight is let go.
  readings++
  shown.value = false

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  }

  opener = null
}

function dismiss(): void {
  if (!inert.value) {
    dialog.value?.close()
  }
}

/** Closes the dialog whatever it is doing: for the page that opened it, once it has moved on from a start. */
function close(): void {
  busy.value = false
  opener = null
  dialog.value?.close()
}

/** Following a link to an evaluation: the page moves on, and focus goes where it puts it. */
function followed(): void {
  if (busy.value) {
    return
  }

  opener = null
  dialog.value?.close()
}

/** "Read it again": its button goes with the failure, so the focus goes back to Cancel first. */
async function readAgain(): Promise<void> {
  cancelButton.value?.focus()
  await read()
}

function written(): void {
  typed.value = true
}

async function submit(): Promise<void> {
  const at = target.value
  const read = estimate.value

  if (inert.value || reading.value || at === null || read === null || stage.value !== 'ready') {
    return
  }

  notice.value = null
  stateSaid.value = false
  fieldProblem.value = limitProblem(limitText.value, read.limit.spent, read.month)

  if (fieldProblem.value !== null) {
    problemPresses.value++
    await nextTick()
    limitInput.value?.focus()

    return
  }

  busy.value = true
  // What the dialog showed when it was pressed: a settle if its estimate said no play was missing.
  const settled = stored.value

  try {
    const answer = await post<StartedEvaluation>('evaluation' in at ? `evaluations/${at.evaluation.id}/replay` : `versions/${at.version.id}/evaluations`, {
      limit: limitToSend(limitText.value),
      estimate: read.estimate?.usd ?? null,
    })

    busy.value = false
    started.value = true
    emit('started', answer.evaluation.id, settled)
  } catch (error) {
    busy.value = false
    await refused(error instanceof ApiError ? startRefusal(error.status, error.body) : startRefusal(0, null))
  }
}

async function refused(refusal: ReturnType<typeof startRefusal>): Promise<void> {
  if (refusal.kind === 'field') {
    fieldProblem.value = refusal.message
    problemPresses.value++
    await nextTick()
    limitInput.value?.focus()

    return
  }

  if (refusal.kind === 'estimate') {
    estimate.value = refusal.estimate
    fieldProblem.value = null

    // What the person wrote is theirs; an untouched field takes the new suggestion.
    if (!typed.value) {
      limitText.value = refusal.estimate.limit.suggested ?? ''
    }

    // A refusal, or no worker, is said once: by what the dialog now shows in its place, as an alert.
    const own = refusal.estimate.refusal !== null ? refusal.estimate.refusal : refusal.estimate.worker ? null : NO_WORKER

    if (own !== null && own === refusal.message) {
      stateSaid.value = true
      await nextTick()
      stateBox.value?.focus()

      return
    }
  }

  notice.value = { message: refusal.message, open: refusal.kind === 'said' ? refusal.open : null }
  await nextTick()
  alertBox.value?.focus()
}

defineExpose({ open, close })
</script>

<template>
  <dialog
    ref="dialog"
    class="evaluate-version m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),520px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    @cancel="cancel"
    @close="closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">{{ title }}</h2>

      <p v-if="reading" role="status" class="m-0 text-muted">Reading the estimate…</p>

      <div v-else-if="failure !== null" ref="alertBox" role="alert" tabindex="-1" class="m-0 min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">
        {{ failure.message }}
      </div>

      <!-- With a refusal nothing can be played: the sentence, what it names, and the evaluation being played, if one is. -->
      <div v-else-if="estimate !== null && stage === 'refused'" ref="stateBox" :role="stateSaid ? 'alert' : undefined" tabindex="-1" class="flex min-w-0 flex-col gap-2">
        <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ estimate.refusal }}</p>
        <!-- A long list scrolls on its own, about ten lines high, and is reached by keyboard. -->
        <ul v-if="listed !== null" tabindex="0" :aria-label="listed.label" class="m-0 max-h-[12.5rem] min-w-0 list-disc overflow-y-auto pl-5 text-[13px] text-muted">
          <li v-for="(item, index) in listed.items" :key="index" class="min-w-0 [overflow-wrap:anywhere]">{{ item }}</li>
        </ul>
        <RouterLink
          v-if="estimate.running !== undefined"
          :to="{ name: 'evaluation', params: { id: String(estimate.running) } }"
          class="self-start font-medium text-ink underline"
          @click="followed"
        >
          Open evaluation {{ estimate.running }}
        </RouterLink>
      </div>

      <!-- What would be played and cost is said whether the evaluation is started here or, with no queue worker, from the
           console: one who goes there next reads what he is about to spend before he leaves the page. -->
      <template v-else-if="estimate !== null && (stage === 'ready' || stage === 'console')">
        <div class="flex min-w-0 flex-col gap-1">
          <p v-if="stored" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ STORED }}</p>
          <p v-else-if="plays !== null" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ plays }}</p>
          <!-- What a replay has spent is said with the limit, which the console's replay does not take. -->
          <p v-if="spent !== null && stage === 'ready'" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ spent }}</p>
          <p v-if="!stored" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ estimateLine(estimate.estimate) }}</p>
          <p v-if="elsewhere !== null && !stored" class="m-0 min-w-0 text-muted [overflow-wrap:anywhere]">{{ elsewhere }}</p>
        </div>
        <div class="flex min-w-0 flex-col gap-1">
          <p v-for="(line, index) in month" :key="index" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ line }}</p>
        </div>
        <!-- With no queue worker the evaluation is played from the console: the command wraps inside its own box, and is selected whole. -->
        <div v-if="stage === 'console'" ref="stateBox" :role="stateSaid ? 'alert' : undefined" tabindex="-1" class="flex min-w-0 flex-col gap-2">
          <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ NO_WORKER }}</p>
          <code class="block min-w-0 select-all whitespace-pre-wrap rounded-lg border border-solid border-line bg-badge px-3 py-2 font-mono text-[13px] leading-5 text-ink [overflow-wrap:anywhere]">{{ estimate.command }}</code>
        </div>
        <div v-else class="flex min-w-0 flex-col gap-1">
          <label :for="`${ids}-limit`" :class="labelClass">Spending limit, USD</label>
          <input
            :id="`${ids}-limit`"
            ref="limitInput"
            v-model="limitText"
            type="text"
            inputmode="decimal"
            autocomplete="off"
            spellcheck="false"
            required
            :aria-describedby="described"
            :aria-invalid="fieldProblem !== null ? 'true' : undefined"
            :class="[controlClass, 'max-w-[12rem]', fieldProblem !== null ? 'border-fail' : 'border-line-strong']"
            @input="written"
          />
          <p v-if="fieldProblem !== null" :id="`${ids}-problem`" :key="problemPresses" role="alert" :class="errorClass">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ fieldProblem }}</span>
          </p>
          <p :id="`${ids}-help`" :class="[noteClass, 'text-muted']">The limit is checked between plays, so an evaluation can pass it by what one play costs.</p>
        </div>
      </template>

      <div v-if="notice !== null" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 text-[13px] text-fail-ink">
        <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ notice.message }}</p>
        <RouterLink v-if="notice.open !== null" :to="{ name: 'evaluation', params: { id: String(notice.open) } }" class="self-start font-medium text-ink underline" @click="followed">
          Open evaluation {{ notice.open }}
        </RouterLink>
      </div>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          ref="cancelButton"
          type="button"
          :aria-disabled="inert ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          Cancel
        </button>
        <button
          v-if="failure !== null && failure.again"
          type="button"
          class="h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface"
          @click="readAgain"
        >
          Read it again
        </button>
        <button
          v-if="!reading && estimate !== null && stage === 'ready'"
          type="submit"
          :aria-disabled="inert ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface"
        >
          {{ inert ? 'Starting…' : playButton(replay, estimate.plays ?? 0) }}
        </button>
      </div>
    </form>
  </dialog>
</template>
