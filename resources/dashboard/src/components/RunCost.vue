<script setup lang="ts">
import { computed } from 'vue'
import { runCost } from '../format'

const props = defineProps<{ run: { status: string; cost_usd: string | null; called_model: boolean; expired?: boolean }; none?: string }>()

const cost = computed(() => runCost(props.run, props.none))
</script>

<template>
  <!-- What is shown is said in other words to a screen reader when the words alone would not be enough. -->
  <span :aria-hidden="cost.hidden !== null ? 'true' : undefined">{{ cost.shown }}</span>
  <span v-if="cost.hidden !== null" class="sr-only">{{ cost.hidden }}</span>
</template>
