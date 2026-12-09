/** Where the drawing's focus is and where it goes: pure, so each rule is tested alone. */

/** The card an arrow, Home or End moves the focus to, along `order`; it stops at the ends. Null for another key. */
export function stepFocus(order: readonly string[], at: string | null, key: string): string | null {
  if (order.length === 0 || !['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft', 'Home', 'End'].includes(key)) {
    return null
  }

  if (key === 'Home') {
    return order[0] ?? null
  }

  if (key === 'End') {
    return order[order.length - 1] ?? null
  }

  const index = at === null ? -1 : order.indexOf(at)

  if (index === -1) {
    return order[0] ?? null
  }

  const forward = key === 'ArrowDown' || key === 'ArrowRight'

  return order[Math.min(order.length - 1, Math.max(0, index + (forward ? 1 : -1)))] ?? null
}

/** The card the focus lands on when the drawing gains it: the last one it had, else the first chosen, else the first. */
export function landing(last: string | null, chosen: readonly string[], order: readonly string[]): string | null {
  if (last !== null && order.includes(last)) {
    return last
  }

  return chosen.find((id) => order.includes(id)) ?? order[0] ?? null
}

/** The card the focus goes to when the one that had it leaves the graph: the one that followed it, else the one before. */
/**
 * The card the focus goes to when several leave the graph: the first of what is left that followed the first lost one
 * along `before`, else the last of what is left before it, else the first of what is left.
 */
export function afterLosses(before: readonly string[], lost: readonly string[], now: readonly string[]): string | null {
  const places = lost.map((id) => before.indexOf(id)).filter((at) => at !== -1)
  const at = places.length === 0 ? -1 : Math.min(...places)
  const next = before.slice(at + 1).find((id) => now.includes(id))
  const previous = before.slice(0, Math.max(at, 0)).reverse().find((id) => now.includes(id))

  return next ?? previous ?? now[0] ?? null
}

/** The card the focus goes to when the one that had it leaves the graph: the one-id case of `afterLosses`. */
export function afterLoss(before: readonly string[], lost: string, now: readonly string[]): string | null {
  return afterLosses(before, [lost], now)
}
