<script setup lang="ts">
import { underCardClass } from '../style'

/**
 * What a run's map says of a node: a number is how many times the run visited it, a badge at the end of its card; a
 * text is the line of a loop, a pill under the card. `waits`: the mark of a wait stands before it in the card.
 */
defineProps<{ said: number | string; waits: boolean }>()
</script>

<template>
  <span
    v-if="typeof said === 'number'"
    :class="waits ? '' : 'ml-auto'"
    class="flex-none rounded-md bg-accent px-1.5 text-[20px] leading-[30px] text-surface"
  >{{ said }}×</span>
  <!-- Measured from inside the card's 6 px border: it begins at the middle of it (graph/under.ts). -->
  <span
    v-else
    :class="underCardClass"
    class="mt-[3px] border border-solid border-grid bg-badge font-sans leading-[28px] text-muted"
  >{{ said }}</span>
</template>
