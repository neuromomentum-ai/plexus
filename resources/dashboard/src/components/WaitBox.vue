<script setup lang="ts">
import { computed, onBeforeUnmount, onBeforeUpdate, onUpdated, ref, useId, watch } from 'vue'
import { ApiError, post } from '../api'
import { STOP_LIMIT_MS } from '../evaluation'
import { shortDate, timeLeft } from '../format'
import { answerProblem, closedWords, noted, noteNotKept, refusalOf, roundWords, stopNoteNotKept, stopProblem, WAIT, type Does, type Refusal } from '../runs/waits'
import type { RunAnswer, RunWait } from '../types'
import WaitMark from './WaitMark.vue'

/**
 * What a run waits for, answered or stopped here; keyed by the wait's id, so that nothing typed outlives its wait.
 * `settled` hears what a press that was sent came to, null with nothing to say, unless that is said at the field: a
 * prop, not an event, since a box the run has taken off the page emits nothing.
 */
const props = defineProps<{ runId: number; wait: RunWait; approve: boolean; late: string | null; now: number; settled: (runId: number, refusal: Refusal | null) => void }>()
const emit = defineEmits<{ pressed: []; gone: [] }>()

const COMMAND = 'php artisan plexus:schedule'
/**
 * How long the buttons rest once drawn, moved or shown again in a tab that was hidden: a click made then may be meant
 * for what stood there.
 */
const REST_MS = 1000

const ids = useId()
const open = computed(() => props.wait.answer === null)
const timed = computed(() => props.wait.kind === 'time')
const left = computed(() => timeLeft(props.wait.due_at, props.now))
const round = computed(() => roundWords(props.wait))
/** The server takes a stop of a wait that is open, or closed so that the run goes on and not taken on by a job. */
const stoppable = computed(() => props.approve && props.wait.answer !== 'stopped' && props.wait.resumed_at === null)
const answered = computed(() => props.wait.answer === 'yes' || props.wait.answer === 'no')

const note = ref('')
const stopNote = ref('')
const asking = ref(false)
/** What is wrong with a note, at the field that holds it; `press` draws the alert anew, so it is said at each press. */
const fault = ref<{ at: Does; said: string; press: number } | null>(null)
let presses = 0

const busy = ref(false)
/**
 * From a press that may have changed the run until the page has read it again: the buttons shown are of the read
 * before.
 */
const stale = ref(false)
/** A press is on its way, or not read yet: nothing more is sent, and nothing typed would be. */
const sent = computed(() => busy.value || stale.value)
const resting = ref(true)
const inert = computed(() => sent.value || resting.value)
let rest: ReturnType<typeof setTimeout> | undefined

function restAnew(): void {
  clearTimeout(rest)
  resting.value = true
  rest = setTimeout(() => {
    resting.value = false
  }, REST_MS)
}

document.addEventListener('visibilitychange', restAnew)

const box = ref<HTMLElement | null>(null)
const heading = ref<HTMLElement | null>(null)
const field = ref<HTMLTextAreaElement | null>(null)
const question = ref<HTMLElement | null>(null)
const stopButton = ref<HTMLButtonElement | null>(null)

watch(
  () => props.wait,
  () => {
    // Asked here, while the press is still known of.
    held = holdsFocus()
    stale.value = false
  },
)
// The question was asked of the wait as it stood: one answered since is asked about again.
watch(
  [() => props.wait.answer, () => props.approve],
  () => {
    asking.value = false
  },
)
watch(
  // `sent` too: as a press goes and comes to its end, the page clears and draws its alert above the box.
  [asking, () => props.wait.answer, () => props.approve, () => props.late === null, () => fault.value === null, sent],
  restAnew,
  { immediate: true },
)

/** Where the focus goes once the box is drawn anew. */
let next: (() => HTMLElement | null) | null = null
let held = false

/** Whether the focus is in the box; a browser that gives a pressed button none leaves it on the page's body. */
const holdsFocus = () => box.value?.contains(document.activeElement) === true || (stale.value && document.activeElement === document.body)

