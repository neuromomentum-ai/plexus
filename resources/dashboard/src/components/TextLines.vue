<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue'
import { foldLines, VALUE } from '../output'
import { codeBlockClass, scrolledTextClass, wrapClass } from '../style'
import ShowMore from './ShowMore.vue'

const LINES = 20

/**
 * The text of a value, folded to its first 20 lines unless `whole`: one paragraph, or where `laid` the block of a laid
 * out text, which `label` names once it scrolls.
 */
const props = defineProps<{ text: string; laid?: boolean; whole?: boolean; label: string }>()

const all = ref(false)
const fold = computed(() => foldLines(props.text, LINES))
const folded = computed(() => !props.whole && fold.value.folded)
const shown = computed(() => (folded.value && !all.value ? fold.value.shown : props.text))
/** Only the opened block scrolls, so it alone is a focusable group. */
const scrolls = computed(() => folded.value && all.value)

const block = useTemplateRef<HTMLElement>('block')
/** The element that shows the text, while it holds it whole. */
defineExpose({ block: computed(() => (shown.value === props.text ? block.value : null)) })
</script>

<template>
  <div class="flex min-w-0 flex-col items-start gap-1.5">
    <!-- Text, never markup. Folded it is twenty lines and never scrolls; opened past twenty it scrolls, so a keyboard reaches it. -->
    <pre
      v-if="laid"
      ref="block"
      :role="scrolls ? 'group' : undefined"
      :aria-label="scrolls ? label : undefined"
      :tabindex="scrolls ? 0 : undefined"
      :class="[codeBlockClass, scrolls ? scrolledTextClass : '']"
    >{{ shown }}</pre>
    <p v-else ref="block" class="m-0 w-full whitespace-pre-wrap" :class="wrapClass">{{ shown }}</p>
    <ShowMore v-if="folded" :open="all" :more="VALUE.showAllLines(fold.total)" @press="all = !all" />
  </div>
</template>
