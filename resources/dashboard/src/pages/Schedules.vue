<script setup lang="ts">
import { computed, ref } from 'vue'
import AskFirst, { type AskSend } from '../components/AskFirst.vue'
import DoneAndRefused from '../components/DoneAndRefused.vue'
import PageState from '../components/PageState.vue'
import ScheduleForm from '../components/ScheduleForm.vue'
import SchedulerSign from '../components/SchedulerSign.vue'
import StaleLine from '../components/StaleLine.vue'
import TimesOfFlows from '../components/TimesOfFlows.vue'
import { NEW_TIME } from '../drafts/offer'
import { focusList, useKeptFocus } from '../keptFocus'
import { usePoll, useTicker } from '../poll'
import { useRefusedOf } from '../refusedOf'
import { QUIET_READ_LIMIT_MS, useResource } from '../resource'
import { type TimesRead, useTimeChanges } from '../schedules/change'
import { timeOf, useAskedTime } from '../schedules/asked'
import { useHeld } from '../schedules/held'
import { countsWords, labelsOf, noteWords, notOfferedWords, offered, REREAD_MS, rowsOf, signOf, unread, wasRead } from '../schedules/page'
import { type Entry, entriesOf, savedWords, TIME } from '../schedules/write'
import type { SchedulesFlow, SchedulesRead } from '../types'

/** The longest time counted on from a read. A newer one is due by then: past it the page is late, not the scheduler. */
const COUNTED_MS = REREAD_MS + QUIET_READ_LIMIT_MS

const { data, state, message, readAt, quietFailedAt, reload } = useResource<SchedulesRead>(() => 'schedules')

const scheduleForm = ref<InstanceType<typeof ScheduleForm> | null>(null)
const askDelete = ref<InstanceType<typeof AskFirst> | null>(null)
const open = computed(() => scheduleForm.value?.isOpen === true || askDelete.value?.isOpen === true)

// A hidden tab reads nothing, and one shown again reads at once. An open form or question holds the reads: one is made
// when it closes.
usePoll(
  () => state.value === 'ready' && !open.value,
  () => reload(true),
  REREAD_MS,
  () => true,
)

const now = ref(Date.now())
useTicker(() => data.value !== null, () => {
  now.value = Date.now()
}, 1000)

/** The time passed since the read; none while `now`, which moves once a second, is older than it. */
const passed = computed(() => Math.max(0, now.value - (readAt.value?.getTime() ?? now.value)))
const sign = computed(() => (data.value === null ? null : signOf(data.value, Math.min(COUNTED_MS, passed.value))))
const plays = computed(() => data.value?.queue === null)
const flows = computed(() => data.value?.flows ?? [])
const rows = computed(() => rowsOf(flows.value, plays.value))
const lost = computed(() => unread(flows.value))
const choices = computed(() => offered(flows.value))
/** What the page says in place of a list; nothing while a flow's times are not known, for it may hold some. */
const empty = computed(() => (rows.value.length > 0 || lost.value.length > 0 ? null : choices.value.length > 0 ? 'no time' : 'no flow'))

const may = computed(() => data.value?.can.trigger === true)
const mayAdd = computed(() => may.value && choices.value.length > 0)

/** What the last save said of its time, by `{slug}/{name}`: drawn under that time's row. */
const timeNotes = ref<Record<string, string[]>>({})

/** The flow of that slug when its times are known: one that was not read is never written to. */
const known = (slug: string): SchedulesFlow | undefined => flows.value.find((flow) => flow.slug === slug && wasRead(flow))
/** What the page calls each of its flows. */
const labels = computed(() => labelsOf(flows.value))
const nameOf = (slug: string): string => labels.value.get(slug) ?? slug
const called = (slug: string, name: string): string => `${name} of ${nameOf(slug)}`

const times = ref<InstanceType<typeof TimesOfFlows> | null>(null)
const addButton = ref<HTMLButtonElement | null>(null)

type Time = { slug: string; name: string }

