import { expect, test, type Locator, type Page, type Route } from '@playwright/test'
import { changed as answered, ranAgo } from './scheduler'
import { fits } from './tables'

// The trigger of a flow that starts at a record or at a Laravel event, as it is read: the box on the flow's page, the
// canvas, the list of runs and the page of a refused run. They read three flows of listened() in workbench/database/
// seeders/DemoSeeder.php: `order-follow-up`, whose trigger only watches the record `orders` and has kept the newest 100
// of the 4,012 firings it counted; `paid-thanks`, which is on for the event `order-paid` and has two done runs and one
// refused; and `paid-order-thanks`, which is on for an order that comes to be paid, makes one run of an order's events
// within 30 seconds, and has four done runs, one refused and two that wait. What the demo has no row for (fields the
// application changed, a value of 5,000 characters, a scheduler that runs) is the real answer changed, never the HTML.
// It writes nothing: listener-setting.spec.ts sets the mode, on a demo of its own.

const RECORD = "How this flow is started: by a record's event"
const EVENT = 'How this flow is started: by an event'
const FLOW = /\/plexus\/api\/flows\/(order-follow-up|paid-order-thanks)$/

/** From a phone to a very wide screen. */
const WIDTHS = [375, 768, 1024, 1280, 1920, 2560]

/** From this window on, what was recorded stands beside the trigger. */
const TWO_FROM = 1024

type Row = Record<string, unknown>

/** Answers the flow's read with the real answer beside a scheduler that runs, its trigger and the number of its active version changed. */
const changed = (page: Page, change?: Parameters<typeof answered>[2]): Promise<void> => answered(page, FLOW, change)

const boxOf = (page: Page, name: string) => page.getByRole('region', { name, exact: true })
const partOf = (box: Locator) => box.getByRole('group', { name: 'The trigger', exact: true })
const recordedOf = (box: Locator) => box.getByRole('list', { name: 'What it would have started, newest first', exact: true })
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
/** The dashed box under a trigger's card: the one link of the drawing is its way to the flow's page. */
const dashedOf = (page: Page) => page.locator('.vue-flow').locator('.border-dashed').filter({ hasText: "Set on the flow's page" })

async function shown(page: Page, slug: string, name: string): Promise<Locator> {
  await page.goto(`/plexus/flows/${slug}/versions`)
  const box = boxOf(page, name)
  await expect(partOf(box)).toBeVisible()

  return box
}

test.beforeEach(({ page }) => changed(page))

