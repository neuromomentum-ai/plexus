<script setup lang="ts">
import { useId } from 'vue'
import { count } from '../format'
import { pageWords } from '../graph/words'
import FoldSummary from './FoldSummary.vue'

// The problems are the engine's, of the stored graph: said in the page's words, "connection" where it says "edge".
defineProps<{ problems: string[] }>()

const id = useId()
</script>

<template>
  <div class="flex flex-col gap-1">
    <p class="m-0 font-semibold text-warn-ink">This application cannot run this version: it is shown as stored.</p>
    <details v-if="problems.length > 0" class="text-muted">
      <FoldSummary :id="`${id}-summary`" class="cursor-pointer">{{ count(problems.length, 'problem') }}</FoldSummary>
      <!-- Bounded, so a long list never pushes the canvas's drawing off the screen: it scrolls, and a keyboard reaches it. -->
      <ul :aria-labelledby="`${id}-summary`" tabindex="0" class="m-0 mt-1 max-h-40 list-disc overflow-y-auto pl-5">
        <li v-for="(problem, index) in problems" :key="index" class="max-w-[80ch]">{{ pageWords(problem) }}</li>
      </ul>
    </details>
  </div>
</template>
