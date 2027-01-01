<script setup lang="ts">
import { computed } from 'vue'
import { entriesOf } from '../output'
import { inputOf, NO_TEXT } from '../cases/words'
import OutputFields from './OutputFields.vue'
import ValueView from './ValueView.vue'

/**
 * What a turn gave: its text under `label`, then its other input by key. `empty` is said when the text is empty; by
 * default it points at the input below, or says only that there is no text when nothing else was given.
 */
const props = defineProps<{ turn: { text: string | null; other: unknown }; label: string; empty?: string }>()
defineSlots<{ name?: (given: { label: string }) => unknown }>()

const other = computed(() => entriesOf(props.turn.other))
const given = computed(() => other.value.fields.length > 0 || other.value.whole !== null)
const said = computed(() => props.empty ?? (given.value ? 'No text: only the input below.' : NO_TEXT))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <ValueView :value="turn.text" :label="label" :empty="said">
      <template v-if="$slots.name" #name="named"><slot name="name" v-bind="named" /></template>
    </ValueView>
    <OutputFields :fields="other.fields" :heading="null" :of="inputOf(label)" />
    <ValueView v-if="other.whole !== null" :value="other.whole" :label="inputOf(label)" />
  </div>
</template>
