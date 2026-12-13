<script setup lang="ts">
import EvaluationMark from './EvaluationMark.vue'

defineProps<{ ok: boolean }>()
</script>

<template>
  <span class="inline-flex items-center gap-1.5" :class="ok ? 'text-pass-ink' : 'font-semibold text-fail-ink'">
    <EvaluationMark :tone="ok ? 'passed' : 'failed'" />
    {{ ok ? 'Passed' : 'Under' }}
  </span>
</template>
