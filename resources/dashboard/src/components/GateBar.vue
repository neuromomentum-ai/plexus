<script setup lang="ts">
import type { GateGroup } from '../types'

defineProps<{ group: GateGroup }>()

const percent = (value: number) => `${Math.min(100, Math.max(0, value * 100))}%`
</script>

<template>
  <!-- A group's rate for the eye, with a mark at the rate it needs: the words beside it say both. -->
  <span aria-hidden="true" class="relative h-2 rounded bg-line">
    <span class="absolute left-0 top-0 h-2 rounded" :class="group.ok ? 'bg-pass' : 'bg-fail'" :style="{ width: percent(group.rate) }" />
    <span class="absolute -top-1 h-4 w-0.5 bg-ink" :style="{ left: percent(group.threshold) }" />
  </span>
</template>
