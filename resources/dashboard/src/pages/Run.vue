<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import GraphMap from '../components/GraphMap.vue'
import JsonBlock from '../components/JsonBlock.vue'
import OutputFields from '../components/OutputFields.vue'
import ReplyText from '../components/ReplyText.vue'
import PageState from '../components/PageState.vue'
import StaleLine from '../components/StaleLine.vue'
import RunCost from '../components/RunCost.vue'
import RunStatus from '../components/RunStatus.vue'
import VersionHash from '../components/VersionHash.vue'
import TurnInput from '../components/TurnInput.vue'
import { duration, elapsed, refusalWords, statusWord, unendedWords, usd } from '../format'
import { failureWords } from '../runs/failures'
import { RUN_STATUS } from '../runs/names'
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
import type { RunDetail, RunStep, VersionDetail } from '../types'

const props = defineProps<{ id: string }>()

const { data, state, quietFailedAt, readAt: readOn, reload } = useResource<{ run: RunDetail }>(() => `runs/${encodeURIComponent(props.id)}`)

const run = computed(() => data.value?.run ?? null)

// A run that waits or runs is read again, quietly, as an evaluation's page is: every 2 seconds while it is played, every 10
// while it waits. The page stays as it is while it reads, and a tick is skipped while the last read has not come back. It
// stops when the run ends or expires (the answer says so) and when the page is left.
usePoll(() => run.value !== null && readsAgain(run.value), () => reload(true), () => (run.value === null ? 0 : pollMs(run.value)))

// What a screen reader is told when a read finds the run in another status than the one shown; nothing on arrival.
const told = ref('')
let shown: { id: number; word: string } | null = null

watch(run, (read) => {
  if (read === null) {
    return
  }

  const word = statusWord(read.status, read.expired)

  if (shown === null || shown.id !== read.id) {
    told.value = ''
  } else if (shown.word !== word) {
    told.value = `Run ${read.id} is now ${word}.`
  }

  shown = { id: read.id, word }
})
const steps = computed(() => run.value?.steps ?? [])

/** What a run that has not ended says: that it has not, and how its page reads it, or that it was most likely abandoned. */
const unendedLine = computed(() => {
  const read = run.value

  if (read === null || read.status !== RUN_STATUS.running) {
    return read === null ? '' : (unendedWords(read.status) ?? '')
  }

  return `${unendedWords(read.status)} ${read.abandoned === true ? abandonedWords() : playingWords()}`
})

/** The step at work in a run being played, if one is. */
const working = computed(() => (run.value === null ? null : atWork(run.value.status, steps.value)))

// The times the server gave count on between reads, by this page's own clock from when the read came: once a second, and
// only while a step is at work, and not while the last read failed: the times are then those of a read that may be out of
// date, and are not counted on until a read gets an answer (which sets `run` and starts the count again from it).
const readAt = ref(Date.now())
const now = ref(Date.now())
watch(run, () => {
  readAt.value = Date.now()
  now.value = readAt.value
})
useTicker(() => working.value !== null && quietFailedAt.value === null, () => {
  now.value = Date.now()
}, 1000)

/** A time the server gave, counted on since it was read; null when it gave none. */
function counted(ms: number | null | undefined): number | null {
  return ms === null || ms === undefined ? null : ms + Math.max(0, now.value - readAt.value)
}

const workingMs = computed(() => counted(working.value?.running_ms))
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

// The step the panel followed while it was at work: kept when that step ends, between two steps, and when the run ends,
// so the panel does not jump back to another step; the next step at work is followed in its turn.
const followed = ref<number | null>(null)
watch(working, (step) => {
  if (step !== null) {
    followed.value = step.sequence
  }
})
watch(
  () => run.value?.id,
  () => {
    followed.value = working.value?.sequence ?? null
  },
)

