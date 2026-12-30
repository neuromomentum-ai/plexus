import { ref, type Ref } from 'vue'
import { ApiError, get } from './api'
import { typeName } from './components/fields/inputFields'
import { useLatest } from './latest'
import type { LinePart } from './lineParts'
import { same } from './plain'
import { UNREAD } from './startFields'
import type { ReturnedField } from './types'

/** What `GET flows/{slug}/returns` answers of the flow's newest version; with no version, `version` null and both lists empty. */
interface FlowReturns {
  version: number | null
  active: number | null
  /** The nodes a run may end at, and whether each says what it gives. */
  endings: { node: string; type: string; says: boolean }[]
  rows: ReturnedField[]
}

/** What a version of a flow returns, as `GET flows/{slug}/returns` answers it. */
export type Returns = FlowReturns & { version: number }

/** Nothing says what the flow returns: it is gone, or it has no version. */
export const NOTHING_SAID = 'nothing'

/** What the read of a chosen flow's returns came to: the returns, NOTHING_SAID, or UNREAD where it failed. */
export type ReturnsRead = Returns | typeof NOTHING_SAID | typeof UNREAD

/** The returns of a read that holds them; null while it is read, and for one that holds none. */
export const returnsIn = (read: ReturnsRead | null): Returns | null => (read === null || typeof read === 'string' ? null : read)

async function readReturns(flow: string): Promise<ReturnsRead> {
  try {
    const answer = await get<Partial<FlowReturns>>(`flows/${encodeURIComponent(flow)}/returns`)

    return typeof answer.version === 'number' && Array.isArray(answer.endings) && Array.isArray(answer.rows) ? (answer as Returns) : NOTHING_SAID
  } catch (error) {
    return error instanceof ApiError && error.status === 404 ? NOTHING_SAID : UNREAD
  }
}

/** The last read of a panel, by what it asked: held outside the form, it outlives a redraw of it. */
export interface HeldReturns {
  asked: string | null
  read: Promise<ReturnsRead> | null
}

export const noReturnsHeld = (): HeldReturns => ({ asked: null, read: null })

/**
 * What the chosen flow returns: null with none chosen and while it is read. The page's own flow, `own`, is read once more
 * when `version`, the number of the version the page shows, changes. What `held` holds of the same is not asked again,
 * but for a read that failed; `again` reads the same flow once more.
 */
export function useReturns(chosen: () => string | null, own: () => string | undefined, version: () => number | undefined, held: HeldReturns = noReturnsHeld()): { read: Ref<ReturnsRead | null>; again: () => void } {
  const tries = ref(0)
  const asked = (): string | null => (chosen() === null ? null : JSON.stringify([chosen(), chosen() === own() ? version() : null]))
  const release = (): void => {
    Object.assign(held, noReturnsHeld())
  }

  async function reading(flow: string): Promise<ReturnsRead> {
    const read = readReturns(flow)
    held.read = read

    if ((await read) === UNREAD && held.read === read) {
      release()
    }

    return read
  }

  const read = useLatest(
    () => `${tries.value} ${asked()}`,
    () => {
      const now = asked()

      if (held.asked !== now) {
        held.asked = now
        held.read = null

        return now === null ? null : reading(chosen()!)
      }

      return held.read
    },
  )

  return {
    read,
    again: () => {
      release()
      tries.value++
    },
  }
}

/** What stands in the help's place under the choice of a flow that is the one the trigger starts. */
export const OWN_FLOW = 'This flow itself. Each of its runs starts the next, until the chain is as deep as it may be (plexus.chain.max_depth).'

