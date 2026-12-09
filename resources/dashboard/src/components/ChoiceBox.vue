<script setup lang="ts">
/**
 * The box Shift and a drag on bare ground draw (GraphCanvas.vue), in the pane's own pixels: from one corner to the other,
 * either way round. It is the pointer's alone: hidden from assistive technology, and it takes no press.
 */
const props = defineProps<{ from: { x: number; y: number }; to: { x: number; y: number } }>()
</script>

<template>
  <div
    aria-hidden="true"
    class="plexus-choice-box pointer-events-none absolute z-[5] box-border border border-dashed border-accent bg-selected/40"
    :style="{
      left: `${Math.min(props.from.x, props.to.x)}px`,
      top: `${Math.min(props.from.y, props.to.y)}px`,
      width: `${Math.abs(props.to.x - props.from.x)}px`,
      height: `${Math.abs(props.to.y - props.from.y)}px`,
    }"
  ></div>
</template>
