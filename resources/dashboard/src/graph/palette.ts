import type { Registry } from '../types'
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

/** The eleven built-in types, each in its group, by name and in this order, with its line. */
const BUILT_IN: { name: string; types: [string, string][] }[] = [
  {
    name: 'A model decides',
    types: [
      ['agent', 'Answers a message'],
      ['classify', 'Picks one label'],
      ['judge', 'Checks a reply'],
    ],
  },
  {
    name: 'Code decides',
    types: [
      ['condition', "Routes on the run's data"],
      ['guard', 'Checks or rewrites text'],
      ['tool', "Calls your app's tool"],
    ],
  },
  {
    name: 'Start and end',
    types: [
      ['trigger.chat', 'A message starts a run'],
      ['trigger.manual', 'A run started by hand'],
      ['trigger.schedule', 'Times set on the flow start a run'],
      ['trigger.webhook', 'A call from another service starts a run'],
      ['output', 'Ends with a reply'],
    ],
  },
]

const KNOWN = new Set(BUILT_IN.flatMap((group) => group.types.map(([type]) => type)))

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

/**
 * The groups with only the types whose words, line or name hold every word typed (split on white space, whatever the
 * letter case); a group left with none is dropped. Nothing typed finds every type.
 */
export function found(list: PaletteGroup[], words: string): PaletteGroup[] {
  const wanted = words.toLowerCase().split(/\s+/).filter((word) => word !== '')

  if (wanted.length === 0) {
    return list
  }

  return list
    .map((group) => ({
      name: group.name,
      types: group.types.filter((type) => {
        const text = [type.words, type.line ?? '', type.type].join('\n').toLowerCase()

        return wanted.every((word) => text.includes(word))
      }),
    }))
    .filter((group) => group.types.length > 0)
}
