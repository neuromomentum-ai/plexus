import { expect, test, type Locator, type Page } from '@playwright/test'
import { ALL_WIDTHS, atEveryWidth, box, changed, withClipboard } from './page'

// A reply whose text is JSON, on a run's page and in a play's panel: shown by its fields, or laid out as JSON, and copied
// as it is stored. The demo's seed holds no such reply, so the real answer is changed in the test, never the HTML. It
// writes nothing.

/** Thirty items, one with a long unbroken word: the text as stored is one line, the layout is 2 + 30 × 4 lines. */
const ITEMS = Array.from({ length: 30 }, (_, i) => ({ n: i, title: i === 3 ? `Long${'word'.repeat(60)}` : `Item ${i}` }))
const STORED = JSON.stringify(ITEMS)
const LINES = 2 + 30 * 4
/** A number too long for a browser's own reading, and a key named twice. */
const AS_WRITTEN = '{"order": 12345678901234567890, "tag": "first", "tag": "second"}'
const PLAIN = 'Dear Ada,\nThe draft is ready.'
const OPENED = 'The text is JSON. Shown by its fields.'
const AS_STORED = 'Shown as it is stored, laid out.'

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

/** The region a run's page tells its answer in, a finished run listed made to answer with `text`. */
async function answered(page: Page, text: string, which = 0): Promise<Locator> {
  const list = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number; status: string }[] }
  const id = list.runs.filter((run) => run.status === 'done')[which]!.id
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

const radio = (where: Locator, label: string, side: 'Fields' | 'JSON') =>
  where.getByRole('radiogroup', { name: `${label}, shown as`, exact: true }).getByRole('radio', { name: side, exact: true })

/** The laid-out text under its line, and how many lines it shows. */
const layoutOf = (where: Locator) => where.getByText(AS_STORED, { exact: true }).locator('xpath=following-sibling::div//pre')
const shownLines = async (pre: Locator) => ((await pre.textContent()) ?? '').split('\n').length

async function readsFieldsThenJson(where: Locator, label: string): Promise<void> {
  await expect(where.getByText(OPENED, { exact: true })).toBeVisible()
  await expect(where.getByText('30 items', { exact: true })).toBeVisible()
  await expect(where.getByRole('definition').filter({ hasText: /^Item 29$/ })).toBeVisible()
  await expect(radio(where, label, 'Fields')).toHaveAttribute('aria-checked', 'true')

  await radio(where, label, 'JSON').click()
  await expect(where.getByText(OPENED)).toHaveCount(0)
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
  await expect(where.getByRole('group', { name: label, exact: true })).toBeVisible()
  await where.getByRole('button', { name: 'Show less' }).click()
  expect(await shownLines(pre)).toBe(20)
}

async function readsPlain(where: Locator, label: string): Promise<void> {
  await expect(where.locator('p', { hasText: 'The draft is ready.' })).toHaveText(PLAIN)
  await expect(where.getByRole('radiogroup', { name: `${label}, shown as` })).toHaveCount(0)
  await expect(where.getByText(OPENED)).toHaveCount(0)
}

// Fails without: the two views of a run's answer, and a plain answer with neither.
test('a run whose answer is JSON shows its fields, and as JSON its first twenty lines; a plain answer shows as it is', async ({ page }) => {
  await readsFieldsThenJson(await answered(page, STORED), 'Answered')
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await readsPlain(await answered(page, PLAIN), 'Answered')
})

// Fails without: a play's reply read by the same viewer.
test('a play whose reply is JSON shows its fields, and as JSON its first twenty lines; a plain reply shows as it is', async ({ page }) => {
  await readsFieldsThenJson(await played(page, STORED), 'The reply')
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await readsPlain(await played(page, PLAIN), 'The reply')
})

// Fails without: the chosen view kept by the browser, for this page read again and for another run.
test('the view chosen holds after a reload and on another run', async ({ page }) => {
  const told = await answered(page, STORED)
  await radio(told, 'Answered', 'JSON').click()
  await page.reload()
  await expect(radio(told, 'Answered', 'JSON')).toHaveAttribute('aria-checked', 'true')

  const other = await answered(page, STORED, 1)
  await expect(radio(other, 'Answered', 'JSON')).toHaveAttribute('aria-checked', 'true')
  await expect(layoutOf(other)).toBeVisible()
})

