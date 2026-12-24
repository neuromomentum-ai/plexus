import type { ChainRow, RunChain } from '../types'

const at = (began: string, seconds: number): string => new Date(Date.parse(began) + seconds * 1000).toISOString()

/** A run done `ms` after it began, `seconds` into its chain. */
function rowOf(began: string, id: number, origin: number | null, depth: number, flow: [string, string], seconds: number, ms: number, over: Partial<ChainRow> = {}): ChainRow {
  return {
    id, origin, depth, flow: { slug: flow[0], name: flow[1] }, status: 'done', failure: null, expired: false,
    triggered_by: 'manual', caller: null,
    at: at(began, seconds), started_at: at(began, seconds), finished_at: at(began, Math.floor(seconds + ms / 1000)), duration_ms: ms,
    cost_usd: '0.004000', called_model: true, ...over,
  }
}

const byEnd = (slug: string): Partial<ChainRow> => ({ triggered_by: 'flow', caller: `flow:${slug}` })
const byRecord = (name: string): Partial<ChainRow> => ({ triggered_by: 'record', caller: `record:${name}` })
const refused = (failure: string): Partial<ChainRow> => ({ status: 'refused', failure, cost_usd: null, called_model: false, duration_ms: null })

const SEVEN = '2026-12-13T10:42:00.000Z'

/** A chain of seven runs, one of them still played: read 7.6 s after it began, from the page of run 5122. */
export function sevenRuns(over: Partial<RunChain> = {}): RunChain {
  const row = (id: number, origin: number | null, depth: number, flow: [string, string], seconds: number, ms: number, more: Partial<ChainRow>) => rowOf(SEVEN, id, origin, depth, flow, seconds, ms, more)

  return {
    first: 5120, began_at: SEVEN, read_at: at(SEVEN, 7.6), starter: 5120, runs: 7, deepest: 2, unended: 'running', whole: true, more: 0,
    spent_usd: '0.0142', budget: { usd: '0.50', flow: { slug: 'order-follow-up', name: 'Order follow-up' }, default: false }, reached: false,
    rows: [
      row(5120, null, 0, ['order-follow-up', 'Order follow-up'], 0, 2100, { ...byRecord('orders'), cost_usd: '0.003100' }),
      row(5121, 5120, 1, ['stock-check', 'Stock check'], 2, 1200, { ...byEnd('order-follow-up'), cost_usd: '0.001200' }),
      row(5122, 5120, 1, ['paid-order-thanks', 'Paid order, thanks'], 2, 1840, { ...byEnd('order-follow-up'), cost_usd: '0.002700' }),
      row(5123, 5120, 1, ['audit-trail', 'Audit trail'], 2, 900, { ...byEnd('order-follow-up'), cost_usd: '0.001400' }),
      row(5124, 5121, 2, ['supplier-mail', 'Supplier mail'], 3, 3020, byRecord('products')),
      row(5125, 5122, 2, ['customer-note', 'Customer note'], 4, 1100, { cost_usd: '0.001800' }),
      row(5126, 5122, 2, ['daily-digest', 'Daily digest'], 4, 0, { ...byEnd('paid-order-thanks'), status: 'running', finished_at: null, duration_ms: null, cost_usd: null, called_model: false }),
    ],
    ...over,
  }
}

const SPENT = '2026-12-13T10:43:00.000Z'

/** A chain of five that spent its budget, two of them refused for it: from the page of run 5306. */
export function spentChain(over: Partial<RunChain> = {}): RunChain {
  const row = (id: number, origin: number | null, depth: number, flow: [string, string], seconds: number, ms: number, more: Partial<ChainRow>) => rowOf(SPENT, id, origin, depth, flow, seconds, ms, more)

  return {
    first: 5301, began_at: SPENT, read_at: at(SPENT, 60), starter: 5304, runs: 5, deepest: 3, unended: null, whole: true, more: 0,
    spent_usd: '0.5021', budget: { usd: '0.50', flow: { slug: 'order-follow-up', name: 'Order follow-up' }, default: false }, reached: true,
    rows: [
      row(5301, null, 0, ['order-follow-up', 'Order follow-up'], 0, 1350, { ...byRecord('orders'), cost_usd: '0.214000' }),
      row(5302, 5301, 1, ['stock-check', 'Stock check'], 1, 1800, { ...byEnd('order-follow-up'), cost_usd: '0.188100' }),
      row(5303, 5301, 1, ['audit-trail', 'Audit trail'], 1, 0, { ...byEnd('order-follow-up'), ...refused('chain_budget') }),
      row(5304, 5302, 2, ['supplier-mail', 'Supplier mail'], 3, 2700, { ...byRecord('products'), cost_usd: '0.100000' }),
      row(5306, 5304, 3, ['supplier-follow-up', 'Supplier follow-up'], 6, 0, { ...byEnd('supplier-mail'), ...refused('chain_budget') }),
    ],
    ...over,
  }
}

const BIG = '2026-12-13T02:00:00.000Z'

/** A part of a chain of 312: the line to run 6044 and the first 20 of the 61 that it started, one of them failed. */
export function bigChain(over: Partial<RunChain> = {}): RunChain {
  const row = (id: number, origin: number | null, depth: number, flow: [string, string], seconds: number, ms: number, more: Partial<ChainRow>) => rowOf(BIG, id, origin, depth, flow, seconds, ms, more)

  return {
    first: 6001, began_at: BIG, read_at: at(BIG, 3600), starter: 6002, runs: 312, deepest: 4, unended: null, whole: false, more: 41,
    spent_usd: '1.2048', budget: { usd: '5.00', flow: { slug: 'nightly-import', name: 'Nightly import' }, default: false }, reached: false,
    rows: [
      row(6001, null, 0, ['nightly-import', 'Nightly import'], 0, 1350, { triggered_by: 'schedule', caller: 'schedule:nightly', cost_usd: '0.000500' }),
      row(6002, 6001, 1, ['product-sync', 'Product sync'], 1, 1800, byEnd('nightly-import')),
      row(6044, 6002, 2, ['restock', 'Restock'], 3, 2700, byRecord('products')),
      ...Array.from({ length: 20 }, (_, nth) =>
        row(6101 + nth, 6044, 3, ['supplier-mail', 'Supplier mail'], 6, 1350, { ...byEnd('restock'), ...(nth === 2 ? { status: 'failed', failure: 'provider', cost_usd: '0.000200' } : {}) }),
      ),
    ],
    ...over,
  }
}

/** A line of `runs` runs, each started by the one before it, from the page of the last. */
export function deepChain(runs: number): RunChain {
  const rows = Array.from({ length: runs }, (_, depth) => rowOf(SEVEN, 5400 + depth, depth === 0 ? null : 5399 + depth, depth, ['restock', 'Restock'], depth, 1000, depth === 0 ? {} : byRecord('products')))

  return { ...sevenRuns(), first: 5400, starter: runs < 2 ? null : 5398 + runs, runs, deepest: runs - 1, unended: null, budget: null, spent_usd: '0.0099', rows }
}
