<script setup lang="ts">
import { BaseEdge } from '@vue-flow/core'
import { computed, ref } from 'vue'
import { onFontsLoaded } from '../fonts'
import { backBelow, backPath, type Box } from '../graph/back'

/**
 * A connection back (graph/back.ts), drawn around what stands in its way, with its port's name on the run back. Its
 * height is reckoned from the nodes as they stand now (`boxes`, a getter called in `below`, so the edge is redrawn only
 * when its height changes); while one end or the other has no box, it runs back at the height stored with it.
 */
const props = defineProps<{
  id: string
  source: string
  target: string
  sourceX: number
  sourceY: number
  targetX: number
  targetY: number
  data: { port: string; map: boolean; lane: number; gap: number; extra: Box[]; below: number }
  boxes: () => ReadonlyMap<string, Box>
}>()

const below = computed(() => {
  const boxes = props.boxes()
  const from = boxes.get(props.source)
  const to = boxes.get(props.target)

  if (from === undefined || to === undefined) {
    return props.data.below
  }

  const others: Box[] = []

  for (const [id, box] of boxes) {
    if (id !== props.source && id !== props.target) {
      others.push(box)
    }
  }

  others.push(...props.data.extra)

  return backBelow(from, to, others, props.data.gap, props.data.lane)
})

const drawn = computed(() => backPath(props.sourceX, props.sourceY, props.targetX, props.targetY, below.value, props.data.lane))

/** Vue Flow measures a name when it draws it and not again, so the edge is made anew for each load of web fonts. */
const loads = ref(0)
onFontsLoaded(() => (loads.value += 1))
</script>

<template>
  <!-- Vue Flow draws a label only where both its numbers are true: a name standing at 0 is moved by a hair. -->
  <BaseEdge
    :key="loads"
    :id="id"
    :path="drawn.path"
    :label="data.port"
    :label-x="drawn.labelX || 0.01"
    :label-y="drawn.labelY || 0.01"
    :label-show-bg="true"
    :label-bg-padding="data.map ? [10, 4] : [4, 1]"
    :label-bg-border-radius="data.map ? 6 : 3"
    :label-style="{ fontSize: data.map ? '20px' : '11px' }"
  />
</template>
