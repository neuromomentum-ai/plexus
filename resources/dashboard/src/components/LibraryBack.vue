<script setup lang="ts">
/** The way back to the library from a library form that is blocked: one link, in words of its own. */
defineProps<{ to: string; text: string }>()
</script>

<template>
  <p class="m-0">
    <RouterLink :to="to" class="text-ink underline">{{ text }}</RouterLink>
  </p>
</template>
