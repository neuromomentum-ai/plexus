<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PageState from '../components/PageState.vue'
import RunCost from '../components/RunCost.vue'
import RunStatus from '../components/RunStatus.vue'
import VersionHash from '../components/VersionHash.vue'
import { count, date, duration, runsSentence } from '../format'
import { focusHeading } from '../navigation'
import { useResource } from '../resource'
import { RUN_STATUS, STARTED_BY, STATUS_FILTERS } from '../runs/names'
import { useWaitCount } from '../runs/waitCount'
import { lateListWords, listLine, WAIT } from '../runs/waits'
import type { FlowSummary, RunsPage } from '../types'

/** What the address may carry. The page reads these and nothing else, so a reload or a shared link shows the same list. */
const NAMES = ['flow', 'version', 'status', 'triggered_by', 'from', 'to', 'thread', 'evaluation', 'page'] as const

const route = useRoute()
const router = useRouter()

function given(name: string): string {
  const value = route.query[name]
  const last = Array.isArray(value) ? value[value.length - 1] : value

  return typeof last === 'string' ? last : ''
}

/** The address's filters, the page apart; empty ones are left out, as the API takes them. */
function filters(): Record<string, string> {
  const query: Record<string, string> = {}

  for (const name of NAMES) {
    if (name !== 'page' && given(name) !== '') {
      query[name] = given(name)
    }
  }

  return query
}

// Leaving for a run's page changes the query too; the list is not read again for that.
let last = 'runs'
const path = computed(() => {
  if (route.name !== 'runs') {
    return last
  }

  const query = new URLSearchParams()

  for (const name of NAMES) {
    if (given(name) !== '') {
      query.set(name, given(name))
    }
  }

  last = query.size === 0 ? 'runs' : `runs?${query}`

  return last
})

const { data, state, message, reload } = useResource<RunsPage>(() => path.value)
const { data: flowsData } = useResource<{ flows: FlowSummary[] }>(() => 'flows')

// The list of what waits is read again when a read of the head's finds other waits: as many may wait, and not the same.
const { count: waitCount, newest } = useWaitCount()
watch([waitCount, newest], ([now], [was]) => {
  if (now !== null && was !== null && given('status') === RUN_STATUS.waiting) {
    void reload(true)
  }
})

// A link followed to the address the list already has asks for the list anew.
watch([() => route.query, path], ([, now], [, was]) => {
  if (route.name === 'runs' && now === was) {
    void reload(true)
  }
})

// A row that goes with the focus in it leaves the focus in the list, or at the page's heading when no row is left.
const list = ref<HTMLElement | null>(null)
watch(data, async () => {
  if (!list.value?.contains(document.activeElement)) {
    return
  }

  await nextTick()

  if (document.activeElement !== document.body) {
    return
  }

  if (list.value !== null) {
    list.value.focus({ preventScroll: true })
  } else {
    void focusHeading()
  }
})

const flow = ref('')
const status = ref('')
const triggeredBy = ref('')
const from = ref('')
const to = ref('')

watch(
  () => route.query,
  () => {
    flow.value = given('flow')
    status.value = given('status')
    triggeredBy.value = given('triggered_by')
    from.value = given('from')
    to.value = given('to')
  },
  { immediate: true },
)

/** The flows to choose from; a slug that the address names and the list lacks stays selectable, so the form never lies. */
const flowOptions = computed(() => {
  const options = (flowsData.value?.flows ?? []).map((one) => ({ slug: one.slug, name: one.name }))

  return flow.value !== '' && !options.some((one) => one.slug === flow.value)
    ? [...options, { slug: flow.value, name: flow.value }]
    : options
})

