<script setup lang="ts">
import { computed, nextTick, reactive, ref, shallowRef, useId, watch } from 'vue'
import ChainPlace from '../components/ChainPlace.vue'
import CrumbSlash from '../components/CrumbSlash.vue'
import GraphMap from '../components/GraphMap.vue'
import { browserMedia, canvasPlace, prefersStill } from '../navigation'
import LineParts from '../components/LineParts.vue'
import ReplyBody from '../components/ReplyBody.vue'
import ReplyHead from '../components/ReplyHead.vue'
import PageState from '../components/PageState.vue'
import StaleLine from '../components/StaleLine.vue'
import RunTold from '../components/RunTold.vue'
import FollowRun from '../components/FollowRun.vue'
import RunChain from '../components/RunChain.vue'
import RunActions from '../components/RunActions.vue'
import RunCost from '../components/RunCost.vue'
import RunStatus from '../components/RunStatus.vue'
import RunSteps from '../components/RunSteps.vue'
import SaidLine from '../components/SaidLine.vue'
import StepValues from '../components/StepValues.vue'
import VersionHash from '../components/VersionHash.vue'
import TurnInput from '../components/TurnInput.vue'
import WaitBox from '../components/WaitBox.vue'
import WaitMark from '../components/WaitMark.vue'
import WarningNote from '../components/WarningNote.vue'
import { duration, elapsed, figure, money, refusalWords, unendedWords } from '../format'
import { isSessionEnded, wordsAfterReading } from '../api'
import { calledWords, callsModel } from '../runs/called'
import { bracketedCode, failureWords, STOPPED } from '../runs/failures'
import { datesLine, GO_ON_LOST, goesOnWords, pressFailure, reasonParts, sendOn } from '../runs/goingOn'
import { bandLines, noValueWords, wentOnLines } from '../runs/items'
import { RUN_STATUS, unended } from '../runs/names'
import { useWaitCount } from '../runs/waitCount'
import { earlierRounds, latestWait, nowWaitingWords, openWaitOf, stoppedLine, WAIT, type Refusal } from '../runs/waits'
import { firstStepOf, graphFor, visitedSentence } from '../graph/map'
import { useRunMarks } from '../graph/marks'
import { holds, placeInThread, replyHeading, replyOf } from '../output'
import { conversationPlace } from '../conversations/page'
import { abandonedWords, aroundId, atWorkWords, expiredWords, playingWords, refusedAskedWords, waitingWords } from '../runs'
import { keptWords, loadedWords } from '../skills/words'
import { turnsWords } from '../turns'
import { useRefocus } from '../runs/refocus'
import { useWatchedRun } from '../runs/watched'
import type { RunAnswer, RunStep, VersionDetail } from '../types'
import { lineIconLowClass, nameLink, subheadClass, headingClass, wrapClass, plainListOf, cardClass, failBoxClass, spreadRowOf } from '../style'
import TriangleMark from '../components/TriangleMark.vue'

const props = defineProps<{ id: string }>()

/** Read once: where the browser asks for reduced motion, a reading is shown whole. */
const still = prefersStill(browserMedia())

const { read: data, shown: drawn, behind, told, chainCame, state, quietFailedAt, readAt: readOn, reload, fast, pressed } = useWatchedRun(() => props.id, () => still)

const run = computed(() => drawn.value?.run ?? null)
const chain = computed(() => drawn.value?.chain ?? null)
const { refresh: countWaits } = useWaitCount()

const waiting = computed(() => run.value?.status === RUN_STATUS.waiting)
const wait = computed(() => (run.value === null ? null : latestWait(run.value)))
const rounds = computed(() => earlierRounds(run.value?.waits ?? [], wait.value))
const stopped = computed(() => (run.value?.failure === STOPPED ? stoppedLine(run.value.waits ?? [], run.value.finished_at) : null))

