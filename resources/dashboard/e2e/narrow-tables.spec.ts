import { expect, test, type Locator, type Page } from '@playwright/test'
import { MAIL_FLOW, mailBoxOf, openMailTrigger } from './mail'
import { changed, panelOf, recordedOf, type Row } from './page'
import { fits, oneDrawing } from './tables'

// A table that does not fit its window is shown as a list of rows that says all the table says, and the boxes of a mail
// trigger, which hold no table, end inside a phone's window. What the demo's seed holds nothing of (a run that waits, an
// evaluation at its limit) is the real answer changed in the test, never the HTML. It writes nothing.

// A read the page sends through a route may still be on its way when a test ends: it is let go of, so that it throws into no other test.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

/** Gives a box once it is drawn in its own fonts: one that comes late breaks the lines anew, between two measures too. */
async function drawn(box: Locator): Promise<Locator> {
  await expect(box).toBeVisible()
  await box.evaluate(() => document.fonts.ready)

  return box
}

/** Has the list of runs or of evaluations answered with its first rows changed as given. */
async function answered(page: Page, list: 'runs' | 'evaluations', changes: Row[]): Promise<void> {
  await page.route(new RegExp(`/plexus/api/${list}(\\?[^/]*)?$`), (route) =>
    changed<Record<string, Row[]>>(route, (body) => {
      changes.forEach((change, at) => Object.assign(body[list]![at]!, change))
    }),
  )
}

/** Every text of a row of the table is in the row of the list; `instead` gives what the list says in place of one, null for nothing. */
async function saysAllOf(row: Locator, tableRow: Locator, instead: Record<string, string | null> = {}): Promise<void> {
  const said = await tableRow.evaluate((one) => {
    const words = document.createTreeWalker(one, NodeFilter.SHOW_TEXT)
    const found: string[] = []
    while (words.nextNode()) {
      found.push(words.currentNode.textContent!.trim())
    }

    return found.filter((text) => text !== '')
  })
  expect(said.length).toBeGreaterThan(4)

  for (const words of said) {
    const listed = words in instead ? instead[words]! : words
    if (listed !== null) {
      await expect(row).toContainText(listed)
    }
  }
}

/** Where the words of an element stand: the bottom of a box of no size set on their baseline. */
const baseline = (words: Locator) =>
  words.evaluate((one) => {
    const mark = document.createElement('span')
    mark.style.display = 'inline-block'
    one.append(mark)
    const at = mark.getBoundingClientRect().bottom
    mark.remove()

    return at
  })

/** The muted facts of a row, each by itself. */
const factsOf = (row: Locator) => row.locator('div', { hasText: /^\d+ \w+ \d{4}, / }).locator('> *')

const unended: Row = { status: 'waiting', failure: null, ended_at: null, duration_ms: null, cost_usd: null, go_on: null, went_on: false }

/** The first runs listed, made the widest the table has: the two kinds of wait, a refusal and a failure that has a box and went on before; then one that ended well. */
const WIDEST: Row[] = [
  { ...unended, triggered_by: 'manual', started_at: '2026-12-12T20:16:00Z', wait: { kind: 'person', round: 2, rounds: 3, due_at: '2026-12-13T14:20:00Z', late_minutes: null } },
  { ...unended, triggered_by: 'webhook', asked: null, wait: { kind: 'time', round: 1, rounds: null, due_at: '2026-12-11T07:00:00Z', late_minutes: 1440 } },
  { status: 'refused', failure: 'overlap', triggered_by: 'schedule', ended_at: null, cost_usd: null, called_model: false, asked: null, go_on: null, went_on: false },
  { status: 'failed', failure: 'provider', triggered_by: 'evaluation', ended_at: 'summarise', cost_usd: '0.004120', called_model: true, go_on: { can: true, stopped: false, place: 'step', failed_step: true, reason: null }, went_on: true },
  { status: 'done', failure: null, triggered_by: 'chat', started_at: '2026-11-30T11:52:00Z', ended_at: 'answer', duration_ms: 2410, cost_usd: '0.010000', called_model: true, go_on: null, went_on: false },
]

