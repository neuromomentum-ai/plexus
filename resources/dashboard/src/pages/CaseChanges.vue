<script setup lang="ts">
import { computed, useId, watch } from 'vue'
import { useRoute } from 'vue-router'
import CaseRead from '../components/CaseRead.vue'
import CaseSetSummary from '../components/CaseSetSummary.vue'
import CasesTable from '../components/CasesTable.vue'
import PageState from '../components/PageState.vue'
import { CASES } from '../cases/page'
import { byWords, changeTable, NO_READ } from '../cases/words'
import { footerWords, noChangeWords } from '../fences/page'
import { date } from '../format'
import { flowPageTitle } from '../navigation'
import { useResource } from '../resource'
import type { CaseBefore, CaseChangesPage, FlowShown } from '../types'

/**
 * The changes of a flow's cases, G6, at `/flows/:slug/case-changes`: every save, newest first, fifty to a page, each with
 * when, by whom and through what, and a table of what was and became in words, with the set's hash before and after.
 * "Show the case as it was" opens the set as it stood before a change, read-only, at `?change=<id>`. The page is in the
 * address (`?page=2`), so a reload or a shared link shows the same changes.
 */
const props = defineProps<{ slug: string }>()

const route = useRoute()
const ids = useId()

const one = (value: unknown): string | null => {
  const given = Array.isArray(value) ? value[0] : value

  return typeof given === 'string' && given !== '' ? given : null
}
const page = computed(() => {
  const given = Number(one(route.query.page))

  return Number.isInteger(given) && given > 1 ? given : 1
})
const change = computed(() => one(route.query.change))

const base = () => `flows/${encodeURIComponent(props.slug)}/case-changes`
const { data, state } = useResource<CaseChangesPage>(() => (change.value === null ? `${base()}${page.value > 1 ? `?page=${page.value}` : ''}` : null))
const { data: before, state: beforeState } = useResource<CaseBefore>(() => (change.value === null ? null : `${base()}?change=${encodeURIComponent(change.value)}`))
// The flow is read for its name.
const { data: flow } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const name = computed(() => flow.value?.flow.name ?? props.slug)

// The title names the flow as the heading does, once it is read, and again after the router titles another page of
// changes by the slug; never once this page is left.
watch([name, () => route.fullPath], () => {
  if (route.name === 'case-changes') {
    document.title = flowPageTitle('case-changes', name.value)
  }
})

const changes = computed(() => (data.value?.data ?? []).map((one) => ({ change: one, rows: changeTable(one) })))
const pageTo = (number: number) => ({ name: 'case-changes', params: { slug: props.slug }, query: number > 1 ? { page: String(number) } : {} })

const cellClass = 'px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'
const sectionClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4'
const headingClass = 'm-0 text-base font-semibold leading-6'
</script>

<template>
  <!-- The changes keep to G6's measure (1120 px) from the frame's left edge. -->
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'cases', params: { slug } }" class="text-muted no-underline">{{ CASES.breadcrumb }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="text-ink">{{ CASES.historyBreadcrumb }}</span>
      </nav>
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
              <CaseSetSummary :set="before.set" :stamp="before.hash" />
            </div>
            <div :class="sectionClass">
              <h3 :id="`${ids}-before-cases`" :class="headingClass">{{ `${before.set.cases.length} case${before.set.cases.length === 1 ? '' : 's'}` }}</h3>
              <CasesTable :cases="before.set.cases" :labelledby="`${ids}-before-cases`" />
            </div>
            <details v-for="(one, at) in before.set.cases" :key="at" class="flex min-w-0 flex-col gap-3">
              <summary class="min-h-7 cursor-pointer font-mono text-[13px] font-medium">{{ one.id }}</summary>
              <div class="mt-3 flex min-w-0 flex-col gap-3">
                <CaseRead :read="one" />
              </div>
            </details>
          </template>
        </section>
      </PageState>
    </template>

    <PageState v-else :state="state" :forbidden="NO_READ">
      <p v-if="changes.length === 0" class="m-0 text-muted">{{ page > 1 ? noChangeWords(page) : CASES.noChange }}</p>
      <ol v-else role="list" class="m-0 flex list-none flex-col gap-3 p-0">
        <li v-for="{ change: one, rows } in changes" :key="one.id" class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-[18px] py-4">
          <!-- The line of when and by whom names the change's table. -->
          <p :id="`${ids}-change-${one.id}`" class="m-0 flex flex-wrap gap-x-2">
            <b class="font-semibold">{{ date(one.at) }}</b>
            <span class="min-w-0 text-muted [overflow-wrap:anywhere]">{{ byWords(one) }}</span>
          </p>
          <table :aria-labelledby="`${ids}-change-${one.id}`" class="w-full border-collapse text-left">
            <thead>
              <tr class="text-muted">
                <th scope="col" :class="[cellClass, 'w-[40%] font-medium']">{{ CASES.what }}</th>
                <th scope="col" :class="[cellClass, 'w-[30%] font-medium']">{{ CASES.was }}</th>
                <th scope="col" :class="[cellClass, 'w-[30%] font-medium']">{{ CASES.became }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, at) in rows" :key="at" class="border-t border-line">
                <td :class="[cellClass, 'font-medium']">{{ row.what }}</td>
                <td :class="[cellClass, row.was === 'none' ? 'text-muted' : '', row.what === `The set's hash` ? 'font-mono text-[13px]' : '']">{{ row.was }}</td>
                <td :class="[cellClass, row.what === `The set's hash` ? 'font-mono text-[13px]' : '']">{{ row.became }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="one.hash_before !== null" class="m-0">
            <RouterLink :to="{ name: 'case-changes', params: { slug }, query: { change: String(one.id) } }" class="text-ink underline">{{ CASES.asItWas }}</RouterLink>
          </p>
        </li>
      </ol>

      <nav v-if="data && (page > 1 || data.next_page !== null)" aria-label="Pages" class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <RouterLink v-if="page > 1" :to="pageTo(page - 1)" class="text-ink underline">{{ CASES.newer }}</RouterLink>
        <RouterLink v-if="data.next_page !== null" :to="pageTo(data.next_page)" class="text-ink underline">{{ CASES.older }}</RouterLink>
      </nav>
      <p class="m-0 text-muted">{{ footerWords(data !== null && data.next_page !== null) }} {{ CASES.asItWasHint }}</p>
    </PageState>
  </div>
</template>
