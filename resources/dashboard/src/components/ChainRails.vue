<script setup lang="ts">
import ChainMark from './ChainMark.vue'

/** The lines at the left of a row of the tree: those that pass beside it, the one it hangs from, and its mark. */
defineProps<{ level: number; rails: boolean[]; last: boolean; parent: boolean; status: string; expired?: boolean }>()

const line = 'absolute left-[9px] border-l-[1.5px] border-grid'
</script>

<template>
  <span aria-hidden="true" class="flex flex-none items-stretch">
    <span v-for="(passes, at) in rails" :key="at" class="relative w-3.5 @min-[1040px]/chain:w-6">
      <span v-if="passes" :class="line" class="inset-y-0"></span>
    </span>
    <span v-if="level > 0" class="relative w-3.5 @min-[1040px]/chain:w-6">
      <span v-if="!last" :class="line" class="inset-y-0"></span>
      <span :class="line" class="top-0 h-[19px] w-1.5 rounded-bl-[9px] border-b-[1.5px] @min-[1040px]/chain:h-1/2 @min-[1040px]/chain:w-4"></span>
    </span>
    <span class="relative flex w-5 justify-center pt-[11px] @min-[1040px]/chain:items-center @min-[1040px]/chain:pt-0">
      <span v-if="parent" :class="line" class="bottom-0 top-[19px] @min-[1040px]/chain:top-1/2"></span>
      <span class="relative h-4"><ChainMark :status="status" :expired="expired" /></span>
    </span>
  </span>
</template>
