<script setup lang="ts">
import type { CheckProblem } from '../canvas'

/** The problems under the drawing; one of a node is pressed to choose it. */
defineProps<{ problems: CheckProblem[] }>()
const emit = defineEmits<{ choose: [problem: CheckProblem] }>()
</script>

<template>
  <!-- Five whole lines (5 x 20 px and 4 gaps of 2 px = 6.75rem), then the problems scroll on their own, so the
       drawing keeps its place; a long one wraps. -->
  <ul
    v-if="problems.length > 0"
    role="list"
    aria-label="Problems of the graph"
    tabindex="0"
    class="m-0 mt-2 flex max-h-[6.75rem] list-none flex-col gap-0.5 overflow-y-auto p-0 text-fail-ink"
  >
    <li v-for="(problem, i) in problems" :key="i" class="min-w-0 break-words leading-5">
      <button
        v-if="problem.node !== null"
        type="button"
        class="m-0 block min-w-0 max-w-full cursor-pointer break-words border-0 bg-transparent p-0 text-left text-[13px] leading-5 text-fail-ink underline underline-offset-2"
        @click="emit('choose', problem)"
      >
        {{ problem.text }}
      </button>
      <template v-else>{{ problem.text }}</template>
    </li>
  </ul>
</template>
