<script setup lang="ts">
import WarnDot from './WarnDot.vue'
import { wrapClass } from '../style'

/** A small line, drawn in the warn colour with a dot before it when it warns; wrap lets the paragraph break anywhere. */
defineProps<{ warn: boolean; wrap?: boolean }>()
</script>

<template>
  <p class="m-0 flex min-w-0 items-start gap-1.5 text-[13px] leading-[18px]" :class="[warn ? 'text-warn-ink' : 'text-muted', wrap ? '[overflow-wrap:anywhere]' : '']">
    <WarnDot v-if="warn" class="mt-0.5 flex-none" />
    <span :class="wrapClass"><slot /></span>
  </p>
</template>
