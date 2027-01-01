<script setup lang="ts">
import { showButtonClass } from '../style'

/** The button that shows rows held back, or takes them back: the caller keeps `open`, and `look` is its class. */
withDefaults(
  defineProps<{
    /** Whether the rows are shown. Null for a button that only adds rows: it says no `aria-expanded`. */
    open: boolean | null
    /** The words while rows are held back. */
    more: string
    /** The words while they are shown; "Show less" where left out. */
    less?: string
    /** The id of what the button shows or hides, for `aria-controls`. */
    controls?: string
    /** The button's class; `showButtonClass`, the 28 px button under a value, where left out. */
    look?: string
  }>(),
  { less: 'Show less', controls: undefined, look: showButtonClass },
)
defineEmits<{ press: [] }>()
</script>

<template>
  <button type="button" :aria-expanded="open ?? undefined" :aria-controls="controls" :class="look" @click="$emit('press')">
    {{ open ? less : more }}
  </button>
</template>
