<script setup lang="ts">
import { computed, useId } from 'vue'
import { count, needs, rate } from '../format'
import { keepsFocus, ROW } from '../rows'
import type { Gate } from '../types'
import GateBar from './GateBar.vue'
import GateResult from './GateResult.vue'

const props = defineProps<{ gate: Gate }>()

const kind = (value: string | null) => (value === null || value === '' ? 'Unknown' : value.charAt(0).toUpperCase() + value.slice(1))

/** Each group with its facts in the words that the table and the rows say. */
const groups = computed(() =>
  props.gate.groups.map((group) => ({
    group,
    kind: kind(group.kind),
    passed: `${group.passed} of ${group.total}`,
    rate: rate(group.rate),
    needs: `needs ${needs(group.threshold)}`,
  })),
)

/** What neither shows: plays counted in no group, and plays that failed outright. */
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

const ids = useId()
const caption = 'The gate, group by group'
const noGroup = 'The gate holds no group.'

const head = 'px-2 py-1.5 text-[13px] font-semibold'
const cell = 'px-2 py-[9px]'
const captionClass = 'px-[18px] pb-2 pt-3.5 text-left text-base font-semibold leading-6'
const nameClass = 'font-mono text-[13px] font-medium'
</script>

<template>
  <!-- The box holds its groups as a table, in a scroller of its own, where it is wide enough for one; narrower, as a list. -->
  <section v-bind="keepsFocus" aria-label="The gate" class="@container/groups relative min-w-0 flex-[2_1_620px] rounded-xl border border-line bg-surface">
    <div role="group" :aria-labelledby="`${ids}-table`" tabindex="0" class="relative overflow-x-auto rounded-xl @max-2xl/groups:hidden">
      <table class="w-full border-collapse">
        <caption :id="`${ids}-table`" :class="captionClass">{{ caption }}</caption>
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
          <tr v-for="said in groups" :key="said.group.name" class="border-t border-line">
            <th scope="row" :class="[cell, nameClass]" class="break-words pl-[18px] text-left">{{ said.group.name }}</th>
            <td :class="cell" class="text-muted">{{ said.kind }}</td>
            <td :class="cell" class="whitespace-nowrap text-right">{{ said.passed }}</td>
            <td :class="cell">
              <span class="flex items-center gap-2.5">
                <GateBar :group="said.group" class="w-[150px] flex-none" />
                <span class="whitespace-nowrap"><b class="font-semibold">{{ said.rate }}</b>, {{ said.needs }}</span>
              </span>
            </td>
            <td :class="cell" class="pr-[18px]"><GateResult :ok="said.group.ok" /></td>
          </tr>
          <tr v-if="groups.length === 0" class="border-t border-line">
            <td colspan="5" :class="cell" class="px-[18px] text-muted">{{ noGroup }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="@2xl/groups:hidden">
      <h2 :id="`${ids}-rows`" :class="captionClass" class="m-0">{{ caption }}</h2>
      <p v-if="groups.length === 0" class="m-0 border-t border-line px-[18px] py-[9px] text-muted">{{ noGroup }}</p>
      <ul v-else role="list" :aria-labelledby="`${ids}-rows`" class="m-0 flex list-none flex-col p-0">
        <li v-for="said in groups" :key="said.group.name" class="flex min-w-0 flex-col gap-1.5 border-t border-line px-[18px] py-3 [overflow-wrap:anywhere]">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5">
            <span class="flex min-w-0 flex-wrap items-baseline gap-x-2.5 gap-y-0.5">
              <span :class="nameClass" class="min-w-0">{{ said.group.name }}</span>
              <span class="min-w-0 text-muted">{{ said.kind }}</span>
            </span>
            <GateResult :ok="said.group.ok" class="ml-auto" />
          </div>
          <GateBar :group="said.group" />
          <div class="flex flex-wrap justify-between gap-x-3">
            <span><b class="font-semibold">{{ said.rate }}</b>, {{ said.needs }}</span>
            <span class="text-muted">{{ said.passed }} {{ ROW.passed }}</span>
          </div>
        </li>
      </ul>
    </div>
    <div v-if="counts.length > 0" class="flex flex-col gap-0.5 border-t border-line px-[18px] py-3">
      <p v-for="sentence in counts" :key="sentence" class="m-0">{{ sentence }}</p>
    </div>
  </section>
</template>