/** Opens the list of runs, its first runs changed as given. */
async function runs(page: Page, changes: Row[]): Promise<Locator> {
  await answered(page, 'runs', changes)
  await page.goto('/plexus/runs')

  return drawn(page.getByRole('region', { name: 'The runs' }))
}

/** What a row says in place of the table's words: of no cost, and of an empty cell, which a row has none of. */
const IN_A_ROW = { none: 'no cost', 'not known yet': null }

const RUN = /^Run \d+$/

/** The width of the window from which the list of runs is a table. */
const TABLE_FROM = 1280

// Fails without: the rows under the table's width and the table from it, one of them shown and read out, every line of both
// kept inside the box, and "went on" on the baseline of the status beside it.
test('the list of runs is rows until its table fits, with nothing beyond its box', async ({ page }) => {
  const box = await runs(page, WIDEST)
  const listed = await box.locator('tbody tr').count()

  for (const width of [375, 640, 768, 1024, TABLE_FROM - 1, TABLE_FROM]) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await oneDrawing(box, width < TABLE_FROM)
      await expect(box.getByRole(width < TABLE_FROM ? 'list' : 'table', { name: 'Runs, newest first', exact: true })).toBeVisible()
      await expect(box.getByText('Runs, newest first', { exact: true }).filter({ visible: true })).toHaveCount(1)
      await expect(box.getByRole('link', { name: RUN })).toHaveCount(listed)
      const [word, after] = ['Failed', 'went on'].map((text) => box.getByText(text, { exact: true }).filter({ visible: true }).first())
      expect(Math.abs((await baseline(word!)) - (await baseline(after!))), `the baselines at ${width} px`).toBeLessThan(1)
      await fits(page, box)
    })
  }
})

// Fails without: a fact of the table's row in its row of the list, the words `by` and `ended at` before two of them, and none said that a run has not.
test('a row of the list of runs says what the table says of the run, and opens it', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const box = await runs(page, WIDEST)
  const rows = box.getByRole('listitem')

  for (const at of WIDEST.keys()) {
    await saysAllOf(rows.nth(at), box.locator('tbody tr').nth(at), IN_A_ROW)
  }

  await expect(factsOf(rows.nth(0))).toHaveText(['12 Dec 2026, 20:16 UTC', 'by manual'])
  await expect(factsOf(rows.nth(4))).toHaveText(['30 Nov 2026, 11:52 UTC', 'by chat', '2.41 s', '0.01 USD', 'ended at answer'])
  await expect(rows.nth(2).getByText('No text was asked.', { exact: true })).toBeVisible()

  const link = rows.nth(4).getByRole('link')
  const name = (await link.textContent())!
  await link.click()
  await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
})

// Fails without: the words "no cost" in a row, over which no heading says of what the table's "none" is.
test('a row says "no cost" of a run that called no model, where the table says "none" under its heading', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const unpriced: Row = { status: 'done', failure: null, cost_usd: null, called_model: true }
  const box = await runs(page, [{ ...unpriced, called_model: false }, unpriced])

  await expect(box.getByRole('listitem').nth(0).getByText(/^(no cost|none|no price)$/)).toHaveText('no cost')
  await expect(box.getByRole('listitem').nth(0).getByText('no model was called', { exact: true })).toBeAttached()
  await expect(box.getByRole('listitem').nth(1).getByText(/^(no cost|none|no price)$/)).toHaveText('no price')

  await page.setViewportSize({ width: TABLE_FROM, height: 900 })
  await expect(box.getByRole('row').nth(1).getByText(/^(no cost|none|no price)$/)).toHaveText('none')
})

