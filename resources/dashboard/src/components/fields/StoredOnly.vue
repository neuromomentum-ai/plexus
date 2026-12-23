<script lang="ts">
/** The notice a setting shown as stored carries. */
export const STORED_ONLY = 'Rows cannot draw this setting as it is stored.'
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { labelClass, noteClass, wideButtonClass } from './style'
import { prettyJson } from '../../json'
import ErrorLine from '../ErrorLine.vue'

/**
 * A stored setting that rows cannot draw: shown as it is stored, never typed over; `restart` asks for it emptied.
 * `why`, where given, is said after the notice in the same note.
 */
const props = defineProps<{ id: string; label: string; value: unknown; problems: string[]; why?: string }>()
const emit = defineEmits<{ restart: [] }>()

// Text in a <pre>, never markup: a stored setting is shown as it is.
const text = computed(() => prettyJson(props.value))
const labelId = `${props.id}-label`
const noteId = `${props.id}-stored-note`
</script>

<template>
  <div :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="noteId" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ label }}</span>
    <pre class="m-0 w-full whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 font-mono text-[13px] leading-5">{{ text }}</pre>
    <p :id="noteId" :class="[noteClass, 'text-muted']">{{ STORED_ONLY }}{{ why === undefined ? '' : ` ${why}` }}</p>
    <ErrorLine v-for="(problem, at) in problems" :key="at">{{ problem }}</ErrorLine>
    <div>
      <button :id="`${id}-restart`" type="button" :class="wideButtonClass" @click="emit('restart')">Start with rows</button>
    </div>
  </div>
</template>
