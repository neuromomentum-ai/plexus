<script setup lang="ts">
import { lineIconLowClass, wrapClass } from '../style'
import TriangleMark from './TriangleMark.vue'

/** A refused press's sentence with the triangle; the words are the slot. */
</script>

<template>
  <p class="m-0 flex items-start gap-1.5 font-medium text-fail">
    <TriangleMark :size="14" :drawing="14" :class="lineIconLowClass" />
    <span :class="wrapClass"><slot /></span>
  </p>
</template>
