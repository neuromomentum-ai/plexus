import { computed, inject, onBeforeUnmount, onMounted, provide, shallowReactive, toRaw, watch, type ComputedRef, type InjectionKey, type Ref } from 'vue'
import { sameConfig } from '../../graph/edit'
import { reread, type FormOf } from '../../graph/readers'
import { isObject, same } from '../../plain'
import type { Field, GraphNode } from '../../types'

/** The texts boxes show and cannot send, each by its box's key. */
export type Unsent = Map<string, string>

/** What a number box holds while its browser reads no number in it, whose text it does not give. */
export const BAD_INPUT = '\u0000'

interface Provided {
  map: Ref<Unsent>
  /** The key of the box with a DOM id; null for a box of a row that is gone. */
  key: (id: string) => string | null
  /** Whether the form is going away, and its boxes with it. */
  leaving: () => boolean
  /** Whether a box that goes now leaves its entry, for another box or the list of the texts without one. */
  leaves?: () => boolean
}

const UNSENT: InjectionKey<Provided> = Symbol('unsent')

/** Who shows an entry: a box, or the list of the texts without one. */
interface Holder {
  box: boolean
  /** False once it went with its form, whose entries stay. */
  drawn: boolean
  /** A box began to hold the entry in its place. */
  lost?: () => void
}

/** The holder of each entry of a map, so a box takes away no entry of another, nor one that no box holds. */
const holders = new WeakMap<Unsent, Map<string, Holder>>()

function holdersOf(map: Unsent): Map<string, Holder> {
  const held = holders.get(toRaw(map)) ?? new Map<string, Holder>()

  holders.set(toRaw(map), held)

  return held
}

/** Whether a box held the entry last: it is what a person typed there, and goes where the setting itself is put back. */
export const boxHeld = (map: Unsent, key: string): boolean => holdersOf(map).get(key)?.box === true

/** Another map goes in the place of one: who held each entry last is known of it there too, under the key `as` gives it. */
export function heldAsIn(from: Unsent, to: Unsent, as: (key: string) => string = (key) => key): void {
  for (const [key, { box }] of holdersOf(from)) {
    if (to.has(as(key))) {
      holdersOf(to).set(as(key), { box, drawn: false })
    }
  }
}

/** Makes the component a form whose boxes hold their texts in `map`; `key` turns a box's DOM id into its key there. */
export function provideUnsent(map: Ref<Unsent>, key: (id: string) => string = (id) => id): void {
  let left = false

  onBeforeUnmount(() => {
    left = true
  })
  provide(UNSENT, { map, key, leaving: () => left })
}

/** For a component whose boxes may give way to others: one that goes while `leaves` says so leaves its entry. */
export function provideLeaving(leaves: () => boolean): void {
  const above = inject(UNSENT, null)

  if (above !== null) {
    provide(UNSENT, { ...above, leaves })
  }
}

/** The key of a box of a page's form: the box's path on the page, without the id the form's ids begin with. */
export const pagePath =
  (ids: string) =>
  (id: string): string =>
    id.startsWith(`${ids}-`) ? id.slice(ids.length + 1) : id

/** For a component that draws a box by its place: the box is keyed by what `named` makes of its DOM id. */
export function provideNamed(named: (id: string) => string): void {
  const above = inject(UNSENT, null)

  if (above !== null) {
    provide(UNSENT, { ...above, key: (id: string) => above.key(named(id)) })
  }
}

/**
 * For a component whose rows' ids are what `stem` gives and the row's counter: the boxes of its rows are keyed by the row's place
 * instead, since a counter starts again in a form drawn anew. `keys` are the counters of the rows, in their order.
 * The function it returns says whether somebody typed or chose in a row: it is not as a new one starts, or a box of it holds a text.
 */
export function provideRowPlaces(stem: () => string, keys: () => readonly number[]): (key: number, row: object, fresh: object) => boolean {
  const above = inject(UNSENT, null)

  if (above === null) {
    return (_, row, fresh) => !untouched(row, fresh)
  }

  const placed = (id: string): string | null => {
    const start = stem()
    const row = id.startsWith(start) ? /^(\d+)(-.*)?$/.exec(id.slice(start.length)) : null

    if (row === null) {
      return above.key(id)
    }

    const place = keys().indexOf(Number(row[1]))

    return place < 0 ? null : above.key(`${start}${place}${row[2] ?? ''}`)
  }

  provide(UNSENT, { ...above, key: placed })

  return (key, row, fresh) => {
    const place = placed(`${stem()}${key}`)
    const inBox = place !== null && [...above.map.value.keys()].some((held) => held === place || held.startsWith(`${place}-`))

    return inBox || !untouched(row, fresh)
  }
}

