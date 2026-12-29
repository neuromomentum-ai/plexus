<script setup lang="ts">
import { computed } from 'vue'
import { entriesOf } from '../output'
import { NO_TEXT } from '../cases/words'
import JsonBlock from './JsonBlock.vue'
import OutputFields from './OutputFields.vue'

/**
 * What a turn gave: its text, then its other input by key, never raw JSON. `empty` is said when the text is
 * empty; by default it points at the input below, or says only that there is no text when nothing else was given.
 */
const props = defineProps<{ turn: { text: string | null; other: unknown }; empty?: string }>()

const other = computed(() => entriesOf(props.turn.other))
const given = computed(() => other.value.fields.length > 0 || other.value.whole !== null)
const said = computed(() => props.empty ?? (given.value ? 'No text: only the input below.' : NO_TEXT))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <p v-if="turn.text" class="m-0 max-w-[70ch] whitespace-pre-wrap break-words">{{ turn.text }}</p>
    <p v-else class="m-0 text-muted">{{ said }}</p>
    <OutputFields :fields="other.fields" :heading="null" of="the input" />
    <JsonBlock v-if="other.whole !== null" :value="other.whole" />
  </div>
</template>
