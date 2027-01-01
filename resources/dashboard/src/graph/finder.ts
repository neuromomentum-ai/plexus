/** What a search reads of a candidate: the names it is known by, and one line that says what it is. */
export interface Findable {
  names: string[]
  line: string
}

const NO_MATCH = 4

/** How well one word matches: 0 a name starts with it, 1 a word of a name does, 2 it is inside a name, 3 it is in the line alone. */
function tierOf(word: string, { names, line }: Findable): number {
  let best = line.toLowerCase().includes(word) ? 3 : NO_MATCH

  for (const name of names.map((one) => one.toLowerCase())) {
    if (name.startsWith(word)) {
      return 0
    }

    if (name.split(/[^\p{L}\p{N}]+/u).some((part) => part.startsWith(word))) {
      best = Math.min(best, 1)
    } else if (name.includes(word)) {
      best = Math.min(best, 2)
    }
  }

  return best
}

const wordsOf = (typed: string): string[] => typed.toLowerCase().split(/\s+/).filter((word) => word !== '')

/** The candidates that hold every word typed (split on white space, whatever the letter case), in the order given. */
export function holding<T>(items: T[], words: string, read: (item: T) => Findable): T[] {
  const wanted = wordsOf(words)

  return wanted.length === 0 ? items : items.filter((item) => wanted.every((word) => tierOf(word, read(item)) < NO_MATCH))
}

/**
 * Those of `holding`, the best match first and those of one rank in the order given.
 * A candidate ranks by its worst word. Nothing typed leaves them as given.
 */
export function ranked<T>(items: T[], words: string, read: (item: T) => Findable): T[] {
  const wanted = wordsOf(words)

  if (wanted.length === 0) {
    return items
  }

  return holding(items, words, read)
    .map((item) => ({ item, rank: Math.max(...wanted.map((word) => tierOf(word, read(item)))) }))
    .sort((a, b) => a.rank - b.rank)
    .map(({ item }) => item)
}
