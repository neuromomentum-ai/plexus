<script lang="ts">
/** The notice a setting shown as stored carries. */
export const STORED_ONLY = 'Rows cannot draw this setting as it is stored.'
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { errorClass, labelClass, noteClass, wideButtonClass } from './style'

/**
 * A stored setting that rows cannot draw: shown as it is stored, never typed over; `restart` asks for it emptied.
 * `why`, where given, is said after the notice in the same note.
 */
const props = defineProps<{ id: string; label: string; value: unknown; problems: string[]; why?: string }>()
const emit = defineEmits<{ restart: [] }>()

// Text in a <pre>, never markup: a stored setting is shown as it is.
const text = computed(() => JSON.stringify(props.value, null, 2) ?? 'null')
const labelId = `${props.id}-label`
const noteId = `${props.id}-stored-note`
</script>

<template>
  <div :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="noteId" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ label }}</span>
    <pre class="m-0 w-full whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 font-mono text-[13px] leading-5">{{ text }}</pre>
    <p :id="noteId" :class="[noteClass, 'text-muted']">{{ STORED_ONLY }}{{ why === undefined ? '' : ` ${why}` }}</p>
    <p v-for="(problem, at) in problems" :key="at" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ problem }}</span>
    </p>
    <div>
      <button :id="`${id}-restart`" type="button" :class="wideButtonClass" @click="emit('restart')">Start with rows</button>
    </div>
  </div>
</template>
