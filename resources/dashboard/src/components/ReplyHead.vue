<script setup lang="ts">
import { subheadClass } from '../style'

/** The heading of a reply: its name, when the run ended where that is said, and under it who wrote the text. */
defineProps<{ tag: 'h2' | 'h3'; label: string; at?: string | null; by: string | null }>()
</script>

<template>
  <div class="flex flex-col gap-0.5">
    <component :is="tag" :class="subheadClass">
      {{ label }}<template v-if="at"> at <span class="font-mono font-medium text-ink">{{ at }}</span></template>
    </component>
    <p v-if="by" class="m-0 text-[13px] text-muted">{{ by }}</p>
  </div>
</template>