// A read the page sends through a route may still be on its way when a test ends: it is let go of.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.describe('on a window of 1280 px', () => {
  test.use({ viewport: { width: 1280, height: 1040 } })

  // Fails without: the box of a record's trigger on the flow's page: its lead, its facts, its mode with the count, and what it recorded.
  test("a record's trigger that only watches says what it listens to, what it counted and the five newest it kept", async ({ page }) => {
    const box = await shown(page, 'order-follow-up', RECORD)

    await expect(box.getByRole('button', { name: 'Run now', exact: true })).toBeVisible()
    await expect(box.getByText("A run starts when a record of orders is created or updated, once the change is committed. Each run is queued and meets this flow's fences.", { exact: true })).toBeVisible()
    await expect(box.getByRole('term')).toHaveText(['Record', 'Events', 'Fields that may go'])
    await expect(box.getByRole('definition')).toHaveText(['orders', 'created, updated', 'id, status, total'])

    const part = partOf(box)
    await expect(part.getByText('Watching only', { exact: true })).toBeVisible()
    await expect(part.getByText('It starts nothing. It records what it would have started: 4,012 runs since 9 Dec 2026, 14:20 UTC.', { exact: true })).toBeVisible()
    await expect(part.getByRole('button')).toHaveText(['Turn on', 'Turn off'])
    // Filled, beside an outlined one.
    await expect(part.getByRole('button', { name: 'Turn on the trigger', exact: true })).toHaveCSS('background-color', 'rgb(24, 24, 27)')
    await expect(part.getByRole('button', { name: 'Turn off the trigger', exact: true })).toHaveCSS('background-color', 'rgb(255, 255, 255)')

    await expect(recordedOf(box).getByRole('listitem')).toHaveText([
      /^13 Dec 2026, 10:42:31 UTC\s*updated\s*orders 4713\s*changed: total\s*\{ "id": 4713, "status": "new", "total": 58 \}$/,
      /^13 Dec 2026, 10:42:19 UTC\s*created\s*orders 4713\s*\{ "id": 4713, "status": "new", "total": 0 \}$/,
      /^13 Dec 2026, 10:42:07 UTC\s*updated\s*orders 4711\s*changed: status\s*\{ "id": 4711, "status": "paid", "total": 129\.5 \}$/,
      /^13 Dec 2026, 10:41:55 UTC\s*created\s*orders 4712\s*\{ "id": 4712, "status": "new", "total": 42 \}$/,
      /^13 Dec 2026, 10:40:12 UTC\s*updated\s*orders 4698\s*changed: status, total\s*\{ "id": 4698, "status": "refunded", "total": 0 \}$/,
    ])
    await expect(box.getByText('The 5 newest of 100 kept.', { exact: true })).toBeVisible()
  })

  // Fails without: the earlier firings read from the last one shown, and the focus given to the first of them where the button stays.
  test('"Show 20 more" brings twenty older ones, counts them in the foot and gives the focus to the first of them', async ({ page }) => {
    const box = await shown(page, 'order-follow-up', RECORD)
    const rows = recordedOf(box).getByRole('listitem')
    await expect(rows).toHaveCount(5)
    await box.getByRole('button', { name: 'Show 20 more', exact: true }).press('Enter')

    await expect(rows).toHaveCount(25)
    await expect(rows.nth(5)).toBeFocused()
    await expect(box.getByText('The 25 newest of 100 kept.', { exact: true })).toBeVisible()
    await expect(box.getByRole('button', { name: 'Show 20 more', exact: true })).toBeVisible()
  })

  // Fails without: the box of an event's trigger, and no list of what was recorded while the trigger is on.
  test("an event's trigger that is on says that it starts runs, offers to stop it, and lists nothing recorded", async ({ page }) => {
    const box = await shown(page, 'paid-thanks', EVENT)

    await expect(box.getByText("A run starts when the application raises order-paid, once an open transaction is committed. Each run is queued and meets this flow's fences.", { exact: true })).toBeVisible()
    await expect(box.getByRole('term')).toHaveText(['Event', 'Fields that may go'])
    await expect(box.getByRole('definition')).toHaveText(['order-paid', "what the application's code answers for this event"])

    const part = partOf(box)
    await expect(part.getByText('On', { exact: true })).toBeVisible()
    await expect(part.getByText('It starts a run for each event it listens to. Its runs are in the list of runs.', { exact: true })).toBeVisible()
    await expect(part.getByRole('button')).toHaveText(['Watch only', 'Turn off'])
    await expect(box.getByText(/^What it would have started/)).toHaveCount(0)
  })

  // Fails without: the conditions and the window of the stored trigger in the box, and the number of firings that wait, as the server reads them.
  test('a trigger with conditions and a window says what it starts a run for, what makes one run, and how many wait', async ({ page }) => {
    const box = await shown(page, 'paid-order-thanks', RECORD)

    await expect(box.getByText("A run starts when a record of orders is created or updated and meets the conditions, once the change is committed. Each run is queued and meets this flow's fences.", { exact: true })).toBeVisible()
    await expect(box.getByRole('term')).toHaveText(['Record', 'Events', 'Fields that may go', 'Only when', 'One run for'])
    await expect(box.getByRole('definition')).toHaveText(['orders', 'created, updated', 'id, status, total', 'status changed', 'status is "paid"', 'the events of one record within 30 seconds'])

    const part = partOf(box)
    await expect(part.getByText('On', { exact: true })).toBeVisible()
    await expect(part.getByText('It starts one run for the events of one record that meet its conditions within 30 seconds, within a minute after them. Its runs are in the list of runs.', { exact: true })).toBeVisible()
    await expect(part.getByText('2 runs wait for their time.', { exact: true })).toBeVisible()
    await expect(part.getByText(/^Nothing asks for these runs/)).toHaveCount(0)
    await expect(part.getByRole('button')).toHaveText(['Watch only', 'Turn off'])
  })

  // Fails without: the server's word of when plexus:schedule last ran in the box, under the mode's sentence, and at the end of the question.
  for (const [name, seconds, sentence] of [
    ['never ran', null, /^Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet\.$/],
    ['is late', 240, /^Nothing asks for these runs now: php artisan plexus:schedule last ran on \d+ [A-Z][a-z]{2} \d{4}, \d\d:\d\d UTC\.$/],
  ] as const) {
    test(`a trigger with a window says that nothing asks for its runs where the scheduler ${name}`, async ({ page }) => {
      await changed(page, (listener) => ranAgo(listener, seconds))
      const box = await shown(page, 'paid-order-thanks', RECORD)
      const part = partOf(box)
      const warning = part.locator('p').filter({ hasText: sentence })

      await expect(warning).toHaveCSS('color', 'rgb(146, 64, 14)')
      const said = (await part.getByText(/^It starts one run for the events of one record /).boundingBox())!
      const warned = (await warning.boundingBox())!
      const waiting = (await part.getByText('2 runs wait for their time.', { exact: true }).boundingBox())!
      expect(warned.y).toBeGreaterThanOrEqual(said.y + said.height)
      expect(waiting.y).toBeGreaterThanOrEqual(warned.y + warned.height)

      for (const width of [375, 1280]) {
        await page.setViewportSize({ width, height: 1040 })
        await holds(page, box)
        await box.screenshot({ path: `test-results/listener/scheduler-${seconds === null ? 'never' : 'late'}-${width}.png`, animations: 'disabled' })
      }

      await changed(page, (listener) => {
        listener.mode = 'off'
        ranAgo(listener, seconds)
      })
      await shown(page, 'paid-order-thanks', RECORD)
      await part.getByRole('button', { name: 'Turn on the trigger', exact: true }).click()
      const question = page.getByRole('dialog', { name: 'Turn the trigger on?' })
      await expect(question.getByText(/ make one run\. Nothing asks for these runs(?: now)?: php artisan plexus:schedule (?:has not run on this host yet|last ran on .+ UTC)\.$/)).toBeVisible()
      await question.getByRole('button', { name: 'Cancel', exact: true }).click()
      await expect(question).toBeHidden()
    })
  }
})

