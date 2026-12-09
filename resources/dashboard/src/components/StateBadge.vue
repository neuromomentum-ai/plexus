<script setup lang="ts">
import { stateWord } from '../format'

defineProps<{ state: string }>()
</script>

<template>
  <span class="inline-flex items-center gap-1.5 rounded-md bg-badge px-2 py-px text-xs font-medium leading-4">
    <svg v-if="state === 'active'" aria-hidden="true" width="8" height="8" viewBox="0 0 8 8">
      <circle cx="4" cy="4" r="4" class="fill-pass" />
    </svg>
    <svg
      v-else-if="state === 'passed'"
      aria-hidden="true"
      width="10"
      height="10"
      viewBox="0 0 10 10"
      class="fill-none stroke-pass stroke-[1.8] [stroke-linecap:round] [stroke-linejoin:round]"
    >
      <path d="M1.5 5.5l2.4 2.4 4.6-5.3" />
    </svg>
    <span :class="state === 'retired' ? 'line-through' : ''">{{ stateWord(state) }}</span>
  </span>
</template>