const selected = computed<RunStep | null>(
  () =>
    steps.value.find((step) => step.sequence === picked.value) ??
    working.value ??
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
/** On the map: the node at work and its chip, the connection into it, and the nodes visited more than once. */
const running = computed(() => (working.value === null ? null : { node: working.value.node_id, words: workingMs.value === null ? 'running' : `running ${elapsed(workingMs.value)}` }))
const flowing = computed(() => (graph.value === null ? null : into(steps.value, graph.value.edges, graph.value.nodes, working.value)))
/** How much of the graph the run visited, and, while it is played, its step at work. */
const routeWords = computed(() => [visited.value, working.value === null ? null : atWorkWords(working.value, workingMs.value)].filter((part) => part !== null).join(' '))
const visitCounts = computed(() => (graph.value === null ? new Map<string, number>() : visits(steps.value, graph.value.nodes)))

/** A node chosen on the map is its first step chosen in the table; a node no step visited does nothing. */
function chooseNode(nodeId: string): void {
  const sequence = firstStepOf(steps.value, nodeId)

  if (sequence !== null) {
    choose(sequence)
  }
}

const last = computed(() => steps.value[steps.value.length - 1])
const leftBy = (step: RunStep) => (step === last.value && step.type === 'output' ? 'ends the run' : (step.port ?? ''))

const stepCost = (step: RunStep) => (step.cost_usd === null && !calls(step) ? '' : usd(step.cost_usd))

const stepsTitle = computed(
  () => `The route, ${steps.value.length.toLocaleString('en-US')} ${steps.value.length === 1 ? 'step' : 'steps'}${run.value?.status === RUN_STATUS.running ? ' so far' : ''}`,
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

const cell = 'px-2 py-[7px]'
const heading = 'm-0 text-[13px] font-semibold leading-[18px] text-muted'
</script>

<template>
  <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
    <RouterLink to="/runs" class="text-muted no-underline">Runs</RouterLink>
    <span aria-hidden="true" class="text-line-strong">/</span>
    <h1 class="m-0 text-base font-semibold leading-6 text-ink">Run {{ id }}</h1>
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
        <span v-if="run.duration_ms !== null" class="font-mono text-[13px]">{{ duration(run.duration_ms) }}</span>
        <span v-else-if="runSoFar !== null" class="font-mono text-[13px]">{{ elapsed(runSoFar) }} so far</span>
        <span class="font-mono text-[13px]"><RunCost :run="run" /></span>
      </div>

      <nav v-if="placed" aria-label="Its thread" class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <!-- Its place, in the conversation's words; the conversation's name is the way to it. -->
        <span v-if="placed && run.thread" class="text-muted"
          >{{ placed.said }}<RouterLink :to="{ name: 'conversation', params: { id: run.thread.id } }" class="font-mono text-[13px] font-medium text-ink underline">{{ placed.key }}</RouterLink></span
        >
        <RouterLink v-if="place && place.before !== null" :to="`/runs/${place.before}`" class="font-medium text-ink underline">Run before</RouterLink>
        <RouterLink v-if="place && place.after !== null" :to="`/runs/${place.after}`" class="font-medium text-ink underline">Run after</RouterLink>
        <RouterLink v-if="run.thread" :to="{ name: 'runs', query: { thread: run.thread.id } }" class="font-medium text-ink underline">The runs of this thread</RouterLink>
      </nav>

      <section aria-label="What was asked and what was answered" class="flex flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4">
        <div class="flex flex-col gap-0.5">
          <h2 :class="heading">Asked</h2>
          <TurnInput :turn="askedTurn" empty="No text was asked." class="text-[15px] leading-[22px]" />
        </div>

        <div v-if="run.expired" class="flex flex-col gap-1.5">
          <h2 :class="heading">Expired</h2>
          <p class="m-0 max-w-[80ch] whitespace-pre-wrap break-words">{{ run.error ?? run.expired_error }}</p>
          <p class="m-0 text-muted">{{ expiredWords(run) }}</p>
        </div>

        <div v-else-if="unendedWords(run.status) !== null" class="flex flex-col gap-1.5">
          <p class="m-0 text-muted">{{ unendedLine }}</p>
          <p v-if="run.status === RUN_STATUS.queued" class="m-0 text-muted">{{ waitingWords(run) }}</p>
        </div>

        <div v-else-if="run.status === RUN_STATUS.failed" class="flex flex-col gap-1 rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink">
          <h2 class="m-0 text-[13px] font-semibold leading-[18px]">
            Failed<template v-if="run.failure">: {{ failureWords(run.failure) }} (<span class="font-mono font-medium text-muted">{{ run.failure }}</span>)</template>
          </h2>
          <p v-if="run.error" class="m-0 max-w-[80ch] whitespace-pre-wrap break-words">{{ run.error }}</p>
          <p v-else class="m-0">No error was recorded.</p>
        </div>

        <div v-else-if="run.status === RUN_STATUS.refused" class="flex flex-col gap-1.5">
          <h2 :class="heading">
            Refused<template v-if="run.failure">: {{ failureWords(run.failure) }} (<span class="font-mono font-medium text-muted">{{ run.failure }}</span>)</template>
          </h2>
          <p v-if="reply.text !== null" class="m-0 max-w-[70ch] whitespace-pre-wrap break-words text-[15px] leading-[22px]">{{ reply.text }}</p>
          <p v-else-if="run.failure !== 'overlap'" class="m-0 text-muted">{{ refusalWords() }}</p>
          <p v-if="refusedAskedWords(run) !== ''" class="m-0 text-muted">{{ refusedAskedWords(run) }}</p>
        </div>

        <div v-else class="flex flex-col gap-1.5">
          <div class="flex flex-col gap-0.5">
            <h2 :class="heading">
              Answered<template v-if="run.ended_at"> at <span class="font-mono font-medium text-ink">{{ run.ended_at }}</span></template>
            </h2>
            <p v-if="holds(reply) && replyHeading(run.fixed, run.called_model)" class="m-0 text-[13px] text-muted">{{ replyHeading(run.fixed, run.called_model) }}</p>
          </div>
          <ReplyText v-if="reply.text !== null" :text="reply.text" paragraph-class="m-0 max-w-[70ch] whitespace-pre-wrap break-words text-[15px] leading-[22px]" />
          <p v-else-if="reply.said" class="m-0 text-muted">{{ reply.said }}</p>
          <JsonBlock v-if="reply.whole !== null" :value="reply.whole" />
          <OutputFields :fields="reply.fields" />
        </div>
      </section>

      <section aria-labelledby="route-heading" class="flex flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] pb-4 pt-3.5">
        <h2 id="route-heading" class="m-0 text-base font-semibold leading-6">The route on the graph</h2>
        <GraphMap
          :key="run.version.id"
          :version-id="run.version.id"
          :lit="lit"
          :chosen="selected === null ? [] : [selected.node_id]"
          :running="running"
          :flowing="flowing"
          :visits="visitCounts"
          @select="chooseNode"
          @read="(versionId, read) => (held = { versionId, graph: read })"
        />
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
          <p v-if="routeWords !== ''" class="m-0 text-muted">{{ routeWords }}</p>
          <RouterLink
            :to="{ name: 'canvas', params: { slug: run.flow.slug, number: String(run.version.number) } }"
            class="font-medium text-ink underline"
          >
            Open the canvas
          </RouterLink>
        </div>
      </section>

      <p v-if="steps.length === 0" class="m-0 text-muted">No step was recorded.</p>

      <!-- Side by side once the row holds both (560 + 20 + 420 px), where the panel stops at 560 px and the table takes the rest. -->
      <div v-else class="@container/steps flex flex-wrap items-start gap-5">
        <section aria-label="Steps of this run" tabindex="0" class="relative min-w-0 flex-[1_1_560px] overflow-x-auto rounded-xl border border-line bg-surface">
          <table class="w-full border-collapse text-sm leading-5">
            <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6">{{ stepsTitle }}</caption>
            <thead>
              <tr class="text-left text-[13px] text-muted">
                <th scope="col" :class="cell" class="pl-[18px] font-semibold">Step</th>
                <th scope="col" :class="cell" class="font-semibold">Node</th>
                <th scope="col" :class="cell" class="font-semibold">Type</th>
                <th scope="col" :class="cell" class="font-semibold">Left by</th>
                <th scope="col" :class="cell" class="text-right font-semibold">Time</th>
                <th scope="col" :class="cell" class="pr-[18px] text-right font-semibold">USD</th>
              </tr>
            </thead>
            <tbody v-for="step in steps" :key="step.sequence" class="border-t border-line">
              <tr :class="step === selected ? 'bg-fail-tint shadow-[inset_0_0_0_2px_var(--color-accent)]' : ''">
                <td :class="cell" class="pl-[18px] text-muted">{{ step.sequence }}</td>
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
                </td>
                <td :class="cell" class="text-muted">{{ step.type }}</td>
                <td :class="cell" class="break-words">
                  <span v-if="step === working" class="inline-flex items-center gap-1.5 font-semibold text-accent">
                    <svg aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="plexus-at-work flex-none"><circle cx="5" cy="5" r="4" class="fill-accent" /></svg>
                    Running
                  </span>
                  <span v-else :class="leftBy(step) === 'ends the run' ? 'text-muted' : ''">{{ leftBy(step) }}</span>
                </td>
                <td v-if="step === working" :class="cell" class="whitespace-nowrap text-right font-mono text-[13px]">{{ workingMs === null ? '' : elapsed(workingMs) }}</td>
                <td v-else :class="cell" class="whitespace-nowrap text-right text-muted">{{ duration(step.duration_ms) }}</td>
                <td :class="cell" class="whitespace-nowrap pr-[18px] text-right font-mono text-[13px]">{{ stepCost(step) }}</td>
              </tr>
              <tr v-if="step.failure" :class="step === selected ? 'bg-fail-tint' : ''">
                <td colspan="6" class="px-[18px] pb-[7px] pt-0 text-fail-ink">Failed: {{ failureWords(step.failure) }}</td>
              </tr>
            </tbody>
          </table>
        </section>

        <section
          v-if="selected"
          aria-labelledby="step-heading"
          tabindex="0"
          class="flex min-w-0 flex-[1_1_420px] flex-col gap-3 rounded-xl border-2 border-accent bg-surface px-[18px] pb-[18px] pt-3.5 @min-[1000px]/steps:max-w-[560px] lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto"
        >
          <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
            <h2 id="step-heading" ref="stepHeading" tabindex="-1" class="m-0 text-base font-semibold leading-6">
              Step {{ selected.sequence }}, <span class="font-mono text-[15px] font-medium">{{ selected.node_id }}</span>
            </h2>
            <span class="text-muted">{{ kind(selected) }}</span>
          </div>

          <dl v-if="calls(selected)" class="m-0 grid grid-cols-[repeat(auto-fit,minmax(110px,1fr))] gap-2">
            <div v-for="[label, number] in tokens(selected)" :key="label" class="flex flex-col rounded-lg bg-ground px-2.5 py-2">
              <dt class="text-[13px] text-muted">{{ label }}</dt>
              <dd class="m-0 text-base font-semibold leading-6">{{ number.toLocaleString('en-US') }}</dd>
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
          <p v-if="keptWords(selected.kept_skills) !== null" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ keptWords(selected.kept_skills) }}</p>
          <p v-if="loadedWords(selected.loaded_skills) !== null" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ loadedWords(selected.loaded_skills) }}</p>

          <div class="flex flex-col gap-1">
            <h3 :class="heading">What the node was given</h3>
            <JsonBlock v-if="selected.input != null" :key="`${selected.sequence}-input`" :value="selected.input" />
            <p v-else class="m-0 text-muted">{{ selected === working ? 'Written when the step ends.' : 'Nothing recorded.' }}</p>
          </div>
          <div class="flex flex-col gap-1">
            <h3 :class="heading">What it returned</h3>
            <JsonBlock v-if="selected.output != null" :key="`${selected.sequence}-output`" :value="selected.output" />
            <p v-else class="m-0 text-muted">{{ selected === working ? 'Nothing yet.' : 'Nothing recorded.' }}</p>
          </div>
        </section>
      </div>
    </template>
  </PageState>
</template>
