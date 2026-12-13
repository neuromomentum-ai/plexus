<script setup lang="ts">
import { TONE_INK, type Verdict } from '../evaluation'
import EvaluationMark from './EvaluationMark.vue'

defineProps<{ result: { words: string; tone: Verdict['tone'] } }>()
</script>

<template>
  <span class="inline-flex items-center gap-[7px] font-medium" :class="TONE_INK[result.tone]">
    <EvaluationMark :tone="result.tone" />
    {{ result.words }}
  </span>
</template>
