<script setup lang="ts">
import { ariaDescribedBy } from './fields/ids'
import { accentButtonClass, helpClass, wrapClass, alertLinesClass } from '../style'
import { computed, ref, useId } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { failureOf, get, post, UnreadAnswer } from '../api'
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
  playsForReal,
  playsLine,
  spentLine,
  startRefusal,
  UNANSWERED,
  type EvaluateTarget,
} from '../evaluations/evaluate'
import { STORED } from '../evaluation'
import { pageWordsOf } from '../graph/words'
import type { EvaluationEstimate, StartedEvaluation } from '../types'
import { READ_AGAIN } from '../writing'
import { controlClass, labelClass, noteClass } from './fields/style'
import { useModal } from './modal'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './dialogFoot'
import DialogForm from './DialogForm.vue'
import { newest } from '../plain'
import { evaluationPlace, evaluationsPlace, focusDrawn } from '../navigation'
import ErrorLine from './ErrorLine.vue'
import ReadingMark from './ReadingMark.vue'

/**
 * The dialog through which a version is evaluated, or an evaluation that ended in an error replayed: nothing is played
 * without it. It reads the estimate as it opens and shows the plays, their cost and the limit to agree to; a refusal is
 * said instead. It does not close on a start: it emits `started` and the page goes on (or calls `close()`).
 */
const emit = defineEmits<{ started: [id: number, settled: boolean] }>()

const ids = useId()
const modal = useModal({
  // Escape while the start is in flight, or once it started: the answer, or the page, decides what happens next.
  stays: () => inert.value,
  closing: () => {
    // A reading still in flight is let go.
    readings.drop()
  },
})
// The contents exist only while the dialog is open, so each opening starts from the estimate it reads.
const { busy, dismiss } = modal
const { foot, cancelButton } = useDialogFoot()
const limitInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const stateBox = ref<HTMLElement | null>(null)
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
/**
 * What a start's refusal said, with what its link opens: the evaluation a 503 names, or the flow's evaluations after a start
 * that got no answer. Null when nothing was refused.
 */
const notice = ref<{ message: string; open: { says: string; to: RouteLocationRaw } | null } | null>(null)
/** Whether the refusal or the no-worker sentence shown came from a refused start: it is then said as an alert. */
const stateSaid = ref(false)
/** Set once a start succeeded: nothing more is sent, and the page that opened the dialog moves on. */
const started = ref(false)
// Each reading counts, so that the answer of one made before the dialog was closed, or read again, is let go.
const readings = newest()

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
/** The called flows the plays play for real. */
const forReal = computed(() => playsForReal(estimate.value?.calls ?? []).join(' '))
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
const described = computed(() => ariaDescribedBy(fieldProblem.value !== null ? `${ids}-problem` : '', `${ids}-help`) ?? '')
const inert = computed(() => busy.value || started.value)

async function open(at: EvaluateTarget): Promise<void> {
  target.value = at
  started.value = false
  notice.value = null
  stateSaid.value = false
  await modal.show(cancelButton)
  await read()
}

/** Reads the estimate, and fills the field with its suggestion; the field is empty, and required, without one. */
async function read(): Promise<void> {
  const at = target.value

  if (at === null) {
    return
  }

  const isLatest = readings.start()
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

    if (!isLatest()) {
      return
    }

    estimate.value = answer
    limitText.value = answer.limit.suggested ?? ''
  } catch (error) {
    if (!isLatest()) {
      return
    }

    failure.value = estimateFailure(failureOf(error).status)
  } finally {
    if (isLatest()) {
      reading.value = false
    }
  }

  // Focus stays on Cancel, where the dialog put it; a refusal of the read is said where a screen reader hears it.
  if (failure.value !== null) {
    await focusDrawn(alertBox)
  }
}

/** Closes the dialog whatever it is doing: for the page that opened it, once it has moved on from a start. */
function close(): void {
  busy.value = false
  modal.leave()
}

/** Following a link to an evaluation, or to the list of them: the page moves on, and focus goes where it puts it. */
function followed(): void {
  if (busy.value) {
    return
  }

  modal.leave()
}

/** "Read it again": its button goes with the failure, so the focus goes back to Cancel first. */
async function readAgain(): Promise<void> {
  cancelButton()?.focus()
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
    await focusDrawn(limitInput)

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

    // Read first: an answer that names no evaluation is said below as one that never came, with the dialog still usable.
    const { id } = answer.evaluation

    if (typeof id !== 'number') {
      throw new UnreadAnswer(200)
    }

    busy.value = false
    started.value = true
    emit('started', id, settled)
  } catch (error) {
    busy.value = false
    const fault = failureOf(error)
    await refused(startRefusal(fault.status, fault.body))
  }
}

/** The link under a refusal, or null where there is nothing to open. */
function opens(refusal: ReturnType<typeof startRefusal>): { says: string; to: RouteLocationRaw } | null {
  if (refusal.kind !== 'said' || target.value === null) {
    return null
  }

  if (refusal.open !== null) {
    return { says: `Open evaluation ${refusal.open}`, to: evaluationPlace(refusal.open) }
  }

  return refusal.message === UNANSWERED ? { says: 'Open the evaluations', to: evaluationsPlace(target.value.flow) } : null
}

