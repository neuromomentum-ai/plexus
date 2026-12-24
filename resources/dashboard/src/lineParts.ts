import type { RouteLocationRaw } from 'vue-router'

/** A part of a line: plain words, a name in the mono face, or a name in words; `to` makes it a link. */
export type LinePart = string | { code: string; to?: RouteLocationRaw } | { text: string; strong?: boolean; to?: RouteLocationRaw }

/** `a`, `a and b`, `a, b and c`, each a name in the mono face. */
export const namesInCode = (names: readonly string[]): LinePart[] =>
  names.flatMap((name, index): LinePart[] => [...(index === 0 ? [] : [index === names.length - 1 ? ' and ' : ', ']), { code: name }])

/** The parts, plain words that stand side by side as one and empty ones left out. */
export const joinedParts = (parts: readonly LinePart[]): LinePart[] =>
  parts.reduce<LinePart[]>((joined, part) => {
    const last = joined.at(-1)

    if (part === '') {
      return joined
    }

    return typeof last === 'string' && typeof part === 'string' ? [...joined.slice(0, -1), last + part] : [...joined, part]
  }, [])

/** What the parts say, without their faces. */
export const wordsOf = (parts: readonly LinePart[]): string => parts.map((part) => (typeof part === 'string' ? part : 'code' in part ? part.code : part.text)).join('')
