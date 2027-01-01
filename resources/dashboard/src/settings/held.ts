import { count } from '../format'
import type { CatalogEntry, ProviderStatus } from '../types'

/** A provider held back: no key, not the default, and no model of the catalog names it. */
export const providerHeld = (provider: ProviderStatus): boolean => !provider.set && !provider.default && provider.models === 0

/** A model held back: Plexus brings it, nothing of it is set here, it is no default, and no node or judge uses it. */
export const modelHeld = (model: CatalogEntry): boolean =>
  model.from === 'plexus' && !model.added && model.at === null && !model.default && model.used_by === 0

/** The rows always listed, then those held back, each in the order given. */
export function parted<T>(rows: readonly T[], held: (row: T) => boolean): { listed: T[]; held: T[] } {
  return { listed: rows.filter((row) => !held(row)), held: rows.filter(held) }
}

export const HELD = {
  providers: (n: number): string => `Show the ${count(n, 'provider')} with no key and no model`,
  models: (n: number): string => `Show the ${count(n, 'model')} Plexus brings that no node uses`,
}
