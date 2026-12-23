<script setup lang="ts">
import { labelClass, noteClass } from './style'

/** A field that is read, not edited: its label and its words, kept as they were written. */
defineProps<{ label: string; text: string }>()
</script>

<template>
  <div class="flex min-w-0 flex-col gap-0.5">
    <span :class="labelClass">{{ label }}</span>
    <p :class="[noteClass, 'whitespace-pre-wrap']">{{ text }}</p>
  </div>
</template>
