<script setup lang="ts">
import { GO_ON } from '../runs/goingOn'
import type { RunSummary } from '../types'
import RunStatus from './RunStatus.vue'
import StepsFailed from './StepsFailed.vue'

/** A listed run's status and what stands beside it, centred on one line so that the words share the status's baseline. */
defineProps<{ run: Pick<RunSummary, 'status' | 'failure' | 'expired' | 'failed_steps' | 'went_on'> }>()
</script>

<template>
  <span class="flex items-center">
    <RunStatus :status="run.status" :failure="run.failure" :expired="run.expired" />
    <StepsFailed :run="run" />
    <span v-if="run.went_on" class="ml-1.5 whitespace-nowrap text-[13px] font-normal text-muted">{{ GO_ON.wentOn }}</span>
  </span>
</template>
