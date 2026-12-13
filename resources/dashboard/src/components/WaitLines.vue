<script setup lang="ts">
import { lateListWords, listLine } from '../runs/waits'
import type { RunListWait } from '../types'

defineProps<{ wait: RunListWait }>()
</script>

<template>
  <!-- What a listed run waits for, and under it how late it is. -->
  <div class="text-[13px]">
    <span class="block text-muted">{{ listLine(wait) }}</span>
    <span v-if="wait.late_minutes !== null" class="flex items-center gap-[5px] text-warn-ink">
      <svg aria-hidden="true" width="13" height="13" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
        <path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" />
      </svg>
      {{ lateListWords(wait.late_minutes) }}
    </span>
  </div>
</template>