/** Whether a row holds only what a new one starts with: nothing was typed or chosen in it. */
export const untouched = (row: object, fresh: object): boolean => sameConfig(row, fresh)

/** The fields, at every level, without those still as a new field starts. */
export const withoutUntouched = <T extends { key: number; fields: T[] }>(rows: readonly T[], fresh: object): T[] =>
  rows.filter(({ key, ...row }) => !untouched(row, fresh)).map((row) => ({ ...row, fields: withoutUntouched(row.fields, fresh) }))

/** An entry of the form's map as its holder keeps it: `write` puts its text under a key, `leave` ends it with what shows it. */
function entryOf(provided: Provided, map: Unsent, me: Holder): { write: (key: string | null, text: string | null) => void; leave: () => void } {
  const held = holdersOf(map)
  let at: string | null = null

  function take(key: string): void {
    if (held.get(key) === me) {
      held.delete(key)
      map.delete(key)
    }
  }

  /** A page that puts another map in place draws its form again: a holder in the former one touches neither. */
  const goes = (): boolean => provided.leaving() || provided.map.value !== map

  return {
    write(key, text) {
      if (key === null || goes()) {
        return
      }

      const stays = at === null || at === key

      if (at !== null && !stays) {
        take(at)
      }

      at = key

      if (text === null) {
        take(key)

        return
      }

      const other = held.get(key)

      held.set(key, me)
      map.set(key, text)

      // One that comes to the key from another place meets an entry about to move on itself.
      if (stays && other !== me) {
        other?.lost?.()
      }
    },
    leave() {
      if (goes() || provided.leaves?.() === true) {
        me.drawn = false
      } else if (at !== null) {
        take(at)
      }
    },
  }
}

/**
 * The text a box holds in its form: `was` is what it held when the box was drawn, and `hold`, called once in setup, keeps
 * the entry as `text` says: the text the box shows and cannot send, or null when it holds none.
 */
export function useUnsent(id: () => string): { was: () => string | undefined; hold: (text: () => string | null) => void } {
  const provided = inject(UNSENT, null)

  if (provided === null) {
    return { was: () => undefined, hold: () => {} }
  }

  const map = provided.map.value
  const entry = entryOf(provided, map, { box: true, drawn: true })

  return {
    was: () => {
      const key = provided.key(id())

      return key === null ? undefined : map.get(key)
    },
    hold(text) {
      watch(
        () => [provided.key(id()), text()] as const,
        ([key, now]) => entry.write(key, now),
        { immediate: true, flush: 'sync' },
      )
      onBeforeUnmount(entry.leave)
    },
  }
}

/**
 * The texts of a part of a form that no box shows, by their path in the part, whose boxes' DOM ids begin with `stem`. They
 * are looked for once the part is drawn and once `again` is another; one goes as a box takes it up, with `remove`, or,
 * where `owns` says it is one of its texts, as the person chooses another `owner`.
 */
export function useWithoutBox(stem: () => string, owner: () => unknown, owns: (path: string) => boolean, again: () => unknown): { texts: ComputedRef<Unsent>; remove: (path: string) => void } {
  const provided = inject(UNSENT, null)
  const listed = shallowReactive(new Map<string, { text: string; entry: ReturnType<typeof entryOf> }>())

  function remove(path: string): void {
    listed.get(path)?.entry.leave()
    listed.delete(path)
  }

  function look(): void {
    const map = provided?.map.value
    const start = provided?.key(stem()) ?? null

    if (map === undefined || start === null) {
      return
    }

    for (const [key, text] of [...map]) {
      if (key.startsWith(start) && holdersOf(map).get(key)?.drawn !== true) {
        const path = key.slice(start.length)
        const entry = entryOf(provided!, map, { box: false, drawn: true, lost: () => listed.delete(path) })

        entry.write(key, text)
        listed.set(path, { text, entry })
      }
    }
  }

  onMounted(look)
  watch(again, look, { flush: 'post' })
  // The part may move, as a check does when the one above it is removed: its texts go with it, as those of its boxes do.
  watch(
    () => provided?.key(stem()) ?? null,
    (start) => listed.forEach(({ text, entry }, path) => entry.write(start === null ? null : start + path, text)),
    { flush: 'sync' },
  )
  // At once, before the boxes of the one chosen are drawn and read what is kept under their keys.
  watch(
    owner,
    () => [...listed.keys()].filter(owns).forEach(remove),
    { flush: 'sync' },
  )
  onBeforeUnmount(() => listed.forEach(({ entry }) => entry.leave()))

  return {
    texts: computed(() => new Map([...listed].map(([path, { text }]) => [path, text]))),
    remove,
  }
}

