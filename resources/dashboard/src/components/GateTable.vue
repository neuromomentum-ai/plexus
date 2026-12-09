<script setup lang="ts">
import { computed } from 'vue'
import { count, needs, rate } from '../format'
import type { Gate } from '../types'

const props = defineProps<{ gate: Gate }>()

const kind = (value: string | null) => (value === null || value === '' ? 'Unknown' : value.charAt(0).toUpperCase() + value.slice(1))
const percent = (value: number) => `${Math.min(100, Math.max(0, value * 100))}%`

/** What the table does not show: plays counted in no group, and plays that failed outright. */
const counts = computed(() => {
  const sentences: string[] = []

  if (props.gate.errors > 0) {
    sentences.push(`${count(props.gate.errors, 'play', 'plays')} ended in an error and ${props.gate.errors === 1 ? 'is' : 'are'} counted in no group.`)
  }

  if (props.gate.failed > 0) {
    sentences.push(`${count(props.gate.failed, 'play', 'plays')} failed outright.`)
  }

  return sentences
})

const head = 'px-2 py-1.5 text-[13px] font-semibold'
const cell = 'px-2 py-[9px]'
</script>

<template>
  <section aria-label="The gate" tabindex="0" class="relative min-w-0 flex-[2_1_620px] overflow-x-auto rounded-xl border border-line bg-surface">
    <table class="w-full border-collapse">
      <caption class="px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6">The gate, group by group</caption>
      <thead>
        <tr class="text-left text-muted">
          <th scope="col" :class="head" class="pl-[18px]">Group</th>
          <th scope="col" :class="head">Kind</th>
          <th scope="col" :class="head" class="text-right">Passed</th>
          <th scope="col" :class="head">Rate, and the rate it needs</th>
          <th scope="col" :class="head" class="pr-[18px]">Result</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="group in gate.groups" :key="group.name" class="border-t border-line">
          <th scope="row" :class="cell" class="break-words pl-[18px] text-left font-mono text-[13px] font-medium">{{ group.name }}</th>
          <td :class="cell" class="text-muted">{{ kind(group.kind) }}</td>
          <td :class="cell" class="whitespace-nowrap text-right">{{ group.passed }} of {{ group.total }}</td>
          <td :class="cell">
            <span class="flex items-center gap-2.5">
              <span aria-hidden="true" class="relative h-2 w-[150px] flex-none rounded bg-line">
                <span
                  class="absolute left-0 top-0 h-2 rounded"
                  :class="group.ok ? 'bg-pass' : 'bg-fail'"
                  :style="{ width: percent(group.rate) }"
                />
                <span class="absolute -top-1 h-4 w-0.5 bg-ink" :style="{ left: percent(group.threshold) }" />
              </span>
              <span class="whitespace-nowrap"><b class="font-semibold">{{ rate(group.rate) }}</b>, needs {{ needs(group.threshold) }}</span>
            </span>
          </td>
          <td :class="cell" class="pr-[18px]">
            <span class="inline-flex items-center gap-1.5" :class="group.ok ? 'text-pass-ink' : 'font-semibold text-fail-ink'">
              <svg
                v-if="group.ok"
                aria-hidden="true"
                width="14"
                height="14"
                viewBox="0 0 14 14"
                class="flex-none fill-none stroke-pass stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"
              >
                <path d="M2.5 7.5l3 3 6-7" />
              </svg>
              <svg v-else aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
                <rect x="1.5" y="1.5" width="11" height="11" rx="2" class="fill-fail" />
              </svg>
              {{ group.ok ? 'Passed' : 'Under' }}
            </span>
          </td>
        </tr>
        <tr v-if="gate.groups.length === 0" class="border-t border-line">
          <td colspan="5" :class="cell" class="px-[18px] text-muted">The gate holds no group.</td>
        </tr>
      </tbody>
    </table>
    <div v-if="counts.length > 0" class="flex flex-col gap-0.5 border-t border-line px-[18px] py-3">
      <p v-for="sentence in counts" :key="sentence" class="m-0">{{ sentence }}</p>
    </div>
  </section>
</template>
