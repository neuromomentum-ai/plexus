<script setup lang="ts">
import { CASES } from '../cases/page'

/** The box that says a flow's stored cases cannot be read here: each fault in a line, then why nothing is saved. */
defineProps<{ problems: string[] }>()
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1 rounded-xl border border-warn-line bg-warn-tint px-5 py-4 text-warn-ink">
    <p v-for="(problem, at) in problems" :key="at" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ problem }}</p>
    <p class="m-0 max-w-[80ch] font-medium">{{ CASES.unreadable }}</p>
  </div>
</template>
