<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import AgainstEvaluation from '../components/AgainstEvaluation.vue'
import EvaluateVersion from '../components/EvaluateVersion.vue'
import EvaluationMark from '../components/EvaluationMark.vue'
import GateTable from '../components/GateTable.vue'
import JsonBlock from '../components/JsonBlock.vue'
import OutputFields from '../components/OutputFields.vue'
import ReplyText from '../components/ReplyText.vue'
import OverrulePlay from '../components/OverrulePlay.vue'
import PageState from '../components/PageState.vue'
import PlayMark from '../components/PlayMark.vue'
import StaleLine from '../components/StaleLine.vue'
import StopEvaluation from '../components/StopEvaluation.vue'
import VersionHash from '../components/VersionHash.vue'
import TurnInput from '../components/TurnInput.vue'
import { compareWords, judgeLine } from '../compare'
import { countedOverruled } from '../evaluations/against'
import { EVALUATION_STATUS, PLAY_MARK } from '../evaluations/names'
import { endedLine, endWords, missingLine, overruledLine, progressLine, readsOn, resultWords, settles, spentLine, stillSaid, STORED, TONE_INK, type Figures } from '../evaluation'
import { count, date, money } from '../format'
import { gateSentence } from '../gate'
import { focusHeading } from '../navigation'
import { holds, playTurns, replyHeading, replyOf, type LoneRun } from '../output'
import { casesWords, judgeHeading, judgeSentence, keepPlay, markAlt, markWords } from '../play'
import { usePoll } from '../poll'
import { useResource } from '../resource'
import type { CaseSummary, EvaluationDetail, PlayDetail } from '../types'

const props = defineProps<{ id: string; result?: string }>()

// Choosing a play keeps the evaluation it is compared with.
const route = useRoute()
const kept = computed(() => (route.query.with === undefined ? {} : { with: route.query.with }))

const { data, state, message, quietFailedAt, readAt, reload } = useResource<{ evaluation: EvaluationDetail }>(() => `evaluations/${encodeURIComponent(props.id)}`)
const evaluation = computed(() => data.value?.evaluation ?? null)

/**
 * The reads since the page saw an evaluation being played end as an error, by its own Stop or by a read: the last two
 * and how many came after the one that saw the end. Null when none is being read on, as for a page that opened on an
 * evaluation already ended, which is read once.
 */
const sinceEnd = ref<{ last: Figures; previous: Figures | null; more: number } | null>(null)

watch(evaluation, (one, before) => {
  const figures = (read: EvaluationDetail): Figures => ({ results: read.results, cost_usd: read.cost_usd })

  if (one === null || before === null || one.id !== before.id || one.status !== EVALUATION_STATUS.error) {
    sinceEnd.value = null
  } else if (before.status === EVALUATION_STATUS.running) {
    sinceEnd.value = { last: figures(one), previous: null, more: 0 }
  } else if (sinceEnd.value !== null) {
    sinceEnd.value = { last: figures(one), previous: sinceEnd.value.last, more: sinceEnd.value.more + 1 }
  }
})

// A running evaluation is read again every 10 seconds, quietly: the page stays as it is while it reads. One that ended
// as an error while the page watched it is read on at the same pace, on the same timer, until its figures settle: a play
// in flight at the end is still stored after it. The tick returns its read, so a read slower than the pace is waited
// for, not read over: a newer read would make the resource drop the older answer, and none would ever be shown.
usePoll(
  () => evaluation.value?.status === EVALUATION_STATUS.running || (sinceEnd.value !== null && readsOn(sinceEnd.value.last, sinceEnd.value.previous, sinceEnd.value.more)),
  () => reload(true),
  10_000,
)

// The first miss is chosen once for an evaluation and kept while it stays among the cases: the cases are listed worst
// first, so a reload of a running evaluation would otherwise move the panel under the reader.
const chosen = ref<number | null>(null)
let chosenFor: number | null = null

watch(evaluation, (one) => {
  if (one === null) {
    return
  }

  chosen.value = keepPlay(one.id === chosenFor ? chosen.value : null, one.cases)
  chosenFor = one.id
})

/** The address's play, else the one chosen. */
const selectedId = computed(() => {
  if (props.result !== undefined) {
    return props.result
  }

  return evaluation.value && evaluation.value.id === chosenFor && chosen.value !== null ? String(chosen.value) : null
})

const { data: playData, state: playState, message: playMessage, reload: reloadPlay } = useResource<{ result: PlayDetail }>(() =>
  selectedId.value === null ? null : `evaluations/${encodeURIComponent(props.id)}/results/${encodeURIComponent(selectedId.value)}`,
)
const play = computed(() => playData.value?.result ?? null)

