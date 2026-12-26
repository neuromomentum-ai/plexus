import { count, date, leastSpent, millionths, spentSum } from '../format'
import { askedBy } from '../runs'
import type { ChainRow, RunChain } from '../types'

/** What a run's page says of the chain of runs it belongs to. */
export const CHAIN = {
  heading: 'Its chain',
  link: 'The runs of this chain',
  moreLink: 'the runs of this chain',
  own: 'this run',
  depth: (depth: number) => `depth ${depth}`,
  columns: { run: 'Run', status: 'Status', cost: 'Cost' },
  shown: 'Shown: the runs from the first to this one, and the first 20 that this one itself started. A chain of up to 50 runs is shown whole.',
  spent: 'Spent by the chain',
  refused: ' A start that would join the chain once it is spent is refused.',
  reached: 'The budget is asked before a run joins the chain and again when a worker takes it from the queue. A run that is being played is not cut, so the chain can end a little over it. A refusal is kept once for a flow, a reason and a minute.',
} as const

const SO_FAR = {
  running: 'So far: a run of the chain is still played. ',
  waiting: 'So far: a run of the chain waits. ',
  queued: 'So far: a run of the chain is still queued. ',
} as const

/**
 * Where the page's run stands in its chain, around the runs the line names: the one that started it and the first.
 * `awaitedBy` is the run that waits for the page's run, if one does.
 */
export function placeLine(chain: RunChain, own: number, awaitedBy: number | null): { before: string; run: number | null; middle: string; first: number | null; after: string } {
  if (chain.starter === null || chain.first === own) {
    return { before: `It began a chain of ${count(chain.runs, 'run')}.`, run: null, middle: '', first: null, after: '' }
  }

  const awaited = chain.starter === awaitedBy

  if (chain.starter === chain.first) {
    return { before: 'Started by ', run: chain.starter, middle: `, which began its chain${awaited ? ' and waits for this run' : ''}.`, first: null, after: '' }
  }

  return { before: 'Started by ', run: chain.starter, middle: `${awaited ? ', which waits for this run' : ''}, in the chain that `, first: chain.first, after: ' began.' }
}

/** The first line of the box: how many runs, how deep, and when the first one began it. */
export function lead(chain: RunChain): string {
  const began = chain.began_at === null ? 'The run that began it is no longer stored.' : `Run ${chain.first} began it on ${date(chain.began_at)}.`

  return `${count(chain.runs, 'run')}, the deepest at depth ${chain.deepest}. ${began}`
}

export const moreWords = (more: number): string => `and ${count(more, 'more run')} that this run itself started: `

/** The way to the list of the chain's runs, which is narrowed by the id of the first. */
export const runsOfChain = (chain: RunChain) => ({ name: 'runs', query: { chain: chain.first } })

/** What started a run; its stored word where there is nothing more to say. */
export const startedWords = (row: ChainRow): string => askedBy(row.triggered_by, row.caller) || row.triggered_by

/** Under the tree: the sum, or the least it can be, against its budget and whose budget it is, or the line of a chain that no budget bounds. */
export function foot(chain: RunChain): {
  soFar: string | null
  sum: { label: string; spent: string; of: string; share: number; reached: boolean; name: string } | null
  whose: { before: string; flow: { slug: string; name: string } | null; after: string } | null
  line: { before: string; strong: string; after: string } | null
} {
  const { budget, reached, unended } = chain
  const { least, why } = leastSpent(chain.partial)
  const spent = `${least}${spentSum(chain.spent_usd)}`

  if (budget === null) {
    const after = `${unended === null ? '' : ' so far'}${why}. No chain budget bounds it: its depth alone does.`

    return { soFar: null, sum: null, whose: null, line: { before: 'The chain has spent ', strong: `${spent} USD`, after } }
  }

  const of = ` of ${budget.usd} USD${why}`
  // Full only once the budget is reached: until then a start may still join.
  const share = reached ? 100 : Math.min(99, Math.floor((millionths(chain.spent_usd) * 100) / millionths(budget.usd)))

  return {
    soFar: unended === null ? null : SO_FAR[unended],
    sum: { label: CHAIN.spent, spent, of, share, reached, name: `${CHAIN.spent}: ${spent}${of}` },
    whose: whoseBudget(budget, reached),
    line: null,
  }
}

function whoseBudget(budget: NonNullable<RunChain['budget']>, reached: boolean): { before: string; flow: { slug: string; name: string } | null; after: string } {
  if (reached) {
    return { before: CHAIN.reached, flow: null, after: '' }
  }

  if (budget.default || budget.flow === null) {
    return { before: `The ${budget.usd} USD is the application's default (plexus.chain.budget).${CHAIN.refused}`, flow: null, after: '' }
  }

  return { before: `The ${budget.usd} USD is the chain budget of `, flow: budget.flow, after: `, the flow of the run that began the chain.${CHAIN.refused}` }
}
