<script setup lang="ts">
import { computed, useId } from 'vue'
import { useRoute } from 'vue-router'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import FoldSummary from '../components/FoldSummary.vue'
import CaseRead from '../components/CaseRead.vue'
import CaseSetSummary from '../components/CaseSetSummary.vue'
import CasesTable from '../components/CasesTable.vue'
import PageState from '../components/PageState.vue'
import SavesList from '../components/SavesList.vue'
import { useModels } from '../cases/models'
import { CASES } from '../cases/page'
import { changeTable, NO_READ } from '../cases/words'
import { footerWords, noChangeWords } from '../fences/page'
import { plural } from '../format'
import { queryPage, sentence } from '../plain'
import { useFlowTitle } from '../flowTitle'
import { useResource } from '../resource'
import type { CaseBefore, CaseChangesPage, CasesAnswer, FlowShown } from '../types'
import { cellClass, headingClass, sectionClass, frameColumnClass } from '../style'

/**
 * The changes of a flow's cases, at `/flows/:slug/case-changes`: every save, newest first, fifty to a page, with the
 * set's hash before and after. "Show the case as it was" opens the set before a change, read-only, at `?change=<id>`.
 * The page is in the address (`?page=2`).
 */
const props = defineProps<{ slug: string }>()

const route = useRoute()
const ids = useId()

const one = (value: unknown): string | null => {
  return sentence(Array.isArray(value) ? value[0] : value)
}
const page = computed(() => queryPage(route.query))
const change = computed(() => one(route.query.change))

const base = () => `flows/${encodeURIComponent(props.slug)}/case-changes`
const { data, state } = useResource<CaseChangesPage>(() => (change.value === null ? `${base()}${page.value > 1 ? `?page=${page.value}` : ''}` : null))
const { data: before, state: beforeState } = useResource<CaseBefore>(() => (change.value === null ? null : `${base()}?change=${encodeURIComponent(change.value)}`))
// The checks the application registers say what a stored check's options are called.
const { data: said } = useResource<CasesAnswer>(() => (change.value === null ? null : `flows/${encodeURIComponent(props.slug)}/cases`))
const registry = computed(() => said.value?.checks ?? [])
const models = useModels(() => change.value !== null)
// The flow is read for its name.
const { data: flow } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const name = computed(() => flow.value?.flow.name ?? props.slug)

useFlowTitle('case-changes', name)

const changes = computed(() => (data.value?.data ?? []).map((one) => ({ id: one.id, change: one, rows: changeTable(one) })))

</script>

<template>
  <div :class="frameColumnClass">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :section="{ route: 'cases', text: CASES.breadcrumb }" :current="CASES.historyBreadcrumb" />
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ CASES.historyHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.historyLead }}</p>
    </div>

    <!-- The set as it stood before a change, read-only. -->
    <template v-if="change !== null">
      <PageState :state="beforeState" :forbidden="NO_READ">
        <section v-if="before" :aria-labelledby="`${ids}-before`" class="flex min-w-0 flex-col gap-4">
          <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
            <h2 :id="`${ids}-before`" :class="[headingClass, 'flex-[1_1_240px] text-lg']">{{ CASES.beforeHeading }}</h2>
            <RouterLink :to="{ name: 'case-changes', params: { slug } }" class="text-ink underline">{{ CASES.backToChanges }}</RouterLink>
          </div>
          <p v-if="before.set === null" class="m-0 text-muted">{{ CASES.noBefore }}</p>
          <template v-else>
            <div :class="sectionClass">
              <CaseSetSummary :set="before.set" :stamp="before.hash" :models="models" />
            </div>
            <div :class="sectionClass">
              <h3 :id="`${ids}-before-cases`" :class="headingClass">{{ plural(before.set.cases.length, 'case') }}</h3>
              <CasesTable :cases="before.set.cases" :labelledby="`${ids}-before-cases`" />
            </div>
            <details v-for="(one, at) in before.set.cases" :key="at" class="flex min-w-0 flex-col gap-3">
              <FoldSummary class="min-h-7 cursor-pointer font-mono text-[13px] font-medium">{{ one.id }}</FoldSummary>
              <div class="mt-3 flex min-w-0 max-w-[960px] flex-col gap-3">
                <CaseRead :read="one" :checks="registry" />
              </div>
            </details>
          </template>
        </section>
      </PageState>
    </template>

    <PageState v-else :state="state" :forbidden="NO_READ">
      <SavesList
        :saves="changes"
        :ids="`${ids}-change-`"
        padding="px-[18px] py-4"
        :widths="['w-[40%]', 'w-[30%]', 'w-[30%]']"
        :first="CASES.what"
        :words="CASES"
        :none="page > 1 ? noChangeWords(page) : CASES.noChange"
        :footer="footerWords(data !== null && data.next_page !== null)"
        route="case-changes"
        :params="{ slug }"
        :page="page"
        :next="data?.next_page"
      >
        <template #row="{ row }">
          <td :class="[cellClass, 'font-medium']">{{ row.what }}</td>
          <td :class="[cellClass, row.was === 'none' ? 'text-muted' : '', row.what === `The set's hash` ? 'font-mono text-[13px]' : '']">{{ row.was }}</td>
          <td :class="[cellClass, row.what === `The set's hash` ? 'font-mono text-[13px]' : '']">{{ row.became }}</td>
        </template>
        <template #under="{ change: one }">
          <p v-if="one.hash_before !== null" class="m-0">
            <RouterLink :to="{ name: 'case-changes', params: { slug }, query: { change: String(one.id) } }" class="text-ink underline">{{ CASES.asItWas }}</RouterLink>
          </p>
        </template>
        <template #foot>{{ ` ${CASES.asItWasHint}` }}</template>
      </SavesList>
    </PageState>
  </div>
</template>
