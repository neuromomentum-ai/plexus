<script setup lang="ts">
import KeptLine from './KeptLine.vue'
import type { KeptForm } from '../drafts/form'

/** The line of the edits kept for a form, above the form or what stands in its place. */
defineProps<{ form: Pick<KeptForm<unknown>, 'line' | 'resume' | 'discard'> }>()
</script>

<template>
  <KeptLine v-if="form.line.value !== null" :entry="form.line.value.entry" :offer="form.line.value.offer" @continue="form.resume" @discard="form.discard" />
</template>
