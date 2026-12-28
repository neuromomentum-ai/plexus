<script setup lang="ts">
import { count } from '../format'
import { RUN_STATUS } from '../runs/names'
import type { RunSummary } from '../types'
import SmallWarning from './SmallWarning.vue'

/** How many steps of a run that is done failed; nothing is drawn at none. */
defineProps<{ run: Pick<RunSummary, 'status' | 'failed_steps'> }>()
</script>

<template>
  <SmallWarning v-if="run.status === RUN_STATUS.done && run.failed_steps > 0" class="ml-1.5 inline-flex whitespace-nowrap text-[13px]">{{ count(run.failed_steps, 'step') }} failed</SmallWarning>
</template>
