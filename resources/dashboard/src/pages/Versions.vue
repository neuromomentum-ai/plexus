<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import ActivateVersion from '../components/ActivateVersion.vue'
import EvaluateVersion from '../components/EvaluateVersion.vue'
import EvaluationMark from '../components/EvaluationMark.vue'
import FlowCasesBox from '../components/FlowCasesBox.vue'
import FlowConversationsBox from '../components/FlowConversationsBox.vue'
import FlowFences from '../components/FlowFences.vue'
import FlowRuns from '../components/FlowRuns.vue'
import GraphMap from '../components/GraphMap.vue'
import ImportFlow from '../components/ImportFlow.vue'
import MakeToken from '../components/MakeToken.vue'
import PageState from '../components/PageState.vue'
import RunNow from '../components/RunNow.vue'
import ScheduleForm from '../components/ScheduleForm.vue'
import StartedBox from '../components/StartedBox.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionHash from '../components/VersionHash.vue'
import Unreadable from '../components/Unreadable.vue'
import WhatChanged from '../components/WhatChanged.vue'
import AskFirst, { type AskSend } from '../components/AskFirst.vue'
import { ApiError, apiUrl, put, remove } from '../api'
import { changedSince, fileWithout, verdict, type Verdict } from '../evaluation'
import { history } from '../evaluations/against'
import { useSay } from '../knowledge/write'
import { CASES } from '../cases/page'
import { CONVERSATIONS } from '../conversations/page'
import { FENCES, takeFencesSaved } from '../fences/page'
import { date } from '../format'
import { graphButton } from '../graph/map'
import { useResource } from '../resource'
import { FLOW_UNREAD } from '../runNow'
import { focusHeading } from '../navigation'
import { type Entry, entriesOf, scheduleBody, TIME } from '../schedules/write'
import { deleteOutcome, TOKEN } from '../tokens'
import { deleteTimeWords, saidOf, switched, without, writeOutcome } from '../triggerWrite'
import { heldSkillsLines } from '../skills/words'
import { activatedWords, activateGone, unopenedWords, VERSIONS_UNREAD } from '../versions/activate'
import { announceDrafted, behindLibraryWords, behindWords, DRAFT_BUTTON, goneWords, mayDraft as documentsBehind, unreadableWords } from '../versions/documents'
import { draftWithCurrentDocuments } from '../versions/draft'
import { useRefresh } from '../versions/refresh'
import type { ActivatedVersion, FlowShown, ListedToken, ListedVersion, VersionSummary } from '../types'

const props = defineProps<{ slug: string }>()

