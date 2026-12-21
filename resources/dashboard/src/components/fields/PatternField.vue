<script setup lang="ts">
import { ref } from 'vue'
import type { Field } from '../../types'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, labelClass } from './style'
import { drawsStored, textFrom, textShown } from './values'

/**
 * A regular expression with its delimiters, as the server compiles it; a stored one that is no text is shown as stored.
 * `refused` draws the box in its fault state, for a sentence said under it by its holder.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const stored = ref(!drawsStored('pattern', props.value))

/** The stored value is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  emit('update', undefined)
}
</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <div v-else class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
    <input
      :id="id"
      type="text"
      :value="textShown(value)"
      :aria-describedby="describedBy || undefined"
      :aria-invalid="refused === true ? 'true' : undefined"
      spellcheck="false"
      autocomplete="off"
      autocapitalize="off"
      :class="[controlClass, borderOf(refused === true), 'font-mono text-[13px]']"
      @input="emit('update', textFrom(($event.target as HTMLInputElement).value))"
    />
  </div>
</template>
