<script setup lang="ts">
import { iconClass, wrapClass } from '../style'
import ChevronMark from './ChevronMark.vue'

/** The head that folds a part of a page: a button with a chevron, a title (the slot), a line and a side at the end. */
defineProps<{ open: boolean; controls?: string }>()
const emit = defineEmits<{ press: [] }>()
</script>

<template>
  <button
    type="button"
    :aria-expanded="open"
    :aria-controls="controls"
    class="flex w-full cursor-pointer flex-wrap items-center gap-x-3 gap-y-0.5 border-0 bg-transparent p-0 text-left"
    @click="emit('press')"
  >
    <span class="inline-flex min-w-0 items-center gap-2 font-semibold">
      <ChevronMark :class="[iconClass, open ? '' : '-rotate-90']" />
      <span :class="wrapClass"><slot /></span>
    </span>
    <slot name="line" />
    <span v-if="$slots.aside" class="ml-auto inline-flex items-center gap-3 whitespace-nowrap">
      <slot name="aside" />
    </span>
  </button>
</template>
