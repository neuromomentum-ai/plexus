<script setup lang="ts">
import { computed, useId } from 'vue'
import { useRoute } from 'vue-router'
import PageState from '../components/PageState.vue'
import { byWords } from '../fences/page'
import { date } from '../format'
import { useResource } from '../resource'
import { changeSubject, changeWords, historyFooter, savesOf, SETTINGS } from '../settings/page'
import type { PlexusSettingChanges } from '../types'

/**
 * The changes of the application's settings, J3, at `/settings/changes`: every save, newest first, fifty changes to a
 * page, each save with when, by whom and through what, and a table of what each setting was and became. The page is in
 * the address (`?page=2`), so a reload or a shared link shows the same changes.
 */
const route = useRoute()
const ids = useId()
const page = computed(() => {
  const given = Number(Array.isArray(route.query.page) ? route.query.page[0] : route.query.page)

  return Number.isInteger(given) && given > 1 ? given : 1
})

const { data, state } = useResource<PlexusSettingChanges>(() => `settings/changes${page.value > 1 ? `?page=${page.value}` : ''}`)

const saves = computed(() =>
  savesOf(data.value?.data ?? []).map((changes) => ({ first: changes[0]!, rows: changes.map((change) => ({ ...changeSubject(change.subject), ...changeWords(change) })) })),
)
const pageTo = (number: number) => ({ name: 'settings-history', query: number > 1 ? { page: String(number) } : {} })
const footer = computed(() => historyFooter(data.value !== null && data.value.next_page !== null))

const cellClass = 'px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0'
</script>

<template>
  <!-- The changes keep to J3's measure (1120 px) from the frame's left edge. -->
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink :to="{ name: 'settings' }" class="text-muted no-underline">{{ SETTINGS.heading }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="text-ink">{{ SETTINGS.changes }}</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ SETTINGS.historyHeading }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">
        Every save, newest first, from the Settings page. Each says who saved, and what each setting was and became. "config" means the value of <span class="font-mono text-[13px]">config/plexus.php</span> at the time.
      </p>
    </div>

    <PageState :state="state">
      <p v-if="saves.length === 0" class="m-0 text-muted">{{ page > 1 ? SETTINGS.noChangeHere : SETTINGS.noChange }}</p>
      <ol v-else role="list" class="m-0 flex list-none flex-col gap-3 p-0">
        <li v-for="(save, at) in saves" :key="at" class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-5 py-4 max-sm:px-4">
          <!-- The line of when and by whom names the save's table. -->
          <p :id="`${ids}-save-${at}`" class="m-0 flex flex-wrap gap-x-2">
            <b class="font-semibold">{{ date(save.first.at) }}</b>
            <span class="min-w-0 text-muted [overflow-wrap:anywhere]">{{ byWords(save.first) }}</span>
          </p>
          <table :aria-labelledby="`${ids}-save-${at}`" class="w-full border-collapse text-left">
            <thead>
              <tr class="text-muted">
                <th scope="col" :class="[cellClass, 'w-[34%] font-medium']">{{ SETTINGS.setting }}</th>
                <th scope="col" :class="[cellClass, 'w-[33%] font-medium']">{{ SETTINGS.was }}</th>
                <th scope="col" :class="[cellClass, 'w-[33%] font-medium']">{{ SETTINGS.became }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, line) in save.rows" :key="line" class="border-t border-line">
                <td :class="cellClass">
                  {{ row.lead }}<template v-if="row.id !== null">{{ ' ' }}<span class="font-mono text-[13px]">{{ row.id }}</span></template>
                </td>
                <td :class="[cellClass, 'text-muted']">{{ row.was }}</td>
                <td :class="[cellClass, 'font-semibold']">{{ row.became }}</td>
              </tr>
            </tbody>
          </table>
        </li>
      </ol>

      <nav v-if="data && (page > 1 || data.next_page !== null)" aria-label="Pages" class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <RouterLink v-if="page > 1" :to="pageTo(page - 1)" class="text-ink underline">{{ SETTINGS.newer }}</RouterLink>
        <RouterLink v-if="data.next_page !== null" :to="pageTo(data.next_page)" class="text-ink underline">{{ SETTINGS.older }}</RouterLink>
      </nav>
      <p class="m-0 text-muted">{{ footer }}</p>
    </PageState>
  </div>
</template>
