<script setup lang="ts">
import { computed } from 'vue'
import { pill } from '../listener'
import type { FlowListener } from '../types'

const props = defineProps<{ mode: FlowListener['mode'] }>()

const state = computed(() => pill(props.mode))
const INK = { warn: 'border-dashed border-warn-ink text-warn-ink', good: 'border-solid border-pass text-pass-ink', muted: 'border-solid border-edge text-muted' }
</script>

<template>
  <span class="whitespace-nowrap rounded-full border px-2 text-[13px]" :class="INK[state.tone]">{{ state.word }}</span>
</template>