test.describe('the canvas', () => {
  test.use({ viewport: { width: 1920, height: 1080 } })

  async function canvas(page: Page, slug = 'order-follow-up'): Promise<void> {
    await page.goto(`/plexus/flows/${slug}/versions/1`)
    await expect(page.getByRole('region', { name: 'Node types' }).getByRole('button').first()).toBeVisible()
    await expect(dashedOf(page)).toBeVisible()
  }

  /** The flow listens with another trigger, its version 2's; version 1, the one drawn, says `said` of its own. */
  async function listensElsewhere(page: Page, said: Row): Promise<void> {
    await changed(page, (listener, flow) => {
      Object.assign(listener, { events: ['deleted'], config: { record: 'orders', on: ['deleted'] } })
      flow.active_version.number = 2
    })
    await page.route(/\/plexus\/api\/versions\/\d+$/, async (route: Route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { version: Row }
      Object.assign(body.version, said)
      await route.fulfill({ response: real, json: body })
    })
  }

  /** The word and the link of the dashed box end before its padding: past its edge they are cut. */
  async function dashedHolds(page: Page): Promise<void> {
    await page.evaluate(() => document.fonts.ready)
    const beyond = await dashedOf(page).evaluate((one) => {
      const edge = one.getBoundingClientRect().right - parseFloat(getComputedStyle(one).paddingRight)

      return [...one.querySelectorAll('span, a')].filter((inner) => inner.getBoundingClientRect().right > edge).map((inner) => `${inner.textContent}: ${inner.getBoundingClientRect().right - edge}`)
    })
    expect(beyond).toEqual([])
  }

  // Fails without: the two types in the palette, the card's line, the dashed box and the fields of the record in its form.
  test("offers the two triggers, and says of a record's what it listens to, that it only watches and what a run is given", async ({ page }) => {
    await canvas(page)
    const types = page.getByRole('region', { name: 'Node types' })
    const group = types.locator(':scope > div').filter({ has: page.getByRole('heading', { name: 'Start and end', level: 2 }) })
    await expect(group.getByRole('button', { name: 'Record trigger', exact: true })).toHaveAccessibleDescription("A record's event starts a run")
    await expect(group.getByRole('button', { name: 'Event trigger', exact: true })).toHaveAccessibleDescription('A Laravel event starts a run')

    await expect(cardOf(page, 'trigger').getByText('orders: created, updated', { exact: true })).toBeVisible()
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated\s*Watching only\.\s*Set on the flow's page$/)
    await dashedHolds(page)

    await cardOf(page, 'trigger').click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    await expect(panel.getByText('orders: created, updated. Watching only: it starts nothing until it is turned on.', { exact: true })).toBeVisible()
    await expect(panel.getByRole('combobox', { name: 'Record', exact: true })).toHaveValue('orders')
    for (const [event, ticked] of [['Created', true], ['Updated', true], ['Deleted', false]] as const) {
      await expect(panel.getByRole('checkbox', { name: event, exact: true })).toBeChecked({ checked: ticked })
    }
    const fields = panel.getByRole('group', { name: 'What a run is given', exact: true })
    await expect(fields.getByText('Named where your application registers the record, and read here.', { exact: true })).toBeVisible()
    await expect(fields.getByRole('listitem')).toHaveText([
      /^record\s+Text, always orders$/,
      /^event\s+Text, one of created, updated$/,
      /^key\s+Text$/,
      /^fields › id\s+Whole number$/,
      /^fields › status\s+Text$/,
      /^fields › total\s+any value: its type is not named$/,
      /^changed\s+List of texts$/,
    ])
    await expect(fields.locator('input, select, textarea, button')).toHaveCount(0)
  })

  // Fails without: the registry read for one who may only view, so the read-only panel says what a run is given.
  test("says to one who may only view what a record's run is given, read only", async ({ page }) => {
    await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
    await page.goto('/plexus/flows/order-follow-up/versions/1')
    await cardOf(page, 'trigger').click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    const fields = panel.getByRole('group', { name: 'What a run is given', exact: true })

    await expect(fields.getByText('Named where your application registers the record, and read here.', { exact: true })).toBeVisible()
    await expect(fields.getByRole('listitem')).toHaveCount(7)
    await expect(panel.locator('input, select, textarea')).toHaveCount(0)
  })

  // Fails without: the canvas saying which version is drawn: version 1 would read as the trigger the flow listens with, and say that it watches now.
  test('of a version that is not the active one says that it watches first, while the application gives other fields', async ({ page }) => {
    const note = { words: 'The application now gives other fields of orders than this version was made with: email was added. The trigger watches until a new version is made, evaluated and turned on.', names: ['orders', 'email'] }
    let active = 2
    await changed(page, (listener, flow) => {
      Object.assign(listener, { fixed: true, note, watched: null, watched_since: null, firings: [], more: false, kept: 0 })
      flow.active_version.number = active
    })
    await canvas(page)
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated\s*Watches first\.\s*Set on the flow's page$/)
    await dashedHolds(page)
    await cardOf(page, 'trigger').click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    await expect(panel.getByText('orders: created, updated. Not what the flow listens to now: once a version with this trigger is active, it watches until it is turned on, unless it was turned on before.', { exact: true })).toBeVisible()

    // The same answer about the version that is active: it watches, and the note says why.
    active = 1
    await canvas(page)
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated\s*Watching only\.\s*Set on the flow's page$/)
    await cardOf(page, 'trigger').click()
    await expect(panel.getByText(`orders: created, updated. ${note.words}`, { exact: true })).toBeVisible()
  })

  // Fails without: the version's `trigger_on` handed to the line, and taken from it once the trigger is edited.
  test('of a version whose activation turns its trigger on says that it is on at once, until the trigger is edited', async ({ page }) => {
    await listensElsewhere(page, { trigger_on: true })
    await canvas(page)
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated\s*On at once\.\s*Set on the flow's page$/)
    await dashedHolds(page)
    await page.screenshot({ path: 'test-results/listener/canvas-on-at-once.png', animations: 'disabled' })

    await cardOf(page, 'trigger').click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    await expect(panel.getByText("orders: created, updated. This version's trigger was turned on before: it starts runs as soon as the version is active.", { exact: true })).toBeVisible()

    await panel.getByRole('checkbox', { name: 'Deleted', exact: true }).check()
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated, deleted\s*Watches first\.\s*Set on the flow's page$/)
  })

  // Fails without: the version's `trigger_off` handed to the line.
  test('of a version whose trigger was turned off before says that it is off at once', async ({ page }) => {
    await listensElsewhere(page, { trigger_off: true })
    await canvas(page)
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated\s*Off at once\.\s*Set on the flow's page$/)
    await dashedHolds(page)
    await page.screenshot({ path: 'test-results/listener/canvas-off-at-once.png', animations: 'disabled' })

    await cardOf(page, 'trigger').click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    await expect(panel.getByText("orders: created, updated. This version's trigger was turned off before: it is off as soon as the version is active, and records nothing until it is turned on.", { exact: true })).toBeVisible()
  })

  // Fails without: the settings of the trigger the flow listens with read as the active version's node holds them, and the two fields of its form.
  test('of the active version of a trigger with conditions and a window says that it is on, and its form holds both', async ({ page }) => {
    await canvas(page, 'paid-order-thanks')
    await expect(dashedOf(page)).toHaveText(/^orders: created, updated, on\s*Set on the flow's page$/)
    await dashedHolds(page)

    await cardOf(page, 'trigger').click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    await expect(panel.getByText('orders: created, updated. On.', { exact: true })).toBeVisible()
    await expect(page.getByText('Watches first.')).toHaveCount(0)

    const conditions = panel.getByRole('group', { name: 'Conditions', exact: true })
    await expect(conditions.getByRole('combobox', { name: 'Field', exact: true })).toHaveCount(2)
    for (const [at, is] of ['changed', 'equals'].entries()) {
      await expect(conditions.getByRole('combobox', { name: 'Field', exact: true }).nth(at)).toHaveValue('status')
      await expect(conditions.getByRole('combobox', { name: 'How it is compared', exact: true }).nth(at)).toHaveValue(is)
    }
    await expect(conditions.getByRole('textbox', { name: 'What it is compared with', exact: true })).toHaveValue('paid')
    await expect(panel.getByRole('spinbutton', { name: 'One run for the events of', exact: true })).toHaveValue('30')
  })
})

// Fails without: the two kinds among those the list is filtered by, and the words of a start the chain's bound refused.
test("an event's runs and a record's are found by who triggered them, and the refused one says that the chain reached its depth", async ({ page }) => {
  await page.goto('/plexus/runs?triggered_by=event')
  const rows = page.getByRole('region', { name: 'The runs' }).getByRole('row').filter({ has: page.getByRole('cell') })
  await expect(rows).toHaveCount(3)
  for (const [at, words] of (['Refused', 'Done', 'Done'] as const).entries()) {
    await expect(rows.nth(at).getByText('Paid, thanks', { exact: false })).toBeVisible()
    await expect(rows.nth(at).getByText(words, { exact: true })).toBeVisible()
    await expect(rows.nth(at).getByRole('cell', { name: 'event', exact: true })).toBeVisible()
  }
  await expect(rows.nth(0).getByText('the chain of runs reached its depth', { exact: true })).toBeVisible()

  await rows.nth(0).getByRole('link', { name: /^Run \d+$/ }).click()
  await expect(page.getByRole('heading', { name: 'Refused: the chain of runs reached its depth (chain)' })).toBeVisible()
  await expect(page.getByText('A chain of runs may be 5 deep here, and this run would be at depth 6. The bound is plexus.chain.max_depth.')).toBeVisible()
  await expect(page.getByText(/by the event order-paid/)).toBeVisible()

  await page.goto('/plexus/runs?triggered_by=record')
  await expect(rows).toHaveCount(5)
  for (const [words, found] of [['Done', 4], ['Refused', 1]] as const) {
    const those = rows.filter({ has: page.getByText(words, { exact: true }) })
      .filter({ has: page.getByRole('cell', { name: 'record', exact: true }) }).filter({ hasText: 'Paid order, thanks' })
    await expect(those).toHaveCount(found)
  }
})

/** The box and the page hold what they draw: nothing beyond an edge, nothing that scrolls, no element smaller than what is in it. */
async function holds(page: Page, box: Locator): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  await fits(page, box)
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)
  // An inline element has no box of its own to be cut by.
  const cut = await box.evaluate((one) =>
    [...one.querySelectorAll('*')]
      .filter((inner) => inner.clientWidth > 1 && (inner.scrollWidth > inner.clientWidth + 1 || inner.scrollHeight > inner.clientHeight + 1))
      .map((inner) => `${inner.tagName.toLowerCase()}: ${inner.textContent.trim().slice(0, 40)}`),
  )
  expect(cut).toEqual([])
}