// After a write the focus goes to the time's row, or to "Add a time" when the row is gone; else, when it fell, to the list.
const { said, say, alertBox, press, readWritten, refused, land } = useKeptFocus<Time>({
  list: () => times.value,
  data: () => data.value,
  reread: () => reload(true),
  open: () => open.value,
  places: [
    ({ slug, name }) => times.value?.focusTime(slug, name) === true,
    () => {
      addButton.value?.focus()

      return addButton.value !== null
    },
  ],
  nothingWritten: () => focusList(times.value),
  vanished: () => () => focusList(times.value),
  mayLand: () => !open.value && !busy.value,
})

/** The time a switch or a delete was asked for last, and what its flow was called then. */
let changing: Time & { flow: string } = { slug: '', name: '', flow: '' }

function timesOf(slug: string): TimesRead | null {
  const flow = known(slug)

  return flow === undefined ? null : { entries: entriesOf(flow), stamp: flow.stamp }
}

/** What the question of a delete sends. While it stands with a refusal it is as if nothing had been pressed. */
async function sendAsked(send: AskSend, says: Parameters<AskSend>[0]): ReturnType<AskSend> {
  const outcome = await send(says)

  if (!outcome.done) {
    refused()
  }

  return outcome
}

const { busy, alert, readingAgain, settle, switchTime, deleteTime } = useTimeChanges({
  timesOf,
  reread: () => readWritten(changing),
  say,
  ask: (words, send) => void askDelete.value?.open(words, (says) => sendAsked(send, says)),
  called,
})
const refusedOf = useRefusedOf(alert, () => changing.flow)

function begin(slug: string, name: string): void {
  press()
  changing = { slug, name, flow: nameOf(slug) }
}

async function flip(slug: string, name: string): Promise<void> {
  if (busy.value) {
    return
  }

  begin(slug, name)
  await switchTime(slug, name)
  await land({ slug, name })
}

function askToDelete(slug: string, name: string): void {
  if (!busy.value) {
    begin(slug, name)
    deleteTime(slug, name)
  }
}

// The flows as they stood when the form was opened, and the one it writes to. A later read of the page does not move
// them: a change another person made meanwhile is refused as stale, and then the form saves from what is read for it.
// A flow that the page has no more, or could not read, stays as it was held.
const { held, hold, holdAgain } = useHeld<SchedulesFlow[]>(
  (last) => {
    const read = flows.value.filter(wasRead)

    return [...read, ...(last ?? []).filter((flow) => !read.some((one) => one.slug === flow.slug))]
  },
  () => reload(true),
)
const chosen = ref('')
const formTimes = computed(() => {
  const flow = held.value?.find((one) => one.slug === chosen.value)

  return { entries: flow === undefined ? [] : entriesOf(flow), stamp: flow?.stamp ?? '', takes: flow?.takes ?? null, runsNow: flow?.runs_now ?? null }
})

function openForm(slug: string, entry: Entry | null, misfit?: Record<string, string[]>): void {
  press()
  hold()
  chosen.value = slug

  if (entry !== null) {
    void scheduleForm.value?.open({ slug, entry, misfit })

    return
  }

  const offers = choices.value.map((flow) => ({ slug: flow.slug, name: nameOf(flow.slug) }))
  void scheduleForm.value?.open({ slug, entry, flows: offers, note: notOfferedWords(flows.value) })
}

function addTime(): void {
  const first = choices.value[0]

  if (!busy.value && first !== undefined) {
    openForm(first.slug, null)
  }
}

function editTime(slug: string, name: string): void {
  const flow = known(slug)
  const entry = flow === undefined ? undefined : entriesOf(flow).find((one) => one.name === name)

  if (!busy.value && entry !== undefined) {
    openForm(slug, entry, flow?.schedules.find((one) => one.name === name)?.misfit)
  }
}

