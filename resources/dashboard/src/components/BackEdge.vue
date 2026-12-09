<script setup lang="ts">
import { BaseEdge } from '@vue-flow/core'
import { computed } from 'vue'
import { backBelow, backPath, type Box } from '../graph/back'

/**
 * A connection back (graph/back.ts), drawn around what stands in its way, with its port's name on the run back. The
 * height it runs back along is reckoned from the nodes as they stand now (`boxes`, graph/back.ts's liveBoxes, made once
 * by the drawing for all its connections back), so a card being dragged is gone around while it moves: the cards, and on
 * the canvas the lines beside a trigger, and the boxes it is given (the chip under the node at work). The map's own nodes
 * that keep room for the lines are not in the way. While either end has no box, it runs back at the height stored with it.
 *
 * The boxes come through a getter called in `below`, not as a value: so only `below` follows them, and the edge is drawn
 * again only when its height changes, while the drawing's `#edge-back` slot that hands them over follows nothing.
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
</script>

<template>
  <!-- Vue Flow draws a label only where both its numbers are true: a name standing at 0 is moved by a hair. -->
  <BaseEdge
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