/**
 * Where a read that took what held the focus puts it: with no scroll, since the reader may be elsewhere on the page by
 * then.
 */
const focusHeading = () => heading.value?.focus({ preventScroll: true })

onBeforeUpdate(() => {
  held ||= holdsFocus()
})

onUpdated(() => {
  if (next !== null) {
    next()?.focus()
    next = null
  } else if (held && box.value?.contains(document.activeElement) !== true) {
    focusHeading()
  }

  held = false
})

onBeforeUnmount(() => {
  clearTimeout(rest)
  document.removeEventListener('visibilitychange', restAnew)

  if (holdsFocus()) {
    emit('gone')
  }
})

function ask(): void {
  if (!inert.value) {
    next = () => question.value
    asking.value = true
  }
}

function keep(): void {
  if (!inert.value) {
    next = () => stopButton.value
    asking.value = false
  }
}

function sayFault(at: Does, said: string): void {
  next = () => field.value
  fault.value = { at, said, press: ++presses }
}

/** A press: its note's fault is said and nothing is sent, or it is sent. */
async function press(does: Does, problem: string | null, path: string, body: { note?: string; [key: string]: unknown }): Promise<void> {
  emit('pressed')
  fault.value = null

  if (problem !== null) {
    sayFault(does, problem)

    return
  }

  const { runId, wait } = props
  const controller = new AbortController()
  const limit = setTimeout(() => controller.abort(), STOP_LIMIT_MS)
  let refusal: Refusal | null = null
  let ofTheNote = false
  busy.value = true

  try {
    const taken = await post<RunAnswer>(path, body, controller.signal)
    const stored = taken.run.waits?.find((one) => one.id === wait.id)
    refusal = (does === 'answer' ? noteNotKept : stopNoteNotKept)(body.note ?? '', stored)
  } catch (error) {
    refusal = refusalOf(error, does)
    ofTheNote = error instanceof ApiError && error.status === 422
  } finally {
    clearTimeout(limit)
    busy.value = false
  }

  if (refusal !== null && ofTheNote && field.value !== null) {
    sayFault(does, refusal.sentence)

    return
  }

  stale.value = refusal === null || refusal.readAgain
  props.settled(runId, refusal)
}

function answer(yes: boolean): void {
  if (!inert.value) {
    void press('answer', answerProblem(yes, note.value), `waits/${props.wait.id}/answer`, { answer: yes ? 'yes' : 'no', ...noted(note.value) })
  }
}

/** The wait is named, so that a stop never ends a later one; its note is kept by an open wait alone. */
function stop(): void {
  if (!inert.value) {
    void press('stop', open.value ? stopProblem(stopNote.value) : null, `runs/${props.runId}/stop`, { wait: props.wait.id, ...(open.value ? noted(stopNote.value) : {}) })
  }
}

const describedBy = (at: Does) => [fault.value?.at === at ? `${ids}-fault` : '', at === 'answer' ? `${ids}-help` : ''].filter((id) => id !== '').join(' ') || undefined

const areaClass = 'block w-full min-w-0 resize-y rounded-lg bg-surface read-only:bg-badge px-2.5 py-2 text-[15px] leading-[22px] text-ink max-sm:text-base max-sm:leading-[22px]'
const areaBorder = (at: Does) => (fault.value?.at === at ? 'border-2 border-fail' : 'border border-line-strong')
const faultClass = 'm-0 flex items-start gap-1.5 font-medium text-fail'
const inertClass = 'aria-disabled:cursor-not-allowed aria-disabled:border-line-strong aria-disabled:bg-badge aria-disabled:text-muted'
const answerClass = `${inertClass} h-11 min-w-28 cursor-pointer items-center justify-center gap-2 rounded-lg px-5 font-semibold max-sm:h-12 max-sm:min-w-0`
const stopClass = `${inertClass} inline-flex h-11 cursor-pointer items-center gap-2 rounded-lg border border-solid`
const bodyClass = computed(() => {
  if (!open.value) {
    return 'gap-2.5 px-4 pb-4 pt-3.5'
  }

  return timed.value ? 'gap-3.5 px-4 pb-4 pt-3.5' : 'gap-3.5 px-4 pb-[18px] pt-4 max-sm:gap-3'
})