const { data, state, reload } = useResource<{ flow: { slug: string; name: string }; versions: ListedVersion[]; can: { export: boolean; edit: boolean; activate: boolean; evaluate: boolean } }>(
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
const activeNumber = computed(() => data.value?.versions.find((version) => version.state === 'active')?.number ?? null)
const dialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
const importFlow = ref<InstanceType<typeof ImportFlow> | null>(null)
/**
 * What the page says of an activation: that a version was activated, or why the question was not asked. Heard by a
 * screen reader, since the region is there from the start; it is never drawn, for it stands under the page's heading,
 * which a list of versions has scrolled away. Another activation starting, or a file imported here, takes it back.
 */
const activated = ref('')
/**
 * The number of the version whose card shows those words to the eye, where its button was pressed; null when no card
 * does, as when the words are a reason that already stands beside the button.
 */
const saidOn = ref<number | null>(null)

/** Whether the list is being read for Activate: a second press meanwhile opens nothing more. */
let reading = false

/**
 * The list is read again first: the page may be hours old, and the dialog names the version that answers now. When the
 * version is by then the active one, or may no longer be activated, nothing opens and the page says why; where that
 * took the button away, the version's card says it in the button's place and the focus it held goes to the page's
 * heading. When the list could not be read again, nothing opens and the card says so; the button stays, with its focus.
 */
async function activate(version: VersionSummary): Promise<void> {
  if (reading || data.value === null || version.why_not_activatable !== null) {
    return
  }

  // Taken back as another activation starts: a refusal must not stand under it, and the same words said again are heard again.
  activated.value = ''
  saidOn.value = null
  reading = true

  let came: boolean

  try {
    came = await readAgain()
  } finally {
    reading = false
  }

  if (!came) {
    activated.value = VERSIONS_UNREAD
    saidOn.value = version.number

    return
  }

  if (data.value === null) {
    return
  }

  const read = data.value.versions.find((one) => one.id === version.id) ?? null
  const may = data.value.can.activate
  const words = unopenedWords(read, may, read?.why_not_activatable ?? null)

  if (read === null || words !== '') {
    const gone = activateGone(read, may)
    activated.value = words
    saidOn.value = gone ? version.number : null

    if (gone) {
      await toHeading()
    }

    return
  }

  void dialog.value?.open(read, data.value.flow.name, activeNumber.value)
}

/** The focus goes to the page's heading: after an activation, and when the button that held it is gone. */
async function toHeading(): Promise<void> {
  const main = document.querySelector('main')

  if (main !== null) {
    await focusHeading(main)
  }
}

/** A file imported from this page: the list is read again, and what was said of an activation before no longer stands. */
function wasImported(): void {
  activated.value = ''
  saidOn.value = null
  void readAgain()
}

async function wasActivated(answer: ActivatedVersion): Promise<void> {
  await readAgain()
  activated.value = activatedWords(answer.version.number, answer.notes)
  saidOn.value = answer.version.number
  await toHeading()
}

// Evaluate is for one who may evaluate, on every version this application can run, the active one included; it opens
// the dialog, which reads the estimate and says there anything that stands in the way.
const evaluateDialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)
const mayEvaluate = (version: VersionSummary) => data.value?.can.evaluate === true && version.readable
const mayActivate = (version: VersionSummary) => data.value?.can.activate === true && version.state !== 'active'

function evaluate(version: VersionSummary): void {
  void evaluateDialog.value?.open({ version: { id: version.id, number: version.number }, flow: props.slug })
}

// "Draft with the current documents" is for one who may edit, on a version this application can run whose documents
// differ from what their source gives now or from what the library holds now, and whose every source can be read (else
// the press would only be refused).
const mayDraft = (version: VersionSummary) => data.value?.can.edit === true && version.readable && documentsBehind(version.documents)
/** The version whose press is in flight; a second press meanwhile does nothing. */
const drafting = ref<number | null>(null)
/** What a press that made nothing said, on the card where it was pressed: why, or the version that already holds them. */
const draftSaid = ref<{ id: number; sentence: string; number: number | null; failed: boolean } | null>(null)

async function draft(version: VersionSummary): Promise<void> {
  if (drafting.value !== null) {
    return
  }

  drafting.value = version.id
  draftSaid.value = null

  try {
    const drafted = await draftWithCurrentDocuments(version.id)

    if (drafted.made) {
      // The page of the new version says what it is, as a save from the canvas is said there.
      announceDrafted(props.slug, drafted.number, version.number, version.documents.behind.length, (version.documents.library?.behind.length ?? 0) > 0)
      await router.push({ name: 'canvas', params: { slug: props.slug, number: String(drafted.number) } })

      return
    }

    // Said first, in the card's status region, which is there while the card may show it; then the list is read again, as
    // after a refused activation, so the card never says "behind" and offers the press beside what the press answered.
    // The press stays in flight until the list has been read again: a second press meanwhile does nothing.
    draftSaid.value = { id: version.id, sentence: drafted.sentence, number: drafted.number, failed: drafted.failed }

    if (drafted.stale) {
      await readAgain()
      const read = data.value?.versions.find((one) => one.id === version.id) ?? null

      // The button that was pressed is gone: the focus it held goes to the page's heading, as after an activation.
      if (read === null || !mayDraft(read)) {
        await toHeading()
      }
    }
  } finally {
    drafting.value = null
  }
}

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

