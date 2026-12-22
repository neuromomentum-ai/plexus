<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import EvaluationResult from '../components/EvaluationResult.vue'
import FlowVersion from '../components/FlowVersion.vue'
import PageState from '../components/PageState.vue'
import RowFacts from '../components/RowFacts.vue'
import { resultWords } from '../evaluation'
import { EVALUATION_STATUS } from '../evaluations/names'
import { date, evaluationCost, figure } from '../format'
import { useResource } from '../resource'
import { keepsFocus, ROW } from '../rows'
import type { EvaluationSummary, FlowSummary } from '../types'
import { captionClass, monoClass, tableCellClass } from '../style'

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
const note = (evaluation: EvaluationSummary): string | null => (evaluation.status === EVALUATION_STATUS.error ? evaluation.ended_because : null)

const rows = computed(() =>
  (data.value?.evaluations ?? []).map((evaluation) => ({ evaluation, result: resultWords(evaluation.status, evaluation.abandoned, evaluation.overruled), note: note(evaluation) })),
)

const ids = useId()
const caption = 'Evaluations, newest first'

const control = 'h-9 rounded-lg border border-line-strong bg-surface px-2.5 text-ink'
const evaluationLink = 'font-medium text-ink underline'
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

    <!-- From md the box holds a table, which scrolls in a tab stop of its own; narrower, a list. -->
    <section v-if="rows.length > 0" v-bind="keepsFocus" aria-label="The evaluations" class="relative rounded-xl border border-line bg-surface">
      <div role="group" :aria-labelledby="`${ids}-table`" tabindex="0" class="relative overflow-x-auto rounded-xl max-md:hidden">
        <table class="w-full border-collapse text-sm leading-5">
          <caption :id="`${ids}-table`" :class="captionClass">{{ caption }}</caption>
          <thead>
            <tr class="text-left text-[13px] text-muted">
              <th scope="col" :class="tableCellClass" class="pl-[18px] font-semibold">Evaluation</th>
              <th scope="col" :class="tableCellClass" class="font-semibold">Flow and version</th>
              <th scope="col" :class="tableCellClass" class="font-semibold">Started</th>
              <th scope="col" :class="tableCellClass" class="font-semibold">Result</th>
              <th scope="col" :class="tableCellClass" class="text-right font-semibold">Plays</th>
              <th scope="col" :class="tableCellClass" class="pr-[18px] text-right font-semibold">Cost</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="{ evaluation, result, note: why } in rows" :key="evaluation.id" class="border-t border-line align-top">
              <td :class="tableCellClass" class="pl-[18px]">
                <RouterLink :to="`/evaluations/${evaluation.id}`" :class="evaluationLink">Evaluation {{ evaluation.id }}</RouterLink>
              </td>
              <td :class="tableCellClass"><FlowVersion :flow="evaluation.flow" :version="evaluation.version" /></td>
              <td :class="tableCellClass" class="whitespace-nowrap text-muted">{{ date(evaluation.started_at) }}</td>
              <td :class="tableCellClass">
                <EvaluationResult :result="result" />
                <span v-if="why" class="block max-w-[36ch] pt-0.5 text-[13px] text-muted [overflow-wrap:anywhere]">{{ why }}</span>
              </td>
              <td :class="tableCellClass" class="text-right">{{ figure(evaluation.results) }}</td>
              <td :class="[tableCellClass, monoClass]" class="whitespace-nowrap pr-[18px] text-right">{{ evaluationCost(evaluation.cost_usd, evaluation.cost_partial) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="md:hidden">
        <h2 :id="`${ids}-rows`" :class="captionClass" class="m-0">{{ caption }}</h2>
        <ul role="list" :aria-labelledby="`${ids}-rows`" class="m-0 flex list-none flex-col p-0">
          <li v-for="{ evaluation, result, note: why } in rows" :key="evaluation.id" class="flex min-w-0 flex-col gap-0.5 border-t border-line px-[18px] py-3 [overflow-wrap:anywhere]">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5">
              <RouterLink :to="`/evaluations/${evaluation.id}`" :class="evaluationLink">Evaluation {{ evaluation.id }}</RouterLink>
              <EvaluationResult :result="result" class="ml-auto" />
            </div>
            <div><FlowVersion :flow="evaluation.flow" :version="evaluation.version" /></div>
            <div v-if="why" class="text-[13px] leading-[18px] text-muted">{{ why }}</div>
            <RowFacts>
              <span v-if="evaluation.started_at">{{ date(evaluation.started_at) }}</span>
              <span>{{ ROW.plays(evaluation.results) }}</span>
              <span><span :class="monoClass" class="text-ink">{{ evaluationCost(evaluation.cost_usd, evaluation.cost_partial) }}</span></span>
            </RowFacts>
          </li>
        </ul>
      </div>
    </section>
  </PageState>
</template>
