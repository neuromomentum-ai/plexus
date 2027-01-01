import { describe, expect, it } from 'vitest'
import { BACK_GAP, backBelow, backSegments } from './back'
import { CARD_WIDTH, cardSize } from './shape'
import type { GraphNode } from './shape'
import { cardPlaces, EDGE_ROOM, edgeBoxes, STARTED_GAP, STARTED_HEIGHT, startedPlace } from './started'

const box = (x: number, y: number, width = CARD_WIDTH, height = 100) => ({ x, y, width, height })
/** The trigger's card, with room above and below it. */
const trigger = box(0, 400)

describe('where the line stands beside a trigger card', () => {
  it('is above the card, its bottom the gap over the card and its left the card\'s, when nothing is near', () => {
    expect(startedPlace(trigger, [], [])).toEqual({ x: 0, y: 400 - STARTED_GAP - STARTED_HEIGHT })
  })

  it('is below the card when a card stands right above it, within the gap', () => {
    const above = box(0, 400 - STARTED_GAP - STARTED_HEIGHT - 80 + 1, CARD_WIDTH, 80)

    expect(startedPlace(trigger, [above], [])).toEqual({ x: 0, y: 500 + STARTED_GAP })
  })

  it('is nowhere when cards stand above and below', () => {
    const above = box(0, 400 - STARTED_GAP - STARTED_HEIGHT - 80 + 1, CARD_WIDTH, 80)
    const below = box(0, 500 + STARTED_GAP + STARTED_HEIGHT, CARD_WIDTH, 80)

    expect(startedPlace(trigger, [above, below], [])).toBeNull()
  })

  it('is below the card when a connection from its port to a card up and to the right crosses the place above', () => {
    // From the card's right edge, at its port's row, up to a card whose header is 300 px higher.
    const edge = box(CARD_WIDTH - EDGE_ROOM, 100, 400, 360)

    expect(startedPlace(trigger, [], [edge])).toEqual({ x: 0, y: 500 + STARTED_GAP })
  })

  it('is above the card when the trigger\'s own connection leads to a card level with it, its box starting at the card\'s right edge', () => {
    const edge = box(CARD_WIDTH, 400, 200, 60)

    expect(startedPlace(trigger, [box(CARD_WIDTH + 100, 400)], [edge])).toEqual({ x: 0, y: 400 - STARTED_GAP - STARTED_HEIGHT })
  })

  it('has a place beside a trigger whose own connection, as the connection boxes make it, leads to a card on its right', () => {
    const nodes = [node('start', ['out']), node('next', ['out'])]
    const edges = edgeBoxes(nodes, [{ from: 'start', port: 'out', to: 'next' }], { start: { x: 0, y: 400 }, next: { x: 320, y: 400 } })

    expect(startedPlace(trigger, [box(320, 400)], edges)).toEqual({ x: 0, y: 400 - STARTED_GAP - STARTED_HEIGHT })
  })

  it('does not grow a place by the gap against a connection: its box carries the room of its own', () => {
    // The place is 336..388; the connection's box starts 4 px under it, inside the gap only.
    const edge = box(100, 388 + 4, 300, 100)

    expect(startedPlace(trigger, [], [edge])).toEqual({ x: 0, y: 400 - STARTED_GAP - STARTED_HEIGHT })
  })

  it('counts a box that touches a card\'s edge exactly as free', () => {
    // The place above is 336..388 and, grown by the gap, 324..400: a card ending at 324 only touches it.
    const touching = box(0, 324 - 80, CARD_WIDTH, 80)

    expect(startedPlace(trigger, [touching], [])).toEqual({ x: 0, y: 400 - STARTED_GAP - STARTED_HEIGHT })
  })

  it('counts a card one pixel into the grown box as covered', () => {
    const into = box(0, 325 - 80, CARD_WIDTH, 80)

    expect(startedPlace(trigger, [into], [])?.y).toBe(500 + STARTED_GAP)
  })

  it('counts a card to the side as in the way only when the grown box reaches it', () => {
    const near = box(CARD_WIDTH + STARTED_GAP - 1, 340, CARD_WIDTH, 48)
    const far = box(CARD_WIDTH + STARTED_GAP, 340, CARD_WIDTH, 48)

    expect(startedPlace(trigger, [near], [])?.y).toBe(500 + STARTED_GAP)
    expect(startedPlace(trigger, [far], [])?.y).toBe(400 - STARTED_GAP - STARTED_HEIGHT)
  })
})