// Fails without: the flow on a line of its own on a phone and beside the link from 768 px, the status at the row's far end at both, also on a line of its own under the link.
test('the flow of a run stands under its link on a phone and beside it from 768 px', async ({ page }) => {
  const box = await runs(page, WIDEST)
  const row = box.getByRole('listitem').nth(4)

  for (const width of [375, 767, 768, TABLE_FROM - 1]) {
    await page.setViewportSize({ width, height: 900 })
    const within = (await row.boundingBox())!
    const link = (await row.getByRole('link').boundingBox())!
    const status = (await row.getByText('Done', { exact: true }).boundingBox())!
    const flow = (await row.getByText(/, version \d+/).boundingBox())!

    expect(Math.abs(status.y - link.y), `${width} px`).toBeLessThan(4)
    expect(Math.abs(within.x + within.width - 18 - status.x - status.width), `${width} px`).toBeLessThan(2)
    if (width < 768) {
      expect(flow.y, `${width} px`).toBeGreaterThanOrEqual(link.y + link.height)
    } else {
      expect(Math.abs(flow.y - link.y), `${width} px`).toBeLessThan(4)
      expect(flow.x - link.x - link.width, `${width} px`).toBeLessThan(20)
    }
  }

  await page.setViewportSize({ width: 375, height: 812 })
  const refused = box.getByRole('listitem').nth(2)
  const within = (await refused.boundingBox())!
  const reason = (await refused.getByText('the run before it had not ended', { exact: true }).boundingBox())!
  expect(reason.y).toBeGreaterThan((await refused.getByRole('link').boundingBox())!.y + 10)
  expect(Math.abs(within.x + within.width - 18 - reason.x - reason.width)).toBeLessThan(2)
})

// Fails without: a long word broken wherever the row ends, in each of the row's lines.
test('a long word in a row of the list of runs is broken inside the row', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const long = 'x'.repeat(300)
  const box = await runs(page, [{ asked: long, ended_at: long, triggered_by: long, flow: { slug: 'long', name: long }, failure: long, status: 'failed' }])

  await expect(box.getByRole('listitem').first()).toContainText(`ended at ${long}`)
  await fits(page, box)
})

// Fails without: the focus handed to the box when the window crosses the width and hides the drawing that held it, or the box out of the order of Tab where it holds rows.
test('a window that crosses the width leaves the focus in the box of the runs, and Tab goes on from it', async ({ page }) => {
  const box = await runs(page, [])
  const onward = { [TABLE_FROM]: box.getByRole('group', { name: 'Runs, newest first', exact: true }), [TABLE_FROM - 1]: box.getByRole('link', { name: RUN }).first() }

  for (const [from, to] of [[TABLE_FROM - 1, TABLE_FROM], [TABLE_FROM, TABLE_FROM - 1]] as const) {
    await page.setViewportSize({ width: from, height: 900 })
    await box.getByRole('link', { name: RUN }).nth(1).focus()
    await page.setViewportSize({ width: to, height: 900 })
    await expect(box).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(onward[to]!).toBeFocused()
  }

  // The box holds rows now, so it is no tab stop: the way back from the first link passes it.
  await page.keyboard.press('Shift+Tab')
  await expect(onward[TABLE_FROM - 1]!).not.toBeFocused()
  await expect(box).not.toBeFocused()
})

/** The width of the window from which the list of evaluations is a table. */
const EVALUATIONS_TABLE_FROM = 768

/** The first evaluations listed, made the widest the table has; then one of a single play that has cost nothing yet. */
const EVALUATIONS: Row[] = [
  { status: 'passed', overruled: 12, ended_because: null, abandoned: false, results: 1240, cost_usd: '0.004120', cost_partial: true, started_at: '2026-12-30T09:00:00Z' },
  { status: 'error', ended_because: 'It reached its spending limit of 1234.50 USD after 118 of 120 plays.', results: 118, cost_usd: '1234.560000', cost_partial: true },
  { status: 'running', ended_because: null, abandoned: false, results: 1, cost_usd: '0.000000', cost_partial: false, started_at: '2026-11-29T16:40:00Z' },
]

/** Opens the list of evaluations, its first evaluations changed as given. */
async function evaluations(page: Page, changes: Row[]): Promise<Locator> {
  await answered(page, 'evaluations', changes)
  await page.goto('/plexus/evaluations')

  return drawn(page.getByRole('region', { name: 'The evaluations' }))
}

// Fails without: the rows of the evaluations under the table's width and the table from it, one of them shown and read out, and every line of both kept inside the box.
test('the list of evaluations is rows until its table fits, with nothing beyond its box', async ({ page }) => {
  const box = await evaluations(page, EVALUATIONS)
  const listed = await box.locator('tbody tr').count()

  for (const width of [375, 640, EVALUATIONS_TABLE_FROM - 1, EVALUATIONS_TABLE_FROM, 1024, 1280]) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await oneDrawing(box, width < EVALUATIONS_TABLE_FROM)
      await expect(box.getByRole(width < EVALUATIONS_TABLE_FROM ? 'list' : 'table', { name: 'Evaluations, newest first', exact: true })).toBeVisible()
      await expect(box.getByRole('link', { name: /^Evaluation \d+$/ })).toHaveCount(listed)
      await fits(page, box)
    })
  }
})

