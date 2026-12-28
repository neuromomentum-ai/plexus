<script setup lang="ts">
import SaidLine from './SaidLine.vue'

/** What a page of one list did last or reads again, and what was refused, with the name `of` the flow it is of. `box` is the refusal's paragraph, for the page to focus. */
defineProps<{ said: string | null; reading?: string | null; alert: string | null; of: string }>()
const box = defineModel<HTMLElement | null>('box', { required: true })
</script>

<template>
  <SaidLine :said="said" :reading="reading" />
  <p v-if="alert" ref="box" role="alert" tabindex="-1" class="m-0 max-w-[80ch] text-[13px] text-fail-ink [overflow-wrap:anywhere]"><b class="font-semibold">{{ of }}:</b> {{ alert }}</p>
</template>
