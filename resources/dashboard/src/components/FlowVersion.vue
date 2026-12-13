<script setup lang="ts">
import VersionHash from './VersionHash.vue'

defineProps<{ flow: { name: string }; version: { number: number; hash: string | null } }>()
</script>

<template>
  {{ flow.name }}, version {{ version.number }}
  <VersionHash :hash="version.hash" />
</template>