// A play the reader chose (a click or a key on its link, not the first miss shown on opening nor a reload) takes focus
// to the panel's heading once that play is shown, which also brings the panel into view on a narrow screen.
const playHeading = ref<HTMLElement | null>(null)
let focusFor: number | null = null

function focusPlay(): void {
  if (focusFor !== null && play.value?.id === focusFor && playHeading.value !== null) {
    focusFor = null
    playHeading.value.focus()
  }
}

function choose(resultId: number): void {
  focusFor = resultId
  focusPlay()
}

watch([play, playHeading], focusPlay, { flush: 'post' })

const result = computed(() => (evaluation.value ? resultWords(evaluation.value.status, evaluation.value.abandoned) : null))
const tone = computed(() => result.value?.tone ?? 'none')

const banners = {
  passed: 'border-pass-line bg-pass-tint',
  failed: 'border-fail-line bg-fail-tint',
  error: 'border-line bg-surface',
  running: 'border-warn-line bg-warn-tint',
  none: 'border-line bg-surface',
}

/** Whether the evaluation is still marked running though nothing has been stored for some time. */
const abandoned = computed(() => evaluation.value?.status === EVALUATION_STATUS.running && evaluation.value.abandoned)

/**
 * The banner's sentences, first what a person looks for first: the progress of one being played; why it ended, when
 * that was said, or that it is abandoned; then what the gate says, or how it ended.
 */
const banner = computed<string[]>(() => {
  const one = evaluation.value

  if (one === null) {
    return []
  }

  if (one.status === EVALUATION_STATUS.running && !one.abandoned) {
    return [progressLine(one)]
  }

  const ended = endedLine(one)
  const gate = gateSentence(one.gate, one.status)

  if (ended !== null) {
    return gate === '' ? [ended] : [ended, gate]
  }

  if (gate !== '') {
    return [gate]
  }

  return one.status === EVALUATION_STATUS.passed ? ['This evaluation passed.'] : one.status === EVALUATION_STATUS.error ? ['This evaluation ended in an error.'] : ['This evaluation did not pass.']
})

/** What is missing: of an evaluation that ended in an error, or of an abandoned one. */
const missing = computed(() => {
  const one = evaluation.value

  return one !== null && (one.status === EVALUATION_STATUS.error || abandoned.value) ? missingLine(one) : null
})

/**
 * What it has spent, of its limit: while it is played, and for one that ended in an error with a reason or with plays
 * missing, for what it spent stays and a replay adds to it.
 */
const spending = computed(() => {
  const one = evaluation.value

  if (one === null) {
    return null
  }

  return one.status === EVALUATION_STATUS.running || (one.status === EVALUATION_STATUS.error && (one.ended_because !== null || missing.value !== null || settling.value)) ? spentLine(one) : null
})

/** Whether it lacks no play (an error stopped in its very last play, or abandoned): it is settled, not replayed. */
const settling = computed(() => evaluation.value !== null && settles(evaluation.value))

const mayStop = computed(() => evaluation.value?.can.evaluate === true && evaluation.value.status === EVALUATION_STATUS.running && !evaluation.value.abandoned)
const mayReplay = computed(
  () => evaluation.value?.can.evaluate === true && (settling.value || abandoned.value || (evaluation.value.status === EVALUATION_STATUS.error && missing.value !== null)),
)

/**
 * What the page says of a stop, a replay, or the end of the evaluation it watched, heard by a screen reader, since the
 * region is there from the start; to the eye the banner says it, where the button was pressed. `spoke` is what kind it
 * is: 'stopped' (a stop's reason), 'replayed' (it is being played again), 'ended' (the page's own read found it ended)
 * or 'abandoned' (that read found it abandoned). Pressing a button again, or another evaluation, takes it back, and so
 * does a read that finds the evaluation no longer in the state it spoke of.
 */
const said = ref('')
const spoke = ref<'replayed' | 'stopped' | 'ended' | 'abandoned' | null>(null)

function say(text: string, of: 'replayed' | 'stopped' | 'ended' | 'abandoned' | null): void {
  said.value = text
  spoke.value = of
}

watch(() => props.id, () => say('', null))