// The times are set by one who may set them: the form is mounted for no one else, and reads the list and its stamp from the flow's answer.
const scheduleForm = ref<InstanceType<typeof ScheduleForm> | null>(null)
const scheduleEntries = computed(() => (shown.value === null ? [] : entriesOf(shown.value.trigger)))
const timeSaid = ref<string | null>(null)
const sayTime = useSay(timeSaid)

function addTime(): void {
  void scheduleForm.value?.open({ slug: props.slug, entry: null })
}

function editTime(name: string): void {
  const entry = scheduleEntries.value.find((one) => one.name === name)

  if (entry !== undefined) {
    void scheduleForm.value?.open({ slug: props.slug, entry })
  }
}

/** A time saved: the flow is read again, quietly, and the page says so. */
async function timeSaved(name: string): Promise<void> {
  await reloadShown(true)
  sayTime(TIME.saved(name))
}

// A switch and a delete from the box save the whole list with the stamp the page read, one write at a time. After any of
// them, done or stale, the flow is read again; done says what was done; stale and a refused switch say their alert in the box.
const askDelete = ref<InstanceType<typeof AskFirst> | null>(null)
const writing = ref(false)
const boxAlert = ref<string | null>(null)

/** Saves `list`; `said` is what the page says once it is done. A stale answer reads the flow again and counts as finished for a question that asked. */
async function writeTimes(list: Entry[], said: string): Promise<{ done: boolean; stale: boolean; alert: string | null }> {
  const stamp = shown.value?.trigger.stamp

  if (writing.value || stamp === undefined) {
    return { done: false, stale: false, alert: null }
  }

  writing.value = true
  boxAlert.value = null
  let outcome: ReturnType<typeof writeOutcome>

  try {
    outcome = writeOutcome(200, await put<unknown>(`flows/${encodeURIComponent(props.slug)}/schedules`, scheduleBody(list, stamp)))
  } catch (error) {
    outcome = error instanceof ApiError ? writeOutcome(error.status, error.body) : writeOutcome(0, null)
  }

  writing.value = false

  if (outcome.done || outcome.stale) {
    await reloadShown(true)
  }

  if (outcome.done) {
    sayTime(said)
  }

  return outcome
}

async function switchTime(name: string): Promise<void> {
  const entry = scheduleEntries.value.find((one) => one.name === name)

  if (entry === undefined || writing.value) {
    return
  }

  const outcome = await writeTimes(switched(scheduleEntries.value, name), saidOf(entry.on ? 'off' : 'on', name))

  if (!outcome.done) {
    boxAlert.value = outcome.alert
  }
}

function deleteTime(name: string): void {
  if (writing.value) {
    return
  }

  const send: AskSend = async () => {
    const outcome = await writeTimes(without(scheduleEntries.value, name), saidOf('deleted', name))

    if (outcome.stale) {
      boxAlert.value = outcome.alert
    }

    return { done: outcome.done || outcome.stale, alert: outcome.alert }
  }

  void askDelete.value?.open(deleteTimeWords(name), send)
}

// A webhook's tokens are made and deleted by one who may set how the flow is started. The token itself never reaches the page:
// the dialog holds it, and says only the name when it closes.
const makeToken = ref<InstanceType<typeof MakeToken> | null>(null)

// The box is read again quietly after its earliest next time, and when the tab is seen again after a while; not while the
// time form or a question is open, for a read then would move the list and the stamp they save: one held is made when it closes.
useRefresh({
  entries: () => (shown.value?.trigger.kind === 'trigger.schedule' ? shown.value.trigger.schedules : []),
  read: () => reloadShown(true),
  answeredAt: () => shownReadAt.value?.getTime() ?? null,
  held: () => scheduleForm.value?.isOpen === true || askDelete.value?.isOpen === true || makeToken.value?.isOpen === true,
})

function addToken(): void {
  void makeToken.value?.open()
}

/** A token made and its dialog closed: the flow is read again, and the dialog has said what there is to say. */
async function tokenMade(): Promise<void> {
  await reloadShown(true)
}

