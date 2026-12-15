<script setup lang="ts">
import { computed } from 'vue'
import RunCost from './RunCost.vue'
import RunStatus from './RunStatus.vue'
import { runCost } from '../format'
import { RUN_STATUS } from '../runs/names'
import { lastAt, lastReason } from '../schedules/page'
import type { ScheduleLast } from '../types'

/**
 * The last run of a time or a trigger, in pieces for the line that holds them: its link, its status, the rest.
 * `snug`: 2 px at both sides of a dot, where 4 px stand without it; the dot kept with the hour; the cost a piece apart.
 * `utc`: UTC after the hour and on its line, where the read gives it in UTC; else the hour is by its time's own zone.
 */
const props = defineProps<{ run: ScheduleLast; snug?: boolean; utc?: boolean }>()

const reason = computed(() => lastReason(props.run))
const priced = computed(() => runCost(props.run).hidden === null)
const dot = computed(() => (props.snug ? 'mx-0.5' : 'mx-1'))
</script>

<template>
  <RouterLink :to="`/runs/${run.id}`" class="whitespace-nowrap font-medium text-ink underline">Run {{ run.id }}</RouterLink>
  <RunStatus :status="run.status" :expired="run.expired" />
  <span class="text-muted">{{ lastAt(run.at) }}<template v-if="utc">{{ '\u00a0UTC' }}</template><template v-if="reason !== ''">{{ snug ? '\u00a0' : ' ' }}<span :class="dot">·</span> <span :class="run.status === RUN_STATUS.failed ? 'text-fail-ink' : ''" class="[overflow-wrap:anywhere]">{{ reason }}</span></template><template v-if="priced && !snug">{{ ' ' }}<span :class="dot">·</span> <RunCost :run="run" /></template></span>
  <span v-if="priced && snug" class="basis-full text-muted"><RunCost :run="run" /></span>
</template>
