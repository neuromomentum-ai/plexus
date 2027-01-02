import { expect, test } from '@playwright/test'
import { newestRun } from './api'
import { MARKUP } from './demo'
import { ALL_WIDTHS, changed, scan, sideways } from './page'

// The demo's caller calls no tool, so the answer of a seeded run is given the calls in the test.
const call = (more: object): object => ({ name: 'look_up', arguments: null, result: null, failed: false, refused: null, cost_usd: null, duration_ms: 1310, most_calls: null, ...more })
const LONG = Array.from({ length: 12 }, (_, at) => `Line ${at + 1} of what the notes say.`).join('\n')
const CALLS = [
  call({ arguments: { topic: 'opening hours', placed: { from: '2026-12-01' }, tags: ['gift', 'return'] }, result: LONG, cost_usd: '0.002000' }),
  call({ name: 'find_orders', arguments: { customer: MARKUP }, failed: true, duration_ms: 90 }),
  call({ arguments: { topic: 'x'.repeat(200) }, refused: 'limit', most_calls: 1, duration_ms: 0 }),
  call({ name: 'send_message', arguments: { text: 'Hello.' }, result: 'The message was sent.', refused: 'evaluation', duration_ms: 0 }),
]

// Fails without: each call an agent made, what it was given and gave, and one that failed or was not made, over the step's values.
test('the step of an agent lists the tools it called, at every width', async ({ page }) => {
  const id = await newestRun(page.request, 'flow=decide&triggered_by=manual')
  await page.route(`**/plexus/api/runs/${id}`, (route) =>
    changed<{ run: { steps: Record<string, unknown>[] } }>(route, ({ run }) => {
      // The failed step is the one shown first.
      Object.assign(run.steps.find((step) => step.model !== null) ?? run.steps[0]!, { type: 'agent', tools: CALLS, failure: 'The model gave no answer.' })
    }),
  )
  await page.goto(`/plexus/runs/${id}`)
  const list = page.getByRole('region', { name: 'Tools it called', exact: true })
  const rows = list.getByRole('listitem')

  for (const width of ALL_WIDTHS) {
    await page.setViewportSize({ width, height: 900 })
    await expect(rows).toHaveCount(4)
    expect(await sideways(page), `${width} px`).toBe(0)
    expect(await list.evaluate((element) => element.scrollWidth - element.clientWidth), `the list at ${width} px`).toBe(0)
  }

  await expect(rows.nth(0)).toContainText('1 look_up 1.31 s · counted as 0.002 USD')
  await expect(rows.nth(0).getByText('topic: opening hours · placed: from 2026-12-01 · tags: gift, return')).toBeVisible()
  const result = rows.nth(0).getByText(/^Line 1 of/)
  expect(await result.evaluate((element) => element.scrollHeight > element.clientHeight)).toBe(true)
  await expect(rows.nth(1).getByText(`customer: ${MARKUP}`)).toBeVisible()
  await expect(rows.nth(1).getByText('The tool failed. The model was told so and went on.')).toBeVisible()
  await expect(rows.nth(2).getByText('Not called: this tool may be called at most once in a run. The model was told so and went on.')).toBeVisible()
  await expect(rows.nth(3)).toContainText('Not called in this evaluation. The step was given this text instead: The message was sent.')
  await expect(page.locator('img[src="x"]')).toHaveCount(0)
  await scan(page)
})
