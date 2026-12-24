<script setup lang="ts">
import { RUN_STATUS } from '../runs/names'
import WaitMark from './WaitMark.vue'

/** The mark of a run in the tree of its chain, by its status; `more` is the mark of the runs not shown. */
defineProps<{ status: string; expired?: boolean }>()
</script>

<template>
  <WaitMark v-if="status === RUN_STATUS.waiting && !expired" :size="16" class="rounded-full bg-surface" />
  <svg v-else aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="block flex-none">
    <g v-if="(status === RUN_STATUS.done || status === RUN_STATUS.failed) && !expired" class="stroke-surface stroke-[1.8] [stroke-linecap:round] [stroke-linejoin:round]">
      <circle cx="8" cy="8" r="8" class="stroke-none" :class="status === RUN_STATUS.done ? 'fill-pass' : 'fill-fail'" />
      <path :d="status === RUN_STATUS.done ? 'M4.6 8.3l2.2 2.2 4.6-4.8' : 'M5.3 5.3l5.4 5.4M10.7 5.3l-5.4 5.4'" class="fill-none" />
    </g>
    <template v-else-if="status === 'more'">
      <circle cx="8" cy="8" r="6.6" class="fill-surface stroke-line-strong stroke-[1.5]" />
      <circle v-for="x in [5, 8, 11]" :key="x" :cx="x" cy="8" r="1" class="fill-muted" />
    </template>
    <template v-else>
      <circle cx="8" cy="8" r="6.6" class="fill-surface stroke-[1.8]" :class="status === RUN_STATUS.refused ? 'stroke-ink' : 'stroke-edge'" />
      <path v-if="status === RUN_STATUS.refused" d="M3.6 12.4L12.4 3.6" class="stroke-ink stroke-[1.8]" />
      <circle v-else-if="status === RUN_STATUS.running" cx="8" cy="8" r="2.6" class="fill-edge" />
    </template>
  </svg>
</template>
