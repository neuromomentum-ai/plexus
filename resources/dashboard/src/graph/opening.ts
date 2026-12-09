export interface Box {
  x: number
  y: number
  width: number
  height: number
}

/** The share of the cards' width and height a fit leaves free around them: the canvas's own "Fit to view". */
export const FIT_PADDING = 0.1
/** How far from the drawing's left edge the flow's start is put when a canvas opens at 100%. */
export const START_MARGIN = 48

const finite = (box: Box) => [box.x, box.y, box.width, box.height].every(Number.isFinite)

/**
 * The view a canvas opens with when its cards cannot all be read at once: 100%, with the flow's start at the left
 * and half way down, so the cards are as large as they are drawn and the reader begins where a run does. Null when a
 * fit shows every card at 100% anyway, and when there is nothing to go by (no start, no card, no view yet): the
 * caller then fits. A card with no finite place or size is left out.
 */
export function opening(cards: Box[], start: Box | null, view: { width: number; height: number }): { x: number; y: number; zoom: number } | null {
  const placed = cards.filter(finite)

  if (start === null || !finite(start) || placed.length === 0 || !(view.width > 0) || !(view.height > 0)) {
    return null
  }

  const left = Math.min(...placed.map((card) => card.x))
  const top = Math.min(...placed.map((card) => card.y))
  const width = Math.max(...placed.map((card) => card.x + card.width)) - left
  const height = Math.max(...placed.map((card) => card.y + card.height)) - top

  if (width * (1 + FIT_PADDING) <= view.width && height * (1 + FIT_PADDING) <= view.height) {
    return null
  }

  return { x: START_MARGIN - start.x, y: view.height / 2 - (start.y + start.height / 2), zoom: 1 }
}