/**
 * The id of the evaluation whose stop, replay or settle the page is dealing with, set from the moment a stop is sent
 * (`stopSending`) or a replay or settle is started until the page's own read after it has landed (null otherwise): a
 * read may see that evaluation's end, and the page says its own sentence of it, not the watcher's. The quiet is for that
 * evaluation only: a read of another one, which the page has moved to meanwhile (the answer of a stop may come after
 * the move), is read as any read is, and its end is said. This relies on an order: the resource sets its data inside
 * `read()`, which queues the watcher's job, so the watcher runs before the `await reload()` of `wasStopped` /
 * `wasReplayed` goes on, while the id is still set. A poll's read that the page's own read supersedes is answered
 * through the resource's `latest`, that is, with the page's own read's answer, so keeping it quiet is right: the one
 * answer that is shown is the page's own.
 *
 * A stop that comes to nothing (refused, not sent, given up on for want of an answer, or its dialog gone) has no
 * sentence of its own, so the end a read found while it was out is kept in `swallowed` and said when the quiet is
 * lifted (`liftQuiet`); a stop that is answered says its reason in its place, and a replay says its own, so they let
 * it go.
 */
let ownReadOf: number | null = null
let swallowed: { words: string; of: 'ended' | 'abandoned' } | null = null

// In order: a line that no longer holds is emptied, then the end the read found is said (so a replayed evaluation that
// ends has the end's sentence, and nothing of being played again).
watch(evaluation, (one, before) => {
  if (one !== null && spoke.value !== null && !stillSaid(spoke.value, one)) {
    say('', null)
  }

  // A stop's reason that still holds is the one sentence of that event: a later read that finds the end (the stop's own
  // read having failed, so that the page still showed the evaluation running) adds nothing to it.
  const reasoned = one !== null && spoke.value === 'stopped' && stillSaid('stopped', one)
  const quiet = one !== null && ownReadOf === one.id
  const end = reasoned ? null : endWords(before, one)

  if (end === null) {
    return
  }

  if (quiet) {
    swallowed = end
  } else {
    say(end.words, end.of)
  }
})

/**
 * The quiet ends without a stop's reason to say: the end a read found meanwhile, if one did, is said now, unless the page
 * has moved to another evaluation or the evaluation has left the state that end spoke of (a person hears no end of one
 * that is being played again).
 */
function liftQuiet(): void {
  const of = ownReadOf
  const held = swallowed
  ownReadOf = null
  swallowed = null

  if (held !== null && of !== null && props.id === String(of) && evaluation.value?.id === of && stillSaid(held.of, evaluation.value)) {
    say(held.words, held.of)
  }
}

// A stop's dialog the page stops offering while a stop is out never reports: the quiet is lifted here. Once the stop is
// answered the page's own read of it has the quiet, and says the reason.
watch(
  () => evaluation.value?.can.evaluate === true,
  (may) => {
    if (!may && stopOut) {
      stopOut = false
      liftQuiet()
    }
  },
)

/** The focus goes to the page's heading after a stop or a replay: the button that held it is gone. */
async function toHeading(): Promise<void> {
  const main = document.querySelector('main')

  if (main !== null) {
    await focusHeading(main)
  }
}

const stopDialog = ref<InstanceType<typeof StopEvaluation> | null>(null)

function stop(): void {
  if (evaluation.value !== null) {
    say('', null)
    void stopDialog.value?.open(evaluation.value.id)
  }
}

/**
 * Whether a stop is out (sent, and not yet answered, or refused and not yet read again), and which one: each stop sent
 * counts, so that the read a refusal makes lifts the quiet only if no later stop was sent meanwhile. An end that a read
 * found before it is kept, for the stop that comes to nothing to say.
 */
let stopOut = false
let stopsSent = 0

/** A stop is sent: until it is answered the page says nothing of that evaluation's end, as the stop's reason is the one sentence of it. */
function stopSending(sending: number): void {
  stopOut = true
  stopsSent++
  ownReadOf = sending
}

/**
 * A stop that was refused, never reached the server or got no answer in time: the page reads again, and says an end
 * that any read found meanwhile.
 */
async function stopUnsent(): Promise<void> {
  const mine = stopsSent

  try {
    await reload(true)
  } finally {
    // Another stop sent while this read was out has the quiet now.
    if (mine === stopsSent) {
      stopOut = false
      liftQuiet()
    }
  }
}

async function wasStopped(reason: string | null, stopped: number): Promise<void> {
  // The evaluation the stop was of: a page moved to another evaluation's address meanwhile says nothing of this one.
  const of = String(stopped)
  stopOut = false
  stopsSent++
  ownReadOf = stopped

  try {
    await reload(true)
  } finally {
    ownReadOf = null
    swallowed = null
  }

  if (props.id !== of) {
    return
  }

  say(reason ?? (evaluation.value === null ? null : endedLine(evaluation.value)) ?? `Evaluation ${props.id} is stopped.`, 'stopped')
  await toHeading()
}

/**
 * A play overruled, or its overrule withdrawn: the evaluation and the play are read again, quietly, so the play stays
 * open; what was done is said where the press was (the panel says it, and takes the focus) and in the status line.
 */
