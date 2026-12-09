<script setup lang="ts">
import { Handle, Position } from '@vue-flow/core'
import { computed } from 'vue'
import { count } from '../format'
import { dropOn } from '../graph/connectTarget'
import { CARD_BORDER, CARD_HEADER, CARD_LINE, CARD_PORT_ROW, CARD_PORTS_PADDING, CARD_WIDTH, cardLine, cardSize, handleId, typeWords } from '../graph/shape'
import type { GraphNode } from '../types'

/**
 * `chosen`: the node is among the page's choice, of one node or of several; its card is ringed. `nodeOf`: the drawing's node
 * of an id, so that a dragged port knows what the card under the pointer is. `refused`: a port is dragged over the card and
 * cannot be connected to it; the card is greyed, its edge dashed, and the sign of refusal stands where the line would end.
 * `dragged`: the handle id of this card's port being dragged, else null; its handle is filled and its name set in the accent.
 */
const props = defineProps<{
  node: GraphNode
  chosen: boolean
  lit: boolean
  connectable: boolean
  nodeOf: (id: string) => GraphNode | undefined
  focused?: boolean
  refused?: boolean
  dragged?: string | null
}>()

/**
 * A port dragged and let go on a trigger, or on its own card, connects nothing (dropOn()). This is the handle's own check,
 * used where a drag starts; a check on the whole flow would also be applied to every stored edge, and so refuse to draw one
 * that leads to a trigger or to its own node.
 */
function takes(connection: { source: string; target: string }): boolean {
  const target = props.nodeOf(connection.target)

  return target !== undefined && dropOn(connection.source, target) === 'valid'
}

/** Every part's height is fixed here from the constants `place()` measures cards by. */
const size = computed(() => cardSize(props.node))
const line = computed(() => cardLine(props.node))
const words = computed(() => typeWords(props.node.type))
const problemCount = computed(() => props.node.problems?.length ?? 0)
const ring = computed(() =>
  props.chosen
    ? '0 0 0 2px var(--color-accent), 0 0 0 6px var(--color-ring-tint)'
    : props.lit
      ? '0 0 0 2px var(--color-accent)'
      : 'var(--shadow-card)',
)
</script>

<template>
  <!-- Stored text is interpolated only: the id, type, model and ports never become markup, a class or a style. -->
  <div
    class="relative box-border flex flex-col rounded-lg text-ink"
    :class="refused ? 'plexus-refused border-dashed border-edge bg-badge' : node.known ? 'border-solid border-card-line bg-surface' : 'border-dashed border-muted bg-surface'"
    :style="{ width: `${CARD_WIDTH}px`, height: `${size.height}px`, borderWidth: `${CARD_BORDER}px`, boxShadow: ring, outline: focused ? '2px solid var(--color-ink)' : undefined, outlineOffset: focused ? '6px' : undefined }"
  >
    <!-- The card's own, level with the middle of the header (its padding box, under the bottom border). While a port is dragged
         the stylesheet stretches it over the whole card, so a drop anywhere on the card finds it (styles.css). -->
    <Handle
      type="target"
      :position="Position.Left"
      :connectable="connectable"
      :connectable-start="false"
      :style="{ top: `${(CARD_HEADER - 1) / 2}px`, '--plexus-end-y': `${(CARD_HEADER - 1) / 2}px` }"
    />
    <!-- The sign of refusal, a circle struck through, over the card's own handle. It takes no pointer events: the handle under
         it is what a dragged port is let go on. -->
    <svg
      v-if="refused"
      aria-hidden="true"
      width="20"
      height="20"
      viewBox="0 0 20 20"
      class="plexus-refused-sign pointer-events-none absolute -left-2.5 z-[2] fill-surface stroke-ink stroke-[1.6]"
      :style="{ top: `${(CARD_HEADER - 1) / 2 - 10}px` }"
    >
      <circle cx="10" cy="10" r="8" />
      <path d="M4.6 15.4L15.4 4.6" />
    </svg>
    <!-- Refused, the header keeps 14 px on its left, so the sign stands clear of the id, and the id and its mark are muted. -->
    <div class="box-border flex flex-none items-center gap-2 border-b border-line pr-[9px]" :class="refused ? 'pl-[14px]' : 'pl-[9px]'" :style="{ height: `${CARD_HEADER}px` }">
      <svg v-if="node.calls_model === true" aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="flex-none">
        <circle cx="5" cy="5" r="4.5" :class="refused ? 'fill-muted' : 'fill-accent'" />
      </svg>
      <span class="min-w-0 truncate whitespace-nowrap font-mono text-[13px] font-medium leading-5" :class="refused ? 'text-muted' : undefined" :title="node.id">{{ node.id }}{{ " " }}</span>
      <!-- A triangle with a bar and the count in words, never a colour alone. It is in the header row, so the card's height
           does not change, and it never shrinks: a long id is what truncates. -->
      <span v-if="problemCount > 0" class="flex flex-none items-center gap-1 whitespace-nowrap text-xs font-medium leading-4 text-fail-ink">
        <svg aria-hidden="true" width="12" height="12" viewBox="0 0 14 14" class="flex-none fill-none stroke-fail-ink stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
          <path d="M7 1.5L13 12.5H1Z" />
          <path d="M7 5.5v3.2M7 10.6v.1" />
        </svg>
        {{ count(problemCount, 'problem', 'problems') }}{{ " " }}
      </span>
      <span class="ml-auto min-w-0 max-w-[45%] flex-none truncate whitespace-nowrap text-xs leading-4 text-muted" :title="words">{{ words }}{{ " " }}</span>
      <span v-if="node.calls_model === true" class="sr-only">calls a model{{ " " }}</span>
    </div>
    <div
      v-if="line !== null"
      class="box-border flex-none truncate whitespace-nowrap px-[9px] text-xs text-muted"
      :style="{ height: `${CARD_LINE}px`, lineHeight: `${CARD_LINE}px` }"
      :title="line"
    >
      {{ line }}
    </div>
    <div class="box-border flex flex-none flex-col" :style="{ paddingTop: `${CARD_PORTS_PADDING}px`, paddingBottom: `${CARD_PORTS_PADDING}px` }">
      <!-- Each port row is the source of its connection: the handle sits on the card's right edge, level with it. -->
      <div v-for="(port, i) in node.ports" :key="i" class="relative box-border px-3 text-right text-xs" :style="{ height: `${CARD_PORT_ROW}px` }">
        <span
          class="block truncate whitespace-nowrap"
          :class="dragged === handleId(i) ? 'font-semibold text-accent' : undefined"
          :style="{ lineHeight: `${CARD_PORT_ROW}px` }"
          :title="port"
          >{{ port }}{{ " " }}</span
        >
        <Handle
          :id="handleId(i)"
          type="source"
          :position="Position.Right"
          :connectable="connectable"
          :connectable-end="false"
          :is-valid-connection="takes"
          :style="dragged === handleId(i) ? { background: 'var(--color-accent)', borderColor: 'var(--color-accent)' } : undefined"
        />
      </div>
      <div v-if="node.ports.length === 0" class="box-border" :style="{ height: `${CARD_PORT_ROW}px` }" />
    </div>
  </div>
</template>