async function refused(refusal: ReturnType<typeof startRefusal>): Promise<void> {
  if (refusal.kind === 'field') {
    fieldProblem.value = refusal.message
    problemPresses.value++
    await focusDrawn(limitInput)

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
      await focusDrawn(stateBox)

      return
    }
  }

  notice.value = { message: refusal.message, open: opens(refusal) }
  await focusDrawn(alertBox)
}

defineExpose({ open, close })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="evaluate-version"
    :labelled-by="`${ids}-heading`"
    width="w-[min(calc(100vw-2rem),520px)]"
  >
    <DialogForm :ids="ids" :heading="title" @submit="submit">

      <p v-if="reading" role="status" class="m-0 text-muted"><ReadingMark>Reading the estimate…</ReadingMark></p>

      <div v-else-if="failure !== null" ref="alertBox" role="alert" tabindex="-1" class="m-0 text-[13px] text-fail-ink" :class="wrapClass">
        {{ failure.message }}
      </div>

      <!-- With a refusal nothing can be played: the sentence, what it names, and the evaluation being played, if one is. -->
      <div v-else-if="estimate !== null && stage === 'refused'" ref="stateBox" :role="stateSaid ? 'alert' : undefined" tabindex="-1" class="flex min-w-0 flex-col gap-2">
        <p class="m-0" :class="wrapClass">{{ estimate.refusal }}</p>
        <!-- A long list scrolls on its own, about ten lines high, and is reached by keyboard. -->
        <ul v-if="listed !== null" tabindex="0" :aria-label="listed.label" class="m-0 max-h-[12.5rem] min-w-0 list-disc overflow-y-auto pl-5 text-[13px] text-muted">
          <li v-for="(item, index) in listed.items" :key="index" :class="wrapClass">{{ item }}</li>
        </ul>
        <RouterLink
          v-if="estimate.running !== undefined"
          :to="evaluationPlace(estimate.running)"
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
          <p v-if="stored" class="m-0" :class="wrapClass">{{ STORED }}</p>
          <p v-else-if="plays !== null" class="m-0" :class="wrapClass">{{ plays }}</p>
          <!-- What a replay has spent is said with the limit, which the console's replay does not take. -->
          <p v-if="spent !== null && stage === 'ready'" class="m-0" :class="wrapClass">{{ spent }}</p>
          <p v-if="!stored" class="m-0" :class="wrapClass">{{ estimateLine(estimate.estimate) }}</p>
          <p v-if="elsewhere !== null && !stored" :class="helpClass">{{ elsewhere }}</p>
          <p v-if="forReal !== '' && !stored" class="m-0" :class="wrapClass">{{ forReal }}</p>
        </div>
        <div class="flex min-w-0 flex-col gap-1">
          <p v-for="(line, index) in month" :key="index" class="m-0" :class="wrapClass">{{ line }}</p>
        </div>
        <!-- With no queue worker the evaluation is played from the console: the command wraps inside its own box, and is selected whole. -->
        <div v-if="stage === 'console'" ref="stateBox" :role="stateSaid ? 'alert' : undefined" tabindex="-1" class="flex min-w-0 flex-col gap-2">
          <p class="m-0" :class="wrapClass">{{ NO_WORKER }}</p>
          <code class="block select-all whitespace-pre-wrap rounded-lg border border-solid border-line bg-badge px-3 py-2 font-mono text-[13px] leading-5 text-ink" :class="wrapClass">{{ estimate.command }}</code>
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
          <ErrorLine v-if="fieldProblem !== null" :id="`${ids}-problem`" :key="problemPresses" role="alert">{{ fieldProblem }}</ErrorLine>
          <p :id="`${ids}-help`" :class="[noteClass, 'text-muted']">The limit is checked between plays, so an evaluation can pass it by what one play costs.</p>
        </div>
      </template>

      <div v-if="notice !== null" ref="alertBox" role="alert" tabindex="-1" :class="alertLinesClass">
        <p class="m-0" :class="wrapClass">{{ notice.message }}</p>
        <RouterLink v-if="notice.open !== null" :to="notice.open.to" class="self-start font-medium text-ink underline" @click="followed">
          {{ notice.open.says }}
        </RouterLink>
      </div>

      <DialogFoot ref="foot" cancel="Cancel" :disabled="inert" @cancel="dismiss">
        <button
          v-if="failure !== null && failure.again"
          type="button"
          :class="accentButtonClass"
          @click="readAgain"
        >
          {{ READ_AGAIN }}
        </button>
        <button
          v-if="!reading && estimate !== null && stage === 'ready'"
          type="submit"
          :aria-disabled="inert ? 'true' : undefined"
          :class="accentButtonClass"
        >
          {{ inert ? 'Starting…' : playButton(replay, estimate.plays ?? 0) }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
