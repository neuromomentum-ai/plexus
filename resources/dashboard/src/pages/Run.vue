<script setup lang="ts">
import { computed, nextTick, reactive, ref, shallowRef, useId, watch } from 'vue'
import CalledRunLine from '../components/CalledRunLine.vue'
import ChainPlace from '../components/ChainPlace.vue'
import CrumbSlash from '../components/CrumbSlash.vue'
import GoOnButton from '../components/GoOnButton.vue'
import GraphMap from '../components/GraphMap.vue'
import { canvasPlace } from '../navigation'
import JsonBlock from '../components/JsonBlock.vue'
import LineParts from '../components/LineParts.vue'
import OutputFields from '../components/OutputFields.vue'
import ReplyText from '../components/ReplyText.vue'
import PageState from '../components/PageState.vue'
import StaleLine from '../components/StaleLine.vue'
import RunChain from '../components/RunChain.vue'
import RunCost from '../components/RunCost.vue'
import RunStatus from '../components/RunStatus.vue'
import SaidLine from '../components/SaidLine.vue'
import VersionHash from '../components/VersionHash.vue'
import TurnInput from '../components/TurnInput.vue'
import WaitBox from '../components/WaitBox.vue'
import WaitMark from '../components/WaitMark.vue'
import WarningNote from '../components/WarningNote.vue'
import { count, duration, elapsed, figure, money, refusalWords, statusWord, unendedWords, usd } from '../format'
import { isSessionEnded, wordsAfterReading } from '../api'
import { calledWords, usdCell } from '../runs/called'
import { bracketedCode, failedNodes, failureReason, failureWords, handledNodes, shortReason, STOPPED } from '../runs/failures'
import { datesLine, GO_ON_LOST, goesOnWords, pressFailure, reasonParts, sendOn, wentOnWords } from '../runs/goingOn'
import { RUN_STATUS, unended } from '../runs/names'
import { useWaitCount } from '../runs/waitCount'
import { chipWords, closedWords, earlierRounds, latestWait, nothingYetWords, nowWaitingWords, stoppedLine, WAIT, waitedMs, waitOfStep, type Refusal } from '../runs/waits'
import { atWork, into, visits } from '../graph/live'
import { firstStepOf, graphFor, visitedSentence } from '../graph/map'
import { route } from '../graph/route'
import { holds, placeInThread, replyHeading, replyOf } from '../output'
import { conversationPlace } from '../conversations/page'
import { usePoll, useTicker } from '../poll'
import { useResource } from '../resource'
import { abandonedWords, atWorkWords, expiredWords, playingWords, pollMs, readsAgain, refusedAskedWords, waitingWords } from '../runs'
import { keptWords, loadedWords } from '../skills/words'
import { turnsWords } from '../turns'
import type { RunAnswer, RunStep, RunWait, VersionDetail } from '../types'
import { lineIconLowClass, nameLink, subheadClass, headingClass, wrapClass } from '../style'
import TriangleMark from '../components/TriangleMark.vue'

const props = defineProps<{ id: string }>()

const { data, state, quietFailedAt, readAt: readOn, reload } = useResource<RunAnswer>(() => `runs/${encodeURIComponent(props.id)}`)

const run = computed(() => data.value?.run ?? null)
const chain = computed(() => data.value?.chain ?? null)

/** Whether a run is still played or waits, or a run of its chain does. */
const goesOn = ({ run, chain }: RunAnswer): boolean => readsAgain(run) || (chain?.unended ?? null) !== null

/** Whether a run of the chain ended under a minute before the server read it. */
const justEnded = ({ chain }: RunAnswer): boolean => chain?.rows.some((row) => Date.parse(chain.read_at ?? '') - Date.parse(row.finished_at ?? '') < 60_000) ?? false

// The page is read again, quietly, while its run or the chain goes on; a wait can last for days, so it is read in a visible
// tab alone. A run's end is stored before the runs that it starts: the page looks once more after it finds that nothing
// goes on, and after it is opened on a chain that has just ended.
const lastLook = ref(false)
watch(data, (read, before) => {
  lastLook.value = read !== null && !goesOn(read) && (before?.run.id === read.run.id ? goesOn(before) : justEnded(read))
})
const played = computed(() => run.value !== null && readsAgain(run.value))
usePoll(
  () => data.value !== null && (goesOn(data.value) || lastLook.value),
  () => reload(true),
  () => (run.value === null ? 0 : pollMs(run.value)),
  () => run.value?.status === RUN_STATUS.waiting || (!played.value && chain.value?.unended === RUN_STATUS.waiting),
)

