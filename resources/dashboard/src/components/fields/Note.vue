<script setup lang="ts">
import { noteClass } from './style'

/** A note under a control about what is stored, which the control cannot show; it wraps, however long a word in it is. */
defineProps<{ id: string; text: string }>()
</script>

<template>
  <p :id="id" :class="[noteClass, 'text-muted']">{{ text }}</p>
</template>
