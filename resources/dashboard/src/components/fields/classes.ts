import { has, isObject } from '../../plain'
type Config = Record<string, unknown>
type Classes = Record<string, { labels: Record<string, string> }>

/** A class as its rows draw it: `key` is the row's own, never a typed name, and the labels stand in their rows' order. */
export interface ClassRow {
  key: string
  name: string
  labels: { key: string; name: string; meaning: string }[]
}

/** What a class's name may not be, with what a run's output holds under it. */
const HELD: Record<string, string> = { reason: "the model's reason", route: 'the way the run went', ended_at: 'where the run ended' }

const NAME = /^[a-z0-9_]+$/

/** A name as the server takes one for a class or a label: a-z, digits and _, and not digits alone. */
export const soundName = (name: string): boolean => NAME.test(name) && !/^[0-9]+$/.test(name)

/** A class's name the server and a version's save take: sound, and none a run's output holds. */
export const soundClass = (name: string): boolean => soundName(name) && !has(HELD, name)

const byName = (a: { name: string }, b: { name: string }): number => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0)
/** An object stored with nothing in it, which arrives as []. */
const emptyStored = (value: unknown): boolean => value === undefined || value === null || (Array.isArray(value) && value.length === 0)

/**
 * The rows of a stored class map, classes and labels in the order of their names; null where rows cannot draw it: no
 * object, a class with no `labels` or a key beside it, labels that are no object, a meaning that is no text.
 */
export function listed(stored: unknown): ClassRow[] | null {
  if (emptyStored(stored)) {
    return []
  }

  if (!isObject(stored)) {
    return null
  }

  const rows: ClassRow[] = []

  for (const [at, [name, definition]] of Object.entries(stored).entries()) {
    if (!isObject(definition) || Object.keys(definition).length !== 1 || !has(definition, 'labels')) {
      return null
    }

    const labels = Array.isArray(definition.labels) && definition.labels.length === 0 ? {} : definition.labels

    if (!isObject(labels) || Object.values(labels).some((meaning) => typeof meaning !== 'string')) {
      return null
    }

    rows.push({ key: `c${at}`, name, labels: Object.entries(labels).map(([label, meaning], each) => ({ key: `c${at}l${each}`, name: label, meaning: meaning as string })).sort(byName) })
  }

  return rows.sort(byName)
}

/** The cases ticked to have a port of their own, in the order the form draws them; none for anything but a list. */
export const stopsOf = (value: unknown): string[] =>
  (Array.isArray(value) ? ['refused', 'cut'].filter((stop) => value.includes(stop)) : [])

/** Whether a stored class map holds a class with a key beside its labels. */
export function holdsKeyBesideLabels(stored: unknown): boolean {
  return isObject(stored) && Object.values(stored).some((definition) => isObject(definition) && has(definition, 'labels') && Object.keys(definition).length > 1)
}

/** How many of each name the rows hold. */
const counted = (rows: readonly { name: string }[]): Map<string, number> => rows.reduce((counts, row) => counts.set(row.name, (counts.get(row.name) ?? 0) + 1), new Map<string, number>())

/**
 * Each row by the name it is written under: its own where no other row has it or last had it, else its last whole name
 * (`last`, by key). A row with neither is left out.
 */
function byWritten<T extends { key: string; name: string }>(rows: readonly T[], last: ReadonlyMap<string, string>): Map<string, T> {
  const counts = counted(rows)
  const written = new Map<string, T>()

  for (const row of rows) {
    const own = row.name !== '' && counts.get(row.name) === 1 && !rows.some((other) => other.key !== row.key && last.get(other.key) === row.name)
    const name = own ? row.name : last.get(row.key)

    if (name !== undefined && !written.has(name)) {
      written.set(name, row)
    }
  }

  return written
}

/** The names in the stored order where the stored object holds them, then the rest in the rows' order. */
const inStoredOrder = (names: Iterable<string>, stored: Config): string[] => {
  const given = [...names]

  return [...Object.keys(stored).filter((name) => given.includes(name)), ...given.filter((name) => !has(stored, name))]
}

/**
 * The class map the rows write: a class or a label whose name is empty or doubled under its last name in `last` (its
 * stored one, where `moved()` took it back), a class nobody changed as its stored object, and the stored object itself
 * where nothing changed.
 */
export function written(rows: ClassRow[], stored: unknown, classLast: ReadonlyMap<string, string>, labelLast: ReadonlyMap<string, string>): Classes {
  const base = isObject(stored) ? stored : {}
  const classes = byWritten(rows, classLast)
  let same = classes.size === Object.keys(base).length
  const next: Classes = {}

  for (const name of inStoredOrder(classes.keys(), base)) {
    const labels = new Map([...byWritten(classes.get(name)!.labels, labelLast)].map(([label, row]) => [label, row.meaning]))
    const was = base[name]
    const wasLabels = isObject(was) && Object.keys(was).length === 1 ? (emptyStored(was.labels) ? {} : was.labels) : null
    const kept = isObject(wasLabels) && Object.keys(wasLabels).length === labels.size && [...labels].every(([label, meaning]) => has(wasLabels, label) && wasLabels[label] === meaning)

    if (kept) {
      next[name] = was as Classes[string]
    } else {
      same = false
      next[name] = { labels: Object.fromEntries(inStoredOrder(labels.keys(), isObject(wasLabels) ? wasLabels : {}).map((label) => [label, labels.get(label)!])) }
    }
  }

  return same ? (stored as Classes) : next
}

