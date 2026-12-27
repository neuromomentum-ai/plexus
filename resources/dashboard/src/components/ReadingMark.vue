<script setup lang="ts">
import PlexusMark from './PlexusMark.vue'
</script>

<template>
  <!-- The words give the row their baseline, so they stand where they stand without the mark. -->
  <span class="inline-flex items-center gap-2">
    <PlexusMark moving :size="16" />
    <span class="self-baseline"><slot /></span>
  </span>
</template>