// Fails without: a fact of the table's row in its row of the list, or the word `play` or `plays` after how many there were.
test('a row of the list of evaluations says what the table says of the evaluation, and opens it', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const box = await evaluations(page, EVALUATIONS)
  const rows = box.getByRole('listitem')

  for (const at of EVALUATIONS.keys()) {
    await saysAllOf(rows.nth(at), box.locator('tbody tr').nth(at))
  }

  await expect(factsOf(rows.nth(0))).toHaveText(['30 Dec 2026, 09:00 UTC', '1,240 plays', '0.00412 USD (not whole)'])
  await expect(factsOf(rows.nth(2))).toHaveText(['29 Nov 2026, 16:40 UTC', '1 play', '0 USD'])

  const link = rows.nth(0).getByRole('link')
  const name = (await link.textContent())!
  await link.click()
  await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
})

const GROUP: Row = { name: 'answering', kind: 'quality', passed: 1176, total: 1200, rate: 0.98, threshold: 0.9, ok: true }

/** The groups of the widest gate ordinary cases make, as the API orders them: the one under the rate it needs first. */
const GROUPS: Row[] = [{ ...GROUP, name: 'declining', kind: 'safety', passed: 1188, rate: 0.99, threshold: 1, ok: false }, GROUP, { ...GROUP, name: 'publishing', kind: null, passed: 1200, rate: 1, threshold: 1 }]

/** Opens an evaluation whose gate holds the groups given, an error and a play that failed outright. */
async function gate(page: Page, groups: Row[]): Promise<Locator> {
  await page.route(/\/plexus\/api\/evaluations\/1$/, (route) =>
    changed<{ evaluation: { gate: Row } }>(route, (body) => {
      Object.assign(body.evaluation.gate, { groups, errors: 1, failed: 1 })
    }),
  )
  await page.goto('/plexus/evaluations/1')

  return drawn(page.getByRole('region', { name: 'The gate' }))
}

/** The width of the gate's own box, inside its border, from which it shows its table. */
const GATE_TABLE_FROM = 672

// Fails without: the gate's table where its own box holds it and its rows where it does not, whatever the window; a step of the window would cut it where the column beside it begins.
test('the gate is rows until its own box holds its table, also beside another column', async ({ page }) => {
  const box = await gate(page, GROUPS)
  const room = () => box.evaluate((one) => one.getBoundingClientRect().width - 2)

  for (const [width, rowsShown] of [[375, true], [640, true], [768, false], [1024, false], [1040, true], [1280, false]] as const) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await oneDrawing(box, rowsShown)
      await expect(box.getByRole(rowsShown ? 'list' : 'table', { name: 'The gate, group by group', exact: true })).toBeVisible()
      await fits(page, box)
    })
  }

  const drawn = new Set<boolean>()
  for (let width = 1112; width <= 1122; width++) {
    await page.setViewportSize({ width, height: 900 })
    const rowsShown = (await room()) < GATE_TABLE_FROM
    drawn.add(rowsShown)
    await oneDrawing(box, rowsShown)
    await fits(page, box)
  }
  expect(drawn).toEqual(new Set([true, false]))
})