function deleteToken(token: ListedToken): void {
  if (writing.value) {
    return
  }

  const send: AskSend = async () => {
    writing.value = true
    let outcome: ReturnType<typeof deleteOutcome>

    try {
      outcome = deleteOutcome(200, await remove<unknown>(`flows/${encodeURIComponent(props.slug)}/hook-tokens/${token.id}`))
    } catch (error) {
      outcome = error instanceof ApiError ? deleteOutcome(error.status, error.body) : deleteOutcome(0, null)
    }

    writing.value = false

    if (outcome.deleted) {
      await reloadShown(true)
      sayTime(TOKEN.deleted(token.name))
    }

    return { done: outcome.deleted, alert: outcome.alert }
  }

  void askDelete.value?.open(TOKEN.deleteWords(token.name), send)
}

/** An evaluation started: its page is where it is watched. */
function wasStarted(id: number): void {
  void router.push({ name: 'evaluation', params: { id: String(id) } })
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
  void router.push({ name: 'canvas', params: { slug: props.slug, number: String(version.number) } })
}

/** From this width (Tailwind's `xl`) "What changed" stands beside the list, sticky, and scrolls on its own; followed as it changes. */
const wideQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 80rem)') : null
const wide = ref(wideQuery?.matches ?? false)
const followWidth = (event: MediaQueryListEvent) => {
  wide.value = event.matches
}
wideQuery?.addEventListener('change', followWidth)
onBeforeUnmount(() => wideQuery?.removeEventListener('change', followWidth))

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
    bare: fileWithout(version),
  })),
)

