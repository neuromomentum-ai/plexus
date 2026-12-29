<script setup lang="ts">
import { filterControlClass, filterLabelClass } from '../style'

/** The flow choice of a list's filter: any flow, or one of the flows named. */
defineProps<{ options: { slug: string; name: string }[] }>()
const model = defineModel<string>()
</script>

<template>
  <label :class="filterLabelClass">
    Flow
    <select v-model="model" :class="filterControlClass" class="min-w-[160px] text-sm font-normal">
      <option value="">Any flow</option>
      <option v-for="one in options" :key="one.slug" :value="one.slug">{{ one.name }}</option>
    </select>
  </label>
</template>
