<script setup lang="ts">
import { errorClass } from './fields/style'

/** The sentences said of a field, under it, each with the mark that is not the ink alone, as the fences' form draws them. */
defineProps<{ id: string; lines: string[] }>()
</script>

<template>
  <div v-if="lines.length > 0" :id="id" class="flex flex-col gap-1">
    <p v-for="(line, at) in lines" :key="at" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
        <path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" />
      </svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
    </p>
  </div>
</template>
