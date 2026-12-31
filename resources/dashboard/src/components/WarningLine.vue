<script setup lang="ts">
import { iconClass, wrapClass } from '../style'
import TriangleMark from './TriangleMark.vue'
/**
 * A warning's mark and its words, the names among them in semibold, or the slot in their place. `small`: in the smaller
 * type of a list's row.
 */
defineProps<{ parts?: { text: string; strong: boolean }[]; small?: boolean }>()
</script>

<template>
  <p class="m-0 flex items-start text-warn-ink" :class="small ? 'max-w-[60ch] gap-[5px] text-[13px] leading-[18px]' : 'max-w-[80ch] gap-1.5'">
    <TriangleMark :size="14" :drawing="16" :class="[iconClass, small ? 'mt-0.5' : 'mt-[3px]']" />
    <span :class="wrapClass"><slot><template v-for="(words, w) in parts" :key="w"><b v-if="words.strong" class="font-semibold">{{ words.text }}</b><template v-else>{{ words.text }}</template></template></slot></span>
  </p>
</template>
