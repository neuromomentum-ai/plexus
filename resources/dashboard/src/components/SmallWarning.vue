<script setup lang="ts">
import { iconClass, lineIconClass } from '../style'
import TriangleMark from './TriangleMark.vue'

/** The small triangle and its words, the slot, in a list's row; the caller gives the layout. In the red of a failure where it says one. */
defineProps<{
  failed?: boolean
  /** Whether the words may run over lines, with the triangle by the first. */
  lines?: boolean
}>()
</script>

<template>
  <span class="gap-[5px]" :class="[lines ? 'items-start' : 'items-center', failed ? 'text-fail-ink' : 'text-warn-ink']">
    <TriangleMark :size="13" :drawing="16" :class="lines ? lineIconClass : iconClass" />
    <slot />
  </span>
</template>
