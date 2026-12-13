<script setup lang="ts">
import { computed } from 'vue'
import { cut } from '../json'

const LIMIT = 2000

const props = defineProps<{ value: unknown }>()

/** Whether a cut text is shown whole: the block's own, or the caller's where it is bound. */
const all = defineModel<boolean>('all', { default: false })
const cutResult = computed(() => cut(props.value, LIMIT))
// Text in a <pre>, never markup: what a run stored is data and is shown as it is.
const text = computed(() => JSON.stringify(all.value ? props.value : cutResult.value.value, null, 2) ?? 'null')
</script>

<template>
  <div class="flex flex-col items-start gap-1.5">
    <pre
      class="m-0 w-full whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 font-mono text-[13px] leading-5"
    >{{ text }}</pre>
    <button
      v-if="cutResult.cut"
      type="button"
      class="h-7 cursor-pointer rounded-lg border border-line-strong bg-surface px-2.5 font-medium text-ink"
      @click="all = !all"
    >
      {{ all ? 'Show less' : 'Show all' }}
    </button>
  </div>
</template>
