<script setup lang="ts">
import { secondaryButton30Class, secondaryButtonClass, wrapClass } from '../style'
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import CrumbSlash from '../components/CrumbSlash.vue'
import ActivateVersion from '../components/ActivateVersion.vue'
import EvaluateVersion from '../components/EvaluateVersion.vue'
import EvaluationMark from '../components/EvaluationMark.vue'
import FlowCasesBox from '../components/FlowCasesBox.vue'
import FlowConversationsBox from '../components/FlowConversationsBox.vue'
import FlowFences from '../components/FlowFences.vue'
import FlowRuns from '../components/FlowRuns.vue'
import GraphMap from '../components/GraphMap.vue'
import ImportFlow from '../components/ImportFlow.vue'
import LineParts from '../components/LineParts.vue'
import MakeToken from '../components/MakeToken.vue'
import PageState from '../components/PageState.vue'
import RunNow from '../components/RunNow.vue'
import ScheduleForm from '../components/ScheduleForm.vue'
import StartedBox from '../components/StartedBox.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionHash from '../components/VersionHash.vue'
import Unreadable from '../components/Unreadable.vue'
import WhatChanged from '../components/WhatChanged.vue'
import { borderedOffClass, borderedOnClass, buttonOffClass, buttonOnClass } from '../components/fields/style'
import AskFirst, { type AskSend, type AskWords } from '../components/AskFirst.vue'
import { apiUrl, failureOf, remove } from '../api'
import { changedSince, fileWithout, TONE_INK, verdict } from '../evaluation'
import { history } from '../evaluations/against'
import { VERSION_STATE } from '../evaluations/names'
import { useSay } from '../knowledge/write'
import { CASES } from '../cases/page'
import { CONVERSATIONS } from '../conversations/page'
import { NEW_TIME } from '../drafts/offer'
import { FENCES, takeFencesSaved } from '../fences/page'
import { date } from '../format'
import { canvasPlace, evaluationPlace, useMedia } from '../navigation'
import { graphButton } from '../graph/map'
import { useListenerChanges } from '../listener/change'
import { useResource } from '../resource'
import { FLOW_UNREAD } from '../runNow'
import { type TimesRead, useTimeChanges } from '../schedules/change'
import { timeId, useAskedTime } from '../schedules/asked'
import { useHeld } from '../schedules/held'
import { SCHEDULE_TRIGGER } from '../schedules/page'
import { entriesOf, savedWords } from '../schedules/write'
import { deleteOutcome, TOKEN } from '../tokens'
import { heldSkillsLines } from '../skills/words'
import { useActivate } from '../versions/activate'
import { callsLines } from '../versions/calls'
import { behindLibraryWords, behindWords, goneWords, unreadableWords } from '../versions/documents'
import { DRAFTS, offeredDrafts, useDraft } from '../versions/draft'
import { useRefresh } from '../versions/refresh'
import type { Callers, FlowShown, ListedToken, ListedVersion, VersionSummary } from '../types'

const props = defineProps<{ slug: string }>()

const { data, state, reload } = useResource<{ flow: { slug: string; name: string }; versions: ListedVersion[]; callers: Callers; can: { export: boolean; edit: boolean; activate: boolean; evaluate: boolean } }>(
  () => `flows/${encodeURIComponent(props.slug)}/versions`,
)

// How the flow is started is read beside the list and never delays or hides it: a read that fails says so in its place.
const { data: shown, readAt: shownReadAt, state: shownState, quietFailedAt, reload: reloadShown } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)

// The fences' form came back here after a save: said once the flow is read, in a line that is there from the start.
const fencesSaid = ref('')
const fencesSaved = takeFencesSaved(props.slug)
if (fencesSaved !== null) {
  const stop = watch(shown, (read) => {
    if (read !== null) {
      fencesSaid.value = fencesSaved
      stop()
    }
  })
}

/**
 * The list and the box read again together, as the canvas does: an activation changes what the box says. Whether the
 * list's read came back; the box's read beside it says its own failure.
 */
async function readAgain(): Promise<boolean> {
  const [came] = await Promise.all([reload(true), reloadShown(true)])

  return came
}

const router = useRouter()

