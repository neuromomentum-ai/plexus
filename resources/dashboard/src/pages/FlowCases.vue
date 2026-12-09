<script setup lang="ts">
import { computed, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import CaseSetSummary from '../components/CaseSetSummary.vue'
import CasesTable from '../components/CasesTable.vue'
import PageState from '../components/PageState.vue'
import { CASES, recentParts, takeCasesSaid } from '../cases/page'
import { casesIn, lead, NO_CASES, NO_READ } from '../cases/words'
import { flowPageTitle } from '../navigation'
import { useResource } from '../resource'
import type { CasesAnswer, FlowShown } from '../types'

/**
 * The cases of a flow, G1, at `/flows/:slug/cases`, for one who may read them: the lead, which warns that a change makes
 * the evaluations made before it stop counting; "Add a case" and "Edit runs, groups and judge" for one who may change
 * them; the set's groups, judge and hash; its cases, filtered by a group kept in the address (`?group=`), a table that is
 * a list under 640 px as G5 draws it; and its last changes. A set that no longer reads here says each fault and why
 * nothing can be saved, and its buttons are not drawn; its cases are listed as stored.
 */
const props = defineProps<{ slug: string }>()

const route = useRoute()
const router = useRouter()
const ids = useId()

const { data, state } = useResource<CasesAnswer>(() => `flows/${encodeURIComponent(props.slug)}/cases`)
const { data: flow } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const name = computed(() => flow.value?.flow.name ?? props.slug)

// The title names the flow as the heading does, once it is read; the router titled the page by its slug before that.
watch([name, () => route.fullPath], () => {
  if (route.name === 'cases') {
    document.title = flowPageTitle('cases', name.value)
  }
})

// A save, a delete or the set's own save came back here: said once the cases are read.
const said = takeCasesSaid(props.slug)

const set = computed(() => data.value?.set ?? null)
const readable = computed(() => (data.value?.problems.length ?? 0) === 0)
const changing = computed(() => data.value !== null && data.value.can_change && readable.value)
const groupNames = computed(() => Object.keys(set.value?.groups ?? {}))
const group = computed(() => {
  const given = Array.isArray(route.query.group) ? route.query.group[0] : route.query.group

  return typeof given === 'string' ? given : ''
})
const shown = computed(() => casesIn(set.value?.cases ?? [], group.value))
const counted = computed(() => `${shown.value.length} case${shown.value.length === 1 ? '' : 's'}`)
// A flow with no set has no case to add one to: both ways in start the set, whose runs and groups come first.
const addTo = computed(() => (set.value === null ? { name: 'case-set', params: { slug: props.slug } } : { name: 'case-new', params: { slug: props.slug } }))

function filter(event: Event): void {
  const value = (event.target as HTMLSelectElement).value
  void router.replace({ query: value === '' ? {} : { group: value } })
}

const sectionClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4'
const headingClass = 'm-0 text-base font-semibold leading-6'
</script>

<template>
  <!-- The page keeps to G1's measure (1120 px) from the frame's left edge. -->
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="text-ink">{{ CASES.breadcrumb }}</span>
      </nav>
      <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
        <div class="flex min-w-0 flex-[1_1_480px] flex-col gap-1.5">
          <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ CASES.pageHeading(name) }}</h1>
          <p class="m-0 max-w-[80ch] text-muted">{{ lead(set?.runs ?? null) }}</p>
        </div>
        <div v-if="changing" class="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
          <RouterLink :to="addTo" class="primary-action h-9 justify-center px-3.5 font-semibold max-sm:w-full">{{ CASES.add }}</RouterLink>
          <RouterLink
            :to="{ name: 'case-set', params: { slug } }"
            class="box-border flex h-9 items-center justify-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink no-underline max-sm:w-full"
          >
            {{ CASES.editSet }}
          </RouterLink>
        </div>
      </div>
    </div>

    <PageState :state="state" :forbidden="NO_READ" :done="said">
      <template v-if="data">
        <!-- A set that no longer reads here: each fault in a line, and why nothing is saved from here. -->
        <div v-if="!readable" class="flex min-w-0 flex-col gap-1 rounded-xl border border-warn-line bg-warn-tint px-5 py-4 text-warn-ink">
          <p v-for="(problem, at) in data.problems" :key="at" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ problem }}</p>
          <p class="m-0 max-w-[80ch] font-medium">{{ CASES.unreadable }}</p>
        </div>

        <p v-if="set === null" class="m-0">{{ NO_CASES }}</p>
        <template v-else>
          <section :aria-labelledby="`${ids}-set`" :class="sectionClass">
            <h2 :id="`${ids}-set`" :class="headingClass">{{ CASES.theSet }}</h2>
            <CaseSetSummary :set="set" :stamp="data.stamp" :active="data.active" />
          </section>

          <section :aria-labelledby="`${ids}-cases`" :class="sectionClass">
            <div class="flex flex-wrap items-center justify-between gap-3">
              <h2 :id="`${ids}-cases`" :class="headingClass">{{ counted }}</h2>
              <div class="flex items-center gap-2">
                <label :for="`${ids}-group`">{{ CASES.group }}</label>
                <select :id="`${ids}-group`" :value="group" class="box-border h-9 min-w-0 rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-ink" @change="filter">
                  <option value="">{{ CASES.everyGroup }}</option>
                  <option v-for="one in groupNames" :key="one" :value="one">{{ one }}</option>
                  <option v-if="group !== '' && !groupNames.includes(group)" :value="group">{{ group }}</option>
                </select>
              </div>
            </div>
            <p v-if="shown.length === 0" class="m-0 text-muted">{{ CASES.noneInGroup }}</p>
            <CasesTable v-else :cases="shown" :labelledby="`${ids}-cases`" :slug="slug" />
          </section>
        </template>

        <section :aria-labelledby="`${ids}-last`" :class="sectionClass">
          <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
            <h2 :id="`${ids}-last`" :class="[headingClass, 'flex-[1_1_240px]']">{{ CASES.last }}</h2>
            <RouterLink :to="{ name: 'case-changes', params: { slug } }" class="text-ink underline">{{ CASES.all }}</RouterLink>
          </div>
          <p v-if="data.changes.length === 0" class="m-0 text-muted">{{ CASES.noChange }}</p>
          <ul v-else :aria-labelledby="`${ids}-last`" role="list" class="m-0 flex list-none flex-col gap-1.5 p-0">
            <li v-for="change in data.changes" :key="change.id" class="min-w-0 [overflow-wrap:anywhere]">
              <span class="text-muted">{{ recentParts(change).who }}</span> {{ recentParts(change).said }}
            </li>
          </ul>
        </section>
      </template>
    </PageState>
  </div>
</template>
