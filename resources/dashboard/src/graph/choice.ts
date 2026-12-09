/** The choice of several nodes: pure, so each rule is tested alone. */
interface Rect {
  x: number
  y: number
  width: number
  height: number
}

/** The ids with `id` taken out when it is among them, else with it added last. */
export function toggled(ids: readonly string[], id: string): string[] {
  return ids.includes(id) ? ids.filter((one) => one !== id) : [...ids, id]
}

/**
 * Makes the set hold the ids, writing only those whose state changes (taken out first, then added), and answers them. The
 * drawing keeps its choice in such a set, made reactive: each card asks it about its own id, so a change of the choice
 * draws again only the cards it takes in or out.
 */
export function follow(set: Set<string>, ids: readonly string[]): string[] {
  const now = new Set(ids)
  const changed: string[] = []

  for (const id of [...set]) {
    if (!now.has(id)) {
      set.delete(id)
      changed.push(id)
    }
  }

  for (const id of now) {
    if (!set.has(id)) {
      set.add(id)
      changed.push(id)
    }
  }

  return changed
}

/**
 * The ids whose card lies wholly inside the box, in the order of the map. The box may be given with a negative width or
 * height (dragged up or to the left); it is normalised first.
 */
export function inside(rects: ReadonlyMap<string, Rect>, box: Rect): string[] {
  const left = Math.min(box.x, box.x + box.width)
  const right = Math.max(box.x, box.x + box.width)
  const top = Math.min(box.y, box.y + box.height)
  const bottom = Math.max(box.y, box.y + box.height)

  return [...rects].filter(([, at]) => at.x >= left && at.y >= top && at.x + at.width <= right && at.y + at.height <= bottom).map(([id]) => id)
}