for (const width of WIDTHS) {
  // Fails without: the width of the box from which the two columns stand beside each other, and facts and fields that wrap below it.
  test(`at ${width} px nothing is cut or scrolls sideways, and what was recorded stands ${width < TWO_FROM ? 'under' : 'beside'} the trigger`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    const box = await shown(page, 'order-follow-up', RECORD)
    await holds(page, box)

    const part = (await partOf(box).boundingBox())!
    const heading = (await box.getByText('What it would have started, newest first', { exact: true }).boundingBox())!
    const lead = (await box.getByText(/^A run starts when a record of /).boundingBox())!
    if (width < TWO_FROM) {
      expect(heading.y).toBeGreaterThanOrEqual(part.y + part.height)
      expect(heading.x).toBeCloseTo(part.x, 0)
    } else {
      expect(heading.x).toBeGreaterThanOrEqual(part.x + part.width)
      expect(heading.y).toBeCloseTo(lead.y, 0)
    }

    await page.screenshot({ path: `test-results/listener/page-${width}.png`, animations: 'disabled', fullPage: true })
  })
}

for (const width of WIDTHS) {
  // Fails without: what the box says wrapped within it, and the rows of the conditions within the panel.
  test(`at ${width} px the conditions and the window are not cut, on the flow's page and on the canvas`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    const box = await shown(page, 'paid-order-thanks', RECORD)
    await expect(box.getByText('2 runs wait for their time.', { exact: true })).toBeVisible()
    await holds(page, box)
    await box.screenshot({ path: `test-results/listener/conditions-${width}.png`, animations: 'disabled' })
    await page.screenshot({ path: `test-results/listener/conditions-page-${width}.png`, animations: 'disabled', fullPage: true })

    // Tall enough for the whole panel, which scrolls on its own beside the drawing.
    await page.setViewportSize({ width, height: 1700 })
    await page.goto('/plexus/flows/paid-order-thanks/versions/1')
    const row = page.getByRole('button', { name: 'trigger Record trigger' })
    await expect(row.or(cardOf(page, 'trigger'))).toBeVisible()
    await row.or(cardOf(page, 'trigger')).click()
    const panel = page.getByRole('complementary', { name: 'trigger', exact: true })
    await expect(panel.getByRole('group', { name: 'Conditions', exact: true })).toBeVisible()
    await holds(page, panel)
    await panel.screenshot({ path: `test-results/listener/panel-${width}.png`, animations: 'disabled' })
    await page.screenshot({ path: `test-results/listener/canvas-${width}.png`, animations: 'disabled' })
  })
}

