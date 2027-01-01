import type { Box } from './back'

/** What hangs under a card of a run's map, as the box that a connection back goes under and the view is fitted to. */

/** How far under its card the chip of the node at work stands; where a run waits, clear of the whole halo. */
export const chipTop = (waits: boolean): number => (waits ? 34 : 16)
/** As high as the template's leading makes it. */
const CHIP_HEIGHT = 34
/** How much wider than its card the longest words make it ("waiting for a person"). */
const CHIP_SPARE = 80
/** Where the line of a loop (components/MapCount.vue) begins, half over its card's frame, and how high its pill is. */
const LINE_TOP = -3
const LINE_HEIGHT = 30

const under = (card: Box, top: number, height: number, spare = 0): Box => ({
  x: card.x - spare / 2,
  y: card.y + card.height + top,
  width: card.width + spare,
  height,
})

/** The chip of the node at work or, where the run `waits`, of the one it waits at. */
export const chipUnder = (card: Box, waits: boolean): Box => under(card, chipTop(waits), CHIP_HEIGHT, CHIP_SPARE)

/** The line that says how far a loop came. */
export const lineUnder = (card: Box): Box => under(card, LINE_TOP, LINE_HEIGHT)

/** A node on the map: a card's width, so the map keeps the canvas's arrangement, and a fixed height. */
export const MAP_HEIGHT = 56