// The version that answers now is the one whose state is `active`; Activate is for another, for one who may activate.
const activeNumber = computed(() => data.value?.versions.find((version) => version.state === VERSION_STATE.active)?.number ?? null)
const dialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
const importFlow = ref<InstanceType<typeof ImportFlow> | null>(null)
/**
 * What the page says of an activation is heard by a screen reader, since the region is there from the start; it is
 * never drawn, for it stands under the page's heading, which a list of versions has scrolled away. To the eye, the card
 * of `saidOn` shows it. A file imported here takes it back.
 */
const { activated, activatedAfter, saidOn, activate: activateVersion, wasActivated, forget: forgetActivation } = useActivate({
  readAgain,
  read: (pressed) => {
    if (data.value === null) {
      return null
    }

    const read = data.value.versions.find((one) => one.id === pressed.id) ?? null

    return { version: read, may: data.value.can.activate, why: read?.why_not_activatable ?? null, flow: data.value.flow.name, active: activeNumber.value, callers: data.value.callers ?? null }
  },
  open: (...asked) => void dialog.value?.open(...asked),
})

function activate(version: VersionSummary): Promise<void> {
  return data.value === null ? Promise.resolve() : activateVersion(version, version.why_not_activatable)
}

/** A file imported from this page: the list is read again, and what was said of an activation is dropped. */
function wasImported(): void {
  forgetActivation()
  void readAgain()
}

// Evaluate is for one who may evaluate, on every version this application can run, the active one included; it opens
// the dialog, which reads the estimate and says there anything that stands in the way.
const evaluateDialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)
const mayEvaluate = (version: VersionSummary) => data.value?.can.evaluate === true && version.readable
const mayActivate = (version: VersionSummary) => data.value?.can.activate === true && version.state !== VERSION_STATE.active

function evaluate(version: VersionSummary): void {
  void evaluateDialog.value?.open({ version: { id: version.id, number: version.number }, flow: props.slug })
}

// The buttons that draft anew are for one who may edit, on a version this application can run: with the current documents
// where they differ from what their source gives now or from what the library holds now, and every source can be read
// (else the press would only be refused); with the versions active now where a flow it calls has another active version.
const draftsOf = (version: ListedVersion) => (data.value?.can.edit === true ? offeredDrafts(version) : [])
const { drafting, isDrafting, draftSaid, draft } = useDraft({
  slug: () => props.slug,
  readAgain,
  offered: (id, kind) => {
    const read = data.value?.versions.find((one) => one.id === id) ?? null

    return read !== null && draftsOf(read).includes(kind)
  },
  // The page of the new version says what it is, as a save from the canvas is said there.
  go: (number) => router.push(canvasPlace(props.slug, number)),
})

// "Run now" is for one who may run: the dialog is mounted for no one else.
const runDialog = ref<InstanceType<typeof RunNow> | null>(null)
/** Whether the flow is being read for "Run now": a second press meanwhile opens nothing more. */
let readingRun = false

/**
 * The flow is read again first: the page may be hours old, and the dialog says what a press would meet now. When the
 * read failed, nothing opens and the box says so; a press takes back only that sentence, never another alert.
 */
async function askToRun(): Promise<void> {
  if (readingRun) {
    return
  }

  readingRun = true

  if (boxAlert.value === FLOW_UNREAD) {
    boxAlert.value = null
  }

  let came: boolean

  try {
    came = await reloadShown(true)
  } finally {
    readingRun = false
  }

  if (!came) {
    boxAlert.value = FLOW_UNREAD

    return
  }

  if (shown.value?.can.run === true && shown.value.run_now !== null) {
    void runDialog.value?.open(shown.value.run_now, shown.value.trigger.kind, shown.value.actor)
  }
}

const flowRuns = ref<InstanceType<typeof FlowRuns> | null>(null)

/** A press that failed: the box (a refusal may take the button away) and the flow's runs (a lost answer may have queued one) are read again. */
async function readAfterRun(): Promise<void> {
  await Promise.all([reloadShown(true), flowRuns.value?.reload()])
}

/** A run asked for: its page is where it is watched. */
function wasAsked(run: number): void {
  void router.push(`/runs/${run}`)
}

