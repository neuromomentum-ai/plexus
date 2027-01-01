import { describe, expect, it } from 'vitest'
import type { GraphEdge, GraphNode } from '../types'
import { boxesOf, middleOf, missing, place, placeAdded, shown, tidy } from './place'
import { cardSize, drawable, type Positions } from './shape'
import { link, node } from './testing'

/** decide.json's graph as `GET versions/{id}` answers it. */
const decide: { nodes: GraphNode[]; edges: GraphEdge[] } = {
  nodes: [
    node('answered', [], { type: 'output', config: { text: '{{ nodes.decide.structured.text }}' } }),
    node('decide', ['out'], { calls_model: true, config: { instructions: 'Decide.', knowledge: ['site'] } }),
    node('declined', [], { type: 'output', config: { text: 'I cannot help with that.' } }),
    node('route', ['declined', 'else'], { type: 'condition' }),
    node('start', ['out'], { type: 'trigger.chat', trigger: true }),
  ],
  edges: [link('decide', 'route'), link('route', 'declined', 'declined'), link('route', 'answered', 'else'), link('start', 'decide')],
}

/** No two cards intersect, and at least 16 px lie between any two. */
function overlaps(nodes: GraphNode[], positions: Positions, ignore: string[] = []): string[] {
  const found: string[] = []
  const shown = nodes.filter((n) => !ignore.includes(n.id))

  for (const [i, a] of shown.entries()) {
    for (const b of shown.slice(i + 1)) {
      const pa = positions[a.id]!
      const pb = positions[b.id]!
      const sa = cardSize(a)
      const sb = cardSize(b)
      const apart =
        pa.x + sa.width + 16 <= pb.x || pb.x + sb.width + 16 <= pa.x || pa.y + sa.height + 16 <= pb.y || pb.y + sb.height + 16 <= pa.y

      if (!apart) {
        found.push(`${a.id} and ${b.id}`)
      }
    }
  }

  return found
}

function shuffled<T>(items: T[]): T[] {
  return [...items].reverse().sort((a, b) => (JSON.stringify(a).length % 3) - (JSON.stringify(b).length % 3))
}

/** Sixty nodes: three chains of twenty, each chain's end leading to the next one's start, the last back to the first. */
function sixty(): { nodes: GraphNode[]; edges: GraphEdge[] } {
  const nodes: GraphNode[] = []
  const edges: GraphEdge[] = []

  for (const chain of ['a', 'b', 'c']) {
    for (let i = 0; i < 20; i++) {
      const id = `${chain}${String(i).padStart(2, '0')}`
      nodes.push(node(id, i % 7 === 3 ? ['yes', 'no', 'else'] : ['out'], { trigger: id === 'a00' }))

      if (i > 0) {
        edges.push(link(`${chain}${String(i - 1).padStart(2, '0')}`, id, i % 7 === 4 ? 'no' : 'out'))
      }
    }
  }

  edges.push(link('a19', 'b00'), link('b19', 'c00'), link('c19', 'a00'))

  return { nodes, edges }
}

