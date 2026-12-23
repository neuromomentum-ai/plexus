<script setup lang="ts">
import { computed, useId, watch } from 'vue'
import { useRoute } from 'vue-router'
import ChangePager from '../components/ChangePager.vue'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import PageState from '../components/PageState.vue'
import { byWords, FENCES, footerWords, noChangeWords } from '../fences/page'
import { changeRows, currencyOf } from '../fences/words'
import { date } from '../format'
import { flowPageTitle } from '../navigation'
import { queryPage } from '../plain'
import { useResource } from '../resource'
import type { FlowShown, SettingsChanges } from '../types'
import { cellClass, wrapClass } from '../style'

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

// The title names the flow as the heading does, once it is read, and again after the router titles another page of
// changes by the slug; never once this page is left.
watch([name, () => route.fullPath], () => {
  if (route.name === 'settings-changes') {
    document.title = flowPageTitle('settings-changes', name.value)
  }
})
const currency = computed(() => currencyOf(flow.value?.fences.settings.budget, ''))
const changes = computed(() => (data.value?.data ?? []).map((change) => ({ change, rows: changeRows(change, currency.value) })))

</script>

<template>
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :current="FENCES.historyBreadcrumb" />
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ FENCES.historyHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ FENCES.historyLead }}</p>
    </div>

    <PageState :state="state">
      <p v-if="changes.length === 0" class="m-0 text-muted">{{ noChangeWords(page) }}</p>
      <ol v-else role="list" class="m-0 flex list-none flex-col gap-3 p-0">
        <li v-for="{ change, rows } in changes" :key="change.id" class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-[18px] py-4">
          <!-- The line of when and by whom names the change's table. -->
          <p :id="`${ids}-change-${change.id}`" class="m-0 flex flex-wrap gap-x-2">
            <b class="font-semibold">{{ date(change.at) }}</b>
            <span class="text-muted" :class="wrapClass">{{ byWords(change) }}</span>
          </p>
          <table :aria-labelledby="`${ids}-change-${change.id}`" class="w-full border-collapse text-left">
            <thead>
              <tr class="text-muted">
                <th scope="col" :class="[cellClass, 'w-[30%] font-medium']">{{ FENCES.setting }}</th>
                <th scope="col" :class="[cellClass, 'w-[35%] font-medium']">{{ FENCES.was }}</th>
                <th scope="col" :class="[cellClass, 'w-[35%] font-medium']">{{ FENCES.became }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, at) in rows" :key="at" class="border-t border-line">
                <td :class="[cellClass, 'font-medium']">{{ row.setting }}</td>
                <td :class="[cellClass, row.was === 'none' ? 'text-muted' : '']">{{ row.was }}</td>
                <td :class="cellClass">{{ row.became }}</td>
              </tr>
            </tbody>
          </table>
        </li>
      </ol>

      <ChangePager v-if="data" route="settings-changes" :params="{ slug }" :page="page" :next="data.next_page" :newer="FENCES.newer" :older="FENCES.older" />
      <p class="m-0 text-muted">{{ footerWords(data !== null && data.next_page !== null) }}</p>
    </PageState>
  </div>
</template>
