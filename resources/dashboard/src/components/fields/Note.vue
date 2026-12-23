<script setup lang="ts">
import { wrapClass } from '../../style'

/** A note under a control about what is stored, which the control cannot show; it wraps, however long a word in it is. */
defineProps<{ id: string; text: string }>()
</script>

<template>
  <p :id="id" class="m-0 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ text }}</p>
</template>
