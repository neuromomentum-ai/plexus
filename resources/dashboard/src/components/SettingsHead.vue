<script setup lang="ts">
import { pageLinkClass } from '../style'

/** The head of a page whose settings are changed in place: its heading, its lead in the slot and the link to the changes. */
defineProps<{ heading: string; changes: string }>()
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-3 max-sm:flex-col max-sm:items-start max-sm:gap-2">
    <div class="flex min-w-0 flex-col gap-1.5">
      <h1 class="m-0 text-2xl font-bold leading-8 max-sm:text-[22px] max-sm:leading-[30px]">{{ heading }}</h1>
      <slot />
    </div>
    <RouterLink :to="{ name: 'settings-history' }" :class="pageLinkClass">{{ changes }}</RouterLink>
  </div>
</template>
