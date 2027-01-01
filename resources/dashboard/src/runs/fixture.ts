import { effectScope } from 'vue'
import type { RunAnswer, RunDetail, RunStep } from '../types'

const LOOP = 'each_item'

const step = (node_id: string, type: string, over: Partial<RunStep> = {}): RunStep => ({
  sequence: 0, node_id, type, port: 'out', duration_ms: 12, cost_usd: null, provider: null, model: null,
  input_tokens: 0, output_tokens: 0, cache_read_tokens: 0, cache_write_tokens: 0, input: null, output: null,
  error: null, failure: null, loaded_skills: [], called: null, said: false, tried_again: null, undone: false, ...over,
})

const agent = (node_id: string, cost_usd: string, over: Partial<RunStep> = {}): RunStep =>
  step(node_id, 'agent', { provider: 'anthropic', model: 'claude-haiku-5-5', cost_usd, ...over })

const FAILED = {
  failure: 'provider',
  error: 'NeuroMomentum\\Plexus\\Exceptions\\AgentFailed: The provider answered 529.',
}

const BEFORE = [step('start', 'trigger.schedule'), agent('pick_news', '0.004200')]

/** The rows as the server numbers them. */
export const numbered = (rows: readonly RunStep[]): RunStep[] => rows.map((row, at) => ({ ...row, sequence: at + 1 }))

/** The rows of an item: the loop's own, `summarize` and `translate`; with `fails`, `summarize` failed so. */
export function itemRows(number: number, of: number, fails: Partial<RunStep> | null = null): RunStep[] {
  const item = { loop: LOOP, number, of }
  const loop = step(LOOP, 'foreach', { port: 'each', output: { item: { title: 'The tram line' }, number, of }, item })

  return fails === null
    ? [loop, agent('summarize', '0.001500', { item }), agent('translate', '0.000600', { item })]
    : [loop, agent('summarize', '0.000000', { ...FAILED, item, ...fails })]
}

/** The rows as they are read while the last of them is at work: it has no port, and a loop's own names no item yet. */
export function lastAtWork(rows: readonly RunStep[]): RunStep[] {
  const { item, ...last } = rows.at(-1)!
  const named = item && last.type !== 'foreach' ? { item } : {}

  return [...rows.slice(0, -1), { ...last, ...named, port: null, duration_ms: null, cost_usd: null, output: null }]
}

/** The row by which the loop ends. */
export const loopDone = (skipped = 0): RunStep =>
  step(LOOP, 'foreach', { port: 'done', output: { results: [], skipped } })

/** A pass of the loop over `of` items, `skips` the numbers of those it skipped, which the server says left by `error`. */
export function passed(of: number, skips: readonly number[] = []): RunStep[] {
  const items = Array.from({ length: of }, (_, at) => at + 1)

  const skipped = { port: 'error', skipped: true as const }

  return [
    ...items.flatMap((number) => itemRows(number, of, skips.includes(number) ? skipped : null)),
    loopDone(skips.length),
  ]
}

/** The forty rows of a run that skipped item 7 of 12 and ended done. */
export const SKIPPED_ONE = numbered([
  ...BEFORE,
  ...passed(12, [7]),
  step('reshape', 'transform'),
  step('publish', 'tool'),
])

/** The rows of a run that failed at `summarize` in item 7 of 12. */
export const FAILED_AT_SEVEN = numbered([
  ...BEFORE,
  ...[1, 2, 3, 4, 5, 6].flatMap((number) => itemRows(number, 12)),
  ...itemRows(7, 12, { port: null }),
])

/** What the pure readers of a run ask of it. */
export const runOf = (status: string, steps: RunStep[], over: Partial<RunDetail> = {}): RunDetail =>
  ({ status, steps, ...over }) as RunDetail

/** An answer of run 412 in this status, with this many steps played. */
export const reading = (status: string, steps: number, over: Partial<RunDetail> = {}): RunAnswer => ({
  run: runOf(status, numbered(Array.from({ length: steps }, (_, at) => step(`step_${at + 1}`, 'agent'))), { id: 412, expired: false, ...over }),
  chain: null,
})

/** What `make` returns, made in a scope of its own. */
export const inScope = <T>(make: () => T): T => effectScope().run(make)!