describe('place, with nothing placed', () => {
  const positions = place(decide.nodes, decide.edges, {})

  it('gives every node of decide.json a finite position, in whole numbers', () => {
    expect(Object.keys(positions).sort()).toEqual(['answered', 'decide', 'declined', 'route', 'start'])

    for (const position of Object.values(positions)) {
      expect(Number.isInteger(position.x)).toBe(true)
      expect(Number.isInteger(position.y)).toBe(true)
    }
  })

  it('lets no two cards overlap', () => {
    expect(overlaps(decide.nodes, positions)).toEqual([])
  })

  it('puts the trigger leftmost', () => {
    const others = decide.nodes.filter((n) => n.id !== 'start').map((n) => positions[n.id]!.x)

    expect(positions.start!.x).toBeLessThan(Math.min(...others))
  })

  it('makes every edge of an acyclic graph go to the right', () => {
    for (const e of decide.edges) {
      expect(positions[e.to]!.x, `${e.from} to ${e.to}`).toBeGreaterThan(positions[e.from]!.x)
    }
  })

  it('puts the trigger leftmost even when the ranks alone would not', () => {
    const nodes = [node('a'), node('b'), node('c'), node('d'), node('t', ['out'], { trigger: true })]
    const edges = [link('b', 'c'), link('c', 'd'), link('d', 'a'), link('t', 'a')]
    const placed = place(nodes, edges, {})
    const others = ['a', 'b', 'c', 'd'].map((id) => placed[id]!.x)

    expect(placed.t!.x).toBeLessThan(Math.min(...others))
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('gives the same result for the nodes and edges in another order', () => {
    expect(place(shuffled(decide.nodes), shuffled(decide.edges), {})).toEqual(positions)
  })

  it('places a graph of one node, and an empty graph', () => {
    const one = place([node('only')], [], {})

    expect(Object.keys(one)).toEqual(['only'])
    expect(Number.isFinite(one.only!.x) && Number.isFinite(one.only!.y)).toBe(true)
    expect(place([], [], {})).toEqual({})
  })

  it('places a node with an edge to itself', () => {
    const nodes = [node('a'), node('b')]
    const placed = place(nodes, [link('a', 'a'), link('a', 'b')], {})

    expect(Object.keys(placed).sort()).toEqual(['a', 'b'])
    expect(placed.b!.x).toBeGreaterThan(placed.a!.x)
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('places a node the edges do not reach', () => {
    const nodes = [...decide.nodes, node('alone')]
    const placed = place(nodes, decide.edges, {})

    expect(Number.isFinite(placed.alone!.x) && Number.isFinite(placed.alone!.y)).toBe(true)
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('places sixty nodes with a cycle without overlap, in under a second, and twice the same', () => {
    const { nodes, edges } = sixty()
    const started = performance.now()
    const placed = place(nodes, edges, {})
    const took = performance.now() - started

    expect(Object.keys(placed)).toHaveLength(60)
    expect(overlaps(nodes, placed)).toEqual([])
    expect(took).toBeLessThan(1000)
    expect(place(shuffled(nodes), shuffled(edges), {})).toEqual(placed)
  })
})

describe('place, with some placed', () => {
  it('returns a placed node exactly as given, and puts a new node between two placed ones right of its predecessor', () => {
    const nodes = [node('a'), node('b'), node('c')]
    const given = { a: { x: 40.5, y: 120.25 }, c: { x: 320, y: 120 } }
    const placed = place(nodes, [link('a', 'b'), link('b', 'c')], given)

    expect(placed.a).toEqual({ x: 40.5, y: 120.25 })
    expect(placed.c).toEqual({ x: 320, y: 120 })
    expect(placed.b!.x).toBeGreaterThan(40.5 + 240)
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('puts a new node whose only neighbour is its successor to the left of it', () => {
    const nodes = [node('a'), node('b')]
    const placed = place(nodes, [link('a', 'b')], { b: { x: 600, y: 200 } })

    expect(placed.b).toEqual({ x: 600, y: 200 })
    expect(placed.a!.x + 240).toBeLessThan(600)
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('never moves two nodes the reader put on top of each other', () => {
    const nodes = [node('a'), node('b'), node('c')]
    const given = { a: { x: 100, y: 100 }, b: { x: 110, y: 105 } }
    const placed = place(nodes, [link('a', 'c'), link('b', 'c')], given)

    expect(placed.a).toEqual({ x: 100, y: 100 })
    expect(placed.b).toEqual({ x: 110, y: 105 })
    expect(overlaps(nodes, placed, ['b'])).toEqual([])
    expect(overlaps(nodes, placed, ['a'])).toEqual([])
  })

  it('counts NaN, a string or a missing y as not placed, and missing names them', () => {
    const nodes = [node('a'), node('b'), node('c'), node('d')]
    const edges = [link('a', 'b'), link('b', 'c'), link('c', 'd')]
    const given = { a: { x: 0, y: 0 }, b: { x: Number.NaN, y: 10 }, c: { x: '400', y: 10 }, d: { x: 900 } }

    expect(missing(nodes, given)).toEqual(['b', 'c', 'd'])

    const placed = place(nodes, edges, given)

    expect(placed.a).toEqual({ x: 0, y: 0 })

    for (const id of ['b', 'c', 'd']) {
      expect(Number.isFinite(placed[id]!.x) && Number.isFinite(placed[id]!.y), id).toBe(true)
    }

    expect(overlaps(nodes, placed)).toEqual([])
    expect(missing(nodes, placed)).toEqual([])
  })

  it('names nothing missing when every node is placed, and ignores a position of no node', () => {
    expect(missing([node('a')], { a: { x: 1, y: 2 }, ghost: { x: 0, y: 0 } })).toEqual([])
    expect(place([node('a')], [], { a: { x: 1, y: 2 }, ghost: { x: 0, y: 0 } })).toEqual({ a: { x: 1, y: 2 } })
  })

  it('lays out nodes with no placed neighbour under the rest', () => {
    const nodes = [node('a'), node('b'), node('x'), node('y'), node('z')]
    const placed = place(nodes, [link('a', 'b'), link('x', 'y')], { a: { x: 0, y: 0 }, b: { x: 400, y: 300 } })
    const bottom = 300 + cardSize(node('b')).height

    for (const id of ['x', 'y', 'z']) {
      expect(placed[id]!.y, id).toBeGreaterThan(bottom)
    }

    expect(placed.y!.x).toBeGreaterThan(placed.x!.x)
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('gives the same result for the nodes and edges in another order', () => {
    const nodes = [...decide.nodes, node('alone')]
    const given = { decide: { x: 480, y: 120 }, start: { x: 40, y: 120 } }

    expect(place(shuffled(nodes), shuffled(decide.edges), given)).toEqual(place(nodes, decide.edges, given))
  })

  it('places a cycle around a placed node without looping', () => {
    const nodes = [node('a'), node('b'), node('c')]
    const placed = place(nodes, [link('a', 'b'), link('b', 'c'), link('c', 'a'), link('b', 'b')], { a: { x: 0, y: 0 } })

    expect(Object.keys(placed).sort()).toEqual(['a', 'b', 'c'])
    expect(overlaps(nodes, placed)).toEqual([])
  })

  it('places sixty nodes with a cycle, a few of them placed, without overlap', () => {
    const { nodes, edges } = sixty()
    const placed = place(nodes, edges, { a00: { x: 0, y: 0 }, b10: { x: 2000, y: 400 }, c05: { x: 900, y: -300 } })

    expect(Object.keys(placed)).toHaveLength(60)
    expect(overlaps(nodes, placed)).toEqual([])
  })
})

describe('place, by the cards as they are drawn', () => {
  /** p and q list one port, but their edges leave by three: each is drawn with three port rows. */
  const nodes = [node('r'), node('p'), node('q'), node('x', [])]
  const edges = [link('r', 'p'), link('r', 'q'), ...['p', 'q'].flatMap((id) => [link(id, 'x'), link(id, 'x', 'late'), link(id, 'x', 'stale')])]
  const drawn = drawable({ nodes, edges }).nodes

  it('measures a node by the ports its edges leave by', () => {
    expect(cardSize(drawn.find((n) => n.id === 'p')!).height).toBe(56 + 2 * 24 + 3 * 24)
  })

  it('stacks two such nodes beside a placed one without overlap by their drawn size', () => {
    const placed = place(nodes, edges, { r: { x: 0, y: 0 } })

    expect(placed.p!.x).toBe(placed.q!.x)
    expect(overlaps(drawn, placed)).toEqual([])
  })

  it('lays them out without overlap by their drawn size when nothing is placed', () => {
    expect(overlaps(drawn, tidy(nodes, edges))).toEqual([])
  })

  it('names the same nodes missing', () => {
    expect(missing(nodes, { r: { x: 0, y: 0 } })).toEqual(['p', 'q', 'x'])
  })
})

describe('tidy', () => {
  it('is place with no positions', () => {
    expect(tidy(decide.nodes, decide.edges)).toEqual(place(decide.nodes, decide.edges, {}))
  })
})

describe('placeAdded', () => {
  /** A new node's card: no ports yet, so one row. */
  const size = { width: 240, height: 80 }
  const rect = (x: number, y: number, height = 80) => ({ x, y, width: 240, height })
  const centre = { x: 1000, y: 1000 }

  it('puts the card right of the chosen node by one column of the grid, at its height', () => {
    expect(placeAdded(size, [rect(100, 40, 128)], rect(100, 40, 128), centre)).toEqual({ x: 100 + 240 + 80, y: 40 })
  })

  it('with none chosen, puts the card\'s middle at the middle of what the drawing shows, in whole pixels', () => {
    expect(placeAdded(size, [rect(0, 0)], null, centre)).toEqual({ x: 1000 - 120, y: 1000 - 40 })
    expect(placeAdded(size, [], null, { x: 10.6, y: -0.4 })).toEqual({ x: -109, y: -40 })
  })

  it('moves the card down a row of the grid at a time while it would overlap another card, or come nearer than the gap', () => {
    const chosen = rect(0, 0)
    // In the way at the first place (0), at the first row down (112: the card's 80 and the gap's 32) and the second (224).
    const others = [chosen, rect(320, 0), rect(330, 120, 100)]
    const at = placeAdded(size, others, chosen, centre)

    expect(at).toEqual({ x: 320, y: 3 * 112 })
    for (const other of others) {
      const apart = at.x + 240 + 32 <= other.x || other.x + other.width + 32 <= at.x || at.y + 80 + 32 <= other.y || other.y + other.height + 32 <= at.y
      expect(apart, JSON.stringify(other)).toBe(true)
    }
  })

  it('keeps the place when the cards around are a gap away or further', () => {
    const chosen = rect(0, 0)

    expect(placeAdded(size, [chosen, rect(320, 80 + 32)], chosen, centre)).toEqual({ x: 320, y: 0 })
    expect(placeAdded(size, [chosen, rect(320 + 240 + 32, 0)], chosen, centre)).toEqual({ x: 320, y: 0 })
  })

  it('with none chosen and a card already at the middle, moves down a row at a time until clear of it', () => {
    // The card at the middle spans 940..1060 down; the new card would span 960..1040, then 1072..1152 (still within
    // the gap of 1060), then 1184..1264, clear.
    const taken = { x: 880, y: 940, width: 240, height: 120 }

    expect(placeAdded(size, [taken], null, centre)).toEqual({ x: 880, y: 960 + 2 * 112 })
  })

  it('with a node chosen whose place to the right is taken twice over, moves down past both', () => {
    const chosen = rect(0, 0)
    const right = [rect(320, 0), rect(320, 112)]

    expect(placeAdded(size, [chosen, ...right], chosen, centre)).toEqual({ x: 320, y: 2 * 112 })
  })

  it('is not stopped by a card that is not finite', () => {
    expect(placeAdded(size, [{ x: Number.NaN, y: 0, width: 240, height: 80 }], null, centre)).toEqual({ x: 880, y: 960 })
  })
})

const card = (id: string, type: string, config: Record<string, unknown>, ports: string[]): GraphNode => node(id, ports, { type, config })
const tall = card('publish', 'approval', { question: 'Publish this?' }, ['approved', 'rejected', 'expired'])
const low = card('notify', 'tool', { tool: 'send_message' }, ['out'])
const last = card('archive', 'tool', { tool: 'archive' }, ['out'])

describe('shown', () => {
  // Fails without: shown(), which moves the lower of two cards that stand closer than 16 px down until 32 px are between them.
  it('shows the lower card moved down, and the next one after it', () => {
    const stored = { publish: { x: 0, y: 0 }, notify: { x: 0, y: 120 }, archive: { x: 0, y: 240 } }

    expect([cardSize(tall).height, cardSize(low).height]).toEqual([176, 104])
    expect(shown([tall, low, last], stored)).toEqual({ publish: { x: 0, y: 0 }, notify: { x: 0, y: 208 }, archive: { x: 0, y: 344 } })
    expect(stored.notify).toEqual({ x: 0, y: 120 })
  })

  // Fails without: a card 16 px or more under another, or beside it, left where it is stored.
  it('leaves cards that are clear of each other, and gives no place to a card that has none', () => {
    const stored = { publish: { x: 0, y: 0 }, notify: { x: 0, y: 192 }, archive: { x: 400, y: 20 } }

    expect(shown([tall, low, last], stored)).toEqual(stored)
    expect(shown([tall, low], { publish: { x: 0, y: 0 } })).toEqual({ publish: { x: 0, y: 0 } })
  })

  // Fails without: an arrangement that needs no pushing after it.
  it('pushes nothing after Tidy up', () => {
    const tidied = tidy(decide.nodes, decide.edges)

    expect(shown(drawable(decide).nodes, tidied)).toEqual(tidied)
  })

  // Fails without: the box of each placed card, and the middle of some.
  it('boxes the placed cards and finds their middle', () => {
    const boxes = boxesOf([tall, low], { publish: { x: 10, y: 20 } })

    expect([...boxes]).toEqual([['publish', { x: 10, y: 20, width: 240, height: 176 }]])
    expect(middleOf([...boxes.values()])).toEqual({ x: 130, y: 108 })
    expect(middleOf([])).toEqual({ x: 0, y: 0 })
  })
})

describe('shown, from the top down', () => {
  // Fails without: the cards sorted by their stored places, whatever order they come in.
  it('moves the lower card though it comes first', () => {
    const stored = { publish: { x: 0, y: 0 }, notify: { x: 0, y: 120 } }

    expect(shown([low, tall], stored)).toEqual({ publish: { x: 0, y: 0 }, notify: { x: 0, y: 208 } })
  })

  // Fails without: 16 px as the least space between two cards shown.
  it('moves a card that stands 15 px under another', () => {
    expect(shown([tall, low], { publish: { x: 0, y: 0 }, notify: { x: 0, y: 191 } }).notify).toEqual({ x: 0, y: 208 })
  })
})
