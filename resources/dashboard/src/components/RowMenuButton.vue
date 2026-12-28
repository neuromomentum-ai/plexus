<script setup lang="ts">
import { listButtonClass } from '../style'

/** The "⋯" of a row, which opens its menu. The list says by a class at which widths it shows. `roomy`: 44 px and without a border. */
defineProps<{ name: string; open: boolean; busy?: boolean; roomy?: boolean }>()
const emit = defineEmits<{ press: [opener: HTMLElement] }>()
</script>

<template>
  <button
    type="button"
    :aria-label="name"
    aria-haspopup="menu"
    :aria-expanded="open ? 'true' : 'false'"
    :aria-disabled="busy ? 'true' : undefined"
    :class="roomy ? 'flex h-11 w-11 flex-none cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent text-ink hover:bg-badge' : [listButtonClass, 'h-8 w-8 rounded-lg px-0']"
    @click="emit('press', $event.currentTarget as HTMLElement)"
  >
    <span aria-hidden="true" class="text-lg leading-none">⋯</span>
  </button>
</template>