// Fails without: a stored key and a stored value that break anywhere, beside the trigger and under it.
for (const width of [375, 1280]) {
  test(`at ${width} px a key of 191 letters and a value cut at 255 wrap where they stand`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await changed(page, (listener) => {
      const [first, second] = listener.firings as Row[]
      Object.assign(first!, { subject: 'k'.repeat(191), changed: ['f'.repeat(64), 'g'.repeat(64)] })
      // As the API gives a firing whose values were longer than 255 characters: cut, with a list as the text of its JSON.
      Object.assign(second!, { fields: { id: 4713, note: `${'v'.repeat(255)}…`, ['n'.repeat(64)]: `[{"deep":"${'w'.repeat(245)}…` }, cut: true })
    })
    const box = await shown(page, 'order-follow-up', RECORD)
    await expect(recordedOf(box).getByRole('listitem').nth(0)).toContainText(`orders ${'k'.repeat(191)}`)
    const cutLine = 'Values longer than 255 characters are cut here. A run gets them whole.'
    await expect(recordedOf(box).getByRole('listitem').nth(1).getByText(cutLine)).toBeVisible()
    await expect(recordedOf(box).getByText(cutLine)).toHaveCount(1)
    await holds(page, box)
    await page.screenshot({ path: `test-results/listener/long-${width}.png`, animations: 'disabled', fullPage: true })
  })
}

// Fails without: the name of a field and a value that break anywhere among the facts.
for (const width of [375, 1280]) {
  test(`at ${width} px ten conditions, a field of 64 letters and a value of 5,000 among them, wrap where they stand`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await changed(page, (listener) => {
      listener.when = [
        { field: 'f'.repeat(64), is: 'in', value: ['w'.repeat(300), 'two  spaces', null, 129.5] },
        { field: 'note', is: 'not_equals', value: 'v'.repeat(5000) },
        ...Array.from({ length: 8 }, (_, at) => ({ field: `field_${at}`, is: 'changed', value: null })),
      ]
    })
    const box = await shown(page, 'paid-order-thanks', RECORD)
    // Ten lines in the place of the demo's two, beside the four facts of one line.
    await expect(box.getByRole('definition')).toHaveCount(14)
    await holds(page, box)
    await page.screenshot({ path: `test-results/listener/long-conditions-${width}.png`, animations: 'disabled', fullPage: true })
  })
}