// The form of a time saves from the list and the stamp the page had when it opened. It is there for one who may not set
// times too: it shows the line of edits kept for a time that cannot be opened.
const scheduleForm = ref<InstanceType<typeof ScheduleForm> | null>(null)
const scheduleEntries = computed(() => (shown.value === null ? [] : entriesOf(shown.value.trigger)))
const { held, hold, holdAgain } = useHeld<TimesRead>(
  () => ({ entries: scheduleEntries.value, stamp: shown.value?.trigger.stamp ?? '', takes: shown.value?.trigger.takes ?? null, runsNow: shown.value?.trigger.runs_now ?? null }),
  () => reloadShown(true),
)
const timeSaid = ref<string | null>(null)
/** What the last save said of its time, by its name: drawn under that time in the box. */
const timeNotes = ref<Record<string, string[]>>({})
const sayTime = useSay(timeSaid)

function addTime(): void {
  if (!busy.value) {
    hold()
    void scheduleForm.value?.open({ slug: props.slug, entry: null })
  }
}

function editTime(name: string): void {
  const entry = scheduleEntries.value.find((one) => one.name === name)

  if (!busy.value && entry !== undefined) {
    hold()
    void scheduleForm.value?.open({ slug: props.slug, entry, misfit: shown.value?.trigger.schedules.find((one) => one.name === name)?.misfit })
  }
}

useAskedTime(
  // The route may ask as it gives the page to another flow, while the one left is still what was read. A flow that is
  // gone has no times to read, and the line of a kept one says so.
  () => shownState.value === 'missing' || (shownState.value === 'ready' && shown.value?.flow.slug === props.slug),
  (asked) => {
    const name = asked === NEW_TIME ? null : asked
    const there = shownState.value === 'ready' && (name === null || scheduleEntries.value.some((one) => one.name === name))

    // A new time is begun where the box offers "Add a time".
    const may = shown.value?.can.trigger === true && (name !== null || shown.value.trigger.kind === SCHEDULE_TRIGGER)

    return { id: timeId(props.slug, name), there, may, open: () => (name === null ? addTime() : editTime(name)) }
  },
  () => scheduleForm.value,
)

/** The line of a kept time's edits says the flow is gone, in the place of "not found". */
const lineSays = computed(() => state.value === 'missing' && scheduleForm.value?.lineSays === true)

/** A time saved: an old refusal goes, the flow is read again, quietly, and the page says so where it is still that flow's. */
async function timeSaved(name: string, flow: string, warnings: string[]): Promise<void> {
  boxAlert.value = null
  await settle(() => reloadShown(true))

  if (flow === props.slug) {
    timeNotes.value = warnings.length > 0 ? { [name]: warnings } : {}
    sayTime(savedWords(name, warnings))
  }
}

// The page's one question: before a time or a token is deleted, and before the trigger is turned on.
const question = ref<InstanceType<typeof AskFirst> | null>(null)
/** Moves the focus where the open question gives it back to nothing as it closes: only the trigger's does. */
let refocus: (() => void) | null = null

function askFirst(words: AskWords, send: AskSend, focusAfter: (() => void) | null = null): void {
  refocus = focusAfter
  void question.value?.open(words, send)
}

// A switch and a delete from the box: after one that is done or stale the flow is read again, and a refusal is said in
// the box.
const { writing, busy, alert: boxAlert, settle, writeAtOnce, writeAsked, switchTime, deleteTime } = useTimeChanges({
  timesOf: () => (shown.value === null ? null : { entries: scheduleEntries.value, stamp: shown.value.trigger.stamp }),
  reread: () => reloadShown(true),
  say: sayTime,
  ask: askFirst,
  flow: () => props.slug,
})

// The route gives this page to another flow: the form and the question of the one left are closed, and what the box said of it goes.
watch(
  () => props.slug,
  () => {
    scheduleForm.value?.leave()
    question.value?.leave()
    boxAlert.value = null
    sayTime(null)
  },
)

// A trigger at a record, an event, a flow's end or a mail: its mode, written as the times are, and the rows of what it recorded.
const startedBox = ref<InstanceType<typeof StartedBox> | null>(null)
const { firings, more: moreKept, loading: loadingFirings, setMode, showMore } = useListenerChanges({
  slug: () => props.slug,
  listenerOf: () => shown.value?.trigger.listener ?? null,
  queueOf: () => shown.value?.trigger.queue ?? null,
  mayOf: () => shown.value?.can.trigger === true,
  reread: () => reloadShown(true),
  ask: (words, send) => askFirst(words, send, () => void focusTheBox()),
  busy,
  alert: boxAlert,
  settle,
  writeAtOnce,
  writeAsked,
})