function show(): void {
  const query: Record<string, string> = {}
  const chosen: [string, string][] = [
    ['flow', flow.value],
    ['status', status.value],
    ['triggered_by', triggeredBy.value],
    ['from', from.value],
    ['to', to.value],
  ]

  // What the form does not show is kept: a version, a thread or an evaluation the reader came by.
  for (const name of ['version', 'thread', 'evaluation']) {
    if (given(name) !== '') {
      chosen.push([name, given(name)])
    }
  }

  for (const [name, value] of chosen) {
    if (value !== '') {
      query[name] = value
    }
  }

  void router.push({ name: 'runs', query })
}

const statusWords = (value: string) => STATUS_FILTERS.find((one) => one.value === value)?.words ?? value

/** The status, to which links lead from elsewhere, and the filters the form does not show: each said in a line with a way to drop it alone. */
const narrowed = computed(() =>
  [
    { name: 'status', words: (value: string) => WAIT.statusLine(statusWords(value)), clear: WAIT.clearStatus },
    { name: 'thread', words: (id: string) => `Runs of thread ${id}.`, clear: "Clear the thread's filter" },
    { name: 'evaluation', words: (id: string) => `Runs played by evaluation ${id}.`, clear: "Clear the evaluation's filter" },
  ]
    .filter((one) => given(one.name) !== '')
    .map((one) => {
      const query = filters()
      delete query[one.name]

      return { name: one.name, words: one.words(given(one.name)), clear: one.clear, to: { name: 'runs', query } }
    }),
)

const pageTo = (page: number) => ({ name: 'runs', query: page > 1 ? { ...filters(), page: String(page) } : filters() })

/** Previous never points past the last page, whatever page a hand-written address asked for. */
const previous = computed(() => (data.value && data.value.page > 1 ? pageTo(Math.min(data.value.page - 1, data.value.pages)) : null))
const next = computed(() => (data.value && data.value.page < data.value.pages ? pageTo(data.value.page + 1) : null))

const empty = computed(() => (data.value ? runsSentence(data.value.total, data.value.runs.length, data.value.page, data.value.pages) : null))

const control =
  'h-9 rounded-lg border border-line-strong bg-surface px-2.5 text-ink'
const cell = 'px-2 py-[7px]'
</script>