// Fails without: a fact of the table's row in the group's row, the word `passed` after how many did, or the bar drawn over the row's whole width at the group's rate.
test('a row of the gate says what the table says of the group, over a bar as wide as the row', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const box = await gate(page, GROUPS)
  const rows = box.getByRole('listitem')
  await expect(rows).toHaveCount(GROUPS.length)

  for (const [at, group] of GROUPS.entries()) {
    const row = rows.nth(at)
    await saysAllOf(row, box.locator('tbody tr').nth(at))
    await expect(row.getByText(`${group.passed} of 1200 passed`, { exact: true })).toBeVisible()

    const within = (await row.boundingBox())!
    const bar = row.locator('[aria-hidden="true"].bg-line')
    const whole = (await bar.boundingBox())!
    const [rate, needed] = [(await bar.locator('> *').nth(0).boundingBox())!, (await bar.locator('> *').nth(1).boundingBox())!]
    expect(whole.x - within.x).toBeCloseTo(18, 0)
    expect(within.x + within.width - whole.x - whole.width).toBeCloseTo(18, 0)
    expect(rate.width / whole.width).toBeCloseTo(group.rate as number, 2)
    expect((needed.x - whole.x) / whole.width).toBeCloseTo(group.threshold as number, 2)
  }

  await expect(box.getByText('1 play ended in an error and is counted in no group.', { exact: true })).toBeVisible()
  await expect(box.getByText('1 play failed outright.', { exact: true })).toBeVisible()
})

// Fails without: the sentence of a gate with no group outside the table, which a phone does not show.
test('a gate that holds no group says so once, on a phone and beside the table', async ({ page }) => {
  const box = await gate(page, [])

  for (const width of [375, 1280]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(box.getByText('The gate holds no group.', { exact: true }).filter({ visible: true })).toHaveCount(1)
    await expect(box.getByRole('list')).toHaveCount(0)
    await fits(page, box)
  }
})

// Fails without: a long word broken wherever the row ends, in each line of an evaluation's row and of a group's.
test('a long word in a row of the evaluations or of the gate is broken inside the row', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const long = 'x'.repeat(300)

  const listed = await evaluations(page, [{ status: 'error', ended_because: long, flow: { slug: 'long', name: long } }])
  await expect(listed.getByRole('listitem').first()).toContainText(long)
  await fits(page, listed)

  const box = await gate(page, [{ ...GROUP, name: long, kind: long }])
  await expect(box.getByRole('listitem').first()).toContainText(long)
  await fits(page, box)
})

/** The width of the window from which a flow's latest runs, and what changed between two versions, are tables. */
const FLOW_TABLES_FROM = 768

/** Opens a flow's page, the first of its latest runs changed as given. */
async function latestRuns(page: Page, changes: Row[]): Promise<Locator> {
  await answered(page, 'runs', changes)
  await page.goto('/plexus/flows/decide/versions')
  const box = page.getByRole('region', { name: 'Its latest runs' })
  await expect(box.getByRole('link', { name: RUN }).first()).toBeVisible()

  return drawn(box)
}

// Fails without: the rows of a flow's latest runs under the table's width and the table from it, one of them shown and read out, and every line of both kept inside the box.
test("a flow's latest runs are rows until their table fits, with nothing beyond its box", async ({ page }) => {
  const box = await latestRuns(page, [...WIDEST.slice(1), { status: 'refused', failure: 'resting', triggered_by: 'evaluation', cost_usd: null, called_model: false }])

  for (const width of [375, 640, FLOW_TABLES_FROM - 1, FLOW_TABLES_FROM, 1024, 1280]) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await oneDrawing(box, width < FLOW_TABLES_FROM)
      await expect(box.getByLabel('Rows of the runs', { exact: true }).filter({ visible: true })).toHaveCount(1)
      await expect(box.getByRole('link', { name: RUN })).toHaveCount(5)
      await fits(page, box)
    })
  }
})

// Fails without: a fact of the table's row in its row of the list, the word `by` before who started the run, "no cost" for "none", and nothing said of a cost not known yet.
test("a row of a flow's latest runs says what the table says of the run, and opens it", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const box = await latestRuns(page, WIDEST)
  const rows = box.getByRole('listitem')

  for (const at of WIDEST.keys()) {
    await saysAllOf(rows.nth(at), box.locator('tbody tr').nth(at), IN_A_ROW)
  }

  await expect(factsOf(rows.nth(0))).toHaveText(['12 Dec 2026, 20:16 UTC', 'by manual'])
  await expect(factsOf(rows.nth(2)).last()).toContainText('no cost')
  await expect(factsOf(rows.nth(4))).toHaveText(['30 Nov 2026, 11:52 UTC', 'by chat', '0.01 USD'])

  const link = rows.nth(4).getByRole('link')
  const name = (await link.textContent())!
  await link.click()
  await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
})

