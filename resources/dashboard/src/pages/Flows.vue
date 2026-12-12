<script setup lang="ts">
import { computed, ref } from 'vue'
import PageState from '../components/PageState.vue'
import ImportFlow from '../components/ImportFlow.vue'
import NewFlow from '../components/NewFlow.vue'
import EvaluationMark from '../components/EvaluationMark.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionHash from '../components/VersionHash.vue'
import Unreadable from '../components/Unreadable.vue'
import { activeWarning, lastEvaluated, verdict, type Verdict } from '../evaluation'
import { budgetWords, count, date, unattendedWords } from '../format'
import { useResource } from '../resource'
import { RUN_STATUS } from '../runs/names'
import { WAIT } from '../runs/waits'
import { activeBehind } from '../versions/documents'
import type { FlowsAnswer, ListedFlow } from '../types'

const { data, state, reload } = useResource<FlowsAnswer>(() => 'flows')

const newFlow = ref<InstanceType<typeof NewFlow> | null>(null)
const importFlow = ref<InstanceType<typeof ImportFlow> | null>(null)
const canEdit = computed(() => data.value?.can?.edit === true)

const rows = computed(() =>
  (data.value?.flows ?? []).map((flow) => ({
    flow,
    band: flow.latest_version ? verdict(flow.latest_version) : null,
    last: lastEvaluated(flow),
    warning: activeWarning(flow),
    behind: activeBehind(flow),
  })),
)

const since = computed(() => data.value?.unattended_since ?? '')
const unwellRuns = (slug: string) => ({
  path: '/runs',
  query: { flow: slug, triggered_by: 'unattended', status: 'unwell', from: since.value },
})

const waitingRuns = (slug: string) => ({ path: '/runs', query: { flow: slug, status: RUN_STATUS.waiting } })

const versionsPath = (flow: ListedFlow) => `/flows/${encodeURIComponent(flow.slug)}/versions`
const canvasOf = (slug: string, number: number) => ({ name: 'canvas', params: { slug, number: String(number) } })

const runsLine = (flow: ListedFlow) =>
  flow.runs.failed === 0
    ? `${count(flow.runs.total, 'run', 'runs')}, none failed`
    : `${count(flow.runs.total, 'run', 'runs')}, ${flow.runs.failed.toLocaleString('en-US')} failed`

const limits = (flow: ListedFlow) =>
  [
    flow.time_limit === null ? null : `A run may take ${count(flow.time_limit, 'second', 'seconds')}.`,
    budgetWords(flow.budget),
  ]
    .filter((sentence) => sentence !== null)
    .join(' ')

