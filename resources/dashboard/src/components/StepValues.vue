<script setup lang="ts">
import { subheadClass } from '../style'
import type { RunStep } from '../types'
import ValueView from './ValueView.vue'

/** `none`: the sentence that stands for each value the step does not hold. */
defineProps<{ step: RunStep; none: { given: string; returned: string } }>()
</script>

<template>
  <!-- Each viewer is keyed by the step, so that its own view starts anew with another step. -->
  <div class="flex min-w-0 flex-col gap-3">
    <ValueView :key="`${step.sequence}-input`" :value="step.input" label="What the node was given" :empty="none.given">
      <template #name="{ label }"><h3 :class="subheadClass">{{ label }}</h3></template>
    </ValueView>
    <ValueView :key="`${step.sequence}-output`" :value="step.output" label="What it returned" :empty="none.returned">
      <template #name="{ label }"><h3 :class="subheadClass">{{ label }}</h3></template>
    </ValueView>
  </div>
</template>
