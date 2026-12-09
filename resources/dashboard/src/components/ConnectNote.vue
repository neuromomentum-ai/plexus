<script setup lang="ts">
import { computed, onMounted, onUpdated, ref } from 'vue'
import type { Drop } from '../graph/connectTarget'
import { alreadyOver, connectOver, refusedTarget } from '../graph/editWords'

type Point = { x: number; y: number }
type Box = Point & { width: number; height: number }

/**
 * What the pointer shows while a port is dragged, for the eye alone: over a card that takes the port, what letting go would
 * connect, at the line's end; over a card that cannot take it (a trigger, or the port's own card), why letting go there
 * connects nothing, at the card. The status line says what the drag is and how it ended, and the panel's choice is the
 * keyboard's way to connect, so it is hidden from assistive technology; and it takes no pointer events, so that it never
 * stands between the pointer and a card.
 *
 * `drop`: what the card is to the port. `already`: a card that takes the port is the one it already leads to, and the words
 * say so, where they stand, in place of what letting go would connect (it would connect nothing). `by`: the card's box,
 * in the drawing's own pixels. `pointer`: the pointer's point there, or null where it is not known. `room`: the drawing's
 * own size. It is placed whole inside the drawing's box, which clips what overflows it, and never over the pointer's point.
 */
const props = defineProps<{ drop: Drop; already?: boolean; port: string; to: string; by: Box; pointer: Point | null; room: { width: number; height: number } }>()

/** The margin kept inside the drawing's edges, and the gap kept from the card and from the pointer. */
const EDGE = 8
const GAP = 12
/** The widest each grows: the words as a line, the note as a tooltip is. */
const WIDEST = { words: 320, note: 248 }

const valid = computed(() => props.drop === 'valid')

/**
 * The sentence in its pieces, each id apart so that it is set in the mono face. The sentence is editWords.ts's own, said of
 * marks that no id holds and cut at them; the ids are put in as text, never as markup.
 */
const PORT = '\u0000'
const TO = '\u0001'
const pieces = computed(() =>
  (props.drop !== 'valid' ? refusedTarget(props.drop, TO) : props.already === true ? alreadyOver(PORT, TO) : connectOver(PORT, TO))
    .split(/(\u0000|\u0001)/)
    .filter((piece) => piece !== '')
    .map((piece) => (piece === PORT ? { text: props.port, id: true } : piece === TO ? { text: props.to, id: true } : { text: piece, id: false })),
)

const own = ref<HTMLElement | null>(null)
/** Its own size, measured once drawn: it is as wide as its words, up to the widest the drawing leaves it. */
const size = ref({ width: 0, height: 0 })

function measure(): void {
  const element = own.value

  if (element !== null && (element.offsetWidth !== size.value.width || element.offsetHeight !== size.value.height)) {
    size.value = { width: element.offsetWidth, height: element.offsetHeight }
  }
}

onMounted(measure)
onUpdated(measure)

const widest = computed(() => Math.max(0, Math.min(valid.value ? WIDEST.words : WIDEST.note, props.room.width - 2 * EDGE)))

/**
 * Where it stands. The words: over the card, from its left edge, where the line ends; else under it, from the same edge.
 * The note: under the card, about its middle; else over it. Then, for both, beside the pointer: under it and to its right,
 * or over it and to its left. Each place is moved in, in whole pixels, from every edge of the drawing it would cross; the
 * first that is then clear of the pointer's point and was not moved up or down is taken (one moved down from the top edge
 * would stand on the card), else the first clear of the pointer's point, and the first of all where none is.
 */
const place = computed((): Point => {
  const { width, height } = size.value
  const { by, pointer, room } = props
  const x = valid.value ? by.x : by.x + (by.width - width) / 2
  const over = { x, y: by.y - GAP - height }
  const under = { x, y: by.y + by.height + GAP }
  const tries: Point[] = valid.value ? [over, under] : [under, over]

  if (pointer !== null) {
    tries.push({ x: pointer.x + GAP, y: pointer.y + GAP }, { x: pointer.x - GAP - width, y: pointer.y - GAP - height })
  }

  const inside = (at: Point): Point => ({
    x: Math.round(Math.max(EDGE, Math.min(at.x, room.width - EDGE - width))),
    y: Math.round(Math.max(EDGE, Math.min(at.y, room.height - EDGE - height))),
  })
  const clear = (at: Point): boolean =>
    pointer === null || pointer.x < at.x - GAP / 2 || pointer.x > at.x + width + GAP / 2 || pointer.y < at.y - GAP / 2 || pointer.y > at.y + height + GAP / 2
  const placed = tries.map(inside)

  return placed.find((at, i) => clear(at) && at.y === Math.round(tries[i]!.y)) ?? placed.find(clear) ?? placed[0]!
})
</script>

<template>
  <!-- Each on its own ground, so that it reads over a card, a line or the grid alike: the words in the ink of a tooltip, the
       note as the panel's small muted lines are, its id in the ink. Hidden until measured. -->
  <span
    ref="own"
    aria-hidden="true"
    class="pointer-events-none absolute z-20 box-border w-max text-[13px] leading-[18px] [overflow-wrap:anywhere]"
    :class="
      valid
        ? 'plexus-connect-words rounded-md bg-ink px-2 py-1 text-surface'
        : 'plexus-connect-note rounded-lg border border-solid border-line bg-surface px-3 py-2 text-muted shadow-card'
    "
    :style="{ left: `${place.x}px`, top: `${place.y}px`, maxWidth: `${widest}px`, visibility: size.width === 0 ? 'hidden' : undefined }"
    ><template v-for="(piece, i) in pieces" :key="i"
      ><span v-if="piece.id" class="font-mono" :class="valid ? undefined : 'text-ink'">{{ piece.text }}</span
      ><template v-else>{{ piece.text }}</template></template
    ></span
  >
</template>
