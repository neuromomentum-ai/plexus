<script setup lang="ts">
/**
 * What is spent of a budget: a label, the sum (`spent` in bold, then `of`, " of 0.50 USD"), and a bar of `share` percent
 * that a screen reader is told by `name`. `quiet` mutes the label and lets the sum go under it where there is no room.
 */
defineProps<{ label: string; spent: string; of: string; name: string; share: number; reached?: boolean; quiet?: boolean }>()
</script>

<template>
  <div class="flex flex-col gap-1">
    <div class="flex justify-between" :class="quiet ? 'flex-wrap items-baseline gap-x-3' : 'gap-3'">
      <span :class="quiet ? 'text-muted' : ''">{{ label }}</span>
      <span><b class="font-semibold">{{ spent }}</b>{{ of }}</span>
    </div>
    <div role="img" :aria-label="name" class="h-2 rounded bg-line">
      <div class="h-2 rounded" :class="reached ? 'bg-fail' : 'bg-ink'" :style="{ width: `${share}%` }"></div>
    </div>
  </div>
</template>
