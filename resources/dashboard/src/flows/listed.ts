import type { LocationQuery } from 'vue-router'
import { count, figure } from '../format'
import { holding } from '../graph/finder'
import { given, has } from '../plain'
import type { ListedFlow } from '../types'

export const FLOWS_ROWS = 20

export type FlowsOf = 'all' | 'active' | 'inactive' | 'failed'

/** What was typed and chosen, and how many rows are shown. */
export interface FlowsAsked {
  typed: string
  of: FlowsOf
  rows: number
}

const HELD: Record<FlowsOf, (flow: ListedFlow) => boolean> = {
  all: () => true,
  active: (flow) => flow.active_version !== null,
  inactive: (flow) => flow.active_version === null,
  failed: (flow) => flow.runs.failed > 0,
}

const WORDS: Record<FlowsOf, string> = {
  all: 'All',
  active: 'Active',
  inactive: 'No active version',
  failed: 'With failed runs',
}

const isOf = (value: string): value is FlowsOf => has(HELD, value)

/** Read from the address: `q`, `of` and `rows`. Anything else reads as nothing typed, all, twenty. */
export function askedOf(query: LocationQuery): FlowsAsked {
  const of = given(query, 'of')
  const rows = /^\d+$/.test(given(query, 'rows')) ? Number(given(query, 'rows')) : 0

  return { typed: given(query, 'q'), of: isOf(of) ? of : 'all', rows: rows > FLOWS_ROWS ? rows : FLOWS_ROWS }
}

/** Written to the address: a key is left out where it holds what `askedOf` gives without it. */
export function queryOf({ typed, of, rows }: FlowsAsked): Record<string, string> {
  return {
    ...(typed === '' ? {} : { q: typed }),
    ...(of === 'all' ? {} : { of }),
    ...(rows === FLOWS_ROWS ? {} : { rows: String(rows) }),
  }
}

/** How many flows each button holds, whatever is typed. */
export function countsOf(flows: readonly ListedFlow[]): Record<FlowsOf, number> {
  const held = (of: FlowsOf): number => flows.filter(HELD[of]).length

  return { all: held('all'), active: held('active'), inactive: held('inactive'), failed: held('failed') }
}

/** The flows of the chosen button that hold what was typed, in their order; those shown; and how many a press adds. */
export function listedOf(
  flows: ListedFlow[],
  { typed, of, rows }: FlowsAsked,
): { found: ListedFlow[]; shown: ListedFlow[]; next: number } {
  const found = holding(flows.filter(HELD[of]), typed, (flow) => ({ names: [flow.name, flow.slug], line: '' }))
  const shown = found.slice(0, rows)

  return { found, shown, next: Math.min(FLOWS_ROWS, found.length - shown.length) }
}

export const FLOWS = {
  search: 'Search by name or slug',
  button: (of: FlowsOf, flows: number): string => `${WORDS[of]} ${figure(flows)}`,
  found: (found: number, all: number): string => `${figure(found)} of ${count(all, 'flow')}`,
  next: (flows: number): string => `Show the next ${figure(flows)}`,
  /** A search that finds nothing: under a button but "All", another button may hold a flow of that name. */
  nothingNamed: (of: FlowsOf): string => (of === 'all' ? 'No flow is named so.' : 'None of these flows is named so.'),
  clear: 'Clear the search',
  noneOf: {
    active: 'No flow has an active version.',
    inactive: 'Every flow has an active version.',
    failed: 'No flow has failed runs.',
  } as Partial<Record<FlowsOf, string>>,
  which: 'Which flows are listed',
}
