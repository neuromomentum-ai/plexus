<script setup lang="ts">
import { GO_ON } from '../runs/goingOn'
import { checkClass } from './fields/style'

/** The box that chooses a run of the list. */
defineProps<{ run: number; checked: boolean }>()
const emit = defineEmits<{ choose: [] }>()
</script>

<template>
  <input type="checkbox" :checked="checked" :aria-label="GO_ON.box(run)" :class="checkClass" @change="emit('choose')" />
</template>
