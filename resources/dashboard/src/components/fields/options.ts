/** The options of a guard or a check that no field describes, as rows: each asked as one of four kinds. */
import type { GuardDetail } from '../../types'
import { has, isStrings } from '../../plain'
import { NEEDS_OPTION } from './faults'
import { pathId } from './ids'

type Config = Record<string, unknown>

export const KINDS = ['Text', 'Number', 'Yes or no', 'List of texts'] as const

export type Kind = (typeof KINDS)[number]

export interface OptionRow {
  /** The row's own key: its controls' ids are made of it, never of a name typed. */
  key: number
  name: string
  /** Null where the stored value is none of the four kinds: it is shown as stored until a kind is chosen. */
  kind: Kind | null
  /** What the row writes; nothing for an option given no value. */
  value: unknown
  /** Added by "Add an option": its name is typed. */
  added: boolean
}

/** The kind a stored value is asked as: Text for one not stored yet, null for a value of none of the four. */
export function kindOf(value: unknown): Kind | null {
  if (value === undefined || typeof value === 'string') {
    return 'Text'
  }

  if (typeof value === 'number') {
    return 'Number'
  }

  if (typeof value === 'boolean') {
    return 'Yes or no'
  }

  return isStrings(value) ? 'List of texts' : null
}

/** What a row holds once its kind is changed: the empty value its control shows, or nothing where the control is an empty box. */
export function emptyOf(kind: Kind): unknown {
  return kind === 'Yes or no' ? false : kind === 'List of texts' ? [] : undefined
}

/** The rows of a config: the required options first, stored or not, then every other key beside `own`, in the stored order. */
export function rowsOf(config: Config, own: readonly string[], requires: readonly string[]): OptionRow[] {
  const required = requires.filter((name) => !own.includes(name))
  const others = Object.keys(config).filter((name) => !own.includes(name) && !required.includes(name))

  return [...required, ...others].map((name, key) => {
    const value = has(config, name) ? config[name] : undefined

    return { key, name, kind: kindOf(value), value, added: false }
  })
}

/** What the rows write, by name: a name by its first row, never one of `own` or none, and nothing of a row with no value. */
export function writes(rows: readonly OptionRow[], own: readonly string[]): Map<string, unknown> {
  const claimed = new Set<string>()
  const values = new Map<string, unknown>()

  for (const row of rows) {
    if (row.name === '' || own.includes(row.name) || claimed.has(row.name)) {
      continue
    }

    claimed.add(row.name)

    if (row.value !== undefined) {
      values.set(row.name, row.value)
    }
  }

  return values
}

/**
 * The config with the rows' options: each where it is stored, a new one last, one with no value or no row taken out, and
 * the keys of `own` as they are. The same config where nothing changed.
 */
export function written(config: Config, rows: readonly OptionRow[], own: readonly string[]): Config {
  const values = writes(rows, own)
  const kept = Object.entries(config)
    .filter(([name]) => own.includes(name) || values.has(name))
    .map(([name, value]): [string, unknown] => [name, own.includes(name) ? value : values.get(name)])
  const next = [...kept, ...[...values].filter(([name]) => !has(config, name))]
  const before = Object.entries(config)

  return next.length === before.length && next.every(([name, value], at) => before[at]![0] === name && Object.is(before[at]![1], value)) ? config : Object.fromEntries(next)
}

/** What is wrong with the name of a row a person added: none, one the node or a field keeps, or one an earlier row has. */
export function nameFault(rows: readonly OptionRow[], row: OptionRow, taken: readonly string[]): string | null {
  if (!row.added) {
    return null
  }

  if (row.name === '') {
    return 'An option needs a name.'
  }

  if (taken.includes(row.name)) {
    return `${row.name} has a field of its own above.`
  }

  return rows.slice(0, rows.indexOf(row)).some((other) => other.name === row.name) ? `Two options are named ${row.name}.` : null
}

/** The guard's refusal of each required option it is not given, by the option's key, where the draft's check says it. */
export function refusalsOf(problems: readonly string[], guard: GuardDetail): Record<string, string> {
  const sentences = problems.flatMap((sentence): [string, string][] => {
    const said = NEEDS_OPTION.exec(sentence)?.groups

    return said?.guard === guard.name && guard.requires.includes(said.row!) ? [[said.row!, sentence]] : []
  })

  return Object.assign(Object.create(null) as Record<string, string>, Object.fromEntries(sentences))
}

/** The id of the row of an option that no field of the guard describes, in the block of the guard's options. */
export const optionRowId = (block: string, name: string): string => pathId(`${block}--option`, name)
