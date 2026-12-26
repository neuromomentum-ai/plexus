<script setup lang="ts">
import { computed } from 'vue'
import { jsonOf } from '../../plain'
import type { GraphNode } from '../../types'
import { entryForm } from '../../values/entry'
import { pieceText } from '../../values/given'
import { wrapClass } from '../../style'
import ValueTextRead from './ValueTextRead.vue'

/** An entry of a sub-flow's `input`, read only: a text with its values, a value of the run as its piece, any other, an empty text too, as it is stored. `inherit` takes the text's size from around it. */
const props = defineProps<{ entry: unknown; node: GraphNode; inherit?: boolean }>()

const form = computed(() => entryForm(props.entry))
const text = computed(() => (props.entry === '' ? null : typeof props.entry === 'string' ? props.entry : form.value?.form === 'path' && typeof form.value.held === 'string' ? pieceText(form.value.held) : null))
const stored = computed(() => (form.value?.form === 'value' ? form.value.held : props.entry))
</script>

<template>
  <span v-if="text !== null" :class="inherit ? undefined : 'text-[13px] leading-[18px]'"><ValueTextRead :text="text" :node="node" /></span>
  <code v-else class="font-mono text-[12px] leading-5 text-muted" :class="wrapClass">{{ jsonOf(stored) }}</code>
</template>
