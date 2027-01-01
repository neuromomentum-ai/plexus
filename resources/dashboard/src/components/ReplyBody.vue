<script setup lang="ts">
import type { Reply } from '../output'
import OutputFields from './OutputFields.vue'
import ValueView from './ValueView.vue'

/**
 * A reply: its text, or what is shown whole in place of one, or the sentence under `label`; then its other fields. A
 * class put on it falls on the first viewer.
 */
defineOptions({ inheritAttrs: false })
defineProps<{ reply: Reply; label: string }>()
defineSlots<{ name?: (given: { label: string }) => unknown }>()
</script>

<template>
  <ValueView v-bind="$attrs" :value="reply.text ?? reply.whole" :label="label" :empty="reply.said ?? undefined">
    <template v-if="$slots.name" #name="named"><slot name="name" v-bind="named" /></template>
  </ValueView>
  <OutputFields :fields="reply.fields" />
</template>
