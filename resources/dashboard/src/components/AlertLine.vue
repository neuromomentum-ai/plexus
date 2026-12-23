<script setup lang="ts">
import { lineIconClass, wrapClass } from '../style'
import TriangleMark from './TriangleMark.vue'

/** A form's alert, focusable, with the triangle and the words the slot. */
</script>

<template>
  <div role="alert" tabindex="-1" class="flex min-w-0 items-start gap-1.5 text-fail-ink">
    <TriangleMark :size="16" :drawing="14" :class="lineIconClass" />
    <span :class="wrapClass"><slot /></span>
  </div>
</template>