/** Two settings more: one stored in another form, which a note says, and one that is no text but holds a long one. */
const SETTINGS: Row[] = [
  { path: ['data', 'retries'], was: 1, was_set: true, now: 1, now_set: true },
  { path: ['data', 'schema'], was: [{ words: `${'word '.repeat(500)}and the last` }], was_set: true, now: [{ words: 'x'.repeat(300) }], now_set: true },
]

/** Opens the comparison of versions 2 and 3 of `revised`, with `settings` among those of the node `loud`, by their paths as the API orders them, and gives the box of that node's settings. */
async function comparison(page: Page, settings: Row[]): Promise<Locator> {
  const path = (setting: Row) => (setting.path as string[]).join('\0')
  await page.route(/\/plexus\/api\/versions\/\d+\/compare\/\d+$/, (route) =>
    changed<{ comparison: { nodes: { changed: { id: string; settings: Row[] }[] } } }>(route, (body) => {
      const loud = body.comparison.nodes.changed.find((node) => node.id === 'loud')!
      loud.settings = [...loud.settings, ...settings].sort((a, b) => (path(a) < path(b) ? -1 : 1))
    }),
  )
  await page.goto('/plexus/flows/revised/versions')

  return drawn(page.getByRole('region', { name: 'Settings of loud' }))
}

/** Opens a page and gives the box of its list. */
async function boxOn(page: Page, path: string, role: 'group' | 'region', name: string | RegExp): Promise<Locator> {
  await page.goto(`/plexus/${path}`)

  return drawn(page.getByRole(role, { name, exact: true }))
}

/**
 * `rows` and `table` give what holds the focus in each drawing: the table's is the rows' where it is not given. `kept`:
 * the width only lays one drawing out anew, so what holds the focus keeps it.
 */
interface Crossed {
  list: string
  widths: [number, number]
  opened: (page: Page) => Promise<Locator>
  rows?: (box: Locator) => Locator
  table?: (box: Locator) => Locator
  kept?: true
}

const CROSSED: Crossed[] = [
  {
    list: 'the evaluations',
    widths: [640, 768],
    opened: (page) => evaluations(page, []),
    rows: (box) => box.getByRole('link', { name: /^Evaluation \d+$/ }).nth(1),
    table: (box) => box.getByRole('group', { name: 'Evaluations, newest first', exact: true }),
  },
  {
    list: "a flow's latest runs",
    widths: [640, 768],
    opened: (page) => latestRuns(page, []),
    rows: (box) => box.getByRole('link', { name: RUN }).nth(1),
    table: (box) => box.getByRole('region', { name: 'Rows of the runs', exact: true }),
  },
  {
    list: 'what changed',
    widths: [640, 768],
    opened: (page) => comparison(page, []),
    rows: (box) => box.getByRole('button', { name: /^Show all [\d,]+ characters$/ }).first(),
    table: (box) => box.getByRole('group', { name: 'Settings of loud', exact: true }),
  },
  {
    list: 'the gate, whose rows hold nothing to focus',
    widths: [640, 768],
    opened: (page) => gate(page, GROUPS),
    table: (box) => box.getByRole('group', { name: 'The gate, group by group', exact: true }),
  },
  {
    list: 'the models',
    widths: [1023, 1024],
    opened: (page) => boxOn(page, 'settings', 'group', 'Models'),
    rows: (box) => box.getByRole('button', { name: 'Edit demo-model', exact: true }),
  },
  {
    list: 'the times of every flow, whose cards become two beside each other',
    widths: [673, 674],
    opened: (page) => boxOn(page, 'schedules', 'region', 'The times'),
    rows: (box) => box.getByRole('button', { name: /^Edit the time / }).first(),
    kept: true,
  },
  {
    list: 'the times of every flow, whose cards become a table',
    widths: [947, 948],
    opened: (page) => boxOn(page, 'schedules', 'region', 'The times'),
    rows: (box) => box.getByRole('button', { name: /^Edit the time / }).first(),
    table: (box) => box.getByRole('button', { name: /^Actions for the time / }).first(),
  },
  {
    list: "the times of every flow, whose rows' menus become buttons",
    widths: [1157, 1158],
    opened: (page) => boxOn(page, 'schedules', 'region', 'The times'),
    rows: (box) => box.getByRole('button', { name: /^Actions for the time / }).first(),
    table: (box) => box.getByRole('button', { name: /^Edit the time / }).first(),
  },
  {
    list: "a flow's conversations",
    widths: [639, 640],
    opened: (page) => boxOn(page, 'flows/assistant/conversations', 'group', '3 conversations'),
    rows: (box) => box.getByRole('link', { name: 'user-42', exact: true }),
  },
  {
    list: "a flow's cases",
    widths: [639, 640],
    opened: (page) => boxOn(page, 'flows/cased/cases', 'group', /^\d+ cases$/),
    rows: (box) => box.getByRole('link', { name: 'answering-2', exact: true }),
  },
]