async function wasOverruled(words: string): Promise<void> {
  say('', null)
  await Promise.all([reload(true), reloadPlay(true)])
  say(words, null)
}

/** A refused overrule or withdrawal: what the page shows may be what changed, so it is read again, quietly. */
function overruleRefused(): void {
  void reload(true)
  void reloadPlay(true)
}

/**
 * A press whose panel left the page before its answer (another play was chosen; the press still went): when the page
 * still shows that evaluation, it is read again, quietly, and the status line says what came of it naming the play, as
 * the panel's heading does, since the person now looks at another one. The play now open is read again only when it is
 * the one the press was of (the person came back to it: that is a new panel, which still offers what was done); any
 * other is left alone, with its form, and nothing moves its focus. A page that shows another evaluation reads nothing
 * and says nothing: its line is its own.
 */
async function pressHeard(evaluation: number, left: Pick<PlayDetail, 'id' | 'case_id' | 'run_index'>, said: string): Promise<void> {
  if (props.id !== String(evaluation)) {
    return
  }

  say('', null)
  await Promise.all([reload(true), play.value?.id === left.id ? reloadPlay(true) : Promise.resolve(true)])

  if (props.id === String(evaluation)) {
    say(`${left.case_id}, play ${left.run_index}: ${said}`, null)
  }
}

const behind = pressHeard

const evaluateDialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)

function replay(): void {
  const one = evaluation.value

  if (one !== null) {
    say('', null)
    void evaluateDialog.value?.open({ evaluation: { id: one.id }, version: { number: one.version.number }, flow: one.flow.slug, ...(settling.value ? { settle: true } : {}) })
  }
}

/**
 * A replay or a settle started (the dialog says which, by what it showed): it is the same evaluation, so the page reads
 * it again and polls while it runs.
 */
async function wasReplayed(id: number, settled: boolean): Promise<void> {
  const again = !settled
  evaluateDialog.value?.close()
  // The evaluation the replay or the settle was of: a page moved to another evaluation's address meanwhile says nothing.
  const of = String(id)
  // Its own read is quiet as a stop's is: one sentence is said for the event, and the watcher is not to say another.
  ownReadOf = id

  let read = false

  try {
    read = await reload(true)
  } finally {
    ownReadOf = null
    swallowed = null
  }

  if (props.id !== of) {
    return
  }

  const one = evaluation.value
  // A read that brought an answer finding it no longer being played (a settle plays nothing, and a worker may end it
  // first) says what it came to; a read that failed leaves the old data, and what is known is that the replay started.
  const end = read && one !== null && one.status !== EVALUATION_STATUS.running ? endWords({ id: one.id, status: EVALUATION_STATUS.running, abandoned: false }, one) : null

  if (end !== null) {
    say(end.words, end.of)
  } else {
    say(again ? `Evaluation ${props.id} is being played again.` : `Evaluation ${props.id} is being settled.`, 'replayed')
  }

  await toHeading()
}

const when = computed(() => {
  const one = evaluation.value

  if (one === null || one.started_at === null) {
    return ''
  }

  return one.finished_at === null ? `Started ${date(one.started_at)}` : `${date(one.started_at)} to ${date(one.finished_at)}`
})

const played = computed(() => {
  const one = evaluation.value

  if (one === null) {
    return ''
  }

  return `${count(one.cases.length, 'case', 'cases')}, ${count(one.results, 'play', 'plays')}`
})

const cost = (usd: string | null, partial: boolean) => `${money(usd)}${partial ? ' (not whole)' : ''}`

const words = computed(() =>
  compareWords(evaluation.value?.compared, evaluation.value?.cases_hash ?? null, evaluation.value?.flow.name ?? '', evaluation.value?.status ?? ''),
)
/** The stored comparison counted the overrules that stood when it was made: a line for each side that had one. */
const storedOverruled = computed(() => {
  const one = evaluation.value
  const withId = words.value.compared?.withId ?? null

  return one === null || withId === null || one.compared_overruled === null
    ? []
    : countedOverruled([
        { id: withId, overruled: one.compared_overruled.with },
        { id: one.id, overruled: one.compared_overruled.own },
      ])
})
const hash = (value: string | null) => (value === null || value === '' ? null : value.slice(0, 8))

// Cases

const all = ref(false)
const caseWords = computed(() => casesWords(evaluation.value?.cases ?? [], evaluation.value?.runs ?? 0))
const missed = computed(() => caseWords.value.missed)
const others = computed(() => (evaluation.value?.cases.length ?? 0) - missed.value.length)
const shown = computed<CaseSummary[]>(() => (all.value ? (evaluation.value?.cases ?? []) : missed.value))

