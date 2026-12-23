<script setup lang="ts">
import { labelClass } from './style'

/** The label and the control of a field of one control; the control, its help and its faults are the slot. */
defineProps<{ id: string; label: string }>()
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ label }}</label>
    <slot />
  </div>
</template>