const node = (id: string, ports: string[], model = false): GraphNode => ({
  id, type: 'agent', known: true, trigger: null, calls_model: model, ports, config: model ? { model: 'm' } : {},
})

describe('the boxes of the connections', () => {
  it('is the box of the two ends of each, grown by the room on every side', () => {
    const nodes = [node('a', ['yes', 'no']), node('b', ['out']), node('c', ['out'], true)]
    const edges = [
      { from: 'a', port: 'no', to: 'b' },
      { from: 'b', port: 'out', to: 'c' },
    ]
    const at = { a: { x: 0, y: 0 }, b: { x: 400, y: 100 }, c: { x: 800, y: 0 } }

    // A card's port rows start at 1 + 38 + 8 = 47, under its lines of 24 each (an agent has two); a row is 24 high.
    const aNo = 47 + 48 + 24 + 12
    const bOut = 100 + 47 + 48 + 12
    const bHeader = 100 + 1 + (38 - 1) / 2
    const cHeader = 0 + 1 + (38 - 1) / 2
    const first = { x: 240 - EDGE_ROOM, y: Math.min(aNo, bHeader) - EDGE_ROOM, width: 400 - 240 + 2 * EDGE_ROOM, height: Math.abs(bHeader - aNo) + 2 * EDGE_ROOM }
    const second = { x: 640 - EDGE_ROOM, y: Math.min(bOut, cHeader) - EDGE_ROOM, width: 800 - 640 + 2 * EDGE_ROOM, height: Math.abs(bOut - cHeader) + 2 * EDGE_ROOM }

    expect(edgeBoxes(nodes, edges, at)).toEqual([first, second])
  })

  it('gives a connection back the boxes of its pieces but the run back, which goes under the line, each grown by the room', () => {
    const nodes = [node('a', ['out']), node('b', ['out'])]
    const at = { a: { x: 400, y: 0 }, b: { x: 0, y: 0 } }
    const height = cardSize(nodes[0]!).height
    const below = backBelow({ x: 400, y: 0, width: 240, height }, { x: 0, y: 0, width: 240, height }, [], BACK_GAP, 0)
    const pieces = backSegments(640, 47 + 48 + 12, 0, 1 + (38 - 1) / 2, below, 0)

    expect(edgeBoxes(nodes, [{ from: 'a', port: 'out', to: 'b' }], at)).toEqual(
      pieces.filter((_, i) => i !== 2).map((piece) => ({ x: piece.x - EDGE_ROOM, y: piece.y - EDGE_ROOM, width: piece.width + 2 * EDGE_ROOM, height: piece.height + 2 * EDGE_ROOM })),
    )
  })

  it('leaves out a connection whose end or port is not there', () => {
    const nodes = [node('a', ['out']), node('b', ['out'])]

    expect(edgeBoxes(nodes, [{ from: 'a', port: 'gone', to: 'b' }, { from: 'a', port: 'out', to: 'nowhere' }], { a: { x: 0, y: 0 }, b: { x: 300, y: 0 } })).toEqual([])
  })
})

describe('the places of the cards after a drag', () => {
  it('are whole numbers, and the line beside a trigger, which is no card, has none', () => {
    const nodes = [
      { id: 'start', type: 'card', position: { x: 10.4, y: 20.6 } },
      { id: 'started:start', type: 'started', position: { x: 10.4, y: -43.6 } },
      { id: 'reply', type: 'card', position: { x: 400.5, y: 0 } },
    ]

    expect(cardPlaces(nodes)).toEqual({ start: { x: 10, y: 21 }, reply: { x: 401, y: 0 } })
  })
})
