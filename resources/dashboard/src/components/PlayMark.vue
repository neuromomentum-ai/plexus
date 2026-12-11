<script setup lang="ts">
import { computed } from 'vue'
import { PLAY_MARK, PLAY_RESULT } from '../evaluations/names'
import { markAlt, markShape } from '../play'

const props = defineProps<{ mark: string; result: string; decorative?: boolean }>()

const shape = computed(() => markShape(props.mark))
const alt = computed(() => markAlt(props.mark, props.result))
/** A play that failed outright is the same shape, outlined in red. */
const outlined = computed(() => props.result === PLAY_RESULT.fail && (shape.value === PLAY_MARK.judge || shape.value === PLAY_MARK.check))
</script>

<template>
  <!-- The shape carries the mark and the colour repeats it; the text alternative says it in words. -->
  <svg
    :role="decorative ? undefined : 'img'"
    :aria-label="decorative ? undefined : alt"
    :aria-hidden="decorative ? 'true' : undefined"
    width="16"
    height="16"
    viewBox="0 0 16 16"
    class="flex-none"
  >
    <circle v-if="shape === PLAY_MARK.passed" cx="8" cy="8" r="6" class="fill-pass" />
    <circle v-else-if="shape === PLAY_MARK.overruled" cx="8" cy="8" r="5.5" class="fill-none stroke-pass stroke-[2]" />
    <path
      v-else-if="shape === PLAY_MARK.judge"
      d="M8 2L14.5 13.5H1.5Z"
      stroke-linejoin="round"
      :class="outlined ? 'fill-none stroke-fail stroke-[2]' : 'fill-warn'"
    />
    <rect
      v-else-if="shape === PLAY_MARK.check"
      x="2.5"
      y="2.5"
      width="11"
      height="11"
      rx="1.5"
      :class="outlined ? 'fill-none stroke-fail stroke-[2]' : 'fill-miss'"
    />
    <path
      v-else-if="shape === PLAY_MARK.error"
      d="M3.5 3.5l9 9M12.5 3.5l-9 9"
      class="fill-none stroke-muted stroke-[2]"
      stroke-linecap="round"
    />
    <circle v-else cx="8" cy="8" r="5.5" fill="none" stroke="var(--color-muted)" stroke-width="1.8" stroke-dasharray="3 2.4" />
  </svg>
</template>
