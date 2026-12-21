<script setup lang="ts">
import { computed } from 'vue'
import type { Field } from '../../types'
import Note from './Note.vue'
import { borderOf, controlClass, labelClass } from './style'
import { textFrom, textNote, textShown } from './values'

/** `refused` draws the box in its fault state, for a sentence said under it by its holder. */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const note = computed(() => textNote(props.value))
const noteId = `${props.id}-note`
const described = computed(() => [props.describedBy, note.value === null ? '' : noteId].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
    <input
      :id="id"
      type="text"
      :value="textShown(value)"
      :aria-describedby="described"
      :aria-invalid="refused === true ? 'true' : undefined"
      autocomplete="off"
      :class="[controlClass, borderOf(refused === true)]"
      @input="emit('update', textFrom(($event.target as HTMLInputElement).value))"
    />
    <Note v-if="note !== null" :id="noteId" :text="note" />
  </div>
</template>
