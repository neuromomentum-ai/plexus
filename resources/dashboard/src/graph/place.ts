import dagre from '@dagrejs/dagre'
import { cardSize, drawable, type GraphEdge, type GraphNode, type Positions } from './shape'
import { compare, has } from '../plain'

/** Between two ranks, left to right. */
const RANK_GAP = 80
/** Between two cards of one rank, and between a card and one placed below it. */
const NODE_GAP = 32
/** The least space between two cards placed here. */
const CLEAR = 16

interface Rect {
  x: number
  y: number
  width: number
  height: number
}

/** A position counts only with two finite numbers; anything else is a node nobody placed. */
function placedAt(positions: Readonly<Record<string, unknown>>, id: string): { x: number; y: number } | null {
  const value = has(positions, id) ? positions[id] : undefined

  if (typeof value !== 'object' || value === null) {
    return null
  }

  const { x, y } = value as { x?: unknown; y?: unknown }

  return typeof x === 'number' && typeof y === 'number' && Number.isFinite(x) && Number.isFinite(y) ? { x, y } : null
}

export function missing(nodes: readonly GraphNode[], positions: Readonly<Record<string, unknown>>): string[] {
  return nodes
    .filter((node) => placedAt(positions, node.id) === null)
    .map((node) => node.id)
    .sort(compare)
}

/**
 * Where the cards are shown: the stored places, with a card that would stand closer than 16 px under another moved down
 * until 32 px are between them, and so on down. Stores nothing.
 */
export function shown(nodes: readonly GraphNode[], places: Positions): Positions {
  const placed = nodes
    .flatMap((node) => {
      const at = placedAt(places, node.id)

      return at === null ? [] : [{ node, at }]
    })
    .sort((a, b) => a.at.y - b.at.y || a.at.x - b.at.x || compare(a.node.id, b.node.id))
  const rects = new Map<string, Rect>()

  for (const { node, at } of placed) {
    rects.set(node.id, slot(at.x, at.y, cardSize(node), rects))
  }

  return record(placed.map(({ node }) => node), rects)
}

/** The box of each card that has a place, by its id. */
export function boxesOf(nodes: readonly GraphNode[], places: Positions): Map<string, Rect> {
  return new Map(
    nodes.flatMap((node) => {
      const at = placedAt(places, node.id)

      return at === null ? [] : [[node.id, { ...at, ...cardSize(node) }] as const]
    }),
  )
}

/** The middle of some boxes; 0, 0 of none. */
export function middleOf(boxes: readonly Rect[]): { x: number; y: number } {
  if (boxes.length === 0) {
    return { x: 0, y: 0 }
  }

  const left = Math.min(...boxes.map((box) => box.x))
  const top = Math.min(...boxes.map((box) => box.y))
  const right = Math.max(...boxes.map((box) => box.x + box.width))
  const bottom = Math.max(...boxes.map((box) => box.y + box.height))

  return { x: (left + right) / 2, y: (top + bottom) / 2 }
}

export function tidy(nodes: readonly GraphNode[], edges: readonly GraphEdge[]): Positions {
  return place(nodes, edges, {})
}

/**
 * A position for every node: a placed one exactly where it is, never moved; the others by their neighbours, or by
 * dagre when nothing is placed. The same graph gives the same positions whatever order it comes in.
 */
export function place(nodes: readonly GraphNode[], edges: readonly GraphEdge[], positions: Readonly<Record<string, unknown>>): Positions {
  // Measured as drawn: an edge by a port the node does not list adds a row to its card.
  const drawn = drawable({ nodes: [...nodes], edges: [...edges] })
  const sorted = drawn.nodes.sort((a, b) => compare(a.id, b.id))
  const links = drawn.edges.sort((a, b) => compare(a.from, b.from) || compare(a.port, b.port) || compare(a.to, b.to))

  const rects = new Map<string, Rect>()

  for (const node of sorted) {
    const at = placedAt(positions, node.id)

    if (at !== null) {
      rects.set(node.id, { ...at, ...cardSize(node) })
    }
  }

  if (rects.size === 0) {
    return record(sorted, layout(sorted, links, true))
  }

  around(sorted, links, rects)

  const rest = sorted.filter((node) => !rects.has(node.id))

  if (rest.length > 0) {
    const all = [...rects.values()]
    const left = Math.min(...all.map((rect) => rect.x))
    const bottom = Math.max(...all.map((rect) => rect.y + rect.height))
    const laid = layout(rest, links, false)

    for (const node of rest) {
      const at = laid.get(node.id)!
      rects.set(node.id, { x: Math.round(left + at.x), y: Math.round(bottom + RANK_GAP + at.y), ...cardSize(node) })
    }
  }

  return record(sorted, rects)
}

/**
 * Where a node just added goes, as a top-left corner in whole pixels: right of the chosen node by one grid column, or with
 * the card's middle at `centre` when none is chosen. While it would overlap or come nearer another card than the gap, it
 * moves down a grid row. A card with no finite place is in nobody's way.
 */
export function placeAdded(
  size: { width: number; height: number },
  others: readonly Rect[],
  chosen: Rect | null,
  centre: { x: number; y: number },
): { x: number; y: number } {
  const at =
    chosen === null
      ? { x: Math.round(centre.x - size.width / 2), y: Math.round(centre.y - size.height / 2) }
      : { x: Math.round(chosen.x + chosen.width + RANK_GAP), y: Math.round(chosen.y) }
  const placed = others.filter((other) => [other.x, other.y, other.width, other.height].every(Number.isFinite))
  const near = (other: Rect) =>
    at.x < other.x + other.width + NODE_GAP &&
    other.x < at.x + size.width + NODE_GAP &&
    at.y < other.y + other.height + NODE_GAP &&
    other.y < at.y + size.height + NODE_GAP

  while (placed.some(near)) {
    at.y += size.height + NODE_GAP
  }

  return at
}

