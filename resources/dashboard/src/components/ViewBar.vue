<script setup lang="ts">
import { ref } from 'vue'
import { walkToolbar } from '../navigation'
import { canvasToolClass } from '../style'

defineProps<{ percent: number }>()
const emit = defineEmits<{ zoomOut: []; whole: []; zoomIn: []; fit: [] }>()

const bar = ref<HTMLElement | null>(null)
/** A button of one sign that changes the zoom by a step. */
const stepClass = 'h-[30px] w-[30px] cursor-pointer rounded-md border-0 bg-surface text-ink'
</script>

<template>
  <!-- The view's buttons over the drawing's lower left corner; what the page adds stands after them, and the arrows walk them all. -->
  <div
    ref="bar"
    role="toolbar"
    aria-label="View"
    class="absolute bottom-4 left-4 z-10 flex max-w-[calc(100%-2rem)] flex-wrap items-center gap-1 rounded-[10px] border border-line bg-surface p-1 shadow-card @min-[640px]/drawing:max-w-[calc(100%-264px)]"
    @keydown="walkToolbar(bar, $event)"
  >
    <button type="button" aria-label="Zoom out" :class="stepClass" @click="emit('zoomOut')">
      <span aria-hidden="true">&minus;</span>
    </button>
    <button
      type="button"
      :aria-label="`${percent}%, zoom to 100%`"
      class="h-[30px] min-w-11 cursor-pointer rounded-md border-0 bg-surface px-1 text-center text-[13px] text-ink"
      @click="emit('whole')"
    >
      {{ percent }}%
    </button>
    <button type="button" aria-label="Zoom in" :class="stepClass" @click="emit('zoomIn')">
      <span aria-hidden="true">+</span>
    </button>
    <button type="button" :class="canvasToolClass" @click="emit('fit')">
      Fit to view
    </button>
    <slot />
  </div>
</template>
