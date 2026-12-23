<script setup lang="ts">
import ErrorLine from './ErrorLine.vue'

/** The sentences said of a field, one ErrorLine each, under it. */
defineProps<{ id: string; lines: string[] }>()
</script>

<template>
  <div v-if="lines.length > 0" :id="id" class="flex flex-col gap-1">
    <ErrorLine v-for="(line, at) in lines" :key="at">{{ line }}</ErrorLine>
  </div>
</template>