/** Every mark in the rows shown, once, in the order of their first appearance, for the legend. */
const legend = computed(() => {
  const seen = new Map<string, { mark: string; result: string }>()

  for (const one of shown.value) {
    for (const p of one.plays) {
      const alt = markAlt(p.mark, p.result)

      if (!seen.has(alt)) {
        seen.set(alt, { mark: p.mark, result: p.result })
      }
    }
  }

  return [...seen].map(([alt, entry]) => ({ alt, ...entry }))
})

// The selected play

const kind = computed(() => evaluation.value?.gate?.groups.find((g) => g.name === play.value?.group)?.kind ?? null)

const reply = computed(() => replyOf(play.value?.output))

type PlayRun = PlayDetail['runs'][number] | LoneRun

/** The play's turns each with its run, and the runs no turn takes. */
const paired = computed(() => {
  const one = play.value

  return one === null ? { pairs: [], beyond: [], none: '' } : playTurns<{ text: string; other: unknown }, PlayRun>(one.turns, one.runs, one.run_id, one.result)
})
const turns = computed(() => paired.value.pairs)
const beyond = computed(() => paired.value.beyond)
const none = computed(() => paired.value.none)

const runWords = (run: PlayRun) =>
  run.ended_at !== null ? `Run ${run.id}, ended at ${run.ended_at}` : run.status !== null ? `Run ${run.id}, ${run.status}` : `Run ${run.id}`

const judged = computed(() => (play.value?.judge ? judgeHeading(play.value.judge.verdict, play.value.judge.model) : null))

const text = (value: unknown) => (typeof value === 'string' && value !== '' ? value : null)

const noPlay = computed(() =>
  (evaluation.value?.cases.length ?? 0) === 0 ? 'No play has been stored yet.' : 'Nothing was missed: no play to read.',
)

// On a wide screen the panel stays in view beside a long table, and scrolls on its own when it is the taller.
const panel = 'flex min-w-0 flex-[1_1_400px] flex-col gap-3.5 rounded-xl border-2 border-accent bg-surface px-[18px] pb-[18px] pt-3.5 @min-[1040px]/cases:max-w-[560px] lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto'
const section = 'flex flex-col gap-1.5 rounded-xl border border-line bg-surface px-[18px] pb-4 pt-3.5'
const subhead = 'm-0 text-[13px] font-semibold leading-[18px] text-muted'
const button = 'flex h-8 items-center rounded-lg border border-line-strong bg-surface px-3 font-medium text-ink no-underline'
</script>