// What a screen reader is told when a read finds the run in another status than the one shown, at another wait, or its wait
// answered; nothing on arrival.
const told = ref('')
let shown: { id: number; word: string; wait: RunWait | null; halts: number } | null = null
const { refresh: countWaits } = useWaitCount()

watch(run, (read) => {
  if (read === null) {
    return
  }

  const word = statusWord(read.status, read.expired)
  const latest = latestWait(read)
  // A run sent on that has failed again reads the same word as before.
  const halts = read.halts?.length ?? 0

  if (shown === null || shown.id !== read.id) {
    told.value = ''
  } else if (shown.word !== word || halts > shown.halts) {
    told.value = `Run ${read.id} is now ${word}.`
    void countWaits(true)
  } else if (latest !== null && (shown.wait?.id !== latest.id || shown.wait.answer !== latest.answer)) {
    void countWaits(true)
    told.value = latest.answer === null ? nowWaitingWords(latest, { sequence: latest.step, node_id: latest.node_id }) : closedWords(latest)
  }

  shown = { id: read.id, word, wait: latest, halts }
})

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

/**
 * A read took the box with the focus in it: to the next round's box if there is one, else to the page's heading, with
 * no scroll.
 */
async function refocus(): Promise<void> {
  await nextTick()

  if (waitBox.value !== null) {
    waitBox.value.focus()
  } else {
    pageHeading.value?.focus({ preventScroll: true })
  }
}

const goOnButton = ref<InstanceType<typeof GoOnButton> | null>(null)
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
    if (id === before && !offered && goOnButton.value?.holdsFocus()) {
      void refocus()
    }
  },
)