<template>
  <h1 class="m-0 text-2xl font-bold leading-8">Runs</h1>

  <form
    class="flex flex-wrap items-end gap-x-4 gap-y-3 rounded-xl border border-line bg-surface px-[18px] py-4"
    @submit.prevent="show"
  >
    <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
      Flow
      <select v-model="flow" :class="control" class="min-w-[160px] text-sm font-normal">
        <option value="">Any flow</option>
        <option v-for="one in flowOptions" :key="one.slug" :value="one.slug">{{ one.name }}</option>
      </select>
    </label>
    <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
      Status
      <select v-model="status" :class="control" class="text-sm font-normal">
        <option value="">Any status</option>
        <option v-for="one in STATUS_FILTERS" :key="one.value" :value="one.value">{{ one.words }}</option>
      </select>
    </label>
    <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
      Triggered by
      <select v-model="triggeredBy" :class="control" class="text-sm font-normal">
        <option value="">Any</option>
        <option :value="STARTED_BY.manual">manual</option>
        <option :value="STARTED_BY.chat">chat</option>
        <option :value="STARTED_BY.evaluation">evaluation</option>
        <option :value="STARTED_BY.schedule">schedule</option>
        <option :value="STARTED_BY.webhook">webhook</option>
        <option value="unattended">schedule or webhook</option>
      </select>
    </label>
    <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
      From (UTC)
      <input v-model="from" type="date" :class="control" class="text-sm font-normal" />
    </label>
    <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
      To (UTC)
      <input v-model="to" type="date" :class="control" class="text-sm font-normal" />
    </label>
    <div class="flex gap-2">
      <button type="submit" class="primary-action h-9 px-4">Show</button>
      <RouterLink
        to="/runs"
        class="flex h-9 items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline"
      >
        Clear
      </RouterLink>
    </div>
  </form>

  <p v-for="one in narrowed" :key="one.name" class="m-0 flex flex-wrap items-center gap-x-3 gap-y-1">
    <span class="break-all">{{ one.words }}</span>
    <RouterLink :to="one.to" class="font-medium text-ink underline"><span aria-hidden="true">Clear</span><span class="sr-only">{{ one.clear }}</span></RouterLink>
  </p>

  <PageState :state="state" :message="message">
    <p v-if="empty" class="m-0 text-muted">{{ empty }}</p>

    <section v-if="data && data.runs.length > 0" ref="list" aria-label="The runs" tabindex="0" class="relative overflow-x-auto rounded-xl border border-line bg-surface">
      <table class="w-full border-collapse text-sm leading-5">
        <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6">Runs, newest first</caption>
        <thead>
          <tr class="text-left text-[13px] text-muted">
            <th scope="col" :class="cell" class="pl-[18px] font-semibold">Run</th>
            <th scope="col" :class="cell" class="font-semibold">Flow and version</th>
            <th scope="col" :class="cell" class="font-semibold">Started</th>
            <th scope="col" :class="cell" class="font-semibold">Status</th>
            <th scope="col" :class="cell" class="font-semibold">Ended at</th>
            <th scope="col" :class="cell" class="font-semibold">Triggered by</th>
            <th scope="col" :class="cell" class="text-right font-semibold">Took</th>
            <th scope="col" :class="cell" class="text-right font-semibold">Cost</th>
            <th scope="col" :class="cell" class="pr-[18px] font-semibold">Asked</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="run in data.runs" :key="run.id" class="border-t border-line align-top">
            <td :class="cell" class="pl-[18px]">
              <RouterLink :to="`/runs/${run.id}`" class="whitespace-nowrap font-medium text-ink underline">Run {{ run.id }}</RouterLink>
            </td>
            <td :class="cell">
              {{ run.flow.name }}, version {{ run.version.number }}
              <VersionHash :hash="run.version.hash" />
            </td>
            <td :class="cell" class="whitespace-nowrap text-muted">{{ date(run.started_at) }}</td>
            <td :class="cell">
              <RunStatus :status="run.status" :failure="run.failure" :expired="run.expired" />
              <template v-if="run.wait">
                <span class="block whitespace-nowrap text-[13px] text-muted">{{ listLine(run.wait) }}</span>
                <span v-if="run.wait.late_minutes !== null" class="flex items-center gap-[5px] whitespace-nowrap text-[13px] text-warn-ink">
                  <svg aria-hidden="true" width="13" height="13" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
                    <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
                  </svg>
                  {{ lateListWords(run.wait.late_minutes) }}
                </span>
              </template>
            </td>
            <td :class="cell" class="break-words font-mono text-[13px]">{{ run.ended_at ?? '' }}</td>
            <td :class="cell" class="text-muted">{{ run.triggered_by }}</td>
            <td :class="cell" class="whitespace-nowrap text-right">{{ duration(run.duration_ms) }}</td>
            <td :class="cell" class="whitespace-nowrap text-right font-mono text-[13px]"><RunCost :run="run" /></td>
            <td :class="cell" class="max-w-[60ch] break-words pr-[18px]">
              <template v-if="run.asked">{{ run.asked }}</template>
              <span v-else class="text-muted">No text was asked.</span>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <nav v-if="data && data.total > 0" aria-label="Pages" class="flex flex-wrap items-center gap-x-4 gap-y-2">
      <span class="text-muted">{{ count(data.total, 'run', 'runs') }}</span>
      <div class="ml-auto flex gap-2">
        <RouterLink v-if="previous" :to="previous" class="flex h-8 items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline">
          Previous
        </RouterLink>
        <span v-else class="flex h-8 items-center px-3 text-muted">Previous</span>
        <RouterLink v-if="next" :to="next" class="flex h-8 items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline">
          Next
        </RouterLink>
        <span v-else class="flex h-8 items-center px-3 text-muted">Next</span>
      </div>
    </nav>
  </PageState>
</template>
