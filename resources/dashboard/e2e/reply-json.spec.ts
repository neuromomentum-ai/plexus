import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Route } from '@playwright/test'

// A reply whose text is JSON, on a run's page and in a play's panel: laid out, its first twenty lines first, with the
// text as stored a click away. The demo's seed holds no such reply, so the real answer is changed in the test, never the
// HTML. It writes nothing.

/** Thirty items, one with a long unbroken word: the text as stored is one line, the layout is 2 + 30 × 4 lines. */
const ITEMS = Array.from({ length: 30 }, (_, i) => ({ n: i, title: i === 3 ? `Long${'word'.repeat(60)}` : `Item ${i}` }))
const STORED = JSON.stringify(ITEMS)
const LINES = 2 + 30 * 4
const PLAIN = 'Dear Ada,\nThe draft is ready.'

async function changed<T>(route: Route, change: (body: T) => void): Promise<void> {
  const real = await route.fetch()
  const body = (await real.json()) as T
  change(body)
  await route.fulfill({ response: real, json: body })
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

/** The region a run's page tells its answer in, the first finished run listed made to answer with `text`. */
async function answered(page: Page, text: string): Promise<Locator> {
  const list = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number; status: string }[] }
  const id = list.runs.find((run) => run.status === 'done')!.id
  await page.route(`**/plexus/api/runs/${id}`, (route) =>
    changed<{ run: Record<string, unknown> }>(route, ({ run }) => {
      run.output = { text, fixed: false, ended_at: 'answered', route: ['start', 'answered'] }
      run.called_model = false
    }),
  )
  await page.goto(`/plexus/runs/${id}`)
  const told = page.getByRole('region', { name: 'What was asked and what was answered' })
  await expect(told.getByRole('heading', { name: /^Answered/ })).toBeVisible()

  return told
}

/** The panel of the play opened on evaluation 1, its reply made to hold `text`. */
async function played(page: Page, text: string): Promise<Locator> {
  await page.route('**/plexus/api/evaluations/1/results/*', (route) =>
    changed<{ result: Record<string, unknown> }>(route, ({ result }) => {
      result.output = { text, fixed: false, ended_at: 'answered', route: ['start', 'answered'] }
    }),
  )
  await page.goto('/plexus/evaluations/1')
  const panel = page.getByRole('region', { name: 'The selected play' })
  await expect(panel.getByRole('heading', { name: 'The reply', exact: true })).toBeVisible()

  return panel
}

/** The laid-out text under its line, and how many lines it shows. */
const layoutOf = (where: Locator) => where.getByText('The text is JSON; it is shown laid out.', { exact: true }).locator('xpath=following-sibling::pre')
const shownLines = async (pre: Locator) => ((await pre.textContent()) ?? '').split('\n').length

async function readsLaidOut(where: Locator): Promise<void> {
  const pre = layoutOf(where)
  await expect(pre).toBeVisible()
  expect(await shownLines(pre)).toBe(20)
  await expect(pre).toContainText('"title": "Item 0"')
  await expect(pre).not.toContainText('"title": "Item 29"')
  const all = where.getByRole('button', { name: `Show all ${LINES} lines` })
  await expect(all).toHaveAttribute('aria-expanded', 'false')

  await all.click()
  expect(await shownLines(pre)).toBe(LINES)
  await expect(pre).toContainText('"title": "Item 29"')
  await expect(where.getByRole('button', { name: 'Show less' })).toHaveAttribute('aria-expanded', 'true')
  await expect(where.getByRole('group', { name: "The text, laid out" })).toBeVisible()

  await where.getByRole('button', { name: 'Show less' }).click()
  expect(await shownLines(pre)).toBe(20)

  await where.getByRole('button', { name: 'Show the text as stored' }).click()
  await expect(layoutOf(where)).toHaveCount(0)
  await expect(where.getByText('The text is JSON; it is shown laid out.')).toHaveCount(0)
  await expect(where.getByText(STORED, { exact: true })).toBeVisible()

  await where.getByRole('button', { name: 'Show it laid out' }).click()
  await expect(layoutOf(where)).toBeVisible()
}

async function readsPlain(where: Locator): Promise<void> {
  await expect(where.getByText('Dear Ada,', { exact: false })).toBeVisible()
  await expect(where.locator('p', { hasText: 'The draft is ready.' })).toHaveText(PLAIN)
  await expect(where.getByRole('button', { name: /^Show (all|the text as stored|less|it laid out)/ })).toHaveCount(0)
  await expect(where.getByText('The text is JSON; it is shown laid out.')).toHaveCount(0)
}

test('a run whose answer is JSON shows it laid out, twenty lines first, and the text as stored a click away', async ({ page }) => {
  await readsLaidOut(await answered(page, STORED))
})

test('a run whose answer is plain text shows it as it always did', async ({ page }) => {
  await readsPlain(await answered(page, PLAIN))
})

test('a play whose reply is JSON shows it laid out, twenty lines first, and the text as stored a click away', async ({ page }) => {
  await readsLaidOut(await played(page, STORED))
})

test('a play whose reply is plain text shows it as it always did', async ({ page }) => {
  await readsPlain(await played(page, PLAIN))
})

for (const width of [375, 2560]) {
  test(`the run's page and the play's panel hold at ${width} px with a JSON answer, folded and open, and pass axe`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })

    const told = await answered(page, STORED)
    await expect(layoutOf(told)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await told.getByRole('button', { name: `Show all ${LINES} lines` }).click()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await told.getByRole('button', { name: 'Show the text as stored' }).click()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await page.unrouteAll({ behavior: 'ignoreErrors' })
    const panel = await played(page, STORED)
    await expect(layoutOf(panel)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await panel.getByRole('button', { name: `Show all ${LINES} lines` }).click()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await panel.getByRole('button', { name: 'Show the text as stored' }).click()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
}
