<script setup lang="ts">
import { ref } from 'vue'
import { wrapClass } from '../style'

/** The alert line of a dialog, which the focus is moved to; the words are the slot. */
const box = ref<HTMLElement | null>(null)

defineExpose({ focus: (): void => box.value?.focus() })
</script>

<template>
  <div ref="box" role="alert" tabindex="-1" class="text-[13px] text-fail-ink" :class="wrapClass"><slot /></div>
</template>
