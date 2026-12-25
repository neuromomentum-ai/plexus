<script setup lang="ts">
/** A line whose sum stands in bold; with no sum, the words alone. */
defineProps<{ line: { before: string; strong: string | null; after: string } }>()
</script>

<template>
  <p class="m-0">{{ line.before }}<b v-if="line.strong !== null" class="font-semibold text-ink">{{ line.strong }}</b>{{ line.after }}</p>
</template>
