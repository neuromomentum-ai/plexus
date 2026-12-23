<script setup lang="ts">
import { lineIconClass, wrapClass } from '../style'
import TriangleMark from './TriangleMark.vue'

/** A warning's mark and its words, the words the slot; `max`: the width its line stops at, none when absent. */
defineProps<{ max?: '70ch' | '80ch' }>()

const WIDTHS = { '70ch': 'max-w-[70ch]', '80ch': 'max-w-[80ch]' }
</script>

<template>
  <p class="m-0 flex items-start gap-2 text-warn-ink" :class="max === undefined ? undefined : WIDTHS[max]">
    <TriangleMark :size="16" :drawing="16" :class="lineIconClass" />
    <span :class="wrapClass"><slot /></span>
  </p>
</template>