// Fails without: the focus handed to the box of both drawings when the width hides the one that holds it: the focus falls to the page, and the next Tab leaves the list.
for (const { list, widths: [narrow, wide], opened, rows, table = rows, kept } of CROSSED) {
  test(`a window that crosses the width leaves the focus in the box of ${list}`, async ({ page }) => {
    await page.setViewportSize({ width: narrow, height: 900 })
    const box = await opened(page)

    if (rows !== undefined) {
      await rows(box).focus()
      await page.setViewportSize({ width: wide, height: 900 })
      await expect(kept ? rows(box) : box).toBeFocused()
    }

    await page.setViewportSize({ width: wide, height: 900 })
    await table!(box).focus()
    await page.setViewportSize({ width: narrow, height: 900 })
    await expect(kept ? table!(box) : box).toBeFocused()
  })
}

/** A version's heading over its values: its number, and the start of its hash after the word a screen reader is given. */
async function headings(page: Page, slug: string): Promise<(number: number) => string> {
  const { versions } = (await (await page.request.get(`/plexus/api/flows/${slug}/versions`)).json()) as { versions: { number: number; hash: string }[] }

  return (number) => `Version ${number} hash ${versions.find((version) => version.number === number)!.hash.slice(0, 8)}`
}

// Fails without: the rows of what changed under the tables' width and the tables from it, one of them shown and read out, and every value kept inside the box, also beside the versions from 1280 px.
test('what changed between two versions is rows until its tables fit, with nothing beyond their boxes', async ({ page }) => {
  for (const [name, opened] of [
    ['Settings of loud', () => comparison(page, SETTINGS)],
    ['Instructions of draft-message', () => page.goto('/plexus/flows/held-skills/versions?from=1&to=2')],
  ] as const) {
    await page.unrouteAll({ behavior: 'wait' })
    await opened()
    const box = page.getByRole('region', { name, exact: true })
    for (const width of [375, 640, FLOW_TABLES_FROM - 1, FLOW_TABLES_FROM, 1024, 1279, 1280]) {
      await test.step(`${name}, ${width} px`, async () => {
        await page.setViewportSize({ width, height: 900 })
        await oneDrawing(box, width < FLOW_TABLES_FROM)
        await expect(box.getByRole(width < FLOW_TABLES_FROM ? 'list' : 'table', { name, exact: true })).toBeVisible()
        await fits(page, box)
      })
    }
  }
})

// Fails without: in a setting's row its name, each version's value under that version's heading and the table's note under both; in a skill's, the two instructions with no name.
test('a row of what changed says the setting and its value in each version, with the note the table has', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const of = await headings(page, 'revised')
  const rows = (await comparison(page, SETTINGS)).getByRole('listitem')
  await expect(rows).toHaveCount(5)
  await expect(rows.nth(0)).toHaveText(`data › pitch${of(2)}not set${of(3)}shrill`)
  await expect(rows.nth(1)).toHaveText(`data › retries${of(2)}1${of(3)}1Stored in another form (such as 1 and 1.0); read as the same value.`)
  await expect(rows.nth(3)).toHaveText(`data › volume${of(2)}high${of(3)}not set`)

  await page.unrouteAll({ behavior: 'wait' })
  const held = await headings(page, 'held-skills')
  await page.goto('/plexus/flows/held-skills/versions?from=1&to=2')
  const skill = page.getByRole('region', { name: 'Instructions of draft-message' }).getByRole('listitem')
  await expect(skill).toHaveCount(1)
  await expect(skill).toHaveText(new RegExp(`^${held(1)}When the reader asks for a message, .*${held(2)}`))
})

