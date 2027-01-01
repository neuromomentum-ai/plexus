<script setup lang="ts">
import { useId } from 'vue'
import type { RunStep } from '../types'
import StepValues from './StepValues.vue'

/** The box of the editor's panel on a step the run shown has played: its last play, of `plays`. */
defineProps<{ run: number; step: RunStep; plays: number; line: string | null; none: { given: string; returned: string } }>()
const heading = useId()
const quiet = 'm-0 text-[13px] leading-[18px] text-muted'
</script>

<template>
  <section :aria-labelledby="heading" class="mb-3 flex min-w-0 flex-col gap-2 rounded-lg border border-line bg-ground px-3 py-2.5">
    <div class="flex flex-wrap items-baseline gap-x-2">
      <h3 :id="heading" class="m-0 text-sm font-semibold">In run {{ run }}</h3>
      <p v-if="line !== null" :class="quiet">{{ line }}</p>
    </div>
    <p v-if="plays > 1" :class="quiet">The last of {{ plays }} plays.</p>
    <StepValues :step="step" :none="none" />
  </section>
</template>
