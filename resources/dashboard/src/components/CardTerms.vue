<script setup lang="ts">
import { monoClass } from '../style'
import { fieldSubheadClass } from './fields/style'

defineProps<{ terms: readonly { term: string; value: string; quiet: boolean; code?: boolean }[] }>()
</script>

<template>
  <!-- Each term has a rule at its left, and the list hides the one at its own left edge: whether the terms stand
       in a row or one under another, a rule stands only between two side by side. -->
  <dl class="m-0 grid grid-cols-[repeat(auto-fit,minmax(min(240px,100%),1fr))] border-t border-line [clip-path:inset(0_0_0_1px)]">
    <div v-for="term in terms" :key="term.term" class="flex min-w-0 flex-col gap-1 border-l border-line px-6 py-3">
      <dt :class="fieldSubheadClass">{{ term.term }}</dt>
      <dd class="m-0 [overflow-wrap:anywhere]" :class="[term.code ? monoClass : '', term.quiet ? 'text-muted' : '']">{{ term.value }}</dd>
    </div>
  </dl>
</template>