/** A list, or other state, a box holds as one text. */
export const heldText = (held: unknown): string => JSON.stringify(held)

/** The state `heldText` wrote; null for no text and for one that is not what `is` takes. */
export function heldFrom<T>(text: string | undefined, is: (held: unknown) => held is T): T | null {
  if (text === undefined) {
    return null
  }

  try {
    const held: unknown = JSON.parse(text)

    return is(held) ? held : null
  } catch {
    return null
  }
}

export const isList = (held: unknown): held is unknown[] => Array.isArray(held)

/** Takes a list of rows, each an object holding a text under every one of `texts`. */
export const rowsWith =
  <T>(...texts: string[]) =>
  (held: unknown): held is T[] =>
    Array.isArray(held) && held.every((row) => isObject(row) && texts.every((key) => typeof row[key] === 'string'))

/** On the canvas, where one map holds the boxes of every node: the key of a node's box. */
export const nodePath = (node: string, path: string): string => `${node} ${path}`

/** Whether a key is of a box of the node. */
export const ofNode = (key: string, node: string): boolean => key.startsWith(nodePath(node, ''))

/** The key of an entry once the node `from` is `to`. */
export const renamedKey = (key: string, from: string, to: string): string => (ofNode(key, from) ? nodePath(to, key.slice(nodePath(from, '').length)) : key)

/** Gives a node's entries to another id, or takes them away where `to` is null: the node was renamed or removed. */
export function moveNode(map: Unsent, from: string, to: string | null): void {
  for (const [key, text] of [...map]) {
    if (ofNode(key, from)) {
      map.delete(key)

      if (to !== null) {
        map.set(renamedKey(key, from, to), text)
      }
    }
  }
}

/** Where a path goes on from a field's key to a box inside the field: a row's, or an inner field's; -1 for a path that does not. */
export const insideAt = (path: string): number => path.search(/--(?:row|field)-|-\d+-/)

/** Whether a path goes on from the field's key to a box inside it: only cases and conditions number their rows with no `--`. */
const isInside = (path: string, { key, kind }: Field): boolean =>
  path.startsWith(key) && insideAt(path.slice(key.length)) === 0 && (path.startsWith('--', key.length) || kind === 'cases' || kind === 'conditions')

/** The field whose box, or a box inside it, has the path in its node; none for a box no field of the form draws. */
export const fieldAt = (path: string, form: readonly Field[]): Field | undefined =>
  form.filter((field) => path === field.key || isInside(path, field)).sort((one, other) => other.key.length - one.key.length)[0]

/**
 * A kept text with its readings of nodes given new `ids` rewritten as those of its setting are. A list a box holds is read
 * back first, since a placeholder may be broken by a line; the JSON of the rest is the text itself, as it was typed.
 */
function rereadText(path: string, text: string, ids: ReadonlyMap<string, string>, form: readonly Field[]): string {
  const field = fieldAt(path, form)
  const key = field?.key ?? path
  const moved = (value: unknown): unknown => reread({ [key]: value }, ids, form).config[key]
  const held = path === 'others' ? null : heldFrom(text, isList)

  if (held === null) {
    return moved(text) as string
  }

  if (path !== key || field?.kind !== 'rows' || !rowsWith<Record<string, unknown>>()(held)) {
    return heldText(moved(held))
  }

  const items = moved(held.map((row) => row.item)) as unknown[]
  const starts = moved(held.map((row) => row.start)) as unknown[]

  return heldText(held.map((row, at) => ({ ...row, item: items[at], start: starts[at] })))
}

/** The texts on this side of a rename and on its other one, for an Undo or a Redo of it. */
export interface Sides {
  here: Unsent
  there: Unsent
}

/**
 * The texts once the node `from` is `to`: its own stand under the new id, and each one is reread by the form of its node,
 * among the `nodes` of now; one that stands as `sides` has it `here` becomes what it was `there`. The very map where nothing changes.
 */
export function renamedTexts(map: Unsent, from: string, to: string, nodes: readonly Pick<GraphNode, 'id' | 'type' | 'config'>[], formOf: FormOf, sides?: Sides): Unsent {
  const now = new Map(map)
  const ids = new Map([[from, to]])

  moveNode(now, from, to)

  for (const [key, text] of now) {
    const node = nodes.find(({ id }) => ofNode(key, id))

    if (node !== undefined) {
      now.set(key, rereadText(key.slice(nodePath(node.id, '').length), text, ids, formOf(node.type, node.config)))
    }
  }

  for (const [key, text] of map) {
    const over = renamedKey(key, from, to)
    const was = sides?.here.get(key) === text ? sides.there.get(over) : undefined

    if (was !== undefined) {
      now.set(over, was)
    }
  }

  return same([...now], [...map]) ? map : now
}
