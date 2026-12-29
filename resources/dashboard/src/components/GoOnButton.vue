<script setup lang="ts">
import { ref } from 'vue'
import { GO_ON } from '../runs/goingOn'
import { inertBorderedClass } from './fields/style'

/** The button "Go on". While `off` it can still be focused; `describedby` names the line that says what a press does, or why none can. */
defineProps<{ off: boolean; describedby?: string }>()

const button = ref<HTMLButtonElement | null>(null)

defineExpose({ holdsFocus: (): boolean => document.activeElement === button.value })
</script>

<template>
  <button ref="button" type="button" :aria-disabled="off ? 'true' : undefined" :aria-describedby="describedby" class="primary-action h-8 px-3 font-semibold" :class="inertBorderedClass">
    {{ GO_ON.button }}
  </button>
</template>
