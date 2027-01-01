import { expect, type Page } from '@playwright/test'
import { applied, type Row } from './page'

// A run that is played, made in the test: its steps, and the answers to a page's reads of it. Nothing is stored.

export const step = (sequence: number, node: string, type: string, port: string | null, duration: number | null, calls: boolean, running: number | null = null): Row => ({
  sequence, node_id: node, type, port, duration_ms: duration, cost_usd: calls ? '0.000100' : null, provider: calls ? 'demo' : null,
  model: calls ? 'demo-model' : null, input_tokens: calls ? 400 : 0, output_tokens: calls ? 60 : 0, cache_read_tokens: 0, cache_write_tokens: 0,
  input: null, output: null, error: null, failure: null, loaded_skills: [], turns: null, kept_skills: [], running_ms: running,
})

export interface Readings {
  reads: () => number
  /** Runs the page's clock, and what the server says of the time goes on with it. */
  runFor: (ms: number) => Promise<void>
  /** The same in one jump, each timer that is due fired once. */
  pass: (ms: number) => Promise<void>
  /** Waits until every read the page made has been answered and applied. */
  settled: () => Promise<void>
}

/**
 * Answers each read of run `id` with the demo's run `base`, given what `change` makes of the milliseconds since the
 * first read. A `base` that is not `id` lets a run that no row holds be read.
 */
export async function readingsOf(page: Page, id: number, change: (since: number) => Row, base: number = id): Promise<Readings> {
  let reads = 0
  let fulfilled = 0
  let first: number | null = null
  // The milliseconds the page's clock has been run, which no real time has passed for.
  let skipped = 0

  await page.route(`**/plexus/api/runs/${id}`, async (route) => {
    reads += 1
    first ??= Date.now()
    const response = await route.fetch({ url: route.request().url().replace(new RegExp(`/runs/${id}$`), `/runs/${base}`) })
    const body = (await response.json()) as { run: Row }
    Object.assign(body.run, { id }, change(Date.now() - first + skipped))
    await route.fulfill({ response, json: body })
    fulfilled += 1
  })

  return {
    reads: () => reads,
    // The time is added before the clock is run, so that a read made by a tick of that run is answered with it.
    runFor: async (ms) => {
      skipped += ms
      await page.clock.runFor(ms)
    },
    pass: async (ms) => {
      skipped += ms
      await page.clock.fastForward(ms)
    },
    // Every read that reached this route has been given to the page, and a request of the page, sent after them and
    // answered after them, is back: the page has applied them, and the clock may be run without ending one at its limit.
    settled: async () => {
      await expect.poll(() => fulfilled === reads).toBe(true)
      await applied(page)
    },
  }
}