/**
 * A refused press, or a note that was not kept, said here until the next press or another run: the run may have gone on
 * and taken the box with it. With `halts`, those at a press of "Go on", it goes once the run read holds more.
 */
const refused = shallowRef<{ sentence: string; readAgain: boolean; halts?: number } | null>(null)
const refusedAlert = ref<HTMLElement | null>(null)
const waitBox = ref<InstanceType<typeof WaitBox> | null>(null)
const pageHeading = ref<HTMLElement | null>(null)
const runTold = ref<InstanceType<typeof RunTold> | null>(null)

watch(
  () => props.id,
  () => {
    refused.value = null
  },
)

/** Sets the page's alert, which takes the focus. */
function say(said: { sentence: string; readAgain: boolean } | null): void {
  refused.value = said

  if (said !== null) {
    void nextTick(() => refusedAlert.value?.focus())
  }
}

/**
 * What a press on the box came to, also one whose answer came after the page showed another run, of which nothing is
 * said.
 */
async function settled(runId: number, refusal: Refusal | null): Promise<void> {
  void countWaits(true)

  if (String(runId) !== props.id) {
    return
  }

  pressed()
  const said = refusal === null ? null : { sentence: refusal.sentence, readAgain: false }
  say(said)

  if ((refusal === null || refusal.readAgain) && (await reload(true)) && said !== null && refusal?.kept === true && refused.value === said) {
    refused.value = { ...said, readAgain: true }
  }
}

watch(
  () => run.value?.halts?.length ?? 0,
  (halts) => {
    if (refused.value?.halts === undefined || halts <= refused.value.halts) {
      return
    }

    const focused = document.activeElement === refusedAlert.value
    refused.value = null

    if (focused) {
      void refocus()
    }
  },
)

const refocus = useRefocus({ box: waitBox, heading: pageHeading, held: () => behind.value !== null })

const runActions = ref<InstanceType<typeof RunActions> | null>(null)
const goOnLine = useId()
/** The runs whose press of "Go on" is away, up to the end of the reading after it, and those read again after no answer. */
const sending = reactive(new Set<number>())
const readingAgain = reactive(new Set<number>())
const goOnHeld = computed(() => run.value !== null && sending.has(run.value.id))
/** What a press will do, or why the run cannot go on. */
const offerParts = computed(() => (run.value === null ? [] : run.value.go_on?.can ? goesOnWords(run.value) : reasonParts(run.value)))

// The button can leave with the focus on it, by a press or by a read.
watch(
  () => [run.value?.id, run.value?.go_on != null] as const,
  ([id, offered], [before]) => {
    if (id === before && !offered && runActions.value?.holdsFocus()) {
      void refocus()
    }
  },
)

/** Shows the run as the answer of a press gave it until the next reading; the chain is the one read last. */
function hold({ run: taken, can }: RunAnswer): null {
  if (data.value !== null && data.value.run.id === taken.id) {
    readOn.value = new Date()
    data.value = { ...data.value, run: taken, can: can ?? data.value.can }
  }

  return null
}

/** Sends the run on. After no answer it is read again first: more halts than at the press say that it has gone on. */
async function goOn(): Promise<void> {
  const read = run.value

  if (read === null || !read.go_on?.can || sending.has(read.id)) {
    return
  }

  const { id } = read
  const halts = read.halts?.length ?? 0
  refused.value = null
  pressed()
  runTold.value!.forget()
  sending.add(id)

  // After an ended session the run is not read again: the reading would only fail.
  const failure = await sendOn(id, (status, body) => (status === 200 ? hold(body as RunAnswer) : { ...pressFailure(status, body), readAgain: !isSessionEnded(status) }))

  if (failure === null || !failure.lost) {
    await settled(id, failure === null ? null : { sentence: failure.alert, readAgain: failure.readAgain, kept: false })
  } else {
    await lookAgain(id, halts)
  }

  sending.delete(id)

  // Where the reading after the press already holds more, the alert speaks of that going on and stays.
  const said = refused.value as { sentence: string; readAgain: boolean } | null

  if (said !== null && String(id) === props.id && (run.value?.halts?.length ?? 0) <= halts) {
    refused.value = { ...said, halts }
  }
}