defineExpose({ focus: focusHeading })
</script>

<template>
  <!-- Told in words: the colour of the band and the marks repeat them. -->
  <section ref="box" :aria-labelledby="`${ids}-heading`" class="flex min-w-0 flex-col overflow-hidden rounded-[10px] border border-line bg-surface">
    <div
      v-if="open && !timed"
      class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 bg-wait-tint px-4 py-2.5 text-warn-ink max-sm:flex-col max-sm:items-start max-sm:gap-y-0.5 max-sm:px-3"
    >
      <h2 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 flex items-center gap-2 text-sm font-semibold leading-5">
        <WaitMark :size="14" />
        {{ WAIT.person }}
      </h2>
      <span class="font-medium">{{ WAIT.until(shortDate(wait.due_at), left) }}</span>
    </div>

    <div class="flex min-w-0 flex-col max-sm:px-3 max-sm:pb-3.5 max-sm:pt-3" :class="bodyClass">
      <h2 v-if="open && timed" :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-medium leading-5 text-muted">
        <WaitMark :size="14" />
        <span>{{ WAIT.time(shortDate(wait.due_at)) }}</span>
        <span v-if="left !== null">{{ WAIT.timeIn(left) }}</span>
      </h2>

      <template v-if="!open">
        <h3 v-if="wait.question" class="m-0 min-w-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ wait.question }}</h3>
        <h2 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 flex min-w-0 items-center gap-2 text-sm font-semibold leading-5">
          <svg v-if="wait.answer === 'stopped'" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none fill-none stroke-ink stroke-[1.6]"><rect x="2.5" y="2.5" width="9" height="9" rx="1.5" /></svg>
          <svg v-else-if="answered" aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="flex-none fill-none stroke-ink stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"><path :d="wait.answer === 'yes' ? 'M3 8.5l3.2 3.2L13 4.8' : 'M4 4l8 8M12 4l-8 8'" /></svg>
          <WaitMark v-else :size="14" />
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ closedWords(wait) }}</span>
        </h2>
        <p v-if="wait.note" class="m-0 max-w-[80ch] whitespace-pre-wrap [overflow-wrap:anywhere]">"{{ wait.note }}"</p>
      </template>

      <p v-if="late !== null" class="m-0 flex max-w-[80ch] items-start gap-2 text-warn-ink">
        <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]"><template v-for="(part, at) in late.split(COMMAND)" :key="at"><span v-if="at > 0" class="font-mono text-[13px]">{{ COMMAND }}</span>{{ part }}</template></span>
      </p>
      <p v-else-if="!open && wait.answer !== 'stopped'" class="m-0 text-muted">{{ WAIT.goesOn }}</p>

      <template v-if="open && !timed">
        <h3 v-if="wait.question" class="m-0 min-w-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ wait.question }}</h3>

        <template v-if="!asking">
          <div
            v-if="wait.shown !== null"
            role="region"
            :aria-label="WAIT.shown"
            tabindex="0"
            class="max-h-[480px] min-w-0 overflow-y-auto whitespace-pre-wrap rounded-lg border border-line-strong px-4 py-3.5 text-base leading-[26px] [overflow-wrap:anywhere] max-sm:p-3 max-sm:leading-[25px]"
          ><p class="m-0 max-w-[68ch]">{{ wait.shown }}</p></div>

          <template v-if="approve">
            <div class="flex max-w-[720px] min-w-0 flex-col gap-1">
              <label :for="`${ids}-note`" class="self-start font-semibold">{{ WAIT.note }}</label>
              <textarea
                :id="`${ids}-note`"
                ref="field"
                v-model="note"
                rows="2"
                :readonly="sent"
                :aria-invalid="fault?.at === 'answer' ? 'true' : undefined"
                :aria-describedby="describedBy('answer')"
                :class="[areaClass, areaBorder('answer')]"
              ></textarea>
              <p v-if="fault?.at === 'answer'" :id="`${ids}-fault`" :key="fault.press" role="alert" :class="faultClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ fault.said }}</span>
              </p>
              <p :id="`${ids}-help`" class="m-0 text-muted">{{ WAIT.noteHelp }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-x-3 gap-y-2.5 max-sm:grid max-sm:grid-cols-2 max-sm:gap-x-2.5">
              <button type="button" :aria-disabled="inert ? 'true' : undefined" class="primary-action" :class="answerClass" @click="answer(true)">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"><path d="M3 8.5l3.2 3.2L13 4.8" /></svg>
                {{ WAIT.yes }}
              </button>
              <button type="button" :aria-disabled="inert ? 'true' : undefined" class="inline-flex border border-solid border-ink bg-surface text-ink" :class="answerClass" @click="answer(false)">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M4 4l8 8M12 4l-8 8" /></svg>
                {{ WAIT.no }}
              </button>
              <span v-if="round !== null" class="ml-auto text-muted max-sm:col-span-2 max-sm:ml-0">{{ round }}</span>
            </div>
          </template>
          <div v-else class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5 text-muted">
            <p class="m-0">{{ WAIT.cannot }}</p>
            <span v-if="round !== null">{{ round }}</span>
          </div>
        </template>
      </template>
      <p v-else-if="open && !approve" class="m-0 text-muted">{{ WAIT.cannot }}</p>

      <template v-if="stoppable">
        <div
          v-if="asking"
          role="group"
          :aria-labelledby="`${ids}-ask`"
          :aria-describedby="answered ? `${ids}-kept` : undefined"
          class="flex min-w-0 flex-col gap-3 rounded-lg border border-line-strong px-4 py-3.5 max-sm:p-3"
        >
          <p :id="`${ids}-ask`" ref="question" tabindex="-1" class="m-0 font-semibold">{{ WAIT.stopAsk(runId) }}</p>
          <p v-if="answered" :id="`${ids}-kept`" class="m-0 text-muted">{{ WAIT.answerKept }}</p>
          <div v-if="open" class="flex max-w-[720px] min-w-0 flex-col gap-1">
            <label :for="`${ids}-stop-note`" class="self-start font-semibold">{{ WAIT.note }}</label>
            <textarea
              :id="`${ids}-stop-note`"
              ref="field"
              v-model="stopNote"
              rows="2"
              :readonly="sent"
              :aria-invalid="fault?.at === 'stop' ? 'true' : undefined"
              :aria-describedby="describedBy('stop')"
              :class="[areaClass, areaBorder('stop')]"
            ></textarea>
            <p v-if="fault?.at === 'stop'" :id="`${ids}-fault`" :key="fault.press" role="alert" :class="faultClass">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ fault.said }}</span>
            </p>
          </div>
          <div class="flex flex-wrap gap-x-3 gap-y-2.5">
            <button type="button" :aria-disabled="inert ? 'true' : undefined" :class="[stopClass, 'border-fail bg-fail px-4 font-semibold text-surface']" @click="stop">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none fill-current"><rect x="2.5" y="2.5" width="9" height="9" rx="1.5" /></svg>
              {{ WAIT.stopButton }}
            </button>
            <button type="button" :aria-disabled="inert ? 'true' : undefined" :class="[stopClass, 'border-line-strong bg-surface px-4 font-medium text-ink']" @click="keep">{{ WAIT.keep }}</button>
          </div>
        </div>
        <div v-else class="flex flex-wrap items-center gap-x-3.5 gap-y-2 border-t border-line pt-3.5 max-sm:flex-col max-sm:items-start max-sm:pt-3">
          <button ref="stopButton" type="button" :aria-disabled="inert ? 'true' : undefined" :class="[stopClass, 'border-line bg-surface px-3.5 font-medium text-ink']" @click="ask">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none fill-none stroke-current stroke-[1.6]"><rect x="2.5" y="2.5" width="9" height="9" rx="1.5" /></svg>
            {{ WAIT.stop }}
          </button>
          <p class="m-0 flex-[1_1_260px] text-muted max-sm:flex-none">{{ WAIT.stopHelp }}</p>
        </div>
      </template>
    </div>
  </section>
</template>
