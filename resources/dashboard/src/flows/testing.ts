import type { ListedFlow } from '../types'

/** A flow as `GET flows` lists it: with an active version and no failed run, unless said. */
export const listedFlow = (name: string, slug: string, more: { active?: boolean; failed?: number } = {}): ListedFlow => ({
  slug,
  name,
  active_version: more.active === false ? null : { id: 1, number: 1, hash: 'a1', evaluation: null, documents: { behind: [], unreadable: [] } },
  latest_version: null,
  versions: 1,
  runs: { total: 12, failed: more.failed ?? 0, by_trigger: {} },
  time_limit: null,
  budget: null,
  cases: null,
  last_evaluated: null,
  unattended_unwell: 0,
})
