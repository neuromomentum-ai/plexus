<script setup lang="ts">
import { computed, useId } from 'vue'
import { calledVersionWords } from '../graph/calls'
import { codeClass, wrapClass } from '../style'
import type { NodeCall } from '../types'
import { labelClass } from './fields/style'
import LineParts from './LineParts.vue'

/** The line "The version it calls" of a sub-flow node, read and never set. `checked`: the call is the check's, what a save would take. */
const props = defineProps<{ call?: NodeCall; checked?: boolean }>()

const line = computed(() => (props.call === undefined ? null : calledVersionWords(props.call, props.checked === true)))
const headingId = useId()
</script>

<template>
  <div v-if="line !== null" role="group" :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-1">
    <span :id="headingId" :class="labelClass">The version it calls</span>
    <p class="m-0 text-[13px] leading-[18px]" :class="[wrapClass, line.warns ? 'text-warn-ink' : 'text-ink']">
      <LineParts :parts="line.parts" :code="`${codeClass} text-muted`" />
    </p>
  </div>
</template>