async function lookAgain(id: number, halts: number): Promise<void> {
  void countWaits(true)

  if (String(id) !== props.id) {
    return
  }

  readingAgain.add(id)
  const came = await reload(true)
  readingAgain.delete(id)

  if (String(id) !== props.id) {
    return
  }

  // Any reading may have shown it gone on, not only this one.
  const on = (run.value?.halts?.length ?? 0) > halts
  const sentence = wordsAfterReading(GO_ON_LOST, on || (came ? false : null))

  if (sentence !== null) {
    say({ sentence, readAgain: false })
  }
}

// The graph the map read, with the version it belongs to: another run's version never lends its graph to this one.
const held = ref<{ versionId: number; graph: VersionDetail['graph'] | null } | null>(null)
const graph = computed(() => (run.value === null ? null : graphFor(held.value, run.value.version.id)))

// After a read that failed the times stand still until the next answer, since they may be out of date.
const { marks, working, workingMs, waitingStep, steps, standing, now, counted } = useRunMarks(
  () => run.value,
  () => graph.value,
  { stale: () => quietFailedAt.value !== null, counting: () => (chain.value?.unended ?? null) !== null, came: () => readOn.value?.getTime() ?? Date.now() },
)

/**
 * What a run that has not ended says: that it has not, and how its page reads it, or that it was most likely abandoned.
 */
const unendedLine = computed(() => {
  const read = run.value

  if (read === null || read.status !== RUN_STATUS.running) {
    return read === null ? '' : (unendedWords(read.status) ?? '')
  }

  return `${unendedWords(read.status)} ${read.abandoned === true ? abandonedWords() : playingWords(fast.value)}`
})

/** The wait while nobody has answered it. */
const openWait = computed(() => openWaitOf(run.value))

/** The server's clock now: when it read the chain, counted on since. */
const chainNow = computed(() => counted(Date.parse(chain.value?.read_at ?? ''), chainCame.value) || now.value)

const runSoFar = computed(() => (run.value?.status === RUN_STATUS.running ? counted(run.value.running_ms) : null))

/** The text of what was asked or answered, whole from the stored value; the summary's copy is cut. */
function wordsOf(stored: unknown, fallback: string | null): string | null {
  const text = stored !== null && typeof stored === 'object' ? (stored as { text?: unknown }).text : null

  return typeof text === 'string' ? text : fallback
}

const asked = computed(() => (run.value ? wordsOf(run.value.input, run.value.asked) : null))

/** What was asked as a turn: its text, then the rest of the input; a text that is not a string stays among the rest. */
const askedTurn = computed(() => {
  const input = run.value?.input
  const other =
    input !== null && typeof input === 'object' && !Array.isArray(input)
      ? Object.fromEntries(Object.entries(input).filter(([key, value]) => key !== 'text' || typeof value !== 'string'))
      : typeof input === 'string'
        ? null
        : input

  return { text: asked.value, other }
})

/** The reply as stored; the summary's copy of its text only when the stored output says nothing at all. */
const reply = computed(() => {
  const read = replyOf(run.value?.output)

  return !holds(read) && run.value?.answered ? { ...read, text: run.value.answered, said: null } : read
})

const place = computed(() => (run.value ? placeInThread(run.value.thread, run.value.id) : null))
// Every run on a thread names its conversation, one alone on it too; the runs before and after need two.
const placed = computed(() => (run.value ? conversationPlace(run.value.thread, run.value.id) : null))

/** The step the panel shows: the one picked, else the first that called a model, else the first. */
const picked = ref<number | null>(null)

// A step the reader chose takes focus to the panel's heading, which also brings the panel into view on a narrow screen.
const stepHeading = ref<HTMLElement | null>(null)