/** The words of the fields a flow trigger ticks among what its flow returns. */
export const RETURNS = {
  choose: 'Choose a flow to see what it returns.',
  stored: 'Nothing says which fields this flow returns, so these are shown as stored.',
  nothing: 'Nothing says which fields this flow returns.',
  unread: 'What the flow returns could not be read.',
  again: 'Read again',
  failed: 'A failed run holds no output, so no field goes with it, and with a condition it starts nothing.',
  newest: (version: number): string => `The fields are those version ${version} returns, the newest version of the flow.`,
  active: (version: number): string => `Version ${version}, the active one, runs now.`,
  lacks: (version: number): string => `Version ${version} does not return it.`,
  full: (most: number): string => `${most} are ticked, the most that may go. Untick one to tick another.`,
  refused: {
    name: 'It cannot go: its name holds a character other than a letter, a digit, _ or -.',
    length: 'It cannot go: its path is longer than 190 characters.',
  },
}

/** What is said where `Refused` is ticked. */
export const REFUSED_HOLDS: LinePart[] = ['A refused run holds only ', { code: 'text' }, ", the refusal's words."]

const onlyAt = (ends: readonly string[]): LinePart[] => ['Only where the run ends at ', ...ends.flatMap((end, at) => (at === 0 ? [{ code: end }] : [', ', { code: end }])), '.']

/** A line for each ending that does not say what it gives. */
export const silentLines = (returns: Returns): LinePart[][] =>
  returns.endings.filter((ending) => !ending.says).map((ending) => [{ code: ending.node }, ' does not say what it gives, so its fields are not listed.'])

/** The version whose fields are listed, and the active one where that is another. */
export const versionWords = ({ version, active }: Returns): string => (active === null || active === version ? RETURNS.newest(version) : `${RETURNS.newest(version)} ${RETURNS.active(active)}`)

/** A field to tick: its path, its name as it is drawn, how many groups it is drawn under, its type in words, and the notes under it. */
export interface ReturnedRow {
  path: string
  name: string
  depth: number
  type: string | null
  ticked: boolean
  /** It cannot go into a run. */
  refused: boolean
  notes: { parts: LinePart[]; warn: boolean }[]
}

/**
 * The fields the flow returns, in their order, a group's by their last name under it; then each stored path the version
 * does not return. With no returns read, the stored paths alone; with `tickedOnly`, no row that is not ticked.
 */
export function returnedRows(stored: readonly string[], returns: Returns | null, tickedOnly = false): ReturnedRow[] {
  const drawn = new Map<string, { field: ReturnedField; depth: number }>()

  const rows = (returns?.rows ?? []).map((field): ReturnedRow => {
    const above = field.path.slice(0, Math.max(0, field.path.lastIndexOf('.')))
    const held = drawn.get(above)
    // A name that holds a dot is no field of the text beside it.
    const group = held !== undefined && ['group', 'any'].includes(held.field.type) ? held : undefined
    const depth = group === undefined ? 0 : group.depth + 1
    drawn.set(field.path, { field, depth })
    const groupSaysIt = group !== undefined && same(group.field.ends, field.ends) && (!tickedOnly || stored.includes(above))

    return {
      path: field.path,
      name: group === undefined ? field.path : field.path.slice(above.length + 1),
      depth,
      type: typeName(field.type, field.list),
      ticked: stored.includes(field.path),
      refused: field.refused !== null,
      notes: [
        ...(field.ends === null || groupSaysIt ? [] : [{ parts: onlyAt(field.ends), warn: false }]),
        ...(field.refused === null ? [] : [{ parts: [RETURNS.refused[field.refused]], warn: false }]),
      ],
    }
  })

  return [
    ...rows.filter((row) => row.ticked || !tickedOnly),
    ...[...new Set(stored)]
      .filter((path) => !drawn.has(path))
      .map((path) => ({ path, name: path, depth: 0, type: null, ticked: true, refused: false, notes: returns === null ? [] : [{ parts: [RETURNS.lacks(returns.version)], warn: true }] })),
  ]
}

/** The stored paths after one is ticked or unticked, in the order of the rows and each once; nothing where none is left. */
export function pathsToStore(stored: readonly string[], returns: Returns | null, path: string, ticked: boolean): string[] | undefined {
  const next = returnedRows(ticked ? [...stored, path] : stored.filter((one) => one !== path), returns, true).map((row) => row.path)

  return next.length === 0 ? undefined : next
}
