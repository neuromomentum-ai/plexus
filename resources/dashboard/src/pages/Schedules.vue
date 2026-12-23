<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import AskFirst from '../components/AskFirst.vue'
import PageState from '../components/PageState.vue'
import ScheduleForm from '../components/ScheduleForm.vue'
import SchedulerSign from '../components/SchedulerSign.vue'
import StaleLine from '../components/StaleLine.vue'
import TimesOfFlows from '../components/TimesOfFlows.vue'
import { NEW_TIME } from '../drafts/offer'
import { useSay } from '../knowledge/write'
import { focusFell, focusHeading } from '../navigation'
import { usePoll, useTicker } from '../poll'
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

/** What was done last, said in a line of the page's own. */
const said = ref<string | null>(null)
/** What the last save said of its time, by `{slug}/{name}`: drawn under that time's row. */
const timeNotes = ref<Record<string, string[]>>({})
const say = useSay(said)

/** The flow of that slug when its times are known: one that was not read is never written to. */
const known = (slug: string): SchedulesFlow | undefined => flows.value.find((flow) => flow.slug === slug && wasRead(flow))
/** What the page calls each of its flows. */
const labels = computed(() => labelsOf(flows.value))
const nameOf = (slug: string): string => labels.value.get(slug) ?? slug
const called = (slug: string, name: string): string => `${name} of ${nameOf(slug)}`

type Time = { slug: string; name: string }
/** The button pressed for what is being done. */
let pressed: Element | null = null
/** The time of a write that has been answered, until land() has placed the focus. */
let written: Time | null = null
/** Whether a read is to be made when the form or the question closes. */
let owed = false

/** Reads again after a write of that time, for land() to place the focus by. */
function readWritten(time: Time): Promise<boolean> {
  written = time
  owed = false

  return reload(true)
}

/** The time a switch or a delete was asked for last, and what its flow was called then. */
let changing: Time & { flow: string } = { slug: '', name: '', flow: '' }

function timesOf(slug: string): TimesRead | null {
  const flow = known(slug)

  return flow === undefined ? null : { entries: entriesOf(flow), stamp: flow.stamp }
}

const { busy, alert, settle, switchTime, deleteTime } = useTimeChanges({
  timesOf,
  reread: () => readWritten(changing),
  say,
  ask: (words, send) => void askDelete.value?.open(words, send),
  called,
})
/** The name of the flow the alert is of: a question asked after it is of another. */
const refusedOf = ref('')
watch(
  alert,
  (is) => {
    if (is !== null) {
      refusedOf.value = changing.flow
    }
  },
  { flush: 'sync' },
)

function begin(slug: string, name: string): void {
  pressed = document.activeElement
  changing = { slug, name, flow: nameOf(slug) }
}

async function flip(slug: string, name: string): Promise<void> {
  if (busy.value) {
    return
  }

  begin(slug, name)
  await switchTime(slug, name)
  written = { slug, name }
  await land()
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
  pressed = document.activeElement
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

const times = ref<InstanceType<typeof TimesOfFlows> | null>(null)
const addButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)

/** The list has the focus since a width hid what was pressed, not since the reader pressed the list. */
const handed = (): boolean => times.value?.holdsFocus() === true && pressed?.getClientRects().length === 0

function focusList(): void {
  if (times.value?.focusList() !== true) {
    void focusHeading()
  }
}

/**
 * After a write the focus goes to the refusal, or the time's row, or "Add a time" when the row is gone, or the heading,
 * unless the reader has gone on. A dialog closed with nothing written only puts back a focus that fell.
 */
async function land(): Promise<void> {
  await nextTick()

  if (open.value || busy.value) {
    return
  }

  const time = written
  written = null

  if (!focusFell() && document.activeElement !== pressed && !handed()) {
    return
  }

  if (time === null) {
    if (focusFell()) {
      focusList()
    }
  } else if (alertBox.value !== null) {
    alertBox.value.focus()
  } else if (times.value?.focusTime(time.slug, time.name) !== true) {
    if (addButton.value !== null) {
      addButton.value.focus()
    } else {
      void focusHeading()
    }
  }
}

watch(open, (is) => {
  if (is) {
    owed = true

    return
  }

  if (owed) {
    void reload(true)
  }

  void land()
})

// A read again that moves the row the focus is in, or takes it away, gives the focus back to it, or to the list, or to
// the page's heading when no row is left. The read after a write is left to land().
watch(data, async () => {
  const on = document.activeElement

  if (written !== null || !(on instanceof HTMLElement) || on === document.body) {
    return
  }

  await nextTick()

  if (!focusFell()) {
    return
  }

  if (on.isConnected) {
    on.focus({ preventScroll: true })
  } else {
    focusList()
  }
})

const addClass = 'primary-action justify-center px-4 font-semibold h-10 max-sm:h-11'
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
    <h1 class="m-0 text-2xl font-bold leading-8 max-sm:text-xl max-sm:leading-7">Schedules</h1>
    <button v-if="mayAdd && empty !== 'no time'" ref="addButton" type="button" :aria-disabled="busy ? 'true' : undefined" :class="addClass" class="max-sm:w-full" @click="addTime">{{ TIME.add }}</button>
  </div>

  <!-- A live region exists before its text does; while it is empty it leaves the flow and takes no gap of the page. -->
  <p role="status" :class="said ? 'm-0 text-muted [overflow-wrap:anywhere]' : 'sr-only'">{{ said }}</p>
  <p v-if="alert" ref="alertBox" role="alert" tabindex="-1" class="m-0 max-w-[80ch] text-[13px] text-fail-ink [overflow-wrap:anywhere]"><b class="font-semibold">{{ refusedOf }}:</b> {{ alert }}</p>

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