/**
 * The sentence of each fault, by where it is said: a class's name by the class's key, its count of labels by
 * `{key}/labels`, a label's name by the label's key and its meaning by `{key}/meaning`. A stop is a fault in the routing class alone.
 */
export function faults(rows: ClassRow[], stops: string[], route: string | null): Map<string, string> {
  const said = new Map<string, string>()
  const classes = counted(rows)

  for (const row of rows) {
    const name = row.name

    if (name === '') {
      said.set(row.key, 'A class needs a name.')
    } else if (has(HELD, name)) {
      said.set(row.key, `A class cannot be named ${name}: that name holds ${HELD[name]}.`)
    } else if (!soundName(name)) {
      said.set(row.key, "A class's name is small letters, digits and _, and not digits alone.")
    } else if (classes.get(name)! > 1) {
      said.set(row.key, `Two classes are named ${name}.`)
    }

    if (row.labels.length < 2 || row.labels.length > 20) {
      said.set(`${row.key}/labels`, 'A class needs 2 to 20 labels.')
    }

    const labels = counted(row.labels)

    for (const label of row.labels) {
      if (label.name === '') {
        said.set(label.key, 'A label needs a name.')

        continue
      }

      if (labels.get(label.name)! > 1) {
        said.set(label.key, `Two labels are named ${label.name}.`)
      } else if (route !== null && name === route && stops.includes(label.name)) {
        said.set(label.key, `${label.name} is also a stop of this node: a port may be only one of them.`)
      }

      if (label.meaning.trim() === '') {
        said.set(`${label.key}/meaning`, `Say what ${label.name} means, in one sentence.`)
      }
    }
  }

  return said
}

/**
 * Rows moved from their last whole name (`last`, by key) to a whole one: not empty, sound, no other row's. A move onto
 * a row's last name stands only while that row moves too, and none onto a `taken` port no row holds (a stop's, a removed
 * label's edge). A row that moved, or had no last name and holds a free one, takes its name in `last`. A row whose name
 * is not whole moves back to its stored name (`back`, by key) where that name is free.
 */
export function moved(
  rows: readonly { key: string; name: string }[],
  last: Map<string, string>,
  sound: (name: string) => boolean = soundName,
  taken: readonly string[] = [],
  back: ReadonlyMap<string, string> = new Map(),
): { from: string; to: string }[] {
  const counts = counted(rows)
  const whole = rows.filter((row) => row.name !== '' && sound(row.name) && counts.get(row.name) === 1)
  const holder = (name: string, key: string): string | undefined => rows.find((row) => row.key !== key && last.get(row.key) === name)?.key
  let standing = whole.filter((row) => last.has(row.key) && last.get(row.key) !== row.name)
  let settled = false

  while (!settled) {
    const keys = new Set(standing.map((row) => row.key))
    const next = standing.filter((row) => {
      const other = holder(row.name, row.key)

      return other === undefined ? !taken.includes(row.name) : keys.has(other)
    })

    settled = next.length === standing.length
    standing = next
  }

  const moves = standing.map((row) => ({ from: last.get(row.key)!, to: row.name }))

  for (const row of whole.filter((one) => !last.has(one.key) && holder(one.name, one.key) === undefined && !taken.includes(one.name))) {
    last.set(row.key, row.name)
  }

  for (const row of standing) {
    last.set(row.key, row.name)
  }

  for (const row of rows.filter((one) => !whole.includes(one) && last.has(one.key))) {
    const name = back.get(row.key)

    if (name !== undefined && name !== last.get(row.key) && sound(name) && !counts.has(name) && holder(name, row.key) === undefined && !taken.includes(name)) {
      moves.push({ from: last.get(row.key)!, to: name })
      last.set(row.key, name)
    }
  }

  return moves
}

const labelNames = (definition: unknown): string[] => (isObject(definition) && isObject(definition.labels) ? Object.keys(definition.labels) : [])

/** The stored name at a drawn name's place: its own where `stored` holds it, else the one at its index no row holds. */
function placed(name: string, drawn: readonly string[], rows: readonly { name: string }[], stored: readonly string[]): string | undefined {
  if (stored.includes(name)) {
    return name
  }

  const at = stored[drawn.indexOf(name)]

  return at === undefined || rows.some((row) => row.name === at) ? undefined : at
}

/** The name the stored version (`was`) holds for each class and each label drawn from `drawn`, by the row's key. */
export function storedNames(rows: readonly ClassRow[], drawn: unknown, was: unknown): { classes: Map<string, string>; labels: Map<string, string> } {
  const classes = new Map<string, string>()
  const labels = new Map<string, string>()

  if (!isObject(drawn) || !isObject(was)) {
    return { classes, labels }
  }

  for (const row of rows) {
    const name = placed(row.name, Object.keys(drawn), rows, Object.keys(was))

    if (name !== undefined) {
      classes.set(row.key, name)
      for (const label of row.labels) {
        const stored = placed(label.name, labelNames(drawn[row.name]), row.labels, labelNames(was[name]))

        if (stored !== undefined) {
          labels.set(label.key, stored)
        }
      }
    }
  }

  return { classes, labels }
}
