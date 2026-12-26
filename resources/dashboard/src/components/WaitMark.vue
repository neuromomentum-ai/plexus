<script setup lang="ts">
defineProps<{ size: number }>()
</script>

<template>
  <!-- A ring with two bars is a pause: the mark of what waits for an answer, a time or a called run. -->
  <svg aria-hidden="true" :width="size" :height="size" viewBox="0 0 14 14" class="flex-none">
    <circle cx="7" cy="7" r="5.5" class="fill-none stroke-warn-ink stroke-[1.8]" />
    <path d="M5.6 4.9v4.2M8.4 4.9v4.2" class="stroke-warn-ink stroke-[1.6] [stroke-linecap:round]" />
  </svg>
</template>