const inks: Record<Verdict['tone'], string> = {
  failed: 'text-fail-ink',
  passed: 'text-pass-ink',
  running: 'text-warn-ink',
  error: 'text-ink',
  none: 'text-muted',
}
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
    <nav aria-label="Breadcrumb" class="flex items-center gap-2 text-muted">
      <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <span v-if="data">{{ data.flow.name }}</span>
      <span v-else>{{ slug }}</span>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <h1 class="m-0 text-base font-semibold leading-6 text-ink">Versions</h1>
    </nav>
    <button
      v-if="data?.can.edit"
      type="button"
      class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
      @click="importFlow?.open()"
    >
      Import a flow file
    </button>
  </div>

  <p role="status" class="sr-only">{{ activated }}</p>

  <StartedBox
    v-if="shown"
    :trigger="shown.trigger"
    :active="shown.flow.active_version?.number ?? null"
    :slug="slug"
    :can="shown.can"
    :run-now="shown.run_now"
    @run="askToRun"
    @add="addTime"
    :busy="writing"
    :alert="boxAlert"
    :read-at="shownReadAt"
    :failed-at="quietFailedAt"
    @edit="editTime"
    @switch="switchTime"
    @remove="deleteTime"
    @make-token="addToken"
    @remove-token="deleteToken"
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

  <PageState :state="state">
    <p v-if="data && data.versions.length === 0" class="m-0 text-muted">This flow has no version yet.</p>

    <!--
      From 1280 px two columns: the versions, one card a row, and the wider "What changed", sticky under the top of the
      window and scrolling on its own when taller than it. Narrower, "What changed" is under the list, full width.
    -->
    <div v-if="data && data.versions.length > 0" class="grid items-start gap-5 xl:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
      <section :aria-label="`Versions of ${data.flow.name}`" class="flex min-w-0 flex-col gap-3">
        <p v-if="withheld" class="m-0 text-muted">Exporting a version to a file needs a permission you do not have.</p>
        <article
          v-for="{ version, line, told, changed, bare } in rows"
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
          <p v-if="version.components_changed" class="m-0 max-w-[80ch] text-warn-ink">
            A component this version uses has changed since it was made.
            <template v-if="changed">{{ changed }}</template>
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
            <div class="flex items-center gap-2 font-semibold" :class="inks[line.tone]">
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
            <RouterLink :to="{ name: 'canvas', params: { slug, number: String(version.number) } }" class="primary-action h-[30px] px-2.5">
              Open the canvas
            </RouterLink>
            <button
              type="button"
              :aria-expanded="isOpen(version)"
              :aria-controls="`version-graph-${version.id}`"
              class="h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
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
          <!-- Evaluate and Activate, in a row of their own under the other actions, in the same place on every card:
               Evaluate first, for one who may evaluate, on every version this application can run; then Activate, for
               one who may activate, on every version but the one that answers now, with its reason beside it (under it
               where the card is narrow), so that the reason is never read as another action's and nothing stands
               between the two. -->
          <div v-if="mayEvaluate(version) || mayActivate(version)" class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <button
              v-if="mayEvaluate(version)"
              type="button"
              :aria-label="`Evaluate version ${version.number}`"
              class="h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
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
              :class="version.why_not_activatable === null ? 'cursor-pointer border-line-strong bg-surface text-ink' : 'cursor-not-allowed border-line-strong bg-badge text-muted'"
              @click="activate(version)"
            >
              Activate
            </button>
            <p v-if="mayActivate(version) && version.why_not_activatable !== null" :id="`activate-why-${version.id}`" class="m-0 min-w-0 text-[13px] text-muted">
              {{ version.why_not_activatable }}
            </p>
          </div>
          <!-- "Draft with the current documents", in a row of its own under the other actions, for one who may edit a
               version behind its source; what a press that made nothing says stands beside it, a refusal as an alert. -->
          <!-- Kept while the card says what its press answered, even once the button is gone. -->
          <div v-if="mayDraft(version) || draftSaid?.id === version.id" class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <!-- Named with its version to assistive technology, the visible words first, as "Activate version N" is. -->
            <button
              v-if="mayDraft(version)"
              type="button"
              :aria-label="drafting === version.id ? undefined : `${DRAFT_BUTTON}, version ${version.number}`"
              :aria-disabled="drafting !== null ? 'true' : undefined"
              class="h-[30px] rounded-lg border border-solid border-line-strong px-2.5 font-medium"
              :class="drafting === null ? 'cursor-pointer bg-surface text-ink' : 'cursor-not-allowed bg-badge text-muted'"
              @click="draft(version)"
            >
              {{ drafting === version.id ? 'Drafting…' : DRAFT_BUTTON }}
            </button>
            <p role="status" class="m-0 min-w-0 text-[13px] text-muted [overflow-wrap:anywhere]">
              <template v-if="draftSaid?.id === version.id && !draftSaid.failed">
                {{ draftSaid.sentence }}
                <RouterLink
                  v-if="draftSaid.number !== null"
                  :to="{ name: 'canvas', params: { slug, number: String(draftSaid.number) } }"
                  class="font-medium text-ink underline"
                >
                  Open version {{ draftSaid.number }}
                </RouterLink>
              </template>
            </p>
            <p v-if="draftSaid?.id === version.id && draftSaid.failed" role="alert" class="m-0 min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">
              {{ draftSaid.sentence }}
            </p>
          </div>
          <!-- What was said of an activation, to the eye: in the card whose button was pressed, which is on screen. -->
          <!-- It may name who overruled the pass: a name of any length wraps inside the card. -->
          <p v-if="saidOn === version.number && activated !== ''" class="m-0 min-w-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ activated }}</p>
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

  <ScheduleForm v-if="shown?.can.trigger" ref="scheduleForm" :entries="scheduleEntries" :stamp="shown.trigger.stamp" @saved="timeSaved" @stale="reloadShown(true)" />

  <MakeToken v-if="shown?.can.trigger || makeToken?.isOpen" ref="makeToken" :slug="slug" @made="tokenMade" @failed="reloadShown(true)" />
  <AskFirst v-if="shown?.can.trigger" ref="askDelete" />
  <RunNow v-if="shown?.can.run || runDialog?.isOpen" ref="runDialog" :slug="slug" @asked="wasAsked" @failed="readAfterRun" />
</template>
