<script setup lang="ts">
import { computed, useId } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import CasesTable from '../components/CasesTable.vue'
import CaseUnreadable from '../components/CaseUnreadable.vue'
import LastCaseChanges from '../components/LastCaseChanges.vue'
import PageState from '../components/PageState.vue'
import SideLayout from '../components/SideLayout.vue'
import TheSet from '../components/TheSet.vue'
import { CASES, mayChange, readableSet, takeCasesSaid } from '../cases/page'
import { casesIn, lead, NO_CASES, NO_READ } from '../cases/words'
import { useFlowTitle } from '../flowTitle'
import { useResource } from '../resource'
import type { CasesAnswer, FlowShown } from '../types'
import { plural } from '../format'
import { headingClass, sectionClass, wayInClass, frameColumnClass } from '../style'

/**
 * The cases of a flow, at `/flows/:slug/cases`, for one who may read them: the lead, which warns that a change makes
 * the evaluations made before it stop counting; the set's groups, judge and hash; its cases, filtered by `?group=`;
 * its last changes. A set that cannot be read here says each fault, and its change buttons are not drawn.
 */
const props = defineProps<{ slug: string }>()

const route = useRoute()
const router = useRouter()
const ids = useId()

const { data, state } = useResource<CasesAnswer>(() => `flows/${encodeURIComponent(props.slug)}/cases`)
const { data: flow } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const name = computed(() => flow.value?.flow.name ?? props.slug)

useFlowTitle('cases', name)

// A save, a delete or the set's own save came back here: said once the cases are read.
const said = takeCasesSaid(props.slug)

const set = computed(() => data.value?.set ?? null)
const readable = computed(() => readableSet(data.value))
const changing = computed(() => mayChange(data.value))
const groupNames = computed(() => Object.keys(set.value?.groups ?? {}))
const group = computed(() => {
  const given = Array.isArray(route.query.group) ? route.query.group[0] : route.query.group

  return typeof given === 'string' ? given : ''
})
const shown = computed(() => casesIn(set.value?.cases ?? [], group.value))
const counted = computed(() => plural(shown.value.length, 'case'))
// A flow with no set has no table: its last changes stand in the main part, and there is no side.
const changesPlace = computed<'default' | 'side'>(() => (set.value === null ? 'default' : 'side'))
// A flow with no set has no case to add one to: both ways in start the set, whose runs and groups come first.
const addTo = computed(() => (set.value === null ? { name: 'case-set', params: { slug: props.slug } } : { name: 'case-new', params: { slug: props.slug } }))

function filter(event: Event): void {
  const value = (event.target as HTMLSelectElement).value
  void router.replace({ query: value === '' ? {} : { group: value } })
}

</script>

<template>
  <div :class="frameColumnClass">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :current="CASES.breadcrumb" />
      <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
        <div class="flex min-w-0 flex-[1_1_480px] flex-col gap-1.5">
          <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ CASES.pageHeading(name) }}</h1>
          <p class="m-0 max-w-[80ch] text-muted">{{ lead(set?.runs ?? null) }}</p>
        </div>
        <div v-if="changing" class="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
          <RouterLink :to="addTo" :class="wayInClass">{{ CASES.add }}</RouterLink>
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
        <!-- A set that cannot be read here: each fault in a line, and why nothing is saved from here. -->
        <CaseUnreadable v-if="!readable" :problems="data.problems" />

        <p v-if="set === null" class="m-0">{{ NO_CASES }}</p>

        <SideLayout shape="read" :side="set !== null">
          <template v-if="set !== null" #before>
            <TheSet :id="`${ids}-set`" :set="set" :stamp="data.stamp" :active="data.active" />
          </template>

          <template v-if="set !== null" #default>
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

          <template #[changesPlace]>
            <LastCaseChanges :id="`${ids}-last`" :slug="slug" :changes="data.changes" />
          </template>
        </SideLayout>
      </template>
    </PageState>
  </div>
</template>
