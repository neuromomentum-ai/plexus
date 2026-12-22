/** An object with keys: not null, not a list. */
export const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** Whether the object holds the key itself. */
export const has = (object: object, key: string): boolean => Object.hasOwn(object, key)

/** Whether two values serialise alike. */
export const same = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b)

/** By code unit, never by locale, so the order is the same in every browser. */
export const compare = (a: string, b: string): number => (a < b ? -1 : a > b ? 1 : 0)

/** A string with something in it, else null. */
export const sentence = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null)

/** The strings with something in them of a list; anything but a list gives none. */
export const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

/**
 * A deep copy of a JSON value. Not structuredClone: the page holds its data in a deep ref, and a reactive proxy cannot be cloned.
 */
export const clone = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T

/** A copy of the object without the keys. */
export const without = <T extends Record<string, unknown>>(object: T, keys: readonly string[]): Record<string, unknown> => Object.fromEntries(Object.entries(object).filter(([key]) => !keys.includes(key)))

/** A copy of the list without the item at the index. */
export const removedAt = <T>(list: readonly T[], index: number): T[] => list.filter((_, at) => at !== index)

/** A copy of the list with the item at the index swapped with the one before (-1) or after (1); the copy unchanged at an end. */
export function swapped<T>(list: readonly T[], index: number, by: -1 | 1): T[] {
  const next = [...list]
  const target = index + by

  if (index < 0 || index >= next.length || target < 0 || target >= next.length) {
    return next
  }

  ;[next[index], next[target]] = [next[target]!, next[index]!]

  return next
}

/** The place after (forward) or before a place in a list of the count, wrapping at both ends;
 * from -1, nothing yet, forward gives the first and back the last. */
export const wrappedStep = (at: number, count: number, forward: boolean): number => (forward ? (at + 1) % count : (at <= 0 ? count : at) - 1)

/** A number when the text is one, otherwise the text as typed, so that the server's sentence names it. */
export const typedNumber = (typed: string, whole: boolean): number | string => {
  const trimmed = typed.trim()

  return (whole ? /^-?\d+$/ : /^-?\d+(\.\d+)?$/).test(trimmed) ? Number(trimmed) : typed
}

/** The items of a list; none for anything else. */
export const list = (value: unknown): unknown[] => (Array.isArray(value) ? value : [])

/** A function that gives 0, then 1, then 2 and so on: the keys of a list of rows, each made once. */
export const keyMaker = (): (() => number) => {
  let made = 0

  return () => made++
}

/** For work that may overlap: `start()` begins one and gives a check that is true only while no later one began; `drop()` makes every check false. */
export function newest(): { start: () => () => boolean; drop: () => void } {
  let latest = 0

  return {
    start: () => {
      const mine = ++latest

      return () => mine === latest
    },
    drop: () => {
      latest++
    },
  }
}
