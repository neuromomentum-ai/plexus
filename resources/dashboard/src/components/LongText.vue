<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue'
import { onResize } from '../resized'
import { showAll } from '../versions/changes'
import { scrolledTextClass } from '../style'
import ShowMore from './ShowMore.vue'

/**
 * A text folded when it is over `over` characters: cut to `lines` lines of its box, else to its first characters.
 * Cut by lines, it has its button only while they hide something, and while the button has the focus.
 */
const props = defineProps<{
  text: string
  /** A text longer than this many characters is folded. */
  over: number
  /** Folded, the text is shown to this many lines of its box; left out, to its first `over` characters and "…". */
  lines?: number
  /** Names the region the unfolded text scrolls in. */
  label: string
  /** The classes of the box's ground: a side's tint in the changes between versions. */
  ground?: string
  /** No box: the text stands as the short texts around it do. */
  bare?: boolean
}>()

/** Whether a long text is unfolded: the fold's own, or the caller's where it is bound. */
const open = defineModel<boolean>('open', { default: false })

const long = computed(() => props.text.length > props.over)
const clamped = computed(() => long.value && props.lines !== undefined)
const shown = computed(() => (long.value && props.lines === undefined ? `${props.text.slice(0, props.over)}…` : props.text))

const cutBox = useTemplateRef<HTMLElement>('cutBox')
/** Whether the lines hide something; so taken until the box is measured. */
const cut = ref(true)
onResize(
  cutBox,
  () => {
    cut.value = cutBox.value!.scrollHeight > cutBox.value!.clientHeight
  },
  () => props.text,
)
/** Whether the button has the focus, which it would lose by being taken away. */
const focused = ref(false)
const foldable = computed(() => long.value && (!clamped.value || open.value || cut.value || focused.value))

const lined = 'w-full whitespace-pre-wrap break-words'
const box = computed(() => (props.bare ? lined : `${lined} rounded-lg border border-line px-3 py-2.5 text-[13px] leading-5`))
</script>

<template>
  <div class="flex flex-col items-start gap-1.5">
    <!-- Text, never markup, its line breaks kept. Unfolded, it scrolls past twenty lines, so a keyboard reaches it. -->
    <div v-if="long && open" role="group" :aria-label="label" tabindex="0" :class="[scrolledTextClass, box, ground]">{{ text }}</div>
    <div v-else :class="[box, ground]">
      <!-- The lines are cut inside the padding, so no half of a line shows under them. -->
      <div
        ref="cutBox"
        :class="clamped ? 'line-clamp-(--lines)' : ''"
        :style="clamped ? { '--lines': lines } : undefined"
      >{{ shown }}</div>
    </div>
    <ShowMore v-if="foldable" :open="open" :more="showAll(text)" @press="open = !open" @focus="focused = true" @blur="focused = false" />
  </div>
</template>
