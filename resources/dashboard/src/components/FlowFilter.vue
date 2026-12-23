<script setup lang="ts">
import { filterControlClass } from '../style'

/** The flow choice of a list's filter: any flow, or one of the flows named. */
defineProps<{ options: { slug: string; name: string }[] }>()
const model = defineModel<string>()
</script>

<template>
  <label class="flex flex-col gap-1 text-[13px] font-semibold text-muted">
    Flow
    <select v-model="model" :class="filterControlClass" class="min-w-[160px] text-sm font-normal">
      <option value="">Any flow</option>
      <option v-for="one in options" :key="one.slug" :value="one.slug">{{ one.name }}</option>
    </select>
  </label>
</template>
