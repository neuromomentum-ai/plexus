<script setup lang="ts">
import { computed } from 'vue'
import { subheadClass } from '../style'
import { CALLS } from '../tools/words'
import type { RunStep } from '../types'
import { noteClass } from './fields/style'
import ToolCallsList from './ToolCallsList.vue'
import ValueView from './ValueView.vue'

/** `none`: the sentence that stands for each value the step does not hold. */
const props = defineProps<{ step: RunStep; none: { given: string; returned: string } }>()

const calls = computed(() => props.step.tools ?? [])
/** A tool step is its one call, so it says only that an evaluation did not make it. */
const isCall = computed(() => props.step.type === 'tool')
</script>

<template>
  <!-- Each viewer is keyed by the step, so that its own view starts anew with another step. -->
  <div class="flex min-w-0 flex-col gap-3">
    <ToolCallsList v-if="!isCall && calls.length > 0" :calls="calls" />
    <p v-else-if="calls.some((call) => call.refused === 'evaluation')" :class="[noteClass, 'text-muted']">{{ CALLS.stepAnswered }}</p>
    <ValueView :key="`${step.sequence}-input`" :value="step.input" label="What the node was given" :empty="none.given">
      <template #name="{ label }"><h3 :class="subheadClass">{{ label }}</h3></template>
    </ValueView>
    <ValueView :key="`${step.sequence}-output`" :value="step.output" label="What it returned" :empty="none.returned">
      <template #name="{ label }"><h3 :class="subheadClass">{{ label }}</h3></template>
    </ValueView>
  </div>
</template>
