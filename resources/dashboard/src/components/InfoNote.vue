<script setup lang="ts">
import InfoMark from './InfoMark.vue'
import { wrapClass } from '../style'
</script>

<template>
  <div role="note" class="flex min-w-0 items-start gap-2.5 rounded-xl border border-warn-line bg-warn-tint px-[18px] py-3.5">
    <InfoMark />
    <p class="m-0 max-w-[72ch]" :class="wrapClass"><slot /></p>
  </div>
</template>
