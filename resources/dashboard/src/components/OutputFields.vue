<script setup lang="ts">
import { computed } from 'vue'
import type { Field } from '../output'
import { subheadClass } from '../style'
import ValueView from './ValueView.vue'

/**
 * A reply's fields beside its text, what a flow's output node carries (`kind`, `lang`, a draft's `subject`), each as
 * stored; nothing when there are none. A turn's other input is shown the same way, with no heading of its own, `of`
 * naming whose they are.
 */
const props = withDefaults(defineProps<{ fields: Field[]; heading?: string | null; of?: string }>(), { heading: 'The rest of the output', of: undefined })

const value = computed(() => Object.fromEntries(props.fields.map((field) => [field.key, field.value])))
</script>

<template>
  <ValueView v-if="fields.length > 0" :value="value" :label="(heading ?? of)!">
    <template v-if="heading" #name="{ label }"><h3 :class="subheadClass">{{ label }}</h3></template>
  </ValueView>
</template>