function record(sorted: readonly GraphNode[], at: Map<string, { x: number; y: number }>): Positions {
  // Entries, not assignment: a node named __proto__ is a key like any other.
  return Object.fromEntries(sorted.map((node) => [node.id, { x: at.get(node.id)!.x, y: at.get(node.id)!.y }]))
}

/**
 * Each unplaced node beside a placed neighbour, one round at a time: right of a placed predecessor first, and only
 * when no node has one, one node left of a placed successor. Each round places at least one node or ends, so a
 * cycle cannot keep it going.
 */
function around(sorted: readonly GraphNode[], links: readonly GraphEdge[], rects: Map<string, Rect>): void {
  const before = neighbours(links, 'to', 'from')
  const after = neighbours(links, 'from', 'to')

  for (;;) {
    let placed = false

    for (const node of sorted) {
      if (rects.has(node.id)) {
        continue
      }

      // The predecessor reaching furthest right, so the node sits right of every placed one.
      const anchor = placedOf(before.get(node.id), rects).reduce<Rect | null>(
        (best, rect) => (best === null || rect.x + rect.width > best.x + best.width ? rect : best),
        null,
      )

      if (anchor !== null) {
        rects.set(node.id, slot(Math.round(anchor.x + anchor.width + RANK_GAP), Math.round(anchor.y), cardSize(node), rects))
        placed = true
      }
    }

    if (placed) {
      continue
    }

    for (const node of sorted) {
      if (rects.has(node.id)) {
        continue
      }

      const anchor = placedOf(after.get(node.id), rects).reduce<Rect | null>((best, rect) => (best === null || rect.x < best.x ? rect : best), null)

      if (anchor !== null) {
        const size = cardSize(node)
        rects.set(node.id, slot(Math.round(anchor.x - RANK_GAP - size.width), Math.round(anchor.y), size, rects))
        placed = true
        break
      }
    }

    if (!placed) {
      return
    }
  }
}

/** For each node, the sorted ids at the other end of its edges; an edge to itself is no neighbour. */
function neighbours(links: readonly GraphEdge[], key: 'from' | 'to', other: 'from' | 'to'): Map<string, string[]> {
  const found = new Map<string, Set<string>>()

  for (const edge of links) {
    if (edge.from !== edge.to) {
      found.set(edge[key], (found.get(edge[key]) ?? new Set()).add(edge[other]))
    }
  }

  return new Map([...found].map(([id, set]) => [id, [...set].sort(compare)]))
}

function placedOf(ids: string[] | undefined, rects: Map<string, Rect>): Rect[] {
  return (ids ?? []).flatMap((id) => rects.get(id) ?? [])
}

/** The first free place at x, from y down: below every card in the way. */
function slot(x: number, y: number, size: { width: number; height: number }, rects: Map<string, Rect>): Rect {
  const rect = { x, y, ...size }

  for (;;) {
    const blocking = [...rects.values()].filter((other) => clashes(rect, other))

    if (blocking.length === 0) {
      return rect
    }

    rect.y = Math.round(Math.max(...blocking.map((other) => other.y + other.height)) + NODE_GAP)
  }
}

function clashes(a: Rect, b: Rect): boolean {
  return a.x < b.x + b.width + CLEAR && b.x < a.x + a.width + CLEAR && a.y < b.y + b.height + CLEAR && b.y < a.y + a.height + CLEAR
}

/**
 * The nodes laid out by dagre, left to right, as top-left corners from 0, 0. dagre is given its own ids (a stored
 * id is never a key of its objects) and the nodes and edges in sorted order, so the result depends on nothing else.
 */
function layout(nodes: readonly GraphNode[], links: readonly GraphEdge[], triggerFirst: boolean): Map<string, Rect> {
  const graph = new dagre.graphlib.Graph({ multigraph: true })
  graph.setGraph({ rankdir: 'LR', ranksep: RANK_GAP, nodesep: NODE_GAP })
  graph.setDefaultEdgeLabel(() => ({}))

  const names = new Map(nodes.map((node, i) => [node.id, `n${i}`]))

  for (const node of nodes) {
    graph.setNode(names.get(node.id)!, { ...cardSize(node) })
  }

  links.forEach((edge, i) => {
    const from = names.get(edge.from)
    const to = names.get(edge.to)

    if (from !== undefined && to !== undefined) {
      graph.setEdge(from, to, {}, `e${i}`)
    }
  })

  dagre.layout(graph)

  const rects = new Map<string, Rect>()

  for (const node of nodes) {
    const label = graph.node(names.get(node.id)!)
    const size = cardSize(node)
    rects.set(node.id, { x: Math.round(label.x! - size.width / 2), y: Math.round(label.y! - size.height / 2), ...size })
  }

  const trigger = triggerFirst ? nodes.find((node) => node.trigger === true) : undefined

  if (trigger !== undefined) {
    const own = rects.get(trigger.id)!
    const others = [...rects].filter(([id]) => id !== trigger.id).map(([, rect]) => rect.x)

    // The ranks alone can put a node left of the trigger; then the trigger gets a column of its own.
    if (others.length > 0 && Math.min(...others) < own.x) {
      own.x = Math.min(...others) - RANK_GAP - own.width
    }
  }

  const all = [...rects.values()]
  const left = Math.min(...all.map((rect) => rect.x))
  const top = Math.min(...all.map((rect) => rect.y))

  for (const rect of all) {
    rect.x -= left
    rect.y -= top
  }

  return rects
}
