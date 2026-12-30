/**
 * A connection back: one to a card that does not stand wholly right of the card it leaves. A curve would run behind the
 * cards between them, so it is drawn around them: out right, down under the cards, back along, up into its card from the left.
 */

export type Box = { x: number; y: number; width: number; height: number }

/** How far the line goes out from a side before it turns. */
export const BACK_OUT = 24
/** How far under the lowest card in its way the line runs back. */
export const BACK_GAP = 32
/** The rounding of each corner, made smaller where a drop is shorter than two of them. */
export const BACK_RADIUS = 12
/** How far a card or a line lower down must stay from the run back, so that the port's name on it stays clear. */
export const BACK_CLEAR = 16
/** How much further out and in a connection back goes for each lane, so that two over one span are told apart. */
export const BACK_LANE = 12
/** How far apart two runs back lie: as high as a port's name on them, larger on a run's map than on the canvas. */
const STEP_MAP = 30
const STEP_CANVAS = 16
/** How far under its run back a port's name reaches on the map, with some air. */
const NAME_FOOT = 28

/** The gap a connection back in this lane runs under the cards by: a step more for each lane, so each name is read. */
export const backGap = (lane: number, map: boolean): number => BACK_GAP + lane * (map ? STEP_MAP : STEP_CANVAS)

/** Whether a connection goes back: its card does not stand wholly to the right of the one it leaves. */
export function goesBack(from: Box, to: Box): boolean {
  return to.x < from.x + from.width
}

/** The span a connection back covers from left to right, its ways out and in included, as far as its lane takes them. */
function spanOf(from: Box, to: Box, lane = 0): { left: number; right: number } {
  const reach = BACK_OUT + lane * BACK_LANE

  return { left: Math.min(from.x, to.x) - reach, right: Math.max(from.x + from.width, to.x + to.width) + reach }
}

/**
 * The height the line runs back along: a gap under the lowest of the two cards and of any box in its way, then under any
 * lower box the run would cross, until it crosses none. A connection in a lane of its own asks for a wider gap.
 */
export function backBelow(from: Box, to: Box, others: readonly Box[], gap: number = BACK_GAP, lane = 0): number {
  const { left, right } = spanOf(from, to, lane)
  const top = Math.min(from.y, to.y)
  const bottom = Math.max(from.y + from.height, to.y + to.height)
  const within = others.filter((other) => other.x < right && other.x + other.width > left)
  let below = bottom

  for (const other of within) {
    if (other.y < bottom && other.y + other.height > top) {
      below = Math.max(below, other.y + other.height)
    }
  }

  below += gap

  const wider = gap - BACK_GAP
  const inWay = () => within.find((other) => crosses(other, below - wider, below))

  // Each turn moves the run back down past a box it crosses; it moves only down, so it ends.
  for (let crossed = inWay(); crossed !== undefined; crossed = inWay()) {
    below = crossed.y + crossed.height + gap
  }

  return below
}

/**
 * Whether a box comes nearer than BACK_CLEAR to the runs back from `above`, the first lane's height, to `below`: the
 * runs of the lanes before this one lie between, so a lane further out goes round each box that one before it goes round.
 */
function crosses(box: Box, above: number, below: number): boolean {
  return box.y < below + BACK_CLEAR && box.y + box.height > above - BACK_CLEAR
}

/**
 * A lane for each connection back, given in their order: the narrowest first, each the lowest lane that no connection
 * already given one, whose span meets its own, holds. So two over one span are drawn apart, and the wider goes round
 * the narrower: no line crosses another.
 */
export function lanes(connections: readonly { from: Box; to: Box }[]): number[] {
  const spans = connections.map(({ from, to }) => spanOf(from, to))
  const given = new Map<number, number>()
  const order = spans.map((span, i) => ({ span, i })).sort((a, b) => a.span.right - a.span.left - (b.span.right - b.span.left) || a.i - b.i)

  for (const { span, i } of order) {
    const taken = new Set([...given].filter(([j]) => spans[j]!.left < span.right && spans[j]!.right > span.left).map(([, lane]) => lane))
    let lane = 0

    while (taken.has(lane)) {
      lane += 1
    }

    given.set(i, lane)
  }

  return spans.map((_, i) => given.get(i)!)
}

