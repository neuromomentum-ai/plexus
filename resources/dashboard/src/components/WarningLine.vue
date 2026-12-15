<script setup lang="ts">
/** A warning's mark and its words, the names among them in semibold. `small`: in the smaller type of a list's row. */
defineProps<{ parts: { text: string; strong: boolean }[]; small?: boolean }>()
</script>

<template>
  <p class="m-0 flex items-start text-warn-ink" :class="small ? 'max-w-[60ch] gap-[5px] text-[13px] leading-[18px]' : 'max-w-[80ch] gap-1.5'">
    <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]" :class="small ? 'mt-0.5' : 'mt-[3px]'"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
    <span class="min-w-0 [overflow-wrap:anywhere]"><template v-for="(words, w) in parts" :key="w"><b v-if="words.strong" class="font-semibold">{{ words.text }}</b><template v-else>{{ words.text }}</template></template></span>
  </p>
</template>
