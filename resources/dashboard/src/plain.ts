/** PHP's `trim()`: space, tab, newline, carriage return, NUL and vertical tab only, so a no-break space is kept. */
export function phpTrim(text: string): string {
  return phpTrimStart(text).replace(/[ \t\n\r\0\v]+$/, '')
}

/** The start of `phpTrim` alone: what stands before a text, dropped. */
export function phpTrimStart(text: string): string {
  return text.replace(/^[ \t\n\r\0\v]+/, '')
}

/** An object with keys: not null, not a list. */
export const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** A number, or a string of digits as a driver that gives numbers as strings answers. */
export const isCount = (value: unknown): boolean => typeof value === 'number' || (typeof value === 'string' && /^\d+$/.test(value))

/** Whether the object holds the key itself. */
export const has = (object: object, key: string): boolean => Object.hasOwn(object, key)

/** Whether two values serialise alike. */
export const same = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b)

/** By code unit, never by locale, so the order is the same in every browser. */
export const compare = (a: string, b: string): number => (a < b ? -1 : a > b ? 1 : 0)

/** A string with something in it, else null. */
export const sentence = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null)

/** A text as it is; an empty one as two quotation marks, so that it is never read as nothing. */
export const emptyQuoted = (text: string): string => (text === '' ? '""' : text)

/** A list whose items are all texts (an empty list is one). */
export const isStrings = (value: unknown): value is string[] => Array.isArray(value) && value.every((item) => typeof item === 'string')

/** The strings of a list, an empty one too; anything but a list gives none. */
export const strings = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [])

/** The strings with something in them of a list; anything but a list gives none. */
export const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

/**
 * A deep copy of a JSON value. Not structuredClone: the page holds its data in a deep ref, and a reactive proxy cannot be cloned.
 */
export const clone = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T

/** A copy of the object without the keys, in the object's order. */
export const without = <T extends Record<string, unknown>>(object: T, keys: Iterable<string>): Record<string, T[string]> => {
  const left = new Set(keys)

  return Object.fromEntries(Object.entries(object).filter(([key]) => !left.has(key))) as Record<string, T[string]>
}

/** A copy of the object with the value of one key replaced, the keys in their order. */
export const replacedAt = (object: Record<string, unknown>, key: string, value: unknown): Record<string, unknown> =>
  Object.fromEntries(Object.entries(object).map(([name, held]) => [name, name === key ? value : held]))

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

/** The word with its first letter as a capital; an empty word stays empty. */
export const capital = (word: string): string => word.charAt(0).toUpperCase() + word.slice(1)

/** The words with their first letter small, as a sentence goes on with them; an empty word stays empty. */
export const uncapital = (word: string): string => word.charAt(0).toLowerCase() + word.slice(1)

/** A number in plain digits, with no exponent whatever its size. */
export function plainDigits(value: number): string {
  const [digits, exponent] = String(value).split('e')

  if (exponent === undefined) {
    return digits!
  }

  const [, sign, whole, part] = /^(-?)(\d)\.?(\d*)$/.exec(digits!)!
  const all = `${whole}${part}`
  const places = Number(exponent)

  return `${sign}${places < 0 ? `0.${'0'.repeat(-places - 1)}${all}` : all.padEnd(places + 1, '0')}`
}

/** A number when the text is one that a number can hold, otherwise the text as typed, so that the server's sentence names it. */
export const typedNumber = (typed: string, whole: boolean): number | string => {
  const trimmed = typed.trim()
  const read = (whole ? /^-?\d+$/ : /^-?\d+(\.\d+)?$/).test(trimmed) ? Number(trimmed) : NaN

  return Number.isFinite(read) ? read : typed
}

/** The items of a list; none for anything else. */
export const list = (value: unknown): unknown[] => (Array.isArray(value) ? value : [])

/** A value carried once: `announce` holds it, and `take` gives it to the first caller that asks, if `matches` accepts it, and always ends it. */
export function oneShot<Held>(): { announce: (held: Held) => void; take: (matches: (held: Held) => boolean) => Held | null } {
  let carried: Held | null = null

  return {
    announce: (held) => {
      carried = held
    },
    take: (matches) => {
      const found = carried
      carried = null

      return found !== null && matches(found) ? found : null
    },
  }
}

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

/** The last value of a route query's name when it is a string; '' when there is none. */
export function given(query: Record<string, unknown>, name: string): string {
  const value = query[name]
  const last = Array.isArray(value) ? value[value.length - 1] : value

  return typeof last === 'string' ? last : ''
}

/** The page a route query's `page` names: the first value when it is a whole number above 1, else 1. */
export function queryPage(query: Record<string, unknown>): number {
  const page = Number(Array.isArray(query.page) ? query.page[0] : query.page)

  return Number.isInteger(page) && page > 1 ? page : 1
}

/** A value as JSON on one line; '' for what JSON cannot hold, undefined. */
export const jsonOf = (value: unknown): string => JSON.stringify(value) ?? ''

/** A text as it is, any other value as JSON on one line. */
export const shown = (value: unknown): string => (typeof value === 'string' ? value : jsonOf(value))

/** A value as a field of plain text shows it: nothing (an absent or null value) as empty. */
export const shownText = (value: unknown): string => (value === undefined || value === null ? '' : shown(value))

/** What a box of plain text writes: the stored value itself while its text is as that shows, else the text. */
export const textOrStored = (text: string, stored: unknown): unknown => (stored !== undefined && text === shownText(stored) ? stored : text)

/** The lists of sentences of an object, by key; what is no list of texts, or holds none, is left out. */
export function sentencesByKey(object: unknown): Record<string, string[]> {
  return isObject(object)
    ? Object.fromEntries(
        Object.entries(object).flatMap(([key, lines]) => {
          const kept = sentences(lines)

          return kept.length > 0 ? [[key, kept]] : []
        }),
      )
    : {}
}

/** What was said of a field, emptied by typing in it; the same object when nothing was said. */
export const withoutSaid = <T extends Record<string, string[]>>(said: T, field: keyof T): T => ((said[field]?.length ?? 0) > 0 ? { ...said, [field]: [] } : said)

/** An outcome without what its fields say of a path; the same outcome when they say nothing of it. */
export function withoutSaidAt<T extends { fields: Record<string, string[]> }>(outcome: T | null, path: string): T | null {
  if (outcome === null || outcome.fields[path] === undefined) {
    return outcome
  }

  const fields = { ...outcome.fields }
  delete fields[path]

  return { ...outcome, fields }
}

/** The list with the item of the key changed by `part`; the other items are as they were. */
export const patched = <T extends { key: string | number }>(list: readonly T[], key: T['key'], part: Partial<T>): T[] => list.map((one) => (one.key === key ? { ...one, ...part } : one))

/** What stands in the place of a source or a flow that a node does not name. */
export const NOT_SET = 'Not set'