function choose(sequence: number): void {
  picked.value = sequence
  void nextTick(() => stepHeading.value?.focus())
}

// The step the panel followed while it was at work or waited: kept when that step ends, between two steps, and when the run
// ends, so the panel does not jump back to another step; the next such step is followed in its turn.
const unendedStep = computed(() => working.value ?? waitingStep.value)
const followed = ref<number | null>(null)
watch(unendedStep, (step) => {
  if (step !== null) {
    followed.value = step.sequence
  }
})
// Set back only when another run is read: a read of the same run, again, leaves the reader's choice where it is.
watch(
  () => run.value?.id,
  () => {
    picked.value = null
    followed.value = unendedStep.value?.sequence ?? null
  },
)

const selected = computed<RunStep | null>(
  () =>
    steps.value.find((step) => step.sequence === picked.value) ??
    unendedStep.value ??
    steps.value.find((step) => step.sequence === followed.value) ??
    steps.value.find(callsModel) ??
    steps.value[0] ??
    null,
)

const going = computed(() => run.value !== null && unended(run.value.status))

/** Keeps the panel at the step whose values a person uses, while the run goes on. */
function stay(): void {
  if (going.value) {
    picked.value = selected.value?.sequence ?? null
  }
}

/** The step the panel follows: the one at work or waited at, else the last shown. */
const newest = computed(() => unendedStep.value ?? steps.value.at(-1) ?? null)

/** Back to following the run; the button goes, so the panel's heading takes the focus. */
function follow(): void {
  followed.value = newest.value?.sequence ?? null
  picked.value = null
  void nextTick(() => stepHeading.value?.focus())
}

const visited = computed(() => (graph.value === null ? null : visitedSentence(behind.value?.run.steps ?? steps.value, graph.value.nodes)))
/** How much of the graph the run visited, and, while it is played, its step at work. */
const routeWords = computed(() => [visited.value, working.value === null ? null : atWorkWords(working.value, workingMs.value)].filter((part) => part !== null).join(' '))
/** The line of what waits, in three parts: its node's id is drawn as an id. */
const nowWaiting = computed(() => {
  if (waitingStep.value === null || openWait.value === null) {
    return null
  }

  return aroundId(nowWaitingWords(openWait.value, waitingStep.value), waitingStep.value.node_id)
})
/** The sentences above what was asked: of each step whose failure the run went on from. */
const goneOn = computed(() => wentOnLines(run.value?.status ?? '', standing.value, 'The step '))
const dates = computed(() => (run.value === null ? '' : datesLine(run.value)))

/** A node chosen on the map is its first step chosen in the table; a node no step visited does nothing. */
function chooseNode(nodeId: string): void {
  const sequence = firstStepOf(steps.value, nodeId)

  if (sequence !== null) {
    choose(sequence)
  }
}

/** What stands for the values a step does not hold. */
const noValues = (step: RunStep) => noValueWords(step, { working: working.value, unended: unendedStep.value, waiting: waitingStep.value, wait: openWait.value })

/** What the shown step called, as its panel says it. */
const calledRun = computed(() => {
  const cost = run.value?.cost_usd ?? null

  return selected.value === null ? null : calledWords(selected.value, cost === null ? null : Number(cost))
})

const kind = (step: RunStep) =>
  [step.type, step.provider !== null || step.model !== null ? [step.provider, step.model].filter((part) => part !== null).join(' / ') : null]
    .filter((part) => part !== null)
    .join(', ')

const tokens = (step: RunStep): [string, number][] => [
  ['New input tokens', step.input_tokens],
  ['From cache', step.cache_read_tokens],
  ['Written to cache', step.cache_write_tokens],
  ['Output tokens', step.output_tokens],
]
</script>

