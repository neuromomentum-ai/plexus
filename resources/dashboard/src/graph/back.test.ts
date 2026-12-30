import { describe, expect, it } from 'vitest'
import { BACK_CLEAR, BACK_GAP, BACK_LANE, BACK_OUT, backBelow, backGap, backPath, backRoom, backSegments, goesBack, lanes, liveBoxes, type Box } from './back'

const box = (x: number, y = 0, width = 240, height = 56) => ({ x, y, width, height })

describe('goesBack', () => {
  it('is a connection to a card that does not stand wholly to the right of the one it leaves', () => {
    expect(goesBack(box(800), box(500))).toBe(true)
    expect(goesBack(box(500), box(500, 200))).toBe(true)
    expect(goesBack(box(500), box(739))).toBe(true)
  })

  it('is not one to a card wholly to the right', () => {
    expect(goesBack(box(500), box(740))).toBe(false)
    expect(goesBack(box(500), box(900, -300))).toBe(false)
  })
})

describe('backBelow', () => {
  it('runs a gap under the lower of the two cards', () => {
    expect(backBelow(box(800, 0), box(500, 20), [])).toBe(76 + BACK_GAP)
  })

  it('runs under a card between them on their row too', () => {
    expect(backBelow(box(1100, 0), box(500, 0), [box(800, 10, 240, 120)])).toBe(130 + BACK_GAP)
  })

  it('pays no mind to a card off their span, or wholly above or below their row', () => {
    const others = [box(2000, 0, 240, 400), box(800, 300, 240, 56), box(800, -400, 240, 56)]

    expect(backBelow(box(1100, 0), box(500, 0), others)).toBe(56 + BACK_GAP)
  })

  it('runs the gap it is given under them', () => {
    expect(backBelow(box(800, 0), box(500, 20), [], 88)).toBe(76 + 88)
  })

  it('counts a card that reaches into the span only where the line goes out', () => {
    expect(backBelow(box(800, 0), box(500, 0), [box(800 + 240 + BACK_OUT - 1, 0, 240, 90)])).toBe(90 + BACK_GAP)
    expect(backBelow(box(800, 0), box(500, 0), [box(800 + 240 + BACK_OUT + 1, 0, 240, 90)])).toBe(56 + BACK_GAP)
  })
})

describe('backBelow, lower down', () => {
  it('runs under a card or a line lower down that the run back would cross', () => {
    const line = box(600, 56 + BACK_GAP - 10, 240, 52)

    expect(backBelow(box(800, 0), box(500, 0), [line])).toBe(line.y + line.height + BACK_GAP)
  })

  it('goes on under the next it would then cross, and stops at the first clear height', () => {
    const first = box(600, 56 + BACK_GAP - 10, 240, 52)
    const second = box(700, first.y + first.height + BACK_GAP, 100, 20)

    expect(backBelow(box(800, 0), box(500, 0), [second, first])).toBe(second.y + second.height + BACK_GAP)
  })

  it('pays no mind to one clear of the run back by more than its label needs', () => {
    expect(backBelow(box(800, 0), box(500, 0), [box(600, 56 + BACK_GAP + BACK_CLEAR + 1, 240, 52)])).toBe(56 + BACK_GAP)
    expect(backBelow(box(800, 0), box(500, 0), [box(2000, 56 + BACK_GAP - 10, 240, 52)])).toBe(56 + BACK_GAP)
  })
})

describe('lanes', () => {
  it('gives each connection back a lane of its own where its span meets the span of one before it', () => {
    const spans = [
      [box(800), box(500)],
      [box(800), box(200)],
      [box(2000), box(1700)],
      [box(1100), box(500)],
    ] as const

    expect(lanes(spans.map(([from, to]) => ({ from, to })))).toEqual([0, 1, 0, 2])
  })

  it('gives the narrower of two the lower lane, so that the wider goes round it and no line crosses another', () => {
    expect(lanes([{ from: box(600), to: box(0) }, { from: box(300), to: box(0) }])).toEqual([1, 0])
  })
})

describe('backBelow, in a lane', () => {
  it('counts a card that only the longer way out of its lane reaches', () => {
    const other = box(800 + 240 + BACK_OUT + BACK_LANE - 1, 0, 240, 90)

    expect(backBelow(box(800, 0), box(500, 0), [other], BACK_GAP, 0)).toBe(56 + BACK_GAP)
    expect(backBelow(box(800, 0), box(500, 0), [other], BACK_GAP, 1)).toBe(90 + BACK_GAP)
  })
})

