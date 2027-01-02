import { computed, nextTick, shallowRef, watch } from 'vue'
import { sameConfig } from '../../graph/edit'
import { givenFrom, missing, notTaken, recast, withoutUnread, type GivenLevel, type GivenState } from '../../values/given'
import { changesOf, type Change } from './changes'
import type { InputField } from './inputFields'
import { provideLeaving } from './unsent'
import { groupFrom } from './values'

type Entries = Record<string, unknown>

/** How a setting holds what the rows draw, where it does not hold their entries themselves. */
export interface GivenAs {
  read: (fields: readonly InputField[], stored: Entries) => Entries
  write: (fields: readonly InputField[], given: Entries, stored: Entries) => Entries
}

const ENTRIES: GivenAs = { read: (_fields, stored) => stored, write: (_fields, given) => given }

/**
 * What the rows of given values hold for a setting, and each edit of them sent as the whole setting, undefined for one
 * with no entry. A field that is the same in another set of `fields` keeps both sides of its switch, any other is read
 * from the value; with no fields nothing is drawn, and what is held stays for the next ones.
 */
export function useGivenForm(value: () => unknown, fields: () => readonly InputField[] | null, send: (next: unknown) => void, as: GivenAs = ENTRIES) {
  /** Null for what is stored as no map of names. */
  const read = computed(() => groupFrom(value()))
  const entries = (stored: Entries): Entries => as.read(fields() ?? [], stored)
  const rows = shallowRef<GivenState>({})
  let before: readonly InputField[] = []
  /** While the boxes of other fields take the place of these: a text that cannot be sent waits for its box. */
  let changing = false

  provideLeaving(() => changing)
  watch(
    fields,
    (now, was) => {
      if (was !== undefined) {
        changing = true
        void nextTick(() => (changing = false))
      }

      if (now !== null) {
        rows.value = recast(now, before, rows.value, entries(read.value ?? {}))
        before = now
      } else {
        // Its text is kept by its key, and may be removed there meanwhile.
        rows.value = withoutUnread(before, rows.value)
      }
    },
    { immediate: true },
  )

  /** The entries no field names. */
  const others = computed(() => notTaken(fields() ?? [], entries(read.value ?? {})))
  const ungiven = computed(() => missing(fields() ?? [], rows.value))
  const made = changesOf(value)

  function write(change: Change<GivenLevel>): void {
    let changed = false
    const next = made((now) => {
      const stored = groupFrom(now) ?? {}
      const held = entries(stored)
      const { rows: given, others: left } = change({ rows: rows.value, others: notTaken(fields() ?? [], held) })
      const input = as.write(fields() ?? [], givenFrom(fields() ?? [], given, left, held), stored)

      rows.value = given
      changed = !sameConfig(input, stored)

      return !changed ? now : Object.keys(input).length === 0 ? undefined : input
    })

    if (changed) {
      send(next)
    }
  }

  return { read, rows, others, ungiven, write }
}
