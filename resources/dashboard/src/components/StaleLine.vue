<script setup lang="ts">
import { computed } from 'vue'
import { stalePageWords } from '../format'
import type { ResourceState } from '../resource'

/**
 * What a page that reads itself again says when a quiet read failed: when it read what it shows. The page keeps what it
 * showed, and the line goes with the first read that gets an answer. `failedAt` and `readAt` are the page's resource's.
 */
const props = defineProps<{ state: ResourceState; failedAt: Date | null; readAt: Date | null }>()

const stale = computed(() => (props.state === 'ready' && props.failedAt !== null && props.readAt !== null ? stalePageWords(props.readAt) : ''))
</script>

<template>
  <!-- Heard when it comes: the line is there from the start, empty and out of the flow, as the started box's is. -->
  <div aria-live="polite" :class="stale ? 'm-0 max-w-[80ch] text-muted' : 'sr-only'">{{ stale }}</div>
</template>
