<script setup lang="ts">
import { computed, useId } from 'vue'
import ReadingMark from './ReadingMark.vue'
import RowFacts from './RowFacts.vue'
import RunCost from './RunCost.vue'
import RunStatus from './RunStatus.vue'
import { date, runCost } from '../format'
import { useResource } from '../resource'
import { keepsFocus, ROW } from '../rows'
import type { RunsPage } from '../types'
import { monoClass, runLink, tableCellClass, headingClass, wrapClass } from '../style'

const props = defineProps<{ slug: string }>()

const headingId = useId()
const { data, state, reload } = useResource<RunsPage>(() => `runs?flow=${encodeURIComponent(props.slug)}`)

// The first five of the answer, newest first as it is given.
const rows = computed(() => (data.value?.runs ?? []).slice(0, 5))
const label = 'Rows of the runs'

// The page reads the runs again, quietly, when a run may have been asked for.
defineExpose({ reload: () => reload(true) })
</script>

<template>
  <section v-bind="keepsFocus" :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
      <h2 :id="headingId" :class="headingClass">Its latest runs</h2>
      <RouterLink :to="{ name: 'runs', query: { flow: slug } }" class="font-medium text-ink underline">All runs of this flow</RouterLink>
    </div>
    <p v-if="state === 'loading'" class="m-0 text-muted"><ReadingMark>Reading…</ReadingMark></p>
    <p v-else-if="state !== 'ready'" class="m-0 text-muted">The runs could not be read.</p>
    <p v-else-if="rows.length === 0" class="m-0 text-muted">No runs yet.</p>
    <template v-else>
      <!-- From md a table, which scrolls in a tab stop of its own; narrower, a list. -->
      <div role="region" :aria-label="label" tabindex="0" class="relative overflow-x-auto max-md:hidden">
        <table class="w-full border-collapse text-sm leading-5">
          <thead>
            <tr class="text-left text-[13px] text-muted">
              <th scope="col" :class="tableCellClass" class="pl-0 font-semibold">Run</th>
              <th scope="col" :class="tableCellClass" class="font-semibold">Status</th>
              <th scope="col" :class="tableCellClass" class="font-semibold">Triggered by</th>
              <th scope="col" :class="tableCellClass" class="font-semibold">Started</th>
              <th scope="col" :class="tableCellClass" class="pr-0 text-right font-semibold">Cost</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="run in rows" :key="run.id" class="border-t border-line align-top">
              <td :class="tableCellClass" class="pl-0">
                <RouterLink :to="`/runs/${run.id}`" :class="runLink">Run {{ run.id }}</RouterLink>
              </td>
              <td :class="tableCellClass"><RunStatus :status="run.status" :failure="run.failure" :expired="run.expired" /></td>
              <td :class="tableCellClass" class="text-muted">{{ run.triggered_by }}</td>
              <td :class="tableCellClass" class="whitespace-nowrap text-muted">{{ date(run.started_at) }}</td>
              <td :class="[tableCellClass, monoClass]" class="whitespace-nowrap pr-0 text-right"><RunCost :run="run" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <ul role="list" :aria-label="label" class="m-0 flex list-none flex-col p-0 md:hidden">
        <li v-for="run in rows" :key="run.id" class="flex flex-col gap-0.5 border-t border-line py-2.5 last:pb-0" :class="wrapClass">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5">
            <RouterLink :to="`/runs/${run.id}`" :class="runLink">Run {{ run.id }}</RouterLink>
            <RunStatus :status="run.status" :failure="run.failure" :expired="run.expired" class="ml-auto" />
          </div>
          <RowFacts>
            <span v-if="run.started_at">{{ date(run.started_at) }}</span>
            <span>{{ ROW.by }} {{ run.triggered_by }}</span>
            <span v-if="runCost(run).shown !== ''"><span :class="monoClass" class="text-ink"><RunCost :run="run" :none="ROW.noCost" /></span></span>
          </RowFacts>
        </li>
      </ul>
    </template>
  </section>
</template>
