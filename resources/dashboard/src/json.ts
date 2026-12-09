/** What a block of JSON shows of a stored value: every string, however deep, cut to a limit of characters. */

export function cut(value: unknown, limit: number): { value: unknown; cut: boolean } {
  let any = false

  const walk = (part: unknown): unknown => {
    if (typeof part === 'string') {
      // Counted in characters, not in UTF-16 units, so a cut never leaves half of a pair.
      if (part.length <= limit) {
        return part
      }

      const characters = Array.from(part)

      if (characters.length <= limit) {
        return part
      }

      any = true
      const left = characters.length - limit

      return `${characters.slice(0, limit).join('')}… (${left.toLocaleString('en-US')} more ${left === 1 ? 'character' : 'characters'})`
    }

    if (Array.isArray(part)) {
      return part.map(walk)
    }

    if (part !== null && typeof part === 'object') {
      return Object.fromEntries(Object.entries(part).map(([key, inner]) => [key, walk(inner)]))
    }

    return part
  }

  const result = walk(value)

  return { value: result, cut: any }
}
