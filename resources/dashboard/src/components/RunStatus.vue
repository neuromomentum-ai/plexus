<script setup lang="ts">
import { statusWord } from '../format'
import { failureWords } from '../runs/failures'
import { RUN_STATUS } from '../runs/names'
import WaitMark from './WaitMark.vue'

defineProps<{ status: string; failure?: string | null; expired?: boolean }>()
</script>

<template>
  <!-- The word carries the status; the mark (a dot, a square, a ring) repeats it for those who tell shapes apart. A run that
       reads expired is one not played: the ring of a run that waits on the queue or was refused, and no failure word beside it. -->
  <span class="inline-flex items-center gap-[7px] font-medium">
    <svg v-if="status === RUN_STATUS.done && !expired" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
      <circle cx="7" cy="7" r="6" class="fill-pass" />
    </svg>
    <svg v-else-if="status === RUN_STATUS.failed && !expired" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
      <rect x="1.5" y="1.5" width="11" height="11" rx="2" class="fill-fail" />
    </svg>
    <WaitMark v-else-if="status === RUN_STATUS.waiting && !expired" :size="14" />
    <svg v-else aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
      <circle cx="7" cy="7" r="5.5" class="fill-none stroke-muted stroke-[1.8]" />
    </svg>
    <span>{{ statusWord(status, expired) }}</span>
    <span v-if="status === RUN_STATUS.failed && failure && !expired" class="text-[13px] font-normal text-fail-ink">{{ failureWords(failure) }}</span>
    <span v-else-if="status === RUN_STATUS.refused && failure" class="text-[13px] font-normal text-muted">{{ failureWords(failure) }}</span>
  </span>
</template>
