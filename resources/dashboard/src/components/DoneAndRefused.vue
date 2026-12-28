<script setup lang="ts">
/** What a page of one list did last, and what was refused, with the name `of` the flow it is of. `box` is the refusal's paragraph, for the page to focus. */
defineProps<{ said: string | null; alert: string | null; of: string }>()
const box = defineModel<HTMLElement | null>('box', { required: true })
</script>

<template>
  <!-- A live region exists before its text does; while it is empty it leaves the flow and takes no gap of the page. -->
  <p role="status" :class="said ? 'm-0 text-muted [overflow-wrap:anywhere]' : 'sr-only'">{{ said }}</p>
  <p v-if="alert" ref="box" role="alert" tabindex="-1" class="m-0 max-w-[80ch] text-[13px] text-fail-ink [overflow-wrap:anywhere]"><b class="font-semibold">{{ of }}:</b> {{ alert }}</p>
</template>
