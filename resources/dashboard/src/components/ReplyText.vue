<script setup lang="ts">
import { computed, ref } from 'vue'
import { foldLines, laidOut } from '../output'
import { figure } from '../format'

/**
 * A reply's text. One that is JSON is laid out, its first twenty lines first, and the text as stored is a click away;
 * any other text is one paragraph, drawn with `paragraphClass`.
 */
const props = defineProps<{ text: string; paragraphClass: string }>()

const LINES = 20

const layout = computed(() => laidOut(props.text))
const fold = computed(() => (layout.value === null ? null : foldLines(layout.value, LINES)))
const all = ref(false)
const stored = ref(false)
/** Only the opened layout scrolls, so it alone is a focusable group. */
const scrolls = computed(() => all.value && fold.value?.folded === true)
</script>

<template>
  <div v-if="layout !== null && fold !== null" class="flex min-w-0 flex-col items-start gap-1.5">
    <template v-if="!stored">
      <p class="m-0 text-[13px] text-muted">The text is JSON; it is shown laid out.</p>
      <!-- Text, never markup. Folded it is twenty lines and never scrolls; opened past twenty it scrolls, so a keyboard reaches it. -->
      <pre
        :role="scrolls ? 'group' : undefined"
        :aria-label="scrolls ? 'The text, laid out' : undefined"
        :tabindex="scrolls ? 0 : undefined"
        :class="scrolls ? 'max-h-[422px] overflow-y-auto' : ''"
        class="m-0 w-full max-w-[100ch] whitespace-pre-wrap break-words rounded-lg border border-line bg-badge px-3 py-2.5 font-mono text-[13px] leading-5"
      >{{ all ? layout : fold.shown }}</pre>
      <button
        v-if="fold.folded"
        type="button"
        :aria-expanded="all"
        class="h-7 cursor-pointer rounded-lg border border-line-strong bg-surface px-2.5 font-medium text-ink"
        @click="all = !all"
      >
        {{ all ? 'Show less' : `Show all ${figure(fold.total)} lines` }}
      </button>
    </template>
    <p v-else :class="[paragraphClass, 'w-full min-w-0']">{{ text }}</p>
    <button
      type="button"
      class="h-7 cursor-pointer rounded-lg border border-line-strong bg-surface px-2.5 font-medium text-ink"
      @click="stored = !stored"
    >
      {{ stored ? 'Show it laid out' : 'Show the text as stored' }}
    </button>
  </div>
  <p v-else :class="paragraphClass">{{ text }}</p>
</template>