/**
 * The line from a handle on the right (sx, sy) to one on the left (tx, ty), running back along `below`, out and in
 * further by its lane; and where its port's name stands, in the middle of the run back.
 */
export function backPath(sx: number, sy: number, tx: number, ty: number, below: number, lane = 0): { path: string; labelX: number; labelY: number } {
  const out = sx + BACK_OUT + lane * BACK_LANE
  const into = tx - BACK_OUT - lane * BACK_LANE
  const r = Math.max(0, Math.min(BACK_RADIUS, (below - sy) / 2))
  const t = Math.max(0, Math.min(BACK_RADIUS, (below - ty) / 2))

  const path = [
    `M${sx} ${sy}`,
    `H${out - r}`,
    `Q${out} ${sy} ${out} ${sy + r}`,
    `V${below - r}`,
    `Q${out} ${below} ${out - r} ${below}`,
    `H${into + t}`,
    `Q${into} ${below} ${into} ${below - t}`,
    `V${ty + t}`,
    `Q${into} ${ty} ${into + t} ${ty}`,
    `H${tx}`,
  ].join('')

  return { path, labelX: (out + into) / 2, labelY: below }
}

/**
 * The points a view fitted to the map must hold for a connection back: the foot of its port's name and, in a lane
 * further out than the first, its two ends, as far past the cards as the lane takes them.
 */
export function backRoom(from: Box, to: Box, below: number, lane: number): { x: number; y: number }[] {
  const { left, right } = spanOf(from, to, lane)
  const { labelX } = backPath(from.x + from.width, from.y, to.x, to.y, below, lane)
  const ends = lane === 0 ? [] : [left + BACK_OUT, right - BACK_OUT].map((x) => ({ x, y: below }))

  return [{ x: labelX, y: below + NAME_FOOT }, ...ends]
}

/**
 * The five straight pieces of the line `backPath` draws, each as a box of no thickness: out, down, back along, up and
 * in. The corners' rounding is left out; a caller that keeps clear of the line grows each piece.
 */
export function backSegments(sx: number, sy: number, tx: number, ty: number, below: number, lane = 0): Box[] {
  const out = sx + BACK_OUT + lane * BACK_LANE
  const into = tx - BACK_OUT - lane * BACK_LANE
  const piece = (x1: number, y1: number, x2: number, y2: number): Box => ({ x: Math.min(x1, x2), y: Math.min(y1, y2), width: Math.abs(x2 - x1), height: Math.abs(y2 - y1) })

  return [piece(sx, sy, out, sy), piece(out, sy, out, below), piece(into, below, out, below), piece(into, ty, into, below), piece(into, ty, tx, ty)]
}

/** A node as Vue Flow holds it while it is drawn: where it stands now (a card being dragged too) and its measured size. */
export type LiveNode = { id: string; type?: string; computedPosition: { x: number; y: number }; dimensions: { width: number; height: number } }

/**
 * The boxes of the nodes as they stand now, by id, in the nodes' order: what a connection back goes around while a card
 * is dragged. Made once for all the connections back, so that a change of the nodes reads each node once, not once for
 * each line. The map's own nodes that keep room for the lines are left out: they are in no line's way.
 */
export function liveBoxes(nodes: readonly LiveNode[]): Map<string, Box> {
  const boxes = new Map<string, Box>()

  for (const node of nodes) {
    if (node.type !== 'room') {
      boxes.set(node.id, { x: node.computedPosition.x, y: node.computedPosition.y, width: node.dimensions.width, height: node.dimensions.height })
    }
  }

  return boxes
}
