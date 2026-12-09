<script setup lang="ts">
import type { Verdict } from '../evaluation'

defineProps<{ tone: Verdict['tone'] }>()
</script>

<template>
  <!-- The mark beside the words of an evaluation: the words carry the state, the mark and the colour repeat it. -->
  <svg v-if="tone === 'failed'" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
    <rect x="1.5" y="1.5" width="11" height="11" rx="2" class="fill-fail" />
  </svg>
  <svg
    v-else-if="tone === 'passed'"
    aria-hidden="true"
    width="14"
    height="14"
    viewBox="0 0 14 14"
    class="flex-none fill-none stroke-pass stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"
  >
    <path d="M2.5 7.5l3 3 6-7" />
  </svg>
  <svg
    v-else-if="tone === 'error'"
    aria-hidden="true"
    width="14"
    height="14"
    viewBox="0 0 14 14"
    class="flex-none fill-none stroke-muted stroke-2 [stroke-linecap:round]"
  >
    <path d="M3 3l8 8M11 3l-8 8" />
  </svg>
  <svg v-else-if="tone === 'running'" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
    <circle cx="7" cy="7" r="5.5" class="fill-none stroke-warn stroke-[1.8]" />
    <path d="M7 7V1.5A5.5 5.5 0 0 1 12.5 7z" class="fill-warn" />
  </svg>
  <svg v-else aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none">
    <circle cx="7" cy="7" r="5.5" fill="none" stroke="var(--color-muted)" stroke-width="1.8" stroke-dasharray="3 2.4" />
  </svg>
</template>
