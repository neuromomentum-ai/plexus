<script setup lang="ts">
import type { Reply } from '../output'
import JsonBlock from './JsonBlock.vue'
import OutputFields from './OutputFields.vue'

/** A reply: its text, drawn by the slot, or the sentence in its place, then what is shown whole and the other fields. */
defineProps<{ reply: Reply }>()
defineSlots<{ default(props: { text: string }): unknown }>()
</script>

<template>
  <slot v-if="reply.text !== null" :text="reply.text" />
  <p v-else-if="reply.said" class="m-0 text-muted">{{ reply.said }}</p>
  <JsonBlock v-if="reply.whole !== null" :value="reply.whole" />
  <OutputFields :fields="reply.fields" />
</template>
