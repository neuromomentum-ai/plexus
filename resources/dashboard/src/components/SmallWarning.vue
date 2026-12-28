<script setup lang="ts">
import { iconClass } from '../style'
import TriangleMark from './TriangleMark.vue'

/** The small triangle and its words, the slot, in a list's row; the caller gives the layout. */
</script>

<template>
  <span class="items-center gap-[5px] text-warn-ink">
    <TriangleMark :size="13" :drawing="16" :class="iconClass" />
    <slot />
  </span>
</template>
