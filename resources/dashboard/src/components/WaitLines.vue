<script setup lang="ts">
import { iconClass } from '../style'
import { lateListWords, listLine } from '../runs/waits'
import type { RunListWait } from '../types'
import TriangleMark from './TriangleMark.vue'

defineProps<{ wait: RunListWait }>()
</script>

<template>
  <!-- What a listed run waits for, and under it how late it is. -->
  <div class="text-[13px]">
    <span class="block text-muted">{{ listLine(wait) }}</span>
    <span v-if="wait.late_minutes !== null" class="flex items-center gap-[5px] text-warn-ink">
      <TriangleMark :size="13" :drawing="16" :class="iconClass" />
      {{ lateListWords(wait.late_minutes) }}
    </span>
  </div>
</template>
