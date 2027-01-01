<script setup lang="ts">
import { iconClass, wrapClass } from '../style'
import ChevronMark from './ChevronMark.vue'

/** The `summary` of a native `details`: the chevron, turned a quarter while the `details` is closed, then the slot. */
</script>

<template>
  <summary class="flex list-none items-center gap-2 [&::-webkit-details-marker]:hidden">
    <ChevronMark :class="[iconClass, '[details:not([open])>summary>&]:-rotate-90']" />
    <span :class="wrapClass"><slot /></span>
  </summary>
</template>
