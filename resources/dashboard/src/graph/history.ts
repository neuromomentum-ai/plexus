import { sameConfig } from './edit'
import type { Positions } from './shape'

/**
 * What an edit changes, as it stood at one moment. The history shares snapshots by reference and writes nothing into
 * them: a caller replaces its place maps and its copy for each edit and never mutates one, and holds the history in a
 * `shallowRef`, so that a deep proxy never stands in for a copy.
 */
export interface Snapshot<C> {
  readonly copy: C | null
  readonly positions: Readonly<Positions>
  readonly gone: Readonly<Positions>
  readonly chosen: readonly string[]
}

export type EditKind = 'add' | 'delete' | 'rename' | 'connect' | 'disconnect' | 'settings' | 'move' | 'tidy' | 'duplicate' | 'paste' | 'disconnect-all'

export interface Entry<C> {
  kind: EditKind
  label: string
  before: Snapshot<C>
  after: Snapshot<C>
  joins: { node: string; keys: readonly string[] } | null
  sealed: boolean
}

export interface History<C> {
  done: readonly Entry<C>[]
  undone: readonly Entry<C>[]
  dropped: boolean
}

export const BOUND = 100

export const EMPTY: History<never> = { done: [], undone: [], dropped: false }

/** The same ids with the same `x` and `y`, in any order. */
export function samePlaces(a: Positions, b: Positions): boolean {
  const ids = Object.keys(a)

  return ids.length === Object.keys(b).length && ids.every((id) => Object.hasOwn(b, id) && a[id]!.x === b[id]!.x && a[id]!.y === b[id]!.y)
}

/** Whether `after` is an edit of `before`: another copy object, other places or other `gone`. The choice is not an edit. */
export function changes<C>(before: Snapshot<C>, after: Snapshot<C>, sameCopy: (a: C | null, b: C | null) => boolean = (a, b) => a === b): boolean {
  return !sameCopy(before.copy, after.copy) || !samePlaces(before.positions, after.positions) || !samePlaces(before.gone, after.gone)
}

function sameKeys(a: readonly string[], b: readonly string[]): boolean {
  const set = new Set(a)

  return set.size === new Set(b).size && b.every((key) => set.has(key))
}

/**
 * Adds an edit. Nothing when it changes nothing. A setting of the node and keys the unsealed top already holds is joined
 * to it (the top keeps its `before` and takes the new `after`, and goes when typed back: when `sameCopy` says its two
 * copies hold the same, by content, as the copies are other objects after any earlier edit). Every record empties the
 * redo list, and past `BOUND` the oldest goes.
 */
export function record<C>(history: History<C>, entry: Omit<Entry<C>, 'sealed'>, sameCopy?: (a: C | null, b: C | null) => boolean): History<C> {
  if (!changes(entry.before, entry.after)) {
    return history
  }

  const top = history.done[history.done.length - 1]

  if (
    top !== undefined &&
    !top.sealed &&
    top.kind === 'settings' &&
    entry.kind === 'settings' &&
    top.joins !== null &&
    entry.joins !== null &&
    top.joins.node === entry.joins.node &&
    sameKeys(top.joins.keys, entry.joins.keys)
  ) {
    const joined: Entry<C> = { ...top, after: entry.after }
    const rest = history.done.slice(0, -1)

    return { ...history, done: changes(joined.before, joined.after, sameCopy) ? [...rest, joined] : rest, undone: [] }
  }

  const sealedDone = seal(history).done
  const pushed = [...sealedDone, { ...entry, sealed: false }]
  const over = pushed.length > BOUND

  return { done: over ? pushed.slice(pushed.length - BOUND) : pushed, undone: [], dropped: history.dropped || over }
}

/** The top of the done list sealed: nothing joins to it. */
export function seal<C>(history: History<C>): History<C> {
  const top = history.done[history.done.length - 1]

  if (top === undefined || top.sealed) {
    return history
  }

  return { ...history, done: [...history.done.slice(0, -1), { ...top, sealed: true }] }
}

/** The top of `done`, sealed, moved to `undone`; null when there is none. */
export function undo<C>(history: History<C>): { history: History<C>; entry: Entry<C> } | null {
  const top = history.done[history.done.length - 1]

  if (top === undefined) {
    return null
  }

  const entry = { ...top, sealed: true }

  return { entry, history: { ...history, done: history.done.slice(0, -1), undone: [...history.undone, entry] } }
}

/** The top of `undone` moved back to `done`; null when there is none. */
export function redo<C>(history: History<C>): { history: History<C>; entry: Entry<C> } | null {
  const top = history.undone[history.undone.length - 1]

  if (top === undefined) {
    return null
  }

  return { entry: top, history: { ...history, done: [...seal(history).done, top], undone: history.undone.slice(0, -1) } }
}

/** The keys added, taken out or changed (by `sameConfig`), sorted. */
export function keysChanged(before: Record<string, unknown>, after: Record<string, unknown>): string[] {
  const keys = new Set([...Object.keys(before), ...Object.keys(after)])

  return [...keys].filter((key) => !Object.hasOwn(before, key) || !Object.hasOwn(after, key) || !sameConfig(before[key], after[key])).sort()
}