/** Shows the run as the answer of a press gave it until the next reading; the chain is the one read last. */
function hold({ run: taken, can }: RunAnswer): null {
  if (data.value !== null && data.value.run.id === taken.id) {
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
  // So that the same status is heard again.
  told.value = ''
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

const steps = computed(() => run.value?.steps ?? [])

/**
 * What a run that has not ended says: that it has not, and how its page reads it, or that it was most likely abandoned.
 */
const unendedLine = computed(() => {
  const read = run.value

  if (read === null || read.status !== RUN_STATUS.running) {
    return read === null ? '' : (unendedWords(read.status) ?? '')
  }

  return `${unendedWords(read.status)} ${read.abandoned === true ? abandonedWords() : playingWords()}`
})

/** The step at work in a run being played, if one is. */
const working = computed(() => (run.value === null ? null : atWork(run.value.status, steps.value)))

/** The step a run waits at, whose port its answer will write. */
const waitingStep = computed(() => {
  const step = steps.value.at(-1)

  return waiting.value && step?.port === null ? step : null
})

/** The wait while nobody has answered it; an answered one still holds its run until a worker takes the run on. */
const openWait = computed(() => (wait.value?.answer === null ? wait.value : null))

// The times the server gave count on between reads, once a second by this page's own clock, while a step is at work or the
// chain goes on. After a read that failed they stand still until the next answer, since they may be out of date.
const readAt = ref(Date.now())
const now = ref(Date.now())
watch(run, () => {
  readAt.value = Date.now()
  now.value = readAt.value
})
useTicker(() => (working.value !== null || (chain.value?.unended ?? null) !== null) && quietFailedAt.value === null, () => {
  now.value = Date.now()
}, 1000)

/** A time the server gave, counted on since it was read; null when it gave none. */
function counted(ms: number | null | undefined): number | null {
  return ms === null || ms === undefined ? null : ms + Math.max(0, now.value - readAt.value)
}

/** The server's clock now: when it read the chain, counted on since. */
const chainNow = computed(() => counted(Date.parse(chain.value?.read_at ?? '')) || now.value)

// The server counts a step's time from its start, a wait included: of a step that waited no time is said while it is at work.
const workingMs = computed(() => (working.value === null || waitOfStep(run.value?.waits ?? [], working.value.sequence) !== null ? null : counted(working.value.running_ms)))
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

const calls = (step: RunStep) => step.model !== null

/** The step the panel shows: the one picked, else the first that called a model, else the first. */
const picked = ref<number | null>(null)
// Set back only when another run is read: a read of the same run, again, leaves the reader's choice where it is.
watch(
  () => run.value?.id,
  () => {
    picked.value = null
  },
)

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
watch(
  () => run.value?.id,
  () => {
    followed.value = unendedStep.value?.sequence ?? null
  },
)

const selected = computed<RunStep | null>(
  () =>
    steps.value.find((step) => step.sequence === picked.value) ??
    unendedStep.value ??
    steps.value.find((step) => step.sequence === followed.value) ??
    steps.value.find(calls) ??
    steps.value[0] ??
    null,
)

// The graph the map read, with the version it belongs to: another run's version never lends its graph to this one.
const held = ref<{ versionId: number; graph: VersionDetail['graph'] | null } | null>(null)
const graph = computed(() => (run.value === null ? null : graphFor(held.value, run.value.version.id)))
const lit = computed(() => (graph.value === null ? null : route(steps.value, graph.value.edges, graph.value.nodes)))
const visited = computed(() => (graph.value === null ? null : visitedSentence(steps.value, graph.value.nodes)))
/**
 * On the map: the node at work or waiting and its chip, the connection into the one at work, and the nodes visited more
 * than once.
 */
const running = computed(() => {
  if (waitingStep.value !== null) {
    return { node: waitingStep.value.node_id, words: openWait.value === null ? WAIT.waitingMark : chipWords(openWait.value), waiting: true as const }
  }

  return working.value === null ? null : { node: working.value.node_id, words: workingMs.value === null ? 'running' : `running ${elapsed(workingMs.value)}` }
})
const flowing = computed(() => (graph.value === null ? null : into(steps.value, graph.value.edges, graph.value.nodes, working.value)))
/** How much of the graph the run visited, and, while it is played, its step at work. */
const routeWords = computed(() => [visited.value, working.value === null ? null : atWorkWords(working.value, workingMs.value)].filter((part) => part !== null).join(' '))
/** The line of what waits, in three parts: its node's id is drawn as an id. */
const nowWaiting = computed(() => {
  if (waitingStep.value === null || openWait.value === null) {
    return null
  }

  const id = waitingStep.value.node_id
  const words = nowWaitingWords(openWait.value, waitingStep.value)
  const at = words.indexOf(`, ${id}, `) + 2

  return { before: words.slice(0, at), id, after: words.slice(at + id.length) }
})
const visitCounts = computed(() => (graph.value === null ? new Map<string, number>() : visits(steps.value, graph.value.nodes)))

/** The steps whose doing stands: a going on undoes the step it goes on from and those after it. */
const standing = computed(() => steps.value.filter((step) => !step.undone))
/** The steps the sentences above what was asked name; a run that ended failed has none. */
const goneOnFrom = computed(() => (run.value?.status === RUN_STATUS.failed ? [] : handledNodes(standing.value)))
/** The nodes that carry the triangle on the map. */
const failed = computed(() => failedNodes(run.value?.status ?? '', standing.value))
const dates = computed(() => (run.value === null ? '' : datesLine(run.value)))
/** The goings on that divide the steps after the step `sequence`. */
const wentOnAfter = (sequence: number) => (run.value?.halts ?? []).filter((halt) => halt.after_step === sequence)
/** The step of the type `fail` that ended the run. */
const endedBy = computed(() => (run.value?.failure === 'ended' ? (steps.value.filter((step) => step.type === 'fail').at(-1)?.node_id ?? null) : null))

/** What the line under a failed step's row says: its failure, the reason, and the try that followed. */
function failedRow(step: RunStep): string {
  if (step.failure === STOPPED) {
    return `Failed: ${failureWords(step.failure)}`
  }

  const reason = shortReason(failureReason(step.error))
  const said = `Failed: ${failureWords(step.failure)}${reason === '' ? '' : `. ${reason}`}`
  const next = step.tried_again

  return next ? `${said}${/[.!?…]$/.test(said) ? '' : '.'} Tried again, try ${next.number} of ${next.of}.` : said
}

/** A node chosen on the map is its first step chosen in the table; a node no step visited does nothing. */
function chooseNode(nodeId: string): void {
  const sequence = firstStepOf(steps.value, nodeId)

  if (sequence !== null) {
    choose(sequence)
  }
}

/** A step's time in words: how long it waited when it did, since its own time is then only the time played. */
function timeWords(step: RunStep): string {
  if (step === waitingStep.value) {
    return ''
  }

  const its = waitOfStep(run.value?.waits ?? [], step.sequence)
  const waited = its === null ? null : waitedMs(its)

  return waited === null ? duration(step.duration_ms) : WAIT.waited(waited)
}

/** What stands for the output of a step that has none. */
function returnedWords(step: RunStep): string {
  if (step !== waitingStep.value || openWait.value === null) {
    return step === unendedStep.value ? 'Nothing yet.' : 'Nothing recorded.'
  }

  return nothingYetWords(openWait.value)
}

const last = computed(() => steps.value[steps.value.length - 1])
const leftBy = (step: RunStep) => (step === last.value && step.type === 'output' ? 'ends the run' : (step.port ?? ''))

const stepCost = (step: RunStep) => usdCell(step) ?? (step.cost_usd === null && !calls(step) ? '' : usd(step.cost_usd))

/** What the shown step called, as its panel says it. */
const calledRun = computed(() => {
  const cost = run.value?.cost_usd ?? null

  return selected.value === null ? null : calledWords(selected.value, cost === null ? null : Number(cost))
})

const stepsTitle = computed(
  () => `The route, ${count(steps.value.length, 'step')}${waiting.value || run.value?.status === RUN_STATUS.running ? ' so far' : ''}`,
)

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

const cell = 'px-2 py-[7px] max-sm:px-1.5'
const firstCell = 'pl-[18px] max-sm:pl-3.5'
</script>

<template>
  <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
    <RouterLink to="/runs" class="text-muted no-underline">Runs</RouterLink>
    <CrumbSlash />
    <h1 ref="pageHeading" tabindex="-1" class="m-0 text-base font-semibold leading-6 text-ink">Run {{ id }}</h1>
  </nav>
  <p role="status" aria-label="The run's status" class="sr-only">{{ told }}</p>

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
        <GoOnButton
          v-if="run.go_on"
          ref="goOnButton"
          :off="!run.go_on.can || goOnHeld"
          :describedby="goOnLine"
          class="ml-auto"
          @click="goOn"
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

      <div v-if="goneOnFrom.length > 0" class="flex flex-col gap-1.5">
        <WarningNote v-for="node in goneOnFrom" :key="node" max="80ch"
          >The step <span class="font-mono text-[13px]">{{ node }}</span> failed and the run went on by its port <span class="font-mono text-[13px]">error</span>.</WarningNote
        >
      </div>

      <section
        :aria-label="waiting ? WAIT.sectionLabel : 'What was asked and what was answered'"
        class="flex flex-col rounded-xl border border-line bg-surface"
        :class="(run.waits ?? []).length > 0 ? 'gap-3.5 px-[18px] pb-[18px] pt-4 max-sm:gap-3 max-sm:px-3 max-sm:pb-3.5 max-sm:pt-3' : 'gap-2.5 px-[18px] py-4'"
      >
        <div class="flex flex-col gap-0.5">
          <h2 :class="subheadClass">Asked</h2>
          <TurnInput :turn="askedTurn" empty="No text was asked." class="text-[15px] leading-[22px]" />
        </div>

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
          <p v-if="run.status === RUN_STATUS.queued" class="m-0 text-muted">{{ waitingWords(run) }}</p>
        </div>

        <template v-else-if="waiting">
          <WaitBox
            v-if="wait !== null"
            ref="waitBox"
            :key="wait.id"
            :run-id="run.id"
            :wait="wait"
            :approve="data?.can?.approve === true"
            :late="run.late ?? null"
            :now="now"
            :awaited-by="run.awaited_by"
            :go-on="data?.can?.goOn === true"
            :settled="settled"
            @pressed="refused = null"
            @gone="refocus"
          />
        </template>

        <template v-else-if="run.status === RUN_STATUS.failed">
          <div class="flex flex-col gap-1 rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink">
            <h2 class="m-0 text-[13px] font-semibold leading-[18px]">
              Failed<template v-if="run.failure">: {{ failureWords(run.failure) }}</template
              ><template v-if="bracketedCode(run.failure) !== null"> (<span class="font-mono font-medium text-muted">{{ bracketedCode(run.failure) }}</span>)</template>
            </h2>
            <p class="m-0 max-w-[80ch] whitespace-pre-wrap break-words">{{ run.error }}</p>
            <p v-if="endedBy !== null" class="m-0" :class="wrapClass">Ended by the step <span class="font-mono text-[13px]">{{ endedBy }}</span>.</p>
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
          <div class="flex flex-col gap-0.5">
            <h2 :class="subheadClass">
              Answered<template v-if="run.ended_at"> at <span class="font-mono font-medium text-ink">{{ run.ended_at }}</span></template>
            </h2>
            <p v-if="holds(reply) && replyHeading(run.fixed, run.called_model)" class="m-0 text-[13px] text-muted">{{ replyHeading(run.fixed, run.called_model) }}</p>
          </div>
          <ReplyText v-if="reply.text !== null" :text="reply.text" paragraph-class="m-0 max-w-[70ch] whitespace-pre-wrap break-words text-[15px] leading-[22px]" />
          <p v-else-if="reply.said" class="m-0 text-muted">{{ reply.said }}</p>
          <JsonBlock v-if="reply.whole !== null" :value="reply.whole" />
          <OutputFields :fields="reply.fields" />
        </div>

        <p v-if="run.go_on" :id="goOnLine" class="m-0 max-w-[80ch] text-muted" :class="wrapClass"><LineParts :parts="offerParts" /></p>

        <section v-if="rounds.length > 0" aria-labelledby="rounds-heading" class="flex min-w-0 flex-col gap-1.5">
          <h2 id="rounds-heading" :class="subheadClass">{{ WAIT.earlier }}</h2>
          <ol class="m-0 flex list-none flex-col gap-2 p-0">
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
          :lit="lit"
          :chosen="selected === null ? [] : [selected.node_id]"
          :running="running"
          :flowing="flowing"
          :visits="visitCounts"
          :failed="failed"
          low
          @select="chooseNode"
          @read="(versionId, read) => (held = { versionId, graph: read })"
        />
        <!-- What waits is a sentence of the line; on a phone, where the map's names are too small to read, it stands
             apart, first. -->
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1" :class="nowWaiting !== null ? 'max-sm:flex-col max-sm:items-stretch max-sm:gap-2.5' : ''">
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

      <!-- Side by side once the row holds both (560 + 20 + 420 px), where the panel stops at 560 px and the table takes
           the rest. -->
      <div v-else class="@container/steps flex flex-wrap items-start gap-5">
        <section aria-label="Steps of this run" tabindex="0" class="relative min-w-0 flex-[1_1_560px] overflow-x-auto rounded-xl border border-line bg-surface">
          <table class="w-full border-collapse text-sm leading-5">
            <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6 max-sm:px-3.5 max-sm:pb-1.5 max-sm:pt-3">{{ stepsTitle }}</caption>
            <thead>
              <tr class="text-left text-[13px] text-muted">
                <th scope="col" :class="[cell, firstCell]" class="font-semibold">Step</th>
                <th scope="col" :class="cell" class="font-semibold">Node</th>
                <!-- The type and the cost are left out on a phone, where they would push the time out of sight: the
                     step's panel says both. -->
                <th scope="col" :class="cell" class="font-semibold max-sm:hidden">Type</th>
                <th scope="col" :class="cell" class="font-semibold">Left by</th>
                <th scope="col" :class="cell" class="text-right font-semibold max-sm:pr-3.5">Time</th>
                <th scope="col" :class="cell" class="pr-[18px] text-right font-semibold max-sm:hidden">USD</th>
              </tr>
            </thead>
            <template v-for="step in steps" :key="step.sequence">
              <tbody class="border-t border-line">
                <tr
                  :aria-current="step === waitingStep ? 'step' : undefined"
                  :class="
                    step !== selected
                      ? ''
                      : step === waitingStep
                        ? 'bg-wait-tint shadow-[inset_0_0_0_2px_var(--color-warn-ink)]'
                        : 'bg-fail-tint shadow-[inset_0_0_0_2px_var(--color-accent)]'
                  "
                >
                  <td :class="[cell, firstCell, step === waitingStep ? 'text-ink' : 'text-muted']">{{ step.sequence }}</td>
                  <td :class="cell">
                    <button
                      type="button"
                      :aria-pressed="step === selected"
                      class="inline-flex max-w-full cursor-pointer items-center gap-2 border-0 bg-transparent p-0 text-left font-mono text-[13px] font-medium text-ink"
                      @click="choose(step.sequence)"
                    >
                      <svg v-if="calls(step)" aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="flex-none">
                        <circle cx="5" cy="5" r="4.5" class="fill-accent" />
                      </svg>
                      <span class="break-words">{{ step.node_id }}</span>
                      <span v-if="calls(step)" class="sr-only">, calls a model</span>
                    </button>
                    <CalledRunLine v-if="step.called" :run="step.called" />
                  </td>
                  <td :class="cell" class="text-muted max-sm:hidden">{{ step.type }}</td>
                  <td :class="cell" class="break-words">
                    <span v-if="step === working" class="inline-flex items-center gap-1.5 font-semibold text-accent">
                      <svg aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="plexus-at-work flex-none"><circle cx="5" cy="5" r="4" class="fill-accent" /></svg>
                      Running
                    </span>
                    <span v-else-if="step === waitingStep" class="inline-flex items-center gap-1.5 font-semibold text-warn-ink"><WaitMark :size="12" />{{ WAIT.waitingMark }}</span>
                    <span v-else :class="leftBy(step) === 'ends the run' ? 'text-muted' : ''">{{ leftBy(step) }}</span>
                  </td>
                  <td v-if="step === working" :class="cell" class="whitespace-nowrap text-right font-mono text-[13px] max-sm:pr-3.5">{{ workingMs === null ? '' : elapsed(workingMs) }}</td>
                  <td v-else :class="cell" class="whitespace-nowrap text-right text-muted max-sm:pr-3.5">{{ timeWords(step) }}</td>
                  <td :class="cell" class="whitespace-nowrap pr-[18px] text-right font-mono text-[13px] max-sm:hidden">{{ stepCost(step) }}</td>
                </tr>
                <tr v-if="step.failure" :class="step === selected ? 'bg-fail-tint' : ''">
                  <td colspan="6" :class="[firstCell, wrapClass]" class="pb-[7px] pr-[18px] pt-0 text-fail-ink max-sm:pr-3.5">{{ failedRow(step) }}</td>
                </tr>
              </tbody>
              <!-- A divider is no step: it has nothing to choose, and no count takes it. -->
              <tbody v-for="(halt, at) in wentOnAfter(step.sequence)" :key="at" class="border-t border-line">
                <tr class="bg-ground">
                  <td colspan="6" class="px-[18px] py-[7px] text-[13px] font-semibold text-muted max-sm:px-3.5">{{ wentOnWords(halt.went_on_at) }}</td>
                </tr>
              </tbody>
            </template>
          </table>
        </section>

        <section
          v-if="selected"
          aria-labelledby="step-heading"
          tabindex="0"
          class="flex min-w-0 flex-[1_1_420px] flex-col gap-3 rounded-xl border-2 bg-surface px-[18px] pb-[18px] pt-3.5 @min-[1000px]/steps:max-w-[560px] lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto"
          :class="selected === waitingStep ? 'border-warn-ink' : 'border-accent'"
        >
          <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
            <h2 id="step-heading" ref="stepHeading" tabindex="-1" :class="headingClass">
              Step {{ selected.sequence }}, <span class="font-mono text-[15px] font-medium">{{ selected.node_id }}</span>
            </h2>
            <span class="text-muted">{{ kind(selected) }}</span>
          </div>

          <dl v-if="calls(selected)" class="m-0 grid grid-cols-[repeat(auto-fit,minmax(110px,1fr))] gap-2">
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

          <div v-if="selected.error || selected.failure" class="flex flex-col gap-1 rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink">
            <p v-if="selected.failure" class="m-0 font-semibold">Failed: {{ failureWords(selected.failure) }}</p>
            <p v-if="selected.error" class="m-0 whitespace-pre-wrap break-words">{{ selected.error }}</p>
          </div>

          <p v-if="turnsWords(selected.turns) !== null" class="m-0 min-w-0" :class="turnsWords(selected.turns)?.warn ? 'text-warn-ink' : ''">
            {{ turnsWords(selected.turns)?.text }}
          </p>
          <p v-if="keptWords(selected.kept_skills) !== null" class="m-0" :class="wrapClass">{{ keptWords(selected.kept_skills) }}</p>
          <p v-if="loadedWords(selected.loaded_skills) !== null" class="m-0" :class="wrapClass">{{ loadedWords(selected.loaded_skills) }}</p>

          <p v-if="calledRun !== null" class="m-0 max-w-[80ch]" :class="wrapClass"><LineParts :parts="calledRun.parts" :link="nameLink" /></p>

          <div class="flex flex-col gap-1">
            <h3 :class="subheadClass">What the node was given</h3>
            <JsonBlock v-if="selected.input != null" :key="`${selected.sequence}-input`" :value="selected.input" />
            <p v-else class="m-0 text-muted">{{ selected === working ? 'Written when the step ends.' : 'Nothing recorded.' }}</p>
          </div>
          <div class="flex flex-col gap-1">
            <h3 :class="subheadClass">What it returned</h3>
            <JsonBlock v-if="selected.output != null" :key="`${selected.sequence}-output`" :value="selected.output" />
            <p v-else class="m-0 text-muted">{{ returnedWords(selected) }}</p>
          </div>
        </section>
      </div>
    </template>
  </PageState>
</template>
