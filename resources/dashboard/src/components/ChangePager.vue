<script setup lang="ts">
import { pageTo } from '../navigation'

/** The newer and older links of a page of changes; nothing is drawn when the one page holds them all. */
defineProps<{
  route: string
  params?: Record<string, string>
  page: number
  next: number | null
  newer: string
  older: string
}>()
</script>

<template>
  <nav v-if="page > 1 || next !== null" aria-label="Pages" class="flex flex-wrap items-center gap-x-4 gap-y-2">
    <RouterLink v-if="page > 1" :to="pageTo(route, params, page - 1)" class="text-ink underline">{{ newer }}</RouterLink>
    <RouterLink v-if="next !== null" :to="pageTo(route, params, next)" class="text-ink underline">{{ older }}</RouterLink>
  </nav>
</template>