// Fails without: one state for the two drawings of a value, a text's and a JSON's alike: a window that crosses the width would fold it again, or unfold it.
test('a long value unfolded in one drawing of what changed is unfolded in the other', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const box = await comparison(page, SETTINGS)
  const text = box.getByRole('group', { name: /^text of loud, version \d$/ })
  const unfold = box.getByRole('button', { name: /^Show all [\d,]+ characters$/ })
  const fold = box.getByRole('button', { name: 'Show less', exact: true })
  const last = box.getByText('and the last').filter({ visible: true })

  await unfold.first().click()
  await box.getByRole('button', { name: 'Show all', exact: true }).click()
  for (const width of [375, FLOW_TABLES_FROM]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(text).toHaveCount(1)
    await expect(text).toHaveAccessibleName('text of loud, version 2')
    await expect(unfold).toHaveCount(1)
    await expect(last).toHaveCount(1)
  }

  await fold.first().click()
  await fold.first().click()
  for (const width of [FLOW_TABLES_FROM, 375]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(fold).toHaveCount(0)
    await expect(text).toHaveCount(0)
    await expect(last).toHaveCount(0)
  }
})

// Fails without: what a reader unfolded forgotten with the comparison it was unfolded in: a value of the next one can have the same label.
test('another comparison starts with its long values folded', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const of = await headings(page, 'revised')
  const box = await comparison(page, [])
  const text = box.getByRole('group', { name: /^text of loud, version \d$/ })
  await box.getByRole('button', { name: /^Show all [\d,]+ characters$/ }).first().click()
  await expect(text).toHaveCount(1)

  const panel = page.getByRole('region', { name: 'What changed' })
  await panel.getByLabel('From', { exact: true }).selectOption('3')
  await panel.getByLabel('To', { exact: true }).selectOption('2')
  await panel.getByRole('button', { name: 'Compare', exact: true }).click()
  await expect(box.getByRole('listitem').first()).toHaveText(`data › pitch${of(3)}shrill${of(2)}not set`)
  await expect(text).toHaveCount(0)
})

// Fails without: a long word broken wherever the row ends, in each line of a run's row and of a setting's.
test("a long word in a row of a flow's latest runs or of what changed is broken inside the row", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const long = 'x'.repeat(300)

  const listed = await latestRuns(page, [{ status: 'failed', failure: long, triggered_by: long }])
  await expect(listed.getByRole('listitem').first()).toContainText(`by ${long}`)
  await fits(page, listed)

  await page.unrouteAll({ behavior: 'wait' })
  const box = await comparison(page, [{ path: [long], was: long.slice(150), was_set: true, now: long, now_set: true }])
  await expect(box.getByRole('listitem').last()).toContainText(long)
  await fits(page, box)
})

// Fails without: the cells' narrower sides under 640 px, without which the table is 5 px wider than a phone's box, and the sides they have from there.
test('the table of node types fits a phone, with the sides of its cells as they were from 640 px', async ({ page }) => {
  await page.goto('/plexus/components')
  const box = page.getByRole('region', { name: 'Node types' })

  for (const [width, side] of [[375, 16], [639, 16], [640, 24]] as const) {
    await page.setViewportSize({ width, height: 900 })
    await expect(box.getByRole('table')).toBeVisible()
    await fits(page, box)
    expect(await box.locator('th, td').evaluateAll((cells) => [...new Set(cells.flatMap((cell) => [getComputedStyle(cell).paddingLeft, getComputedStyle(cell).paddingRight]))])).toEqual([`${side}px`])
  }
})

// Fails without: the values of a kept mail, and the rows of a mail trigger's conditions, wrapped inside their boxes on a phone.
test("a mail trigger's form and its box on the flow's page end inside a phone's window", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 1040 })
  await page.goto(`${MAIL_FLOW}/versions`)
  await expect(recordedOf(mailBoxOf(page)).getByRole('listitem')).toHaveCount(1)
  await fits(page, mailBoxOf(page))

  await openMailTrigger(page)
  await fits(page, panelOf(page))
})