describe('the lanes of one pair of cards', () => {
  const heights = (map: boolean, others: Box[] = []) =>
    [0, 1, 2, 3].map((lane) => backBelow(box(800), box(500), others, backGap(lane, map), lane))
  const apart = (all: number[]) => all.slice(1).map((below, i) => below - all[i]!)

  // Fails without: runs back as far apart as a port's name is high, on the map and on the canvas.
  it.each([[true, 30], [false, 16]])('keep room for the name on each (map: %s)', (map, room) => {
    expect(apart(heights(map))).toEqual([room, room, room])
  })

  // Fails without: every lane led round a box that the first of them meets; the outer ones would run where the first does.
  it('stay as far apart under a box in their way', () => {
    const [first, ...rest] = heights(true, [box(500, 57, 240, 30)])

    expect(first).toBe(87 + BACK_GAP)
    expect(apart([first!, ...rest])).toEqual([30, 30, 30])
  })
})

describe('backRoom', () => {
  // Fails without: the view fitted to the foot of the name, and to a lane's ends as far out as the lane takes them alone.
  it('holds the name, and the two ends of a line in a lane further out', () => {
    expect(backRoom(box(800), box(500), 100, 0)).toEqual([{ x: 770, y: 128 }])
    expect(backRoom(box(800), box(500), 100, 3).map(({ x }) => x)).toEqual([770, 500 - 3 * BACK_LANE, 1040 + 3 * BACK_LANE])
  })
})

describe('backSegments', () => {
  it('is the five straight pieces of the line, each as a box of no thickness', () => {
    expect(backSegments(1040, 28, 500, 28, 120, 0)).toEqual([
      { x: 1040, y: 28, width: 24, height: 0 },
      { x: 1064, y: 28, width: 0, height: 92 },
      { x: 476, y: 120, width: 588, height: 0 },
      { x: 476, y: 28, width: 0, height: 92 },
      { x: 476, y: 28, width: 24, height: 0 },
    ])
  })
})

describe('backPath', () => {
  it('goes out to the right, down, back along under the cards, and in from the left', () => {
    const { path, labelX, labelY } = backPath(1040, 28, 500, 28, 120)

    expect(path).toBe('M1040 28H1052Q1064 28 1064 40V108Q1064 120 1052 120H488Q476 120 476 108V40Q476 28 488 28H500')
    expect(labelX).toBe(770)
    expect(labelY).toBe(120)
  })

  it('goes out and in further by its lane', () => {
    const { path, labelX } = backPath(1040, 28, 500, 28, 120, 1)

    expect(path).toBe(`M1040 28H${1064 + BACK_LANE - 12}Q${1064 + BACK_LANE} 28 ${1064 + BACK_LANE} 40V108Q${1064 + BACK_LANE} 120 ${1064 + BACK_LANE - 12} 120H${476 - BACK_LANE + 12}Q${476 - BACK_LANE} 120 ${476 - BACK_LANE} 108V40Q${476 - BACK_LANE} 28 ${476 - BACK_LANE + 12} 28H500`)
    expect(labelX).toBe(770)
  })

  it('makes a corner smaller where its drop is shorter than two of them', () => {
    const { path } = backPath(100, 100, 0, 110, 115)

    expect(path).toBe('M100 100H116.5Q124 100 124 107.5V107.5Q124 115 116.5 115H-21.5Q-24 115 -24 112.5V112.5Q-24 110 -21.5 110H0')
  })
})

describe('liveBoxes', () => {
  it('is each node as it stands now, by id: where Vue Flow draws it and its measured size, not its stored place', () => {
    // Fails without: `computedPosition` and `dimensions` read in back.ts's `liveBoxes` (a node being dragged has moved
    // only in `computedPosition`; its `position` is where it was dropped last).
    const nodes = [
      { id: 'a', type: 'card', position: { x: 0, y: 0 }, computedPosition: { x: 10, y: 20, z: 0 }, dimensions: { width: 240, height: 56 } },
      { id: 'started:a', type: 'started', position: { x: 0, y: 0 }, computedPosition: { x: 300, y: 40, z: 0 }, dimensions: { width: 120, height: 30 } },
    ]

    expect([...liveBoxes(nodes)]).toEqual([
      ['a', { x: 10, y: 20, width: 240, height: 56 }],
      ['started:a', { x: 300, y: 40, width: 120, height: 30 }],
    ])
  })

  it('leaves out the nodes of the map that keep room for the lines', () => {
    // Fails without: the `node.type !== 'room'` filter in back.ts's `liveBoxes` (a line would run under the room kept
    // for another line, and the map would grow with each drawing).
    const nodes = [
      { id: 'a', type: 'card', computedPosition: { x: 0, y: 0 }, dimensions: { width: 240, height: 56 } },
      { id: 'room:0', type: 'room', computedPosition: { x: 400, y: 200 }, dimensions: { width: 1, height: 1 } },
    ]

    expect([...liveBoxes(nodes).keys()]).toEqual(['a'])
  })
})
