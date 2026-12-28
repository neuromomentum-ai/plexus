<script setup lang="ts">
import { computed, useId } from 'vue'
import { useRoute } from 'vue-router'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import PageState from '../components/PageState.vue'
import SavesList from '../components/SavesList.vue'
import { FENCES, footerWords, noChangeWords } from '../fences/page'
import { changeRows, currencyOf } from '../fences/words'
import { useFlowTitle } from '../flowTitle'
import { queryPage } from '../plain'
import { useResource } from '../resource'
import type { FlowShown, SettingsChanges } from '../types'
import { cellClass } from '../style'

/**
 * The changes of a flow's settings, at `/flows/:slug/settings-changes`: every save, newest first, fifty to a page, each
 * with when, by whom and through what, and a table of what each setting was and became in words. The page is in the
 * address (`?page=2`), so a reload or a shared link shows the same changes.
 */
const props = defineProps<{ slug: string }>()

const route = useRoute()
const ids = useId()
const page = computed(() => queryPage(route.query))

const { data, state } = useResource<SettingsChanges>(() => `flows/${encodeURIComponent(props.slug)}/settings-changes${page.value > 1 ? `?page=${page.value}` : ''}`)
// The flow is read for its name and for the currency a change of a budget without its own is said in.
const { data: flow } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)

const name = computed(() => flow.value?.flow.name ?? props.slug)

useFlowTitle('settings-changes', name)
const currency = computed(() => currencyOf(flow.value?.fences.settings.budget, ''))
const changes = computed(() => (data.value?.data ?? []).map((change) => ({ id: change.id, change, rows: changeRows(change, currency.value) })))

</script>

<template>
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :current="FENCES.historyBreadcrumb" />
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ FENCES.historyHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ FENCES.historyLead }}</p>
    </div>

    <PageState :state="state">
      <SavesList
        :saves="changes"
        :ids="`${ids}-change-`"
        padding="px-[18px] py-4"
        :widths="['w-[30%]', 'w-[35%]', 'w-[35%]']"
        :first="FENCES.setting"
        :words="FENCES"
        :none="noChangeWords(page)"
        :footer="footerWords(data !== null && data.next_page !== null)"
        route="settings-changes"
        :params="{ slug }"
        :page="page"
        :next="data?.next_page"
      >
        <template #row="{ row }">
          <td :class="[cellClass, 'font-medium']">{{ row.setting }}</td>
          <td :class="[cellClass, row.was === 'none' ? 'text-muted' : '']">{{ row.was }}</td>
          <td :class="cellClass">{{ row.became }}</td>
        </template>
      </SavesList>
    </PageState>
  </div>
</template>
