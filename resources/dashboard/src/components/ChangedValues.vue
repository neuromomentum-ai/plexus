<script setup lang="ts">
import { computed, reactive } from 'vue'
import { keepsFocus } from '../rows'
import type { Comparison, SettingChange } from '../types'
import SettingValue from './SettingValue.vue'
import VersionHash from './VersionHash.vue'

/** Both sides of a changed value. `of` names it in full, for the block a long one scrolls in; `note` is said under the two sides. */
interface ChangedValue extends Omit<SettingChange, 'path'> {
  name: string | null
  of: string
  note: string | null
}

const props = defineProps<{ title: string; from: Comparison['from']; to: Comparison['to']; values: ChangedValue[] }>()

const sides = computed(() => [{ side: 'was', version: props.from }, { side: 'now', version: props.to }] as const)
const named = computed(() => props.values.some((value) => value.name !== null))

const labelOf = (value: ChangedValue, version: { number: number }) => `${value.of}, version ${version.number}`

/** The values a reader unfolded, by their labels: one state for the table and the list. */
const open = reactive<Record<string, boolean>>({})

const cell = 'px-3.5 py-2 align-top'
const nameClass = 'font-mono text-[13px] font-medium'
</script>

<template>
  <!-- From md a table, never narrower than its columns can be read at, in a scroller that is a tab stop; narrower, a list. The
       box's ring is inside it: the card around cuts off what is beyond. -->
  <section v-bind="keepsFocus" :aria-label="title" class="focus-visible:-outline-offset-2!">
    <div role="group" :aria-label="title" tabindex="0" class="overflow-x-auto max-md:hidden">
      <table class="w-full table-fixed border-collapse" :class="named ? 'min-w-[560px]' : 'min-w-[420px]'">
        <caption class="sr-only">{{ title }}</caption>
        <colgroup v-if="named">
          <col class="w-[24%]" />
          <col class="w-[38%]" />
          <col class="w-[38%]" />
        </colgroup>
        <thead>
          <tr class="text-left text-[13px] text-muted">
            <th v-if="named" scope="col" :class="cell" class="font-semibold">Setting</th>
            <th v-for="{ side, version } in sides" :key="side" scope="col" :class="cell" class="font-semibold">Version {{ version.number }} <VersionHash :hash="version.hash" /></th>
          </tr>
        </thead>
        <tbody>
          <template v-for="value in values" :key="value.of">
            <tr class="border-t border-line">
              <th v-if="value.name !== null" scope="row" :rowspan="value.note !== null ? 2 : undefined" :class="[cell, nameClass]" class="break-words text-left">{{ value.name }}</th>
              <td v-for="{ side, version } in sides" :key="side" :class="cell" class="min-w-0 break-words">
                <SettingValue v-model:open="open[labelOf(value, version)]" :value="value[side]" :set="value[`${side}_set`]" :label="labelOf(value, version)" :tone="side" />
              </td>
            </tr>
            <tr v-if="value.note !== null">
              <td colspan="2" class="px-3.5 pb-2 text-muted">{{ value.note }}</td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    <ul role="list" :aria-label="title" class="m-0 flex list-none flex-col p-0 md:hidden">
      <li v-for="value in values" :key="value.of" class="flex min-w-0 flex-col gap-1.5 px-3.5 py-2.5 [overflow-wrap:anywhere] not-first:border-t not-first:border-line">
        <span v-if="value.name !== null" :class="nameClass">{{ value.name }}</span>
        <div v-for="{ side, version } in sides" :key="side" class="flex min-w-0 flex-col gap-0.5">
          <span class="text-[13px] leading-[18px] text-muted">Version {{ version.number }} <VersionHash :hash="version.hash" /></span>
          <SettingValue block v-model:open="open[labelOf(value, version)]" :value="value[side]" :set="value[`${side}_set`]" :label="labelOf(value, version)" :tone="side" />
        </div>
        <span v-if="value.note !== null" class="text-muted">{{ value.note }}</span>
      </li>
    </ul>
  </section>
</template>