<template>
  <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
    <RouterLink to="/runs" class="text-muted no-underline">Runs</RouterLink>
    <CrumbSlash />
    <h1 ref="pageHeading" tabindex="-1" class="m-0 text-base font-semibold leading-6 text-ink">Run {{ id }}</h1>
  </nav>
  <RunTold ref="runTold" :run="told" @changed="countWaits(true)" />

  <StaleLine :state="state" :failed-at="quietFailedAt" :read-at="readOn" />
  <PageState :state="state">
    <template v-if="run">
      <div class="flex flex-wrap items-center gap-x-[18px] gap-y-2">
        <RunStatus :status="run.status" :failure="run.failure" :expired="run.expired" />
        <span class="text-muted">{{ run.flow.name }}, version {{ run.version.number }}</span>
        <VersionHash :hash="run.version.hash" />
        <RouterLink
          v-if="run.evaluation"
          :to="
            run.evaluation.result_id !== null
              ? `/evaluations/${run.evaluation.id}/plays/${run.evaluation.result_id}`
              : `/evaluations/${run.evaluation.id}`
          "
          class="text-muted underline"
          >played by evaluation {{ run.evaluation.id
          }}<template v-if="run.evaluation.case_id !== null">, case {{ run.evaluation.case_id }}</template
          ><template v-if="run.evaluation.run_index !== null">, play {{ run.evaluation.run_index }}</template></RouterLink
        >
        <span v-if="run.duration_ms !== null" class="font-mono text-[13px]">{{ unended(run.status) ? WAIT.played(elapsed(run.duration_ms)) : duration(run.duration_ms) }}</span>
        <span v-else-if="runSoFar !== null" class="font-mono text-[13px]">{{ WAIT.soFar(elapsed(runSoFar)) }}</span>
        <span v-if="!waiting" class="font-mono text-[13px]"><RunCost :run="run" /></span>
        <span v-else-if="run.cost_usd !== null" class="font-mono text-[13px]">{{ WAIT.soFar(money(run.cost_usd)) }}</span>
        <RunActions
          ref="runActions"
          :go-on="run.go_on ? { off: !run.go_on.can || goOnHeld, describedby: goOnLine } : null"
          :case-to="drawn?.can?.case ? { name: 'case-new', params: { slug: run.flow.slug }, query: { run: run.id } } : null"
          @go-on="goOn"
        />
      </div>

      <p v-if="dates !== ''" class="m-0 text-muted">{{ dates }}</p>

      <nav v-if="placed" aria-label="Its thread" class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <!-- Its place, in the conversation's words; the conversation's name is the way to it. -->
        <span v-if="placed && run.thread" class="text-muted"
          >{{ placed.said }}<RouterLink :to="{ name: 'conversation', params: { id: run.thread.id } }" class="font-mono text-[13px] font-medium text-ink underline">{{ placed.key }}</RouterLink></span
        >
        <RouterLink v-if="place && place.before !== null" :to="`/runs/${place.before}`" class="font-medium text-ink underline">Run before</RouterLink>
        <RouterLink v-if="place && place.after !== null" :to="`/runs/${place.after}`" class="font-medium text-ink underline">Run after</RouterLink>
        <RouterLink v-if="run.thread" :to="{ name: 'runs', query: { thread: run.thread.id } }" class="font-medium text-ink underline">The runs of this thread</RouterLink>
      </nav>

      <ChainPlace v-if="chain" :chain="chain" :own="run.id" :awaited-by="run.awaited_by" />

      <div v-if="goneOn.length > 0" class="flex flex-col gap-1.5">
        <WarningNote v-for="(parts, at) in goneOn" :key="at" max="80ch"><LineParts :parts="parts" code="font-mono text-[13px]" /></WarningNote>
      </div>

      <section
        :aria-label="waiting ? WAIT.sectionLabel : 'What was asked and what was answered'"
        :class="[cardClass, (run.waits ?? []).length > 0 ? 'gap-3.5 px-[18px] pb-[18px] pt-4 max-sm:gap-3 max-sm:px-3 max-sm:pb-3.5 max-sm:pt-3' : 'gap-2.5 px-[18px] py-4']"
      >
        <TurnInput :turn="askedTurn" label="Asked" empty="No text was asked." class="text-[15px] leading-[22px]">
          <template #name="{ label }"><h2 :class="subheadClass">{{ label }}</h2></template>
        </TurnInput>

        <SaidLine :said="null" :reading="readingAgain.has(run.id) ? GO_ON_LOST.reading : null" />

        <div v-if="refused !== null" ref="refusedAlert" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 rounded-lg border border-fail-line bg-fail-tint px-3 py-2.5 text-fail-ink">
          <p class="m-0 flex items-start gap-1.5 font-semibold">
            <TriangleMark :size="14" :drawing="14" :class="lineIconLowClass" />
            <span :class="wrapClass">{{ refused.sentence }}</span>
          </p>
          <p v-if="refused.readAgain" class="m-0 ml-5">{{ WAIT.readAgain }}</p>
        </div>

        <div v-if="run.expired" class="flex flex-col gap-1.5">
          <h2 :class="subheadClass">Expired</h2>
          <p class="m-0 max-w-[80ch] whitespace-pre-wrap break-words">{{ run.error ?? run.expired_error }}</p>
          <p class="m-0 text-muted">{{ expiredWords(run) }}</p>
        </div>

        <div v-else-if="unendedWords(run.status) !== null" class="flex flex-col gap-1.5">
          <p class="m-0 text-muted">{{ unendedLine }}</p>
          <p v-if="run.status === RUN_STATUS.queued" class="m-0 text-muted">{{ waitingWords(run, fast) }}</p>
        </div>

        <template v-else-if="waiting">
          <WaitBox
            v-if="wait !== null"
            ref="waitBox"
            :key="wait.id"
            :run-id="run.id"
            :wait="wait"
            :approve="drawn?.can?.approve === true"
            :late="run.late ?? null"
            :now="now"
            :awaited-by="run.awaited_by"
            :go-on="drawn?.can?.goOn === true"
            :settled="settled"
            @pressed="refused = null"
            @gone="refocus"
          />
        </template>

        <template v-else-if="run.status === RUN_STATUS.failed">
          <div :class="failBoxClass">
            <h2 class="m-0 text-[13px] font-semibold leading-[18px]">
              Failed<template v-if="run.failure">: {{ failureWords(run.failure) }}</template
              ><template v-if="bracketedCode(run.failure) !== null"> (<span class="font-mono font-medium text-muted">{{ bracketedCode(run.failure) }}</span>)</template>
            </h2>
            <p class="m-0 max-w-[80ch] whitespace-pre-wrap break-words">{{ run.error }}</p>
            <p v-for="(parts, at) in bandLines(run)" :key="at" class="m-0" :class="wrapClass"><LineParts :parts="parts" code="font-mono text-[13px]" /></p>
          </div>
          <div v-if="stopped !== null" class="flex min-w-0 flex-col gap-1">
            <p class="m-0 flex items-center gap-2 font-semibold">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none fill-none stroke-ink stroke-[1.6]"><rect x="2.5" y="2.5" width="9" height="9" rx="1.5" /></svg>
              <span :class="wrapClass">{{ stopped.said }}</span>
            </p>
            <p v-if="stopped.note !== null" class="m-0 max-w-[80ch] whitespace-pre-wrap [overflow-wrap:anywhere]">"{{ stopped.note }}"</p>
          </div>
        </template>

        <div v-else-if="run.status === RUN_STATUS.refused" class="flex flex-col gap-1.5">
          <h2 :class="subheadClass">
            Refused<template v-if="run.failure">: {{ failureWords(run.failure) }} (<span class="font-mono font-medium text-muted">{{ run.failure }}</span>)</template>
          </h2>
          <p v-if="reply.text !== null" class="m-0 max-w-[70ch] whitespace-pre-wrap break-words text-[15px] leading-[22px]">{{ reply.text }}</p>
          <p v-else-if="run.failure !== 'overlap'" class="m-0 text-muted">{{ refusalWords() }}</p>
          <p v-if="refusedAskedWords(run) !== ''" class="m-0 text-muted">{{ refusedAskedWords(run) }}</p>
        </div>

        <div v-else class="flex flex-col gap-1.5">
          <ReplyBody :reply="reply" label="Answered" class="text-[15px] leading-[22px]">
            <template #name="{ label }">
              <ReplyHead tag="h2" :label="label" :at="run.ended_at" :by="holds(reply) ? replyHeading(run.fixed, run.called_model) : null" />
            </template>
          </ReplyBody>
        </div>

        <p v-if="run.go_on" :id="goOnLine" class="m-0 max-w-[80ch] text-muted" :class="wrapClass"><LineParts :parts="offerParts" /></p>

        <section v-if="rounds.length > 0" aria-labelledby="rounds-heading" class="flex min-w-0 flex-col gap-1.5">
          <h2 id="rounds-heading" :class="subheadClass">{{ WAIT.earlier }}</h2>
          <ol :class="plainListOf('gap-2')">
            <li v-for="(round, at) in rounds" :key="at" class="flex flex-col gap-0.5 border-t border-line pt-2" :class="wrapClass">
              <span>{{ round.said }}</span>
              <span v-if="round.note !== null" class="max-w-[80ch] whitespace-pre-wrap text-muted">"{{ round.note }}"</span>
            </li>
          </ol>
        </section>
      </section>

      <RunChain v-if="chain" :chain="chain" :own="run.id" :now="chainNow" />

      <section
        aria-labelledby="route-heading"
        class="flex flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] pb-4 pt-3.5"
        :class="(run.waits ?? []).length > 0 ? 'max-sm:px-3.5 max-sm:pb-3.5 max-sm:pt-3' : ''"
      >
        <h2 id="route-heading" :class="headingClass">The route on the graph</h2>
        <GraphMap
          :key="run.version.id"
          :version-id="run.version.id"
          v-bind="marks"
          :chosen="selected === null ? [] : [selected.node_id]"
          low
          @select="chooseNode"
          @read="(versionId, read) => (held = { versionId, graph: read })"
        />
        <!-- What waits is a sentence of the line; on a phone, where the map's names are too small to read, it stands
             apart, first. -->
        <div :class="[spreadRowOf('gap-y-1'), nowWaiting !== null ? 'max-sm:flex-col max-sm:items-stretch max-sm:gap-2.5' : '']">
          <p v-if="nowWaiting !== null" class="m-0 min-w-0 text-muted max-sm:flex max-sm:flex-col-reverse max-sm:gap-2.5">
            <span v-if="routeWords !== ''">{{ routeWords }}</span>
            {{ ' ' }}
            <span class="max-sm:flex max-sm:items-center max-sm:gap-2.5 max-sm:rounded-lg max-sm:bg-wait-tint max-sm:px-3 max-sm:py-2.5 max-sm:text-warn-ink">
              <WaitMark :size="14" class="sm:hidden" />
              <span :class="wrapClass"
                >{{ nowWaiting.before }}<span class="font-mono text-[13px] max-sm:font-medium sm:text-ink">{{ nowWaiting.id }}</span
                >{{ nowWaiting.after }}</span
              >
            </span>
          </p>
          <p v-else-if="routeWords !== ''" class="m-0 text-muted">{{ routeWords }}</p>
          <RouterLink
            :to="canvasPlace(run.flow.slug, run.version.number)"
            class="font-medium text-ink underline"
            :class="nowWaiting !== null ? 'max-sm:flex max-sm:min-h-11 max-sm:items-center max-sm:self-start' : ''"
          >
            Open the canvas
          </RouterLink>
        </div>
      </section>

      <p v-if="steps.length === 0" class="m-0 text-muted">No step was recorded.</p>

      <!-- Side by side once the row holds both (560 + 20 + 420 px): the two boxes share the row. -->
      <div v-else class="flex flex-wrap items-start gap-5">
        <RunSteps
          :run="run"
          :selected="selected"
          :working="working"
          :working-ms="workingMs"
          :waiting-step="waitingStep"
          @choose="choose"
        />

        <section
          v-if="selected"
          aria-labelledby="step-heading"
          tabindex="0"
          class="flex min-w-0 flex-[1_1_420px] flex-col gap-3 rounded-xl border-2 bg-surface px-[18px] pb-[18px] pt-3.5 lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto"
          :class="selected === waitingStep ? 'border-warn-ink' : 'border-accent'"
        >
          <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
            <h2 id="step-heading" ref="stepHeading" tabindex="-1" :class="headingClass">
              Step {{ selected.sequence }}, <span class="font-mono text-[15px] font-medium">{{ selected.node_id }}</span>
            </h2>
            <span class="text-muted">{{ kind(selected) }}</span>
            <FollowRun v-if="going && picked !== null && selected !== newest" @follow="follow" @gone="stepHeading?.focus()" />
          </div>

          <dl v-if="callsModel(selected)" class="m-0 grid grid-cols-[repeat(auto-fit,minmax(110px,1fr))] gap-2">
            <div v-for="[label, number] in tokens(selected)" :key="label" class="flex flex-col rounded-lg bg-ground px-2.5 py-2">
              <dt class="text-[13px] text-muted">{{ label }}</dt>
              <dd class="m-0 text-base font-semibold leading-6">{{ figure(number) }}</dd>
            </div>
            <div class="flex flex-col rounded-lg bg-ground px-2.5 py-2 sm:hidden">
              <dt class="text-[13px] text-muted">Cost</dt>
              <dd class="m-0 text-base font-semibold leading-6">{{ money(selected.cost_usd) }}</dd>
            </div>
          </dl>

          <div v-if="selected === working" class="flex items-center gap-2.5 rounded-lg bg-fail-tint px-3 py-2.5">
            <svg aria-hidden="true" width="12" height="12" viewBox="0 0 12 12" class="plexus-at-work flex-none"><circle cx="6" cy="6" r="5" class="fill-accent" /></svg>
            <p class="m-0">
              <strong class="font-semibold">Running<template v-if="workingMs !== null"> for {{ elapsed(workingMs) }}</template>.</strong>
              Its tokens, its cost and what it returned are written when it ends; this panel then shows them.
            </p>
          </div>

          <div v-if="selected.error || selected.failure" :class="failBoxClass">
            <p v-if="selected.failure" class="m-0 font-semibold">Failed: {{ failureWords(selected.failure) }}</p>
            <p v-if="selected.error" class="m-0 whitespace-pre-wrap break-words">{{ selected.error }}</p>
          </div>

          <p v-if="turnsWords(selected.turns) !== null" class="m-0 min-w-0" :class="turnsWords(selected.turns)?.warn ? 'text-warn-ink' : ''">
            {{ turnsWords(selected.turns)?.text }}
          </p>
          <p v-if="keptWords(selected.kept_skills) !== null" class="m-0" :class="wrapClass">{{ keptWords(selected.kept_skills) }}</p>
          <p v-if="loadedWords(selected.loaded_skills) !== null" class="m-0" :class="wrapClass">{{ loadedWords(selected.loaded_skills) }}</p>

          <p v-if="calledRun !== null" class="m-0 max-w-[80ch]" :class="wrapClass"><LineParts :parts="calledRun.parts" :link="nameLink" /></p>

          <StepValues :step="selected" :none="noValues(selected)" @focusin="stay" @click="stay" />
        </section>
      </div>
    </template>
  </PageState>
</template>
