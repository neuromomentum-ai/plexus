<script setup lang="ts">
import { headingClass } from '../style'

defineProps<{ headingId: string; heading: string; line: string; quiet?: boolean }>()
</script>

<template>
  <!-- The head of a box of a flow's page: its heading, a line under it, and beside them the way in the box gives. -->
  <div class="flex flex-wrap items-center gap-3">
    <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1">
      <h2 :id="headingId" :class="headingClass">{{ heading }}</h2>
      <p class="m-0 max-w-[80ch]" :class="quiet ? 'text-muted' : ''">{{ line }}</p>
    </div>
    <slot />
  </div>
</template>
