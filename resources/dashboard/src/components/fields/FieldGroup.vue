<script setup lang="ts">
import { labelClass, noteClass } from './style'

/** The frame of a field of several controls: its label, its help, and the controls in the slot. */
defineProps<{ id: string; label: string; describedBy: string; help?: string | null }>()
</script>

<template>
  <div :id="id" role="group" :aria-labelledby="`${id}-label`" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="`${id}-label`" :class="labelClass">{{ label }}</span>
    <p v-if="help != null" :id="`${id}-help`" :class="[noteClass, 'text-muted']">{{ help }}</p>
    <slot />
  </div>
</template>
