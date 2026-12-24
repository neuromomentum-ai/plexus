<script setup lang="ts">
import { computed } from 'vue'
import { runLink } from '../style'
import type { RunChain } from '../types'

/** A run of a chain by its number: a link where the run is still stored. */
const props = defineProps<{ id: number; chain: RunChain }>()

// The rows always hold the runs from the first to the page's own, as far as they are stored.
const stored = computed(() => props.chain.rows.some((row) => row.id === props.id))
</script>

<template>
  <RouterLink v-if="stored" :to="`/runs/${id}`" :class="runLink">Run {{ id }}</RouterLink>
  <template v-else>Run {{ id }}</template>
</template>
