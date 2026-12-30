<script setup lang="ts">
import { computed } from 'vue'
import { emptyQuoted } from '../plain'
import { FOLD, folded, showAll } from '../versions/changes'
import JsonBlock from './JsonBlock.vue'
import { showButtonClass } from '../style'

/**
 * One stored value: a side of a changed setting, or a field of an output or an input. `label` names the block a long
 * value scrolls in; `tone` says which side of a change it is, which the version's heading says in words: the tint only
 * repeats it. A value that is no side of a change is `plain`.
 */
const props = defineProps<{
  value: unknown
  set: boolean
  label: string
  tone: 'was' | 'now' | 'plain'
  /** Whether a short value stands as a block as wide as its row, whose tint has more room above and below. */
  block?: boolean
}>()

/** Whether a long value is unfolded: the value's own, or the caller's where it is bound. */
const open = defineModel<boolean>('open', { default: false })

const as = computed((): 'unset' | 'empty' | 'quotes' | 'text' | 'long' | 'json' => {
  if (!props.set) {
    return 'unset'
  }

  // A stored empty object arrives as [], as an empty list does: neither is told apart, so both are said as "empty".
  if (Array.isArray(props.value) && props.value.length === 0) {
    return 'empty'
  }

  if (props.value === '') {
    return 'quotes'
  }

  if (typeof props.value === 'string') {
    return folded(props.value) ? 'long' : 'text'
  }

  return typeof props.value === 'number' || typeof props.value === 'boolean' ? 'text' : 'json'
})

const text = computed(() => (typeof props.value === 'string' ? props.value : String(props.value)))
const room = computed(() => (props.block ? 'py-1' : 'py-0.5'))
const tint = computed(() => ({ was: 'bg-fail-tint', now: 'bg-pass-tint', plain: 'bg-badge' })[props.tone])
/** A short value is marked struck through on the side compared from, firmer on the side compared to. */
const mark = computed(() => ({ was: 'line-through', now: 'font-medium', plain: '' })[props.tone])
</script>

<template>
  <span v-if="as === 'unset'" class="text-muted">not set</span>
  <span v-else-if="as === 'empty'" class="text-muted">empty</span>
  <span v-else-if="as === 'quotes'" class="rounded-md px-2 font-mono text-[13px]" :class="[room, tint]">{{ emptyQuoted('') }}</span>
  <span v-else-if="as === 'text'" class="whitespace-pre-wrap break-words rounded-md px-2 font-mono text-[13px] [box-decoration-break:clone]" :class="[room, tint, mark]">{{ text }}</span>
  <div v-else-if="as === 'long'" class="flex flex-col items-start gap-1.5">
    <!-- Text, never markup, its line breaks kept. Unfolded, it scrolls past twenty lines, so a keyboard reaches it. -->
    <div
      v-if="open"
      role="group"
      :aria-label="label"
      tabindex="0"
      class="max-h-[422px] w-full overflow-y-auto whitespace-pre-wrap break-words rounded-lg border border-line px-3 py-2.5 text-[13px] leading-5"
      :class="tint"
    >{{ text }}</div>
    <div v-else class="w-full whitespace-pre-wrap break-words rounded-lg border border-line px-3 py-2.5 text-[13px] leading-5" :class="tint">{{ text.slice(0, FOLD) }}…</div>
    <button
      type="button"
      :aria-expanded="open"
      :class="showButtonClass"
      @click="open = !open"
    >
      {{ open ? 'Show less' : showAll(text) }}
    </button>
  </div>
  <JsonBlock v-else v-model:all="open" :value="value" />
</template>
