<script setup lang="ts">
import { computed } from 'vue'
import { type Span, wordSide } from '../chain/tree'
import { duration } from '../format'
import { RUN_STATUS } from '../runs/names'
import { monoClass } from '../style'
import type { ChainRow } from '../types'
import ChainMark from './ChainMark.vue'

/** A run's bar on the chain's axis, with the time it was played; a run that was not played is its mark alone. */
const props = defineProps<{ row: ChainRow; span: Span | null; intervals: number; track: number }>()

const percent = (part: number): string => `${part * 100}%`

const colour = computed(() => {
  if (props.span?.open) {
    return 'bg-[repeating-linear-gradient(135deg,var(--color-line-strong)_0_6px,var(--color-grid)_6px_12px)]'
  }

  const ended = props.row.expired ? '' : props.row.status

  return ended === RUN_STATUS.done ? 'bg-pass' : ended === RUN_STATUS.failed ? 'bg-fail' : 'bg-line-strong'
})

/** The word beside the bar: the status of a run that goes on, else the time it was played. */
const label = computed(() => {
  const { span, row } = props

  if (span === null || span.mark) {
    return null
  }

  const words = span.open ? row.status : duration(row.duration_ms)

  if (words === '') {
    return null
  }

  const before = { words, class: 'mr-[7px]', style: { right: percent(1 - span.from) } }
  const after = { words, class: 'ml-[7px]', style: { left: percent(span.to) } }
  const inside = { words, class: 'ml-1 rounded bg-surface px-1', style: { left: percent(span.from) } }

  return { before, after, inside }[wordSide(span, words, props.track)]
})
</script>

<template>
  <span
    aria-hidden="true"
    data-part="track"
    class="relative hidden min-w-0 flex-1 border-r border-line bg-[linear-gradient(to_right,var(--color-line)_1px,transparent_1px)] @min-[1040px]/chain:block"
    :style="{ backgroundSize: `${percent(1 / intervals)} 100%` }"
  >
    <span v-if="span?.mark" class="absolute top-[calc(50%-8px)] -ml-2" :style="{ left: percent(span.from) }"><ChainMark :status="row.status" :expired="row.expired" /></span>
    <template v-else-if="span">
      <span class="absolute top-[calc(50%-6px)] h-3 min-w-0.5 rounded" :class="colour" :style="{ left: percent(span.from), width: percent(span.to - span.from) }"></span>
      <span v-if="label" class="absolute top-[calc(50%-9px)] whitespace-nowrap leading-[18px] text-muted" :class="[monoClass, label.class]" :style="label.style">{{ label.words }}</span>
    </template>
  </span>
</template>
