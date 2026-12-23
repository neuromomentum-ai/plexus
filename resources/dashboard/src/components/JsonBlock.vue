<script setup lang="ts">
import { computed } from 'vue'
import { cut, prettyJson } from '../json'

const LIMIT = 2000

/** `whole` shows the value uncut in a block that scrolls and takes focus, named by `label`. */
const props = defineProps<{ value: unknown; whole?: boolean; label?: string }>()

/** Whether a cut text is shown whole: the block's own, or the caller's where it is bound. */
const all = defineModel<boolean>('all', { default: false })
const cutResult = computed(() => cut(props.value, LIMIT))
// Text in a <pre>, never markup: what a run stored is data and is shown as it is.
const text = computed(() => prettyJson(all.value || props.whole ? props.value : cutResult.value.value))
</script>

<template>
  <div class="flex flex-col items-start gap-1.5">
    <pre
      :tabindex="whole ? 0 : undefined"
      :role="whole ? 'region' : undefined"
      :aria-label="whole ? label : undefined"
      :class="whole ? 'max-h-[60vh] overflow-auto' : ''"
      class="m-0 w-full whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 font-mono text-[13px] leading-5"
    >{{ text }}</pre>
    <button
      v-if="cutResult.cut && !whole"
      type="button"
      class="h-7 cursor-pointer rounded-lg border border-line-strong bg-surface px-2.5 font-medium text-ink"
      @click="all = !all"
    >
      {{ all ? 'Show less' : 'Show all' }}
    </button>
  </div>
</template>