/** The pressed button may be gone once the box was read again: the focus goes to the box's alert, or to the trigger's part where there is none. */
async function focusTheBox(): Promise<void> {
  await nextTick()

  if (boxAlert.value !== null) {
    startedBox.value?.focusAlert()
  } else {
    startedBox.value?.focusTrigger()
  }
}

// A webhook's tokens are made and deleted by one who may set how the flow is started. The token itself never reaches the page:
// the dialog holds it, and says only the name when it closes.
const makeToken = ref<InstanceType<typeof MakeToken> | null>(null)

// The box is read again quietly after its earliest next time, and when the tab is seen again after a while. A read due
// while the time form or a question is open is made when it closes.
useRefresh({
  entries: () => (shown.value?.trigger.kind === 'trigger.schedule' ? shown.value.trigger.schedules : []),
  read: () => reloadShown(true),
  answeredAt: () => shownReadAt.value?.getTime() ?? null,
  held: () => scheduleForm.value?.isOpen === true || question.value?.isOpen === true || makeToken.value?.isOpen === true,
})

function addToken(): void {
  void makeToken.value?.open()
}

/** A token made and its dialog closed: the flow is read again, and the dialog has said what there is to say. */
async function tokenMade(): Promise<void> {
  await reloadShown(true)
}

function deleteToken(token: ListedToken): void {
  if (busy.value) {
    return
  }

  const send: AskSend = async () => {
    writing.value = true
    let outcome: ReturnType<typeof deleteOutcome>

    try {
      outcome = deleteOutcome(200, await remove<unknown>(`flows/${encodeURIComponent(props.slug)}/hook-tokens/${token.id}`))
    } catch (error) {
      const fault = failureOf(error)
      outcome = deleteOutcome(fault.status, fault.body)
    }

    writing.value = false

    if (outcome.deleted) {
      await reloadShown(true)
    }

    return { done: outcome.deleted, alert: outcome.alert, closed: outcome.deleted ? () => sayTime(TOKEN.deleted(token.name)) : undefined }
  }

  askFirst(TOKEN.deleteWords(token.name), send)
}

/** An evaluation started: its page is where it is watched. */
function wasStarted(id: number): void {
  void router.push(evaluationPlace(id))
}

// A version's map opens when its button is pressed, and is read only then. A flow of one version has its map open on
// arrival; one of more shows a comparison, whose map is of the version compared to, so every card's map is closed.
const pressed = ref<Record<number, boolean>>({})
// One sentence above the list, not one a card, and only when there is a file it would have been offered for.
const withheld = computed(() => data.value !== null && !data.value.can.export && data.value.versions.some((version) => version.readable))
const alone = computed(() => (data.value?.versions.length ?? 0) === 1)
const isOpen = (version: VersionSummary) => pressed.value[version.id] ?? alone.value

function toggle(version: VersionSummary): void {
  pressed.value = { ...pressed.value, [version.id]: !isOpen(version) }
}

function openCanvas(version: VersionSummary): void {
  void router.push(canvasPlace(props.slug, version.number))
}

/** From this width (Tailwind's `xl`) "What changed" stands beside the list, sticky, and scrolls on its own; followed as it changes. */
const wide = useMedia('(min-width: 80rem)')