const bands: Record<Verdict['tone'], string> = {
  failed: 'bg-fail-tint text-fail-ink',
  passed: 'bg-pass-tint text-pass-ink',
  running: 'bg-warn-tint text-warn-ink',
  error: 'bg-ground text-ink',
  none: 'bg-ground text-muted',
}
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
    <h1 class="m-0 text-2xl font-bold leading-8">Flows</h1>
    <div v-if="canEdit" class="flex flex-wrap items-center gap-2">
      <button
        type="button"
        class="h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink"
        @click="importFlow?.open()"
      >
        Import a flow file
      </button>
      <button
        type="button"
        class="h-9 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3.5 font-semibold text-surface"
        @click="newFlow?.open()"
      >
        New flow
      </button>
    </div>
  </div>
  <NewFlow v-if="canEdit" ref="newFlow" />
  <ImportFlow v-if="canEdit" ref="importFlow" @imported="reload(true)" @unread="reload(true)" />

  <PageState :state="state">
    <p v-if="data && data.flows.length === 0" class="m-0 text-muted">
      <template v-if="canEdit">No flows yet. Make one with "New flow", or import one with </template>
      <template v-else>No flows yet. Import one with </template>
      <span class="font-mono text-[13px] text-ink">php artisan plexus:import flow.json</span>
    </p>

    <!-- Cards of at least 720 px, as many to a row as fit: two on a wide screen; a flow alone spans the row. -->
    <div v-if="rows.length > 0" class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,720px),1fr))] gap-5">
      <article
        v-for="{ flow, band, last, warning, behind } in rows"
        :key="flow.slug"
        class="flex flex-col rounded-xl border border-line bg-surface"
      >
        <div class="flex flex-wrap items-start gap-x-6 gap-y-3 px-6 py-5">
          <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
            <div class="flex items-baseline gap-3">
              <h2 class="m-0 text-xl font-bold leading-7">
                <!-- A flow's name opens its canvas, as "Open the canvas" does; a flow with no version has only its versions' page. -->
                <RouterLink
                  :to="flow.latest_version ? canvasOf(flow.slug, flow.latest_version.number) : versionsPath(flow)"
                  class="text-ink no-underline"
                >
                  {{ flow.name }}
                </RouterLink>
              </h2>
              <span class="font-mono text-[13px] text-muted">{{ flow.slug }}</span>
            </div>
            <p v-if="flow.latest_version?.note" class="m-0 max-w-[62ch] text-muted">{{ flow.latest_version.note }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <RouterLink
              v-if="flow.latest_version"
              :to="canvasOf(flow.slug, flow.latest_version.number)"
              class="primary-action h-[34px] px-3"
            >
              Open the canvas
            </RouterLink>
            <RouterLink
              :to="versionsPath(flow)"
              class="flex h-[34px] items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline"
            >
              Versions
            </RouterLink>
            <RouterLink
              :to="{ path: '/runs', query: { flow: flow.slug } }"
              class="flex h-[34px] items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline"
            >
              Runs
            </RouterLink>
          </div>
        </div>

        <!-- It takes the height a taller card beside it gives, so the evaluation's band sits at the foot of every card. -->
        <div class="grid flex-1 grid-cols-[repeat(auto-fit,minmax(min(240px,100%),1fr))] border-t border-line">
          <section class="flex flex-col gap-1.5 border-r border-line px-6 py-4">
            <h3 class="m-0 text-[13px] font-semibold leading-[18px] text-muted">Active version</h3>
            <template v-if="flow.active_version">
              <div class="flex items-center gap-2 text-base font-semibold leading-6">
                <svg aria-hidden="true" width="8" height="8" viewBox="0 0 8 8"><circle cx="4" cy="4" r="4" class="fill-pass" /></svg>
                <span>Version {{ flow.active_version.number }}</span>
                <VersionHash :hash="flow.active_version.hash" />
              </div>
              <!-- Said here when the band below speaks of another version: never twice on one card. -->
              <template v-if="warning">
                <p class="m-0 min-w-0 text-warn-ink [overflow-wrap:anywhere]">{{ warning.sentence }}</p>
                <RouterLink :to="`/evaluations/${warning.link}`" class="self-start font-medium text-ink underline">Read the evaluation</RouterLink>
              </template>
              <!-- The documents it answers with, when their source or the library gives others now: said of the active version, whichever is latest. -->
              <template v-if="behind">
                <p class="m-0 min-w-0 text-warn-ink [overflow-wrap:anywhere]">{{ behind.sentence }}</p>
                <RouterLink :to="canvasOf(flow.slug, behind.number)" class="self-start font-medium text-ink underline">Open version {{ behind.number }}</RouterLink>
              </template>
            </template>
            <template v-else>
              <div class="flex items-center gap-2 text-base font-semibold leading-6">
                <EvaluationMark tone="none" />
                <span>None yet</span>
              </div>
              <p class="m-0 text-muted">The flow answers nobody until a version is activated.</p>
            </template>
          </section>

          <section class="flex flex-col gap-1.5 border-r border-line px-6 py-4">
            <h3 class="m-0 text-[13px] font-semibold leading-[18px] text-muted">Latest version</h3>
            <div v-if="!flow.latest_version" class="text-base font-semibold leading-6">None yet</div>
            <template v-else>
              <div class="flex items-center gap-2 text-base font-semibold leading-6">
                <span>Version {{ flow.latest_version.number }}</span>
                <VersionHash :hash="flow.latest_version.hash" />
                <StateBadge :state="flow.latest_version.state" />
              </div>
              <p class="m-0 text-muted">
                {{ count(flow.latest_version.nodes, 'node', 'nodes') }}, made on {{ date(flow.latest_version.created_at) }}.
                <template v-if="flow.latest_version.readable && flow.latest_version.calls_model">It calls a model.</template>
              </p>
              <Unreadable v-if="!flow.latest_version.readable" :problems="flow.latest_version.problems" />
            </template>
          </section>

          <section class="flex flex-col gap-1.5 px-6 py-4">
            <h3 class="m-0 text-[13px] font-semibold leading-[18px] text-muted">Runs</h3>
            <div class="text-base font-semibold leading-6">
              {{ flow.runs.total === 0 ? 'No runs yet.' : runsLine(flow) }}<template v-if="flow.runs.waiting">, <RouterLink :to="waitingRuns(flow.slug)" class="whitespace-nowrap text-ink underline">{{ WAIT.flowWaiting(flow.runs.waiting) }}</RouterLink></template>
            </div>
            <template v-if="flow.unattended_unwell > 0">
              <p class="m-0 flex min-w-0 items-start gap-2 text-warn-ink [overflow-wrap:anywhere]">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
                  <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
                </svg>
                <span class="min-w-0">{{ unattendedWords(flow.unattended_unwell, since) }}</span>
              </p>
              <!-- 44 px tall below sm, as M2 draws it; above, a plain text link, as "Read the evaluation" is. -->
              <RouterLink :to="unwellRuns(flow.slug)" :aria-label="`Show these runs of ${flow.name}`" class="self-start font-medium text-ink underline max-sm:flex max-sm:min-h-11 max-sm:items-center">
                Show these runs
              </RouterLink>
            </template>
            <p class="m-0 text-muted">{{ limits(flow) }}</p>
          </section>
        </div>

        <div
          v-if="band"
          :class="bands[band.tone]"
          class="flex flex-wrap items-center gap-x-6 gap-y-3 rounded-b-xl border-t border-line px-6 py-4"
        >
          <div class="flex items-center gap-2 font-semibold">
            <EvaluationMark :tone="band.tone" />
            <span>{{ band.heading }}</span>
          </div>
          <p v-if="band.detail" class="m-0 max-w-[80ch] flex-[1_1_360px] text-ink">{{ band.detail }}</p>
          <RouterLink v-if="band.link !== null" :to="`/evaluations/${band.link}`" class="font-medium text-ink underline">
            Read the evaluation
          </RouterLink>
          <template v-if="last">
            <p class="m-0 max-w-[80ch] flex-[1_1_360px] text-ink">{{ last.sentence }}</p>
            <RouterLink :to="`/evaluations/${last.link}`" class="font-medium text-ink underline">Read the evaluation</RouterLink>
          </template>
          <!-- A row of its own under the verdict, so the link stays beside the detail it reads. -->
          <p v-if="band.warning" class="m-0 flex-[1_1_100%] text-warn-ink">{{ band.warning }}</p>
          <p v-if="band.caveat" class="m-0 flex-[1_1_100%] text-muted">{{ band.caveat }}</p>
        </div>
      </article>
    </div>
  </PageState>
</template>
