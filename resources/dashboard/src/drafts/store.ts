import { config } from '../config'
import { isObject } from '../plain'

export type Place = 'version' | 'time' | 'case' | 'case-set' | 'fences' | 'skill' | 'knowledge-base' | 'document' | 'settings'

export interface Entry<T = unknown> {
  place: Place
  /** What the draft is of: `{slug}/{version id}`, `{slug}/{name}`, a case's id, a skill's name, `new`, and so on. */
  id: string
  shape: number
  /** When it was last written, as ISO. */
  written: string
  /** Its name for the list, as it was when written. */
  name: string
  /** The flow or the base it belongs to, for the list's words; null where it has none. */
  of: string | null
  /** The address that opens the place. */
  to: string
  /** What the save would be checked against: a version's id, a stamp, a skill's `saved_at`. */
  against: unknown
  held: T
}

export const DAYS = 30

const DAY_MS = 24 * 60 * 60 * 1000

/** Told of one entry written, or removed where it is null; of the removal of all with no place and no id. */
type Heard = (...told: [place: Place, id: string, entry: Entry | null] | [place: null, id: null, entry: null]) => void

const listeners = new Set<Heard>()

function storage(): Storage | null {
  try {
    return window.localStorage
  } catch {
    return null
  }
}

/** The keys that begin `prefix`, taken before any is changed. */
function keysBeginning(prefix: string): string[] {
  const store = storage()

  if (store === null) {
    return []
  }

  try {
    return Array.from({ length: store.length }, (_, at) => store.key(at)).filter((key): key is string => key !== null && key.startsWith(prefix))
  } catch {
    return []
  }
}

const dashboardPrefix = (): string => `plexus:unsaved:${config().path}:`
const personPrefix = (person: string): string => `${dashboardPrefix()}${person}:`
const keyOf = (person: string, place: Place, id: string): string => `${personPrefix(person)}${place}:${id}`

function parsed(text: string | null): Entry | null {
  if (text === null) {
    return null
  }

  try {
    const value: unknown = JSON.parse(text)

    if (!isObject(value) || typeof value.shape !== 'number' || typeof value.written !== 'string' || Number.isNaN(Date.parse(value.written))) {
      return null
    }

    return value as unknown as Entry
  } catch {
    return null
  }
}

function tell(place: Place, id: string, entry: Entry | null): void {
  listeners.forEach((heard) => heard(place, id, entry))
}

/** Whether this page keeps edits at all: the host names a person to keep them under. */
export function keeps(): boolean {
  return config().person !== null
}

export function read(place: Place, id: string): Entry | null {
  const { person } = config()
  const store = storage()

  if (person === null || store === null) {
    return null
  }

  try {
    return parsed(store.getItem(keyOf(person, place, id)))
  } catch {
    return null
  }
}

/** False when nothing was kept: no person is named, or the storage refused. */
export function write(entry: Entry): boolean {
  const { person } = config()
  const store = storage()

  if (person === null || store === null) {
    return false
  }

  try {
    store.setItem(keyOf(person, entry.place, entry.id), JSON.stringify(entry))
  } catch {
    return false
  }

  tell(entry.place, entry.id, entry)

  return true
}

export function remove(place: Place, id: string): void {
  const { person } = config()
  const store = storage()

  if (person === null || store === null) {
    return
  }

  try {
    store.removeItem(keyOf(person, place, id))
  } catch {
    return
  }

  tell(place, id, null)
}

/** The person's own entries, the latest written first. */
export function listed(): Entry[] {
  const { person } = config()
  const store = storage()

  if (person === null || store === null) {
    return []
  }

  try {
    return keysBeginning(personPrefix(person))
      .map((key) => parsed(store.getItem(key)))
      .filter((entry): entry is Entry => entry !== null)
      .sort((first, second) => Date.parse(second.written) - Date.parse(first.written))
  } catch {
    return []
  }
}

/** Removes anyone's entry of this dashboard that is older than `DAYS` or cannot be read. */
export function sweep(now: Date): void {
  const store = storage()

  if (store === null) {
    return
  }

  for (const key of keysBeginning(dashboardPrefix())) {
    try {
      const entry = parsed(store.getItem(key))

      if (entry === null || now.getTime() - Date.parse(entry.written) > DAYS * DAY_MS) {
        store.removeItem(key)
      }
    } catch {
      // A storage that refuses this key is left as it is.
    }
  }
}

export function until(entry: Entry): Date {
  return new Date(Date.parse(entry.written) + DAYS * DAY_MS)
}

/** Hears the person's entries change: in other tabs by the window's `storage` event, in this tab by its own writes. Returns the stop. */
export function watch(heard: Heard): () => void {
  function ofWindow(event: StorageEvent): void {
    const { person } = config()

    if (person === null || (event.storageArea !== null && event.storageArea !== storage())) {
      return
    }

    // A storage cleared whole names no key.
    if (event.key === null) {
      heard(null, null, null)

      return
    }

    if (!event.key.startsWith(personPrefix(person))) {
      return
    }

    const rest = event.key.slice(personPrefix(person).length)
    const colon = rest.indexOf(':')

    if (colon > 0) {
      heard(rest.slice(0, colon) as Place, rest.slice(colon + 1), parsed(event.newValue))
    }
  }

  listeners.add(heard)
  window.addEventListener('storage', ofWindow)

  return () => {
    listeners.delete(heard)
    window.removeEventListener('storage', ofWindow)
  }
}
