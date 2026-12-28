<script setup lang="ts">
import { lateListWords, listLine } from '../runs/waits'
import type { RunListWait } from '../types'
import SmallWarning from './SmallWarning.vue'

defineProps<{ wait: RunListWait }>()
</script>

<template>
  <!-- What a listed run waits for, and under it how late it is. -->
  <div class="text-[13px]">
    <span class="block text-muted">{{ listLine(wait) }}</span>
    <SmallWarning v-if="wait.late_minutes !== null" class="flex">{{ lateListWords(wait.late_minutes) }}</SmallWarning>
  </div>
</template>
