<script setup lang="ts">
import { ref } from 'vue'
import { borderOf } from './style'

/**
 * The button of a field that opens a list of values `{id}-values`, named by the element `{id}-label` and the shown text, which
 * is the slot. `invalid` says a refused field to assistive technology as well as in its border.
 */
defineProps<{ id: string; open: boolean; describedBy?: string; refused?: boolean; invalid?: boolean; disabled?: boolean }>()

const emit = defineEmits<{ press: []; toggle: [] }>()

const button = ref<HTMLButtonElement | null>(null)

defineExpose({ focus: (): void => button.value?.focus() })
</script>

<template>
  <button
    :id="id"
    ref="button"
    type="button"
    :aria-labelledby="`${id}-label ${id}-shown`"
    :aria-describedby="describedBy"
    aria-haspopup="dialog"
    :aria-expanded="open ? 'true' : 'false'"
    :aria-controls="open ? `${id}-values` : undefined"
    :aria-invalid="invalid && refused === true ? 'true' : undefined"
    :disabled="disabled"
    :class="[borderOf(refused === true), 'flex min-h-8 w-full min-w-0 cursor-pointer items-center gap-2 rounded-lg border bg-surface px-2 py-1 text-left text-[13px] text-ink']"
    @mousedown="emit('press')"
    @click="emit('toggle')"
  >
    <slot />
  </button>
</template>