// Fails without: the stored text on the clipboard, and what "Copy" says standing where it pushes nothing under the pointer.
test('"Copy" takes the stored text, and "Copied." moves neither the switch nor the button', async ({ page }) => {
  await withClipboard(page)
  const told = await answered(page, STORED)
  const copy = told.getByRole('button', { name: 'Copy, Answered', exact: true })
  const views = told.getByRole('radiogroup', { name: 'Answered, shown as', exact: true })
  await expect(copy).toBeVisible()
  const before = [await box(views), await box(copy)]

  await copy.click()

  await expect(told.getByRole('status').filter({ hasText: 'Copied.' })).toBeVisible()
  expect(await page.evaluate(() => window.__copied)).toBe(STORED)
  expect([await box(views), await box(copy)]).toEqual(before)
})

// Fails without: a number of 20 digits and a key named twice read from the text's own characters.
test('the fields hold a number of 20 digits and a key named twice as they are written', async ({ page }) => {
  const told = await answered(page, AS_WRITTEN)

  // The answer's own viewer: what was asked may have rows too.
  const answer = told.locator('[class*="@container/value"]').filter({ has: page.getByRole('radiogroup', { name: 'Answered, shown as' }) })

  await expect(answer.getByRole('term')).toHaveText(['order', 'tag', 'tag'])
  await expect(answer.getByRole('definition')).toHaveText(['12345678901234567890', 'first', 'second'])
})

// Fails without: the fields kept inside their box at every width, and read by a screen reader.
test("the run's page holds a JSON answer at every width, by its fields and as JSON, and passes axe", async ({ page }) => {
  const told = await answered(page, STORED)
  await expect(told.getByText('30 items', { exact: true })).toBeVisible()
  await atEveryWidth(page, "a run's answer by its fields", { widths: ALL_WIDTHS })
  await radio(told, 'Answered', 'JSON').click()
  await atEveryWidth(page, "a run's answer as JSON", { widths: ALL_WIDTHS })
})

// Fails without: the two views kept inside the panel of a play at every width, and read by a screen reader.
test("the play's panel holds a JSON reply at every width, as JSON and by its fields, and passes axe", async ({ page }) => {
  await radio(await answered(page, STORED), 'Answered', 'JSON').click()
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  const panel = await played(page, STORED)
  await expect(layoutOf(panel)).toBeVisible()
  await atEveryWidth(page, "a play's reply as JSON", { widths: ALL_WIDTHS })
  await radio(panel, 'The reply', 'Fields').click()
  await atEveryWidth(page, "a play's reply by its fields", { widths: ALL_WIDTHS })
})

// Fails without: "Show all" standing only under a text that the six lines of its box cut.
test('a text of 638 characters in the rest of an output has "Show all" in a narrow box, and none in a wide one', async ({ page }) => {
  const list = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number; status: string }[] }
  const id = list.runs.find((run) => run.status === 'done')!.id
  const body = 'word '.repeat(128).slice(0, 638)
  await page.route(`**/plexus/api/runs/${id}`, (route) =>
    changed<{ run: Record<string, unknown> }>(route, ({ run }) => {
      run.output = { text: PLAIN, body, fixed: false, ended_at: 'answered', route: ['start', 'answered'] }
    }),
  )
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto(`/plexus/runs/${id}`)
  const told = page.getByRole('region', { name: 'What was asked and what was answered' })
  const all = told.getByRole('button', { name: 'Show all 638 characters' })
  await expect(told.getByRole('definition').filter({ hasText: 'word word' })).toBeVisible()
  await expect(all).toHaveCount(0)

  await page.setViewportSize({ width: 375, height: 900 })
  await expect(all).toBeVisible()
})

// Fails without: a step's panel and a play's panel as wide as their row gives them, past 560 px.
test("at 1920 px a step's panel and a play's panel take the width their row gives them", async ({ page }) => {
  await page.setViewportSize({ width: 1920, height: 1080 })
  const fills = async (panel: Locator) => {
    const [drawn, row] = [await box(panel), await box(panel.locator('xpath=..'))]
    expect(drawn.width).toBeGreaterThan(560)
    expect(Math.abs(drawn.x + drawn.width - row.x - row.width)).toBeLessThanOrEqual(1)
  }

  await answered(page, PLAIN)
  await fills(page.getByRole('region', { name: /^Step \d+/ }))
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await fills(await played(page, PLAIN))
})
