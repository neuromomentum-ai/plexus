<script setup lang="ts">
import { ref } from 'vue'
import { addressCodeClass } from '../style'
import { TOKEN } from '../tokens'
import CopyLine from './CopyLine.vue'

/**
 * An address of the application that others call, with its copy button and what a caller sends it; `method` stands
 * before it and is not copied. With no address, `off` says why none answers.
 */
defineProps<{ address: string | null; off?: string | null; method?: string; words: string }>()

const block = ref<HTMLElement | null>(null)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <p class="m-0 font-semibold">The address</p>
    <p v-if="address === null" class="m-0 max-w-[80ch] text-warn-ink">{{ off }}</p>
    <template v-else>
      <code :class="addressCodeClass">{{ method === undefined ? '' : `${method} ` }}<span ref="block">{{ address }}</span></code>
      <CopyLine :label="TOKEN.copyAddress" :text="address" :block="block" />
      <p class="m-0 max-w-[80ch] text-muted">{{ words }}</p>
    </template>
  </div>
</template>
