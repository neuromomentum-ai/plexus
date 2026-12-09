import { BACK_GAP, BACK_LANE, backBelow, backSegments, goesBack, lanes } from './back'
import type { Box } from './opening'
import { CARD_BASE, CARD_BORDER, CARD_HEADER, CARD_LINE, CARD_PORT_ROW, CARD_PORTS_PADDING, CARD_WIDTH, cardLine, cardSize } from './shape'
import type { GraphEdge, GraphNode, Positions } from './shape'

/** The line beside a trigger's card: as wide as the card, and this high. */
export const STARTED_HEIGHT = 52
/** The room kept between the line and what stands near it. */
export const STARTED_GAP = 12
/** What a connection's box is grown by on every side: a bound of the curve Vue Flow draws between its two ends. */
export const EDGE_ROOM = 24

/** Whether two boxes share an area: boxes that only touch do not. */
function crosses(a: Box, b: Box): boolean {
  return a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height
}

/**
 * The boxes of each connection, grown by `EDGE_ROOM` on every side. A curve is the one box of its two ends (the source
 * card's right edge at its port's row, the target card's left edge at its header's middle, as `NodeCard` places its
 * handles); a connection back (graph/back.ts) is four of its five straight pieces, as the drawing runs it under the
 * cards, in the lane it is given there: its run back is left out, since it goes under whatever stands in its way. A connection whose end or port is not there is not drawn, and has none. `nodes` are the
 * nodes as `drawable()` gives them.
 */
export function edgeBoxes(nodes: GraphNode[], edges: GraphEdge[], positions: Positions): Box[] {
  const byId = new Map(nodes.map((node) => [node.id, node]))
  const cards = new Map(nodes.flatMap((node) => (positions[node.id] === undefined ? [] : [[node.id, { ...positions[node.id]!, width: CARD_WIDTH, height: cardSize(node).height }] as const])))
  const drawn = edges.flatMap((edge) => {
    const from = byId.get(edge.from)
    const row = from === undefined ? -1 : from.ports.indexOf(edge.port)
    const start = cards.get(edge.from)
    const end = cards.get(edge.to)

    return from === undefined || !byId.has(edge.to) || row < 0 || start === undefined || end === undefined ? [] : [{ edge, from, row, start, end, back: goesBack(start, end) }]
  })
  const backs = drawn.filter((one) => one.back)
  const given = new Map(lanes(backs.map(({ start, end }) => ({ from: start, to: end }))).map((lane, i) => [backs[i]!, lane]))
  const grown = (box: Box): Box => ({ x: box.x - EDGE_ROOM, y: box.y - EDGE_ROOM, width: box.width + 2 * EDGE_ROOM, height: box.height + 2 * EDGE_ROOM })

  return drawn.flatMap((one): Box[] => {
    const { edge, from, row, start, end } = one
    const x1 = start.x + CARD_WIDTH
    const y1 = start.y + CARD_BASE - CARD_PORTS_PADDING + (cardLine(from) === null ? 0 : CARD_LINE) + row * CARD_PORT_ROW + CARD_PORT_ROW / 2 - CARD_BORDER
    const x2 = end.x
    const y2 = end.y + CARD_BORDER + (CARD_HEADER - 1) / 2
    const lane = given.get(one)

    if (lane !== undefined) {
      const others = [...cards].filter(([id]) => id !== edge.from && id !== edge.to).map(([, card]) => card)
      const below = backBelow(start, end, others, BACK_GAP + lane * BACK_LANE, lane)

      // The run back (the third piece) is left out: it goes under whatever stands there, the line beside a trigger too.
      return backSegments(x1, y1, x2, y2, below, lane)
        .filter((_, piece) => piece !== 2)
        .map(grown)
    }

    return [grown({ x: Math.min(x1, x2), y: Math.min(y1, y2), width: Math.abs(x2 - x1), height: Math.abs(y2 - y1) })]
  })
}

/**
 * Where the line beside a trigger's card stands: above the card (its bottom `STARTED_GAP` over the card's top, its left the
 * card's), else below it (its top `STARTED_GAP` under the card's bottom), else nowhere. A place is free when its box, grown
 * by `STARTED_GAP`, crosses no other card's box, and the box itself crosses no connection's box; touching an edge counts as
 * free. A connection's box already carries `EDGE_ROOM` on every side: grown by the gap as well, the box of the trigger's own
 * connection, which leaves from the card's right edge, would reach over the card's corner, and a line would have no place
 * beside a trigger that has a connection. `cards` are the other cards, `edges` the boxes of the connections (`edgeBoxes()`).
 */
export function startedPlace(card: Box, cards: Box[], edges: Box[]): { x: number; y: number } | null {
  const free = (place: { x: number; y: number }): boolean => {
    const box = { ...place, width: CARD_WIDTH, height: STARTED_HEIGHT }
    const grown = { x: place.x - STARTED_GAP, y: place.y - STARTED_GAP, width: CARD_WIDTH + 2 * STARTED_GAP, height: STARTED_HEIGHT + 2 * STARTED_GAP }

    return !cards.some((other) => crosses(grown, other)) && !edges.some((other) => crosses(box, other))
  }

  const above = { x: card.x, y: card.y - STARTED_GAP - STARTED_HEIGHT }
  const below = { x: card.x, y: card.y + card.height + STARTED_GAP }

  return free(above) ? above : free(below) ? below : null
}

/**
 * The places of the cards after a drag, each as whole numbers. The line beside a trigger is a node of the drawing's own, of
 * another type, and has no place of the graph's: it is left out, so that none is saved or kept for it.
 */
export function cardPlaces(nodes: { id: string; type?: string; position: { x: number; y: number } }[]): Positions {
  return Object.fromEntries(nodes.filter((node) => node.type === 'card').map((node) => [node.id, { x: Math.round(node.position.x), y: Math.round(node.position.y) }]))
}
