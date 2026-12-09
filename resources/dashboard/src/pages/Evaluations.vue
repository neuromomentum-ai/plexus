<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import EvaluationMark from '../components/EvaluationMark.vue'
import PageState from '../components/PageState.vue'
import VersionHash from '../components/VersionHash.vue'
import { resultWords } from '../evaluation'
import { date, money } from '../format'
import { useResource } from '../resource'
import type { EvaluationSummary, FlowSummary } from '../types'

const route = useRoute()
const router = useRouter()

function given(): string {
  const value = route.query.flow
  const last = Array.isArray(value) ? value[value.length - 1] : value

  return typeof last === 'string' ? last : ''
}

// Leaving for an evaluation's page changes the query too; the list is not read again for that.
let last = 'evaluations'
const path = computed(() => {
  if (route.name !== 'evaluations') {
    return last
  }

  last = given() === '' ? 'evaluations' : `evaluations?${new URLSearchParams({ flow: given() })}`

  return last
})

const { data, state, message } = useResource<{ evaluations: EvaluationSummary[] }>(() => path.value)
const { data: flowsData } = useResource<{ flows: FlowSummary[] }>(() => 'flows')

const flow = ref('')

watch(() => route.query, () => (flow.value = given()), { immediate: true })

/** The flows to choose from; a slug that the address names and the list lacks stays selectable, so the form never lies. */
const flowOptions = computed(() => {
  const options = (flowsData.value?.flows ?? []).map((one) => ({ slug: one.slug, name: one.name }))

  return flow.value !== '' && !options.some((one) => one.slug === flow.value) ? [...options, { slug: flow.value, name: flow.value }] : options
})

function show(): void {
  void router.push({ name: 'evaluations', query: flow.value === '' ? {} : { flow: flow.value } })
}

/** Under a row's result: why an evaluation ended in an error, when that was said. An abandoned one says so in its result. */
const note = (evaluation: EvaluationSummary): string | null => (evaluation.status === 'error' ? evaluation.ended_because : null)

const rows = computed(() =>
  (data.value?.evaluations ?? []).map((evaluation) => ({ evaluation, result: resultWords(evaluation.status, evaluation.abandoned, evaluation.overruled), note: note(evaluation) })),
)

const inks = { passed: 'text-pass-ink', failed: 'text-fail-ink', error: 'text-ink', running: 'text-warn-ink', none: 'text-muted' }

const control = 'h-9 rounded-lg border border-line-strong bg-surface px-2.5 text-ink'
const cell = 'px-2 py-[7px]'
</script>

<template>
  <h1 class="m-0 text-2xl font-bold leading-8">Evaluations</h1>

  <form class="flex flex-wrap items-end gap-x-4 gap-y-3 rounded-xl border border-line bg-surface px-[18px] py-4" @submit.prevent="show">
    <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
      Flow
      <select v-model="flow" :class="control" class="min-w-[160px] text-sm font-normal">
        <option value="">Any flow</option>
        <option v-for="one in flowOptions" :key="one.slug" :value="one.slug">{{ one.name }}</option>
      </select>
    </label>
    <div class="flex gap-2">
      <button type="submit" class="primary-action h-9 px-4">Show</button>
      <RouterLink to="/evaluations" class="flex h-9 items-center rounded-lg border border-line-strong px-3 font-medium text-ink no-underline">
        Clear
      </RouterLink>
    </div>
  </form>

  <PageState :state="state" :message="message">
    <p v-if="data && data.evaluations.length === 0" class="m-0 text-muted">
      {{ given() === '' ? 'No evaluations yet.' : 'No evaluations of this flow.' }}
    </p>

    <section v-if="rows.length > 0" aria-label="The evaluations" tabindex="0" class="relative overflow-x-auto rounded-xl border border-line bg-surface">
      <table class="w-full border-collapse text-sm leading-5">
        <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6">Evaluations, newest first</caption>
        <thead>
          <tr class="text-left text-[13px] text-muted">
            <th scope="col" :class="cell" class="pl-[18px] font-semibold">Evaluation</th>
            <th scope="col" :class="cell" class="font-semibold">Flow and version</th>
            <th scope="col" :class="cell" class="font-semibold">Started</th>
            <th scope="col" :class="cell" class="font-semibold">Result</th>
            <th scope="col" :class="cell" class="text-right font-semibold">Plays</th>
            <th scope="col" :class="cell" class="pr-[18px] text-right font-semibold">Cost</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="{ evaluation, result, note: why } in rows" :key="evaluation.id" class="border-t border-line align-top">
            <td :class="cell" class="pl-[18px]">
              <RouterLink :to="`/evaluations/${evaluation.id}`" class="font-medium text-ink underline">Evaluation {{ evaluation.id }}</RouterLink>
            </td>
            <td :class="cell">
              {{ evaluation.flow.name }}, version {{ evaluation.version.number }}
              <VersionHash :hash="evaluation.version.hash" />
            </td>
            <td :class="cell" class="whitespace-nowrap text-muted">{{ date(evaluation.started_at) }}</td>
            <td :class="cell">
              <span class="inline-flex items-center gap-[7px] font-medium" :class="inks[result.tone]">
                <EvaluationMark :tone="result.tone" />
                {{ result.words }}
              </span>
              <span v-if="why" class="block max-w-[36ch] pt-0.5 text-[13px] text-muted [overflow-wrap:anywhere]">{{ why }}</span>
            </td>
            <td :class="cell" class="text-right">{{ evaluation.results.toLocaleString('en-US') }}</td>
            <td :class="cell" class="whitespace-nowrap pr-[18px] text-right font-mono text-[13px]">
              {{ money(evaluation.cost_usd) }}<template v-if="evaluation.cost_partial"> (not whole)</template>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </PageState>
</template>
