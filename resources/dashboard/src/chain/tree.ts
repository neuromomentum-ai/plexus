import { RUN_STATUS, unended } from '../runs/names'
import type { ChainRow } from '../types'

/** So many levels a run is indented at most; a deeper one stands at the last and says its depth. */
export const LEVELS = 6

export interface TreeLine {
  row: ChainRow
  /** Where the row is drawn, 0 to LEVELS. */
  level: number
  /** The row's depth, where it is not the level the row is drawn at: deeper than the last one, or its starter's row is gone. */
  deeper: number | null
  /** The last of the rows that hang from the same line. */
  last: boolean
  /** Whether a line passes down beside the row, for each level but the one it hangs from. */
  rails: boolean[]
  /** Whether a run hangs from this one. */
  parent: boolean
  /** The page's own run. */
  own: boolean
}

/**
 * The rows as the tree draws them: each under its starter, in the order of the ids. A row whose starter is not among
 * the rows stands at the first level and says its depth. With `more`, a row of what the page's run also started follows them.
 */
export function lines(rows: readonly ChainRow[], own: number, more = false): TreeLine[] {
  const ids = new Set(rows.map((row) => row.id))
  const under = new Map<number | null, ChainRow[]>()

  for (const row of [...rows].sort((a, b) => a.id - b.id)) {
    const starter = row.origin !== null && ids.has(row.origin) ? row.origin : null
    under.set(starter, [...(under.get(starter) ?? []), row])
  }

  const placed: { row: ChainRow; level: number }[] = []
  const place = (starter: number | null, level: number): void => {
    for (const row of under.get(starter) ?? []) {
      placed.push({ row, level })
      place(row.id, Math.min(level + 1, LEVELS))
    }
  }
  place(null, 0)

  const levels = placed.map((one) => one.level)

  if (more) {
    levels.push(moreLevel(placed.find((one) => one.row.id === own)?.level ?? 0))
  }

  // For each level, whether the row last drawn at it is followed by another that hangs from the same line.
  const open: boolean[] = []

  return placed.map(({ row, level }, at) => {
    const next = levels.slice(at + 1).find((other) => other <= level)
    const last = next !== level
    open[level] = !last

    return {
      row, level, last,
      deeper: row.depth !== level ? row.depth : null,
      rails: open.slice(1, Math.max(1, level)),
      parent: (levels[at + 1] ?? 0) > level,
      own: row.id === own,
    }
  })
}

/** The level of the row that stands for the runs not shown, under the page's run. */
export const moreLevel = (own: number): number => Math.min(own + 1, LEVELS)

/** A part of the axis, from 0 to 1. */
export interface Span {
  from: number
  to: number
  /** A run that has not ended: its end is now. */
  open: boolean
  /** A run that was never played: a mark where it was asked for, with no length. */
  mark: boolean
}

const SECOND = 1000
const MINUTE = 60 * SECOND
const HOUR = 60 * MINUTE
const DAY = 24 * HOUR

/** What may stand between two ticks and how many times over, so that four to six ticks stand on any axis over 2 s and their words stay short. */
const STEPS: readonly (readonly [step: number, most: number])[] = [
  ...[SECOND, MINUTE].flatMap((unit) => [[unit, 5], [2 * unit, 5], [3 * unit, 5], [5 * unit, 5], [10 * unit, 5], [15 * unit, 4], [30 * unit, 4]] as const),
  ...[1, 2, 3, 6, 12, 24].map((hours) => [hours * HOUR, 5] as const),
]

function ticksOf(length: number): number[] {
  const step = STEPS.find(([one, most]) => length <= one * most)?.[0] ?? Math.ceil(length / (5 * DAY)) * DAY

  return Array.from({ length: Math.max(1, Math.ceil(length / step)) + 1 }, (_, nth) => nth * step)
}

const instant = (iso: string | null): number | null => (iso === null || Number.isNaN(Date.parse(iso)) ? null : Date.parse(iso))

/** When a row's bar begins and ends, by what is known of its status; null where the row has no time. */
function timesOf(row: ChainRow, now: number): { from: number; to: number; open: boolean; mark: boolean } | null {
  const asked = instant(row.at)

  if (asked === null) {
    return null
  }

  const finished = instant(row.finished_at)

  if (row.status === RUN_STATUS.refused || (row.expired && finished === null)) {
    return { from: asked, to: asked, open: false, mark: true }
  }

  const from = row.status === RUN_STATUS.queued ? asked : (instant(row.started_at) ?? asked)
  const open = unended(row.status) && !row.expired
  // A stored time has whole seconds, and the time played leaves a wait out: the later of the two is the end.
  const to = open ? now : Math.max(finished ?? from, from + (row.duration_ms ?? 0))

  return { from, to: Math.max(from, to), open, mark: false }
}

/**
 * Each row's part of an axis that begins with the earliest of their bars and ends at the first tick after
 * their latest moment: `now` (milliseconds) for a run that has not ended. Null where a row has no time.
 */
export function spans(rows: readonly ChainRow[], now: number): { total_ms: number; ticks: number[]; of: Map<number, Span | null> } {
  const times = rows.map((row) => ({ id: row.id, times: timesOf(row, now) }))
  const known = times.flatMap((one) => (one.times === null ? [] : [one.times]))
  const start = Math.min(...known.map((one) => one.from))
  const ticks = ticksOf(known.length === 0 ? 0 : Math.max(...known.map((one) => one.to)) - start)
  const total_ms = ticks.at(-1)!

  return {
    total_ms,
    ticks,
    of: new Map(times.map((one) => [one.id, one.times === null ? null : { ...one.times, from: (one.times.from - start) / total_ms, to: (one.times.to - start) / total_ms }])),
  }
}

/** The narrowest track, in a box of 1040 px: less 784 px of the row's columns and padding, and less its right border. */
const NARROWEST = 255
/** A character of the word beside a bar, in 13 px mono, taken wide; and the margin between the word and its bar. */
const CHARACTER = 8
const MARGIN = 7

/**
 * The side of its bar that a word stands on: one that has room for it on a track of `track` px, else inside the bar's
 * start. The right is tried first, but of a run that goes on the left, since its bar ends near the edge.
 */
export function wordSide(span: Span, words: string, track: number): 'before' | 'after' | 'inside' {
  const fits = (room: number): boolean => room * Math.max(NARROWEST, track) >= words.length * CHARACTER + MARGIN
  const [before, after] = [fits(span.from), fits(1 - span.to)]

  if (span.open) {
    return before ? 'before' : after ? 'after' : 'inside'
  }

  return after ? 'after' : before ? 'before' : 'inside'
}