useAskedTime(
  () => state.value === 'ready' && data.value !== null,
  (id) => {
    if (id === NEW_TIME) {
      return { id, there: true, may: mayAdd.value, open: addTime }
    }

    const { slug, name } = timeOf(id)

    if (slug === null || name === null) {
      return null
    }

    const flow = flows.value.find((one) => one.slug === slug)

    return flow !== undefined && !wasRead(flow) ? null : { id, there: flow?.schedules.some((one) => one.name === name) === true, may: may.value, open: () => editTime(slug, name) }
  },
  () => scheduleForm.value,
)

async function timeSaved(name: string, slug: string, warnings: string[]): Promise<void> {
  const time = called(slug, name)
  alert.value = null
  await settle(() => readWritten({ slug, name }))
  timeNotes.value = warnings.length > 0 ? { [`${slug}/${name}`]: warnings } : {}
  say(savedWords(time, warnings))
  await land()
}

const addClass = 'primary-action justify-center px-4 font-semibold h-10 max-sm:h-11'
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
    <h1 class="m-0 text-2xl font-bold leading-8 max-sm:text-xl max-sm:leading-7">Schedules</h1>
    <button v-if="mayAdd && empty !== 'no time'" ref="addButton" type="button" :aria-disabled="busy ? 'true' : undefined" :class="addClass" class="max-sm:w-full" @click="addTime">{{ TIME.add }}</button>
  </div>

  <DoneAndRefused v-model:box="alertBox" :said="said" :reading="readingAgain" :alert="alert" :of="refusedOf" />

  <!-- There for one who may not set times too: it shows the line of edits kept for a time that cannot be opened. -->
  <ScheduleForm
    ref="scheduleForm"
    :entries="formTimes.entries"
    :stamp="formTimes.stamp"
    :flow-name="nameOf(chosen)"
    :takes="formTimes.takes"
    :runs-now="formTimes.runsNow"
    @flow="(slug) => (chosen = slug)"
    @saved="timeSaved"
    @stale="holdAgain"
  />

  <PageState :state="state" :message="message">
    <StaleLine :state="state" :failed-at="quietFailedAt" :read-at="readAt" />
    <SchedulerSign v-if="sign" :sign="sign" />

    <TimesOfFlows v-if="rows.length > 0" ref="times" :rows="rows" :labels="labels" :may="may" :busy="busy" :plays="plays" :said="sign?.kind === 'queue'" :notes="timeNotes" @edit="editTime" @switch="flip" @remove="askToDelete" />
    <p v-for="flow in lost" :key="flow.slug" class="m-0 text-warn-ink [overflow-wrap:anywhere]">
      The times of <RouterLink :to="`/flows/${flow.slug}/versions`" class="font-medium text-ink underline">{{ nameOf(flow.slug) }}</RouterLink> could not be read.
    </p>
    <div v-if="rows.length > 0" class="flex flex-col gap-1.5 text-muted">
      <p class="m-0">{{ countsWords(rows) }}</p>
      <p class="m-0">{{ noteWords(may) }}</p>
    </div>

    <div v-if="empty === 'no time'" class="flex flex-col items-start gap-2.5 rounded-xl border border-line bg-surface p-5">
      <p class="m-0 font-semibold">No flow has a time yet.</p>
      <p class="m-0 max-w-[70ch] text-muted">A flow can be given a time once its active version starts at a schedule trigger. Then it runs by the clock, on the queue.</p>
      <button v-if="mayAdd" ref="addButton" type="button" :aria-disabled="busy ? 'true' : undefined" :class="addClass" @click="addTime">{{ TIME.add }}</button>
    </div>
    <div v-else-if="empty === 'no flow'" class="flex flex-col gap-1.5 rounded-xl border border-line bg-surface px-5 py-4">
      <p class="m-0 font-semibold">No flow can be given a time yet.</p>
      <p class="m-0 max-w-[70ch] text-muted">
        A time belongs to a flow whose active version starts at a schedule trigger, and no flow has one. Give a flow such a version on its canvas and activate it{{ may ? '; "Add a time" appears here then.' : '.' }}
      </p>
    </div>
  </PageState>

  <!-- Kept while it is open: a read made for it must not take it away. -->
  <AskFirst v-if="may || askDelete?.isOpen" ref="askDelete" />
</template>
