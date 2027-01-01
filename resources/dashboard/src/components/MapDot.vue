<script setup lang="ts">
import { Handle, Position } from '@vue-flow/core'
import { MARK_CLASS, type StepMark } from '../graph/marks'
import { CARD_WIDTH } from '../graph/shape'
import { chipTop, MAP_HEIGHT } from '../graph/under'
import { underCardClass } from '../style'
import MapCount from './MapCount.vue'
import TriangleMark from './TriangleMark.vue'
import WaitMark from './WaitMark.vue'

/** The dot of a step on a map, with a run's marks on it. */
defineProps<{
  id: string
  /** What the run shown says of the step; null where no run is shown. */
  mark: StepMark | null
  /** Whether the run shown lights a route: a step off it is muted. */
  routed: boolean
  chosen: boolean
}>()
</script>

<template>
  <div
    class="relative box-border flex cursor-pointer items-center gap-2 rounded-[14px] border-solid px-4 font-mono"
    :class="[
      mark?.waits
        ? 'border-warn-ink text-ink'
        : !routed
          ? 'border-card-line text-ink'
          : mark?.played
            ? mark.earlier
              ? [MARK_CLASS.earlier, 'text-ink/60']
              : [MARK_CLASS.played, 'text-ink']
            : 'border-line-strong text-muted',
      mark?.atWork ? MARK_CLASS.atWork : 'bg-surface',
      chosen && !mark?.waits ? 'shadow-[0_0_0_6px_var(--color-accent),0_0_0_18px_var(--color-ring-tint)]' : '',
    ]"
    :style="{
      width: `${CARD_WIDTH}px`,
      height: `${MAP_HEIGHT}px`,
      borderWidth: mark?.waits || (routed && mark?.played) ? '6px' : '3px',
      fontSize: '24px',
    }"
  >
    <!-- The node at work: a halo that pulses (still, with reduced motion) and a chip under it that counts its
         time. The node a run waits at: a halo that stands still, which a ring of the chosen would cover, and a
         chip that says for what. -->
    <TriangleMark v-if="mark?.failed" :size="34" :drawing="14" class="pointer-events-none absolute -left-px bottom-full mb-[25px] fill-none stroke-fail-ink stroke-[1.3] [stroke-linecap:round] [stroke-linejoin:round]" />
    <span v-if="mark?.chip != null" class="pointer-events-none absolute -z-10 rounded-[30px]" :class="mark.waits ? ['-inset-6', MARK_CLASS.waitHalo] : ['-inset-[22px]', MARK_CLASS.halo]"></span>
    <Handle type="target" :position="Position.Left" :connectable="false" />
    <span class="min-w-0 truncate whitespace-nowrap leading-[32px]">{{ id }}</span>
    <WaitMark v-if="mark?.waits" :size="26" class="ml-auto" />
    <MapCount v-if="mark != null && mark.visits !== null" :said="mark.visits" :waits="mark.waits" />
    <Handle type="source" :position="Position.Right" :connectable="false" />
    <span
      v-if="mark?.chip != null"
      :class="[underCardClass, 'leading-[34px]', mark.waits ? MARK_CLASS.waitChip : MARK_CLASS.chip]"
      :style="{ marginTop: `${chipTop(mark.waits)}px` }"
    >{{ mark.chip }}</span>
  </div>
</template>
