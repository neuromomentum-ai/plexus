<script setup lang="ts">
import { computed, useId } from 'vue'
import RunCost from './RunCost.vue'
import RunStatus from './RunStatus.vue'
import { date } from '../format'
import { useResource } from '../resource'
import type { RunsPage } from '../types'

const props = defineProps<{ slug: string }>()

const headingId = useId()
const { data, state, reload } = useResource<RunsPage>(() => `runs?flow=${encodeURIComponent(props.slug)}`)

// The first five of the answer, newest first as it is given.
const rows = computed(() => (data.value?.runs ?? []).slice(0, 5))
const cell = 'px-2 py-[7px]'

// The page reads the runs again, quietly, when a run may have been asked for.
defineExpose({ reload: () => reload(true) })
</script>

<template>
  <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
      <h2 :id="headingId" class="m-0 text-base font-semibold leading-6">Its latest runs</h2>
      <RouterLink :to="{ name: 'runs', query: { flow: slug } }" class="font-medium text-ink underline">All runs of this flow</RouterLink>
    </div>
    <p v-if="state === 'loading'" class="m-0 text-muted">Reading…</p>
    <p v-else-if="state !== 'ready'" class="m-0 text-muted">The runs could not be read.</p>
    <p v-else-if="rows.length === 0" class="m-0 text-muted">No runs yet.</p>
    <div v-else role="region" aria-label="Rows of the runs" tabindex="0" class="relative overflow-x-auto">
      <table class="w-full border-collapse text-sm leading-5">
        <thead>
          <tr class="text-left text-[13px] text-muted">
            <th scope="col" :class="cell" class="pl-0 font-semibold">Run</th>
            <th scope="col" :class="cell" class="font-semibold">Status</th>
            <th scope="col" :class="cell" class="font-semibold">Triggered by</th>
            <th scope="col" :class="cell" class="font-semibold">Started</th>
            <th scope="col" :class="cell" class="pr-0 text-right font-semibold">Cost</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="run in rows" :key="run.id" class="border-t border-line align-top">
            <td :class="cell" class="pl-0">
              <RouterLink :to="`/runs/${run.id}`" class="whitespace-nowrap font-medium text-ink underline">Run {{ run.id }}</RouterLink>
            </td>
            <td :class="cell"><RunStatus :status="run.status" :failure="run.failure" :expired="run.expired" /></td>
            <td :class="cell" class="text-muted">{{ run.triggered_by }}</td>
            <td :class="cell" class="whitespace-nowrap text-muted">{{ date(run.started_at) }}</td>
            <td :class="cell" class="whitespace-nowrap pr-0 text-right font-mono text-[13px]"><RunCost :run="run" /></td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
