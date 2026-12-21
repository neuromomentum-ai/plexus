import type { Registry } from '../types'
import { BUILT_IN_TYPES } from './builtIn'
import { ranked, type Findable } from './finder'
import { typeWords } from './shape'

/** A type a node can be added of: its name, its words, and one line that says what it does (none for a host's type). */
export interface PaletteType {
  type: string
  words: string
  line: string | null
}

/** Said when a search finds no type: in the list of types and in the canvas's search "Add a node here". */
export const NOTHING_FOUND = 'No type is named so.'

/** The data type a dragged type of the list carries; the drawing takes a drag of this type alone. */
export const TYPE_DRAG = 'application/x-plexus-type'

/** The look of a field that searches the types, in the list of types and in the canvas's search. */
export const SEARCH_FIELD = 'box-border h-[34px] w-full min-w-0 rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-ink placeholder:text-muted'

export interface PaletteGroup {
  name: string
  types: PaletteType[]
}

/** The built-in types by group, in the table's order: each group's name once, in the order the table first names it. */
const BUILT_IN: { name: string; types: [string, string][] }[] = [...new Set(BUILT_IN_TYPES.map((row) => row.group))].map((name) => ({
  name,
  types: BUILT_IN_TYPES.filter((row) => row.group === name).map((row): [string, string] => [row.type, row.line]),
}))

const KNOWN = new Set(BUILT_IN_TYPES.map((row) => row.type))

/**
 * The types the registry holds, in their groups: a built-in type is told by its name alone, and stands in its group in
 * a fixed order; every other type is from the host's application, shown by its name, in the registry's order. A group
 * with no type is left out.
 */
export function groups(registry: Pick<Registry, 'nodes'>): PaletteGroup[] {
  const held = [...new Set(registry.nodes.map((node) => node.type))]
  const builtIn = BUILT_IN.map((group) => ({
    name: group.name,
    types: group.types.filter(([type]) => held.includes(type)).map(([type, line]) => ({ type, words: typeWords(type), line })),
  }))
  const own = { name: 'From your app', types: held.filter((type) => !KNOWN.has(type)).map((type) => ({ type, words: type, line: null })) }

  return [...builtIn, own].filter((group) => group.types.length > 0)
}

const readType = (type: PaletteType): Findable => ({ names: [type.words, type.type], line: type.line ?? '' })

/**
 * The groups with only the types whose words, line or name hold every word typed (split on white space, whatever the
 * letter case), the best match first within a group; a group left with none is dropped. Nothing typed finds every type.
 */
export function found(list: PaletteGroup[], words: string): PaletteGroup[] {
  if (words.trim() === '') {
    return list
  }

  return list.map((group) => ({ name: group.name, types: ranked(group.types, words, readType) })).filter((group) => group.types.length > 0)
}

/** The same types as one list across the groups, the best match first over all of them; nothing typed keeps the groups' order. */
export const foundFlat = (list: PaletteGroup[], words: string): PaletteType[] => ranked(
  list.flatMap((group) => group.types),
  words,
  readType,
)