<template>
  <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-2 text-muted">
    <RouterLink to="/evaluations" class="text-muted no-underline">Evaluations</RouterLink>
    <span aria-hidden="true" class="text-line-strong">/</span>
    <h1 class="m-0 text-base font-semibold leading-6 text-ink">Evaluation {{ id }}</h1>
  </nav>

  <p role="status" class="sr-only">{{ said }}</p>

  <StaleLine :state="state" :failed-at="quietFailedAt" :read-at="readAt" />
  <PageState :state="state" :message="message">
    <template v-if="evaluation && result">
      <div class="flex flex-wrap items-center gap-x-[18px] gap-y-2">
        <span class="inline-flex items-center gap-[7px] font-semibold" :class="TONE_INK[result.tone]">
          <EvaluationMark :tone="result.tone" />
          {{ result.words }}
        </span>
        <span class="text-muted">
          {{ evaluation.flow.name }},
          <RouterLink :to="`/flows/${encodeURIComponent(evaluation.flow.slug)}/versions`" class="text-muted underline">
            version {{ evaluation.version.number }}
          </RouterLink>
          <!-- A space of its own: between two elements on two lines Vue leaves none, and the number ran into the hash. -->
          {{ ' ' }}<VersionHash :hash="evaluation.version.hash" />
        </span>
        <span class="text-muted">{{ played }}</span>
        <span v-if="when" class="text-muted">{{ when }}</span>
        <!-- Said once: where the banner says what was spent, this row does not say it again. -->
        <span v-if="!spending" class="font-mono text-[13px]">{{ cost(evaluation.cost_usd, evaluation.cost_partial) }}</span>
      </div>
      <!-- Who set each flag aside, and why, is on the play's own panel; of a pass, whether it would hold without them. -->
      <p v-if="overruledLine(evaluation) !== null" class="m-0 text-muted">{{ overruledLine(evaluation) }}</p>

      <div class="flex flex-col gap-2.5 rounded-xl border px-[18px] py-3.5" :class="banners[tone]">
        <div class="flex flex-col gap-1">
          <p v-for="(line, index) in banner" :key="index" class="m-0 max-w-[80ch] text-[15px] leading-[22px] [overflow-wrap:anywhere]">{{ line }}</p>
          <p v-if="spending" class="m-0 max-w-[80ch] text-[15px] leading-[22px]">{{ spending }}</p>
          <p v-if="missing" class="m-0 max-w-[80ch] text-[15px] leading-[22px]">{{ missing }}</p>
          <p v-else-if="settling && evaluation.can.evaluate" class="m-0 max-w-[80ch] text-[15px] leading-[22px]">{{ STORED }}</p>
        </div>
        <button v-if="mayStop" type="button" :aria-label="`Stop evaluation ${evaluation.id}`" :class="button" class="cursor-pointer self-start" @click="stop">
          Stop
        </button>
        <button v-else-if="mayReplay" type="button" :class="button" class="cursor-pointer self-start" @click="replay">{{ settling ? 'Settle the evaluation' : 'Replay what is missing' }}</button>
      </div>

      <!-- Side by side once the row holds both (620 + 20 + 340 px), where the column stops at 560 px and the gate takes the rest. -->
      <div class="@container/gate flex flex-wrap items-start gap-5">
        <GateTable v-if="evaluation.gate" :gate="evaluation.gate" />
        <p v-else class="m-0 min-w-0 flex-[2_1_620px] text-muted">
          {{ evaluation.status === EVALUATION_STATUS.running ? 'The gate is drawn when every play is in.' : 'No gate was stored for this evaluation.' }}
        </p>

        <div class="flex min-w-0 flex-[1_1_340px] flex-col gap-5 @min-[980px]/gate:max-w-[560px]">
          <section :class="section">
            <h2 class="m-0 text-base font-semibold leading-6">Against the active version</h2>
            <p v-if="words.empty" class="m-0 text-muted">{{ words.empty }}</p>
            <template v-else-if="words.compared">
              <p v-if="words.compared.withId !== null" class="m-0 text-muted">
                Compared with
                <RouterLink :to="`/evaluations/${words.compared.withId}`" class="text-muted underline">evaluation {{ words.compared.withId }}</RouterLink>.
              </p>
              <p v-if="words.differentSet" class="m-0 text-warn-ink">{{ words.differentSet }}</p>
              <p v-for="line in storedOverruled" :key="line" class="m-0 text-muted">{{ line }}</p>
              <p v-if="words.compared.better.length === 0 && words.compared.worse.length === 0" class="m-0 text-muted">No case moved.</p>
              <div v-for="list in [{ name: 'Better', lines: words.compared.better }, { name: 'Worse', lines: words.compared.worse }]" :key="list.name">
                <template v-if="list.lines.length > 0">
                  <h3 :class="subhead">{{ list.name }}</h3>
                  <ul class="m-0 list-none p-0">
                    <li v-for="line in list.lines" :key="line.id">
                      <span class="font-mono text-[13px]">{{ line.id }}</span>: {{ line.before }} → {{ line.after }}
                    </li>
                  </ul>
                </template>
              </div>
            </template>
          </section>

          <AgainstEvaluation :evaluation="evaluation" />

          <section :class="section">
            <h2 class="m-0 text-base font-semibold leading-6">What was played</h2>
            <dl class="m-0 flex flex-col gap-1.5">
              <div class="flex justify-between gap-3">
                <dt class="text-muted">Version</dt>
                <dd class="m-0 font-mono text-[13px]">
                  <code v-if="hash(evaluation.version_hash)" :title="evaluation.version_hash ?? ''">{{ hash(evaluation.version_hash) }}</code>
                  <template v-else>Not stored</template>
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-muted">Case set</dt>
                <dd class="m-0 font-mono text-[13px]">
                  <code v-if="hash(evaluation.cases_hash)" :title="evaluation.cases_hash ?? ''">{{ hash(evaluation.cases_hash) }}</code>
                  <template v-else>Not stored</template>
                  <span v-if="evaluation.cases_current === false" class="font-sans text-sm text-warn-ink">, not the flow's case set now</span>
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-muted">Plays asked for a case</dt>
                <dd class="m-0 font-mono text-[13px]">{{ evaluation.runs }}</dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-muted">Judge</dt>
                <dd class="m-0 break-all font-mono text-[13px]">{{ judgeLine(evaluation.judge_model, evaluation.results, evaluation.status) }}</dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-muted">The flow's own calls</dt>
                <dd class="m-0 font-mono text-[13px]">{{ money(evaluation.flow_cost_usd) }}</dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-muted">The judge's calls</dt>
                <dd class="m-0 font-mono text-[13px]">{{ money(evaluation.judge_cost_usd) }}</dd>
              </div>
            </dl>
            <p v-if="evaluation.cost_partial" class="m-0 text-muted">A call had no price, so the cost is not whole.</p>
            <p v-if="evaluation.imported" class="m-0 text-muted">Imported from another application: its runs are not here.</p>
            <RouterLink v-else :to="{ name: 'runs', query: { evaluation: String(evaluation.id) } }" class="self-start font-medium text-ink underline">
              The runs of this evaluation
            </RouterLink>
          </section>
        </div>
      </div>

      <!-- Side by side once the row holds both (620 + 20 + 400 px), where the panel stops at 560 px and the table takes the rest. -->
      <div class="@container/cases flex flex-wrap items-start gap-5">
        <section aria-label="Cases with a miss" tabindex="0" class="relative min-w-0 flex-[2_1_620px] overflow-x-auto rounded-xl border border-line bg-surface">
          <table class="w-full border-collapse">
            <caption class="px-[18px] pb-1 pt-3.5 text-left">
              <span class="block text-base font-semibold leading-6">
                {{ missed.length === 0 ? 'No case was missed.' : `${count(missed.length, 'case', 'cases')} missed at least once` }}
              </span>
              <span v-if="legend.length > 0" class="flex flex-wrap gap-x-[18px] gap-y-1 pt-1 text-[13px] font-normal text-muted">
                <span v-for="entry in legend" :key="entry.alt" class="inline-flex items-center gap-1.5">
                  <PlayMark :mark="entry.mark" :result="entry.result" decorative />
                  {{ entry.alt }}
                </span>
              </span>
            </caption>
            <thead v-if="shown.length > 0">
              <tr class="text-left text-[13px] text-muted">
                <th scope="col" class="py-1.5 pl-[18px] pr-2 font-semibold">Case</th>
                <th scope="col" class="px-2 py-1.5 font-semibold">Group</th>
                <th scope="col" class="px-2 py-1.5 font-semibold">Passed</th>
                <th scope="col" class="py-1.5 pl-2 pr-[18px] font-semibold">Plays</th>
              </tr>
            </thead>
            <tbody v-if="shown.length > 0">
              <tr v-for="one in shown" :key="one.case_id" class="border-t border-line align-middle">
                <th scope="row" class="break-words py-[5px] pl-[18px] pr-2 text-left font-mono text-[13px] font-medium">{{ one.case_id }}</th>
                <td class="px-2 py-[5px] text-muted">{{ one.group ?? '' }}</td>
                <td class="whitespace-nowrap px-2 py-[5px]">{{ one.passed }} of {{ one.plays.length }}</td>
                <td class="py-[5px] pl-2 pr-[18px]">
                  <span class="flex flex-wrap gap-1">
                    <RouterLink
                      v-for="p in one.plays"
                      :key="p.result_id"
                      :to="{ name: 'play', params: { id, result: String(p.result_id) }, query: kept }"
                      :aria-label="`play ${p.run_index}, ${markAlt(p.mark, p.result)}`"
                      :aria-current="String(p.result_id) === selectedId ? 'true' : undefined"
                      class="flex h-[26px] w-[26px] items-center justify-center rounded-md no-underline"
                      @click="choose(p.result_id)"
                      :class="String(p.result_id) === selectedId ? 'shadow-[inset_0_0_0_2px_var(--color-accent)]' : ''"
                    >
                      <PlayMark :mark="p.mark" :result="p.result" decorative />
                    </RouterLink>
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-if="others > 0 || all" class="flex flex-wrap items-center justify-between gap-2.5 border-t border-line px-[18px] py-3">
            <span class="flex flex-col text-muted">
              <span v-if="caseWords.passed">{{ caseWords.passed }}</span>
              <span v-if="caseWords.partial">{{ caseWords.partial }}</span>
            </span>
            <button type="button" :aria-expanded="all" :class="button" class="cursor-pointer" @click="all = !all">
              {{ all ? 'Show only the missed cases' : `Show all ${evaluation.cases.length} cases` }}
            </button>
          </div>
        </section>

        <section aria-label="The selected play" tabindex="0" :class="panel">
          <p v-if="selectedId === null" class="m-0 text-muted">{{ noPlay }}</p>
          <PageState v-else :state="playState" :message="playMessage">
            <template v-if="play">
              <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <h2 ref="playHeading" tabindex="-1" class="m-0 text-base font-semibold leading-6">
                  <span class="break-all font-mono text-[15px] font-medium">{{ play.case_id }}</span
                  >, play {{ play.run_index }}
                </h2>
                <!-- The mark alone: who overruled a play, when and why are said once, in the block under the heading. -->
                <span class="inline-flex min-w-0 items-center gap-1.5 font-semibold text-ink [overflow-wrap:anywhere]">
                  <PlayMark :mark="play.mark" :result="play.result" decorative />
                  <span class="min-w-0">{{ markWords(play.mark, play.result) }}</span>
                </span>
              </div>

              <p v-if="play.mark === PLAY_MARK.judge" class="m-0 text-muted">{{ judgeSentence(play.result, kind) }}</p>

              <div v-if="play.overruled" class="flex min-w-0 flex-col gap-1">
                <p class="m-0 min-w-0 font-semibold [overflow-wrap:anywhere]">
                  Overruled<template v-if="play.overruled.by"> by {{ play.overruled.by }}</template
                  ><template v-if="date(play.overruled.at)"> at {{ date(play.overruled.at) }}</template>
                </p>
                <p v-if="text(play.overruled.note)" class="m-0 min-w-0 whitespace-pre-wrap [overflow-wrap:anywhere]">{{ play.overruled.note }}</p>
              </div>

              <div class="flex flex-col gap-1">
                <h3 :class="subhead">The case's turns</h3>
                <p v-if="play.cases_current === false" class="m-0 text-warn-ink">
                  The case set has changed since this was played: these are the case's turns as they are now.
                </p>
                <p v-if="play.turns === null" class="m-0 text-muted">The case's turns cannot be read here.</p>
                <p v-else-if="play.turns.length === 0" class="m-0 text-muted">The case has no turns.</p>
                <ol v-else class="m-0 flex flex-col gap-2.5 pl-5">
                  <li v-for="(pair, index) in turns" :key="index" class="flex flex-col gap-1">
                    <TurnInput :turn="pair.turn" />
                    <RouterLink v-if="pair.run" :to="`/runs/${pair.run.id}`" class="self-start text-ink underline">{{ runWords(pair.run) }}</RouterLink>
                    <p v-else class="m-0 text-muted">{{ none }}</p>
                  </li>
                </ol>
                <ul v-if="beyond.length > 0" class="m-0 flex list-none flex-col gap-1 p-0">
                  <li v-for="run in beyond" :key="run.id">
                    <RouterLink :to="`/runs/${run.id}`" class="text-ink underline">{{ runWords(run) }}</RouterLink>
                  </li>
                </ul>
              </div>

              <div class="flex flex-col gap-1.5">
                <div class="flex flex-col gap-0.5">
                  <h3 :class="subhead">The reply</h3>
                  <p v-if="holds(reply) && replyHeading(play.fixed, play.called_model)" class="m-0 text-[13px] text-muted">{{ replyHeading(play.fixed, play.called_model) }}</p>
                </div>
                <ReplyText v-if="reply.text !== null" :text="reply.text" paragraph-class="m-0 whitespace-pre-wrap break-words" />
                <p v-else-if="reply.said" class="m-0 text-muted">{{ reply.said }}</p>
                <JsonBlock v-if="reply.whole !== null" :value="reply.whole" />
                <OutputFields :fields="reply.fields" />
              </div>

              <div v-if="play.mark === PLAY_MARK.check && text(play.why)" class="flex flex-col gap-1">
                <h3 :class="subhead">What a check found</h3>
                <p class="m-0 whitespace-pre-wrap break-words">{{ play.why }}</p>
              </div>

              <div v-if="play.mark === PLAY_MARK.error && text(play.why)" class="flex flex-col gap-1">
                <h3 :class="subhead">What went wrong</h3>
                <p class="m-0 whitespace-pre-wrap break-words">{{ play.why }}</p>
              </div>

              <div v-if="play.judge && judged" class="flex flex-col gap-1 rounded-lg px-3 py-2.5" :class="judged.flagged ? 'bg-warn-tint' : 'bg-badge'">
                <h3 class="m-0 text-[13px] font-semibold leading-[18px]" :class="judged.flagged ? 'text-warn-ink' : 'text-ink'">{{ judged.text }}</h3>
                <p v-if="text(play.judge.why)" class="m-0 whitespace-pre-wrap break-words">{{ play.judge.why }}</p>
                <p v-if="text(play.judge.quote)" class="m-0 break-words text-muted">It quoted: "{{ play.judge.quote }}"</p>
              </div>

              <!-- Keyed by the play: another play starts with nothing pressed and nothing said. -->
              <OverrulePlay
                :key="play.id"
                :evaluation="evaluation.id"
                :play="play"
                :may="evaluation.can.overrule === true"
                :behind="behind"
                @done="wasOverruled"
                @refused="overruleRefused"
              />
            </template>
          </PageState>
        </section>
      </div>
    </template>
  </PageState>

  <StopEvaluation v-if="evaluation?.can.evaluate" ref="stopDialog" @sending="stopSending" @stopped="wasStopped" @refused="stopUnsent" @gone="toHeading" />
  <EvaluateVersion v-if="evaluation?.can.evaluate" ref="evaluateDialog" @started="wasReplayed" />
</template>