const rows = computed(() =>
  (data.value?.versions ?? []).map((version) => ({
    version,
    line: verdict(version),
    told: history(
      version.evaluations,
      version.evaluations_count,
      version.latest_evaluation?.abandoned ? version.latest_evaluation.id : null,
    ),
    changed: changedSince(version),
    calls: callsLines(version),
    drafts: draftsOf(version),
    bare: fileWithout(version),
  })),
)
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
    <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
      <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
      <CrumbSlash />
      <span v-if="data">{{ data.flow.name }}</span>
      <span v-else>{{ slug }}</span>
      <CrumbSlash />
      <h1 class="m-0 text-base font-semibold leading-6 text-ink">Versions</h1>
    </nav>
    <button
      v-if="data?.can.edit"
      type="button"
      :class="secondaryButtonClass"
      @click="importFlow?.open()"
    >
      Import a flow file
    </button>
  </div>

  <p role="status" class="sr-only">{{ activated }}<span v-if="activatedAfter !== null" class="block">{{ ` ${activatedAfter}` }}</span></p>

  <ScheduleForm
    ref="scheduleForm"
    :entries="held?.entries ?? []"
    :stamp="held?.stamp ?? ''"
    :flow-name="shown?.flow.name ?? slug"
    :takes="held?.takes ?? null"
    :runs-now="held?.runsNow ?? null"
    @saved="timeSaved"
    @stale="holdAgain"
  />

  <StartedBox
    v-if="shown"
    ref="startedBox"
    :trigger="shown.trigger"
    :time-notes="timeNotes"
    :active="shown.flow.active_version?.number ?? null"
    :slug="slug"
    :can="shown.can"
    :run-now="shown.run_now"
    @run="askToRun"
    @add="addTime"
    :busy="busy"
    :alert="boxAlert"
    :read-at="shownReadAt"
    :failed-at="quietFailedAt"
    :firings="firings"
    :more-kept="moreKept"
    :loading-firings="loadingFirings"
    @edit="editTime"
    @switch="(name) => switchTime(slug, name)"
    @remove="(name) => deleteTime(slug, name)"
    @make-token="addToken"
    @remove-token="deleteToken"
    @set-mode="setMode"
    @more-firings="showMore"
  />
  <p v-else-if="shownState !== 'loading'" class="m-0 text-muted">How this flow is started could not be read.</p>
  <!-- A live region exists before its text does; while it is empty it leaves the flow, so it takes no gap of the page. -->
  <p role="status" :class="timeSaid ? 'm-0 min-h-0 text-muted' : 'sr-only'">{{ timeSaid }}</p>
  <p role="status" :class="fencesSaid ? 'm-0 font-medium text-pass-ink' : 'sr-only'">{{ fencesSaid }}</p>
  <FlowFences v-if="shown" :fences="shown.fences" :can="shown.can.fences" :slug="slug" />
  <p v-else-if="shownState !== 'loading'" class="m-0 text-muted">{{ FENCES.unread }}</p>
  <FlowCasesBox v-if="shown" :box="shown.cases_box" :slug="slug" />
  <p v-else-if="shownState !== 'loading'" class="m-0 text-muted">{{ CASES.unread }}</p>
  <!-- No box until the entries' migration is run: the answer's box is null then. -->
  <FlowConversationsBox v-if="shown && shown.threads_box" :box="shown.threads_box" :slug="slug" />
  <p v-else-if="!shown && shownState !== 'loading'" class="m-0 text-muted">{{ CONVERSATIONS.unread }}</p>
  <FlowRuns ref="flowRuns" :slug="slug" />

  <PageState :state="lineSays ? 'ready' : state">
    <p v-if="data && data.versions.length === 0" class="m-0 text-muted">This flow has no version yet.</p>

    <!--
      From 1280 px two columns: the versions, one card a row, and the wider "What changed", sticky under the top of the
      window and scrolling on its own when taller than it. Narrower, "What changed" is under the list, full width.
    -->
    <div v-if="data && data.versions.length > 0" class="grid items-start gap-5 xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
      <section :aria-label="`Versions of ${data.flow.name}`" class="flex min-w-0 flex-col gap-3">
        <p v-if="withheld" class="m-0 text-muted">Exporting a version to a file needs a permission you do not have.</p>
        <article
          v-for="{ version, line, told, changed, calls, drafts, bare } in rows"
          :key="version.id"
          class="flex flex-col gap-2 rounded-xl border border-line bg-surface px-[18px] py-4"
        >
          <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <h2 class="m-0 text-[17px] font-bold leading-6">Version {{ version.number }}</h2>
            <VersionHash :hash="version.hash" />
            <StateBadge :state="version.state" />
            <span class="ml-auto text-muted">{{ date(version.created_at) }}</span>
          </div>
          <p v-if="version.note" class="m-0 max-w-[80ch]">{{ version.note }}</p>
          <p v-if="version.author" class="m-0 text-muted">Made by {{ version.author }}.</p>
          <Unreadable v-if="!version.readable" :problems="version.problems" />
          <!-- One thought: the change, then what it means for an evaluation the verdict rests on (shown only with it). -->
          <p v-if="version.other_components_changed" class="m-0 max-w-[80ch] text-warn-ink">
            A component this version uses has changed since it was made.
            <template v-if="changed">{{ changed }}</template>
          </p>
          <!-- The flows it calls, a line each: the version it calls, and the one active there now where that is another. -->
          <p v-for="(called, i) in calls" :key="`calls-${i}`" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]" :class="called.warns ? 'text-warn-ink' : 'text-muted'">
            <LineParts :parts="called.parts" />
          </p>
          <!-- Its documents against their source and against the library: nothing is said when every base is as it is given, or names none. -->
          <p v-if="version.documents.behind.length > 0" class="m-0 max-w-[80ch] text-warn-ink [overflow-wrap:anywhere]">{{ behindWords(version.documents.behind) }}</p>
          <p v-if="(version.documents.library?.behind.length ?? 0) > 0" class="m-0 max-w-[80ch] text-warn-ink [overflow-wrap:anywhere]">{{ behindLibraryWords(version.documents.library!.behind) }}</p>
          <p v-if="version.documents.unreadable.length > 0" class="m-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ unreadableWords(version.documents.unreadable) }}</p>
          <p v-if="(version.documents.library?.gone.length ?? 0) > 0" class="m-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ goneWords(version.documents.library!.gone) }}</p>
          <!-- The skills it holds, then those whose copy differs from the library's (its description, instructions or tools), those
               the library cannot use, and those it no longer has; nothing when it holds none. -->
          <p
            v-for="(line, i) in heldSkillsLines(version.held_skills)"
            :key="`skills-${i}`"
            class="m-0 max-w-[80ch] [overflow-wrap:anywhere]"
            :class="line.warn ? 'text-warn-ink' : 'text-muted'"
          >
            {{ line.text }}
          </p>
          <div class="flex flex-col gap-0.5">
            <div class="flex items-center gap-2 font-semibold" :class="TONE_INK[line.tone]">
              <EvaluationMark :tone="line.tone" />
              <span>{{ line.heading }}</span>
            </div>
            <p v-if="line.detail" class="m-0 max-w-[80ch] pl-[22px]">{{ line.detail }}</p>
            <p v-if="line.warning" class="m-0 max-w-[80ch] pl-[22px] text-warn-ink">{{ line.warning }}</p>
            <p v-if="line.caveat" class="m-0 pl-[22px] text-muted">{{ line.caveat }}</p>
            <p v-if="told" class="m-0 max-w-[80ch] pl-[22px] text-muted">{{ told }}</p>
            <RouterLink v-if="line.link !== null" :to="`/evaluations/${line.link}`" class="self-start pl-[22px] font-medium text-ink underline">
              Read the evaluation
            </RouterLink>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <RouterLink :to="canvasPlace(slug, version.number)" class="primary-action h-[30px] px-2.5">
              Open the canvas
            </RouterLink>
            <button
              type="button"
              :aria-expanded="isOpen(version)"
              :aria-controls="`version-graph-${version.id}`"
              :class="secondaryButton30Class"
              @click="toggle(version)"
            >
              {{ graphButton(isOpen(version)) }}
            </button>
            <!-- The link and what the file lacks are shown under one condition. Its address holds the version's numeric id only. -->
            <template v-if="version.readable && data.can.export">
              <a :href="apiUrl(`versions/${version.id}/export`)" download class="font-medium text-ink underline">Export to a file</a>
              <p v-if="bare" class="m-0 text-muted">{{ bare }}</p>
            </template>
          </div>
          <!-- Evaluate and Activate, in a row of their own in the same place on every card. Activate's reason stands
               beside it (under it where the card is narrow), so that it is never read as another action's. -->
          <div v-if="mayEvaluate(version) || mayActivate(version)" class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <button
              v-if="mayEvaluate(version)"
              type="button"
              :aria-label="`Evaluate version ${version.number}`"
              :class="secondaryButton30Class"
              @click="evaluate(version)"
            >
              Evaluate
            </button>
            <button
              v-if="mayActivate(version)"
              type="button"
              :aria-label="`Activate version ${version.number}`"
              :aria-disabled="version.why_not_activatable !== null ? 'true' : undefined"
              :aria-describedby="version.why_not_activatable !== null ? `activate-why-${version.id}` : undefined"
              class="h-[30px] rounded-lg border border-solid px-2.5 font-medium"
              :class="version.why_not_activatable === null ? borderedOnClass : borderedOffClass"
              @click="activate(version)"
            >
              Activate
            </button>
            <p v-if="mayActivate(version) && version.why_not_activatable !== null" :id="`activate-why-${version.id}`" class="m-0 min-w-0 text-[13px] text-muted">
              {{ version.why_not_activatable }}
            </p>
          </div>
          <!-- The buttons that draft the version anew, in a row of their own under the other actions, for one who may edit;
               what a press that made nothing says stands beside them, a refusal as an alert. -->
          <!-- Kept while the card says what its press answered, even once its button is gone. -->
          <div v-if="drafts.length > 0 || draftSaid?.id === version.id" class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <!-- Named with its version to assistive technology, the visible words first, as "Activate version N" is. -->
            <button
              v-for="kind in drafts"
              :key="kind"
              type="button"
              :aria-label="isDrafting(version.id, kind) ? undefined : `${DRAFTS[kind].button}, version ${version.number}`"
              :aria-disabled="drafting !== null ? 'true' : undefined"
              class="h-[30px] rounded-lg border border-solid border-line-strong px-2.5 font-medium"
              :class="drafting === null ? buttonOnClass : buttonOffClass"
              @click="draft(version, kind)"
            >
              {{ isDrafting(version.id, kind) ? 'Drafting…' : DRAFTS[kind].button }}
            </button>
            <p role="status" class="m-0 text-[13px] text-muted" :class="wrapClass">
              <template v-if="draftSaid?.id === version.id && !draftSaid.failed">
                {{ draftSaid.sentence }}
                <RouterLink
                  v-if="draftSaid.number !== null"
                  :to="canvasPlace(slug, draftSaid.number)"
                  class="font-medium text-ink underline"
                >
                  Open version {{ draftSaid.number }}
                </RouterLink>
              </template>
            </p>
            <p v-if="draftSaid?.id === version.id && draftSaid.failed" role="alert" class="m-0 text-[13px] text-fail-ink" :class="wrapClass">
              {{ draftSaid.sentence }}
            </p>
          </div>
          <!-- What was said of an activation, to the eye: in the card whose button was pressed, which is on screen. -->
          <!-- It may name who overruled the pass: a name of any length wraps inside the card. -->
          <template v-if="saidOn === version.number && activated !== ''">
            <p class="m-0 max-w-[80ch] text-muted" :class="wrapClass">{{ activated }}</p>
            <p v-if="activatedAfter !== null" class="m-0 max-w-[80ch] text-muted" :class="wrapClass">{{ activatedAfter }}</p>
          </template>
          <div :id="`version-graph-${version.id}`">
            <GraphMap v-if="isOpen(version)" :version-id="version.id" :lit="null" :chosen="[]" @select="openCanvas(version)" />
          </div>
        </article>
      </section>
      <WhatChanged
        :slug="slug"
        :versions="data.versions"
        :scrolls="wide"
        class="xl:sticky xl:top-5 xl:max-h-[calc(100dvh-40px)] xl:overflow-y-auto"
      />
    </div>
  </PageState>

  <ImportFlow v-if="data?.can.edit" ref="importFlow" @imported="wasImported" @unread="readAgain" />

  <!-- Kept while the reader may activate: a refusal is read again behind the dialog, and must not take it away. -->
  <ActivateVersion v-if="data?.can.activate" ref="dialog" @activated="wasActivated" @refused="readAgain" />

  <EvaluateVersion v-if="data?.can.evaluate" ref="evaluateDialog" @started="wasStarted" />

  <MakeToken v-if="shown?.can.trigger || makeToken?.isOpen" ref="makeToken" :slug="slug" @made="tokenMade" @failed="reloadShown(true)" />
  <AskFirst v-if="shown?.can.trigger || question?.isOpen" ref="question" @done="refocus?.()" @gone="refocus?.()" />
  <RunNow v-if="shown?.can.run || runDialog?.isOpen" ref="runDialog" :slug="slug" @asked="wasAsked" @failed="readAfterRun" />
</template>
