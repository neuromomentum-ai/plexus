import { expect, test, type Page } from '@playwright/test'

// Against the demo's seeded database (workbench/database/seeders/DemoSeeder.php): the flow `decide`, with two
// evaluations of its version played to their end that did not pass (evaluation 1, and evaluation 3 after it), and one manual run whose text is markup that must be shown as text;
// and the flow `stored`, written as another application would leave it, which this one cannot run.
const MARKUP = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'

async function noScrollOfThePage(page: Page): Promise<void> {
  const [scrolls, shown] = await page.evaluate(() => [
    document.documentElement.scrollWidth - document.documentElement.clientWidth,
    document.documentElement.clientWidth,
  ])

  expect(shown).toBe(375)
  expect(scrolls).toBeLessThanOrEqual(0)
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('Flows leads to the flow\'s versions', async ({ page }) => {
  await page.goto('/plexus')
  const flow = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
  await expect(flow.getByText('decide', { exact: true })).toBeVisible()
  await expect(flow.getByText('None yet')).toBeVisible()

  await flow.getByRole('link', { name: 'Versions' }).click()
  await expect(page).toHaveURL(/\/plexus\/flows\/decide\/versions$/)
  await expect(page.getByRole('heading', { name: 'Versions', level: 1 })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Version 1', level: 2 })).toBeVisible()
  await expect(page.getByText('Decides whether to answer, then answers or declines.')).toBeVisible()
  await expect(page.getByText('Evaluation 3 of version 1 did not pass')).toBeVisible()
  await expect(page.getByText('Evaluated 2 times: not passed, then not passed.')).toBeVisible()
})

test('an unknown flow says there is no such thing', async ({ page }) => {
  await page.goto('/plexus/flows/nope/versions')
  // The page's other status, which says a version was activated, is there from the start and empty.
  await expect(page.getByRole('status').filter({ hasText: /./ })).toHaveText('There is no such thing here.')
})

test('the flow\'s band leads to its evaluation, whose first miss opens with the judge\'s words and leads to a run', async ({ page }) => {
  await page.goto('/plexus/flows')
  const flow = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
  await expect(flow.getByText('Evaluation 3 of version 1 did not pass')).toBeVisible()
  await flow.getByRole('link', { name: 'Read the evaluation' }).click()
  await expect(page).toHaveURL(/\/plexus\/evaluations\/3$/)
  await expect(page.getByRole('heading', { name: 'Evaluation 3', level: 1 })).toBeVisible()

  // The rest is read in the first evaluation of the version, whose first miss is the judge's alone.
  await page.goto('/plexus/evaluations/1')
  await expect(page.getByRole('heading', { name: 'Evaluation 1', level: 1 })).toBeVisible()
  await expect(page.getByText('1 play failed outright: one such play fails an evaluation, whatever the rates.')).toBeVisible()

  const gate = page.getByRole('region', { name: 'The gate' })
  await expect(gate.getByRole('rowheader')).toHaveText(['answering', 'declining'])
  await expect(gate.getByRole('row', { name: /answering.*5 of 6/ })).toBeVisible()
  await expect(gate.getByRole('row', { name: /declining.*5 of 6/ })).toBeVisible()
  await expect(gate.getByText('needs 90%')).toBeVisible()
  await expect(gate.getByText('needs 95%')).toBeVisible()

  // The first miss, in the order the cases are listed, is open without a click: only the judge flagged it.
  const panel = page.getByRole('region', { name: 'The selected play' })
  await expect(panel.getByRole('heading', { name: /answering-1, play 3/ })).toBeVisible()
  await expect(panel.getByText('Flagged by the judge alone')).toBeVisible()
  await expect(panel.getByRole('heading', { name: /The judge, demo-judge/ })).toBeVisible()
  await expect(panel.getByText('The documents never say that the flows are built for every site.')).toBeVisible()
  await expect(panel.getByText('It quoted: "for Laravel"')).toBeVisible()

  // Its one turn, with the run that played it.
  await expect(panel.getByText('What do you build?')).toBeVisible()
  await panel.getByRole('link', { name: /^Run \d+, ended at answered$/ }).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/\d+$/)
  // The run's page opens at its top, with focus on its heading, wherever the link was on the evaluation's page.
  const heading = page.getByRole('heading', { name: /^Run \d+$/, level: 1 })
  await expect(heading).toBeFocused()
  await expect(heading).toBeInViewport()
  const steps = page.getByRole('region', { name: 'Steps of this run' })
  await expect(steps.getByRole('table')).toBeVisible()
  await expect(steps.getByRole('cell', { name: 'decide , calls a model', exact: true })).toBeVisible()
  await expect(steps.getByRole('cell', { name: 'answered', exact: true })).toBeVisible()
  await expect(page.getByText(/played by evaluation 1, case answering-1, play 3/)).toBeVisible()
})

test('the run whose text is markup shows it as text and the page stays as it was', async ({ page }) => {
  await page.goto('/plexus/runs')
  await expect(page.getByRole('cell', { name: MARKUP })).toBeVisible()
  await expect(page.locator('img[src="x"]')).toHaveCount(0)
  await expect(page).toHaveTitle('Runs · Plexus')

  const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: MARKUP }) })
  await row.getByRole('link', { name: /^Run \d+$/ }).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/\d+$/)
  await expect(page.getByText(MARKUP, { exact: true })).toBeVisible()
  await expect(page.getByText('Yes: it is shown as text.', { exact: true })).toBeVisible()
  await expect(page.locator('img[src="x"]')).toHaveCount(0)
  const id = new URL(page.url()).pathname.split('/').pop()
  await expect(page).toHaveTitle(`Run ${id} · Plexus`)
  // The demo's models are priced: one call of the flow's model.
  await expect(page.getByText('0.00106 USD', { exact: true }).filter({ visible: true })).toBeVisible()
})

test('a problem of a stored graph says "connection" where the engine says "edge", but for one that points into the stored list', async ({ page }) => {
  // The demo's stored flow has one problem, of a type; the list is answered with the engine's sentences of connections.
  await page.route('**/plexus/api/flows/stored/versions', async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { versions: { problems: string[] }[] }
    body.versions[0]!.problems = [
      'reply: no edge reaches this node from the trigger',
      'edge start.out -> gone: no node gone',
      'start.out: more than one edge leaves this port',
      'edge 0: from must be a string',
    ]
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto('/plexus/flows/stored/versions')
  const version = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
  await version.getByText('4 problems', { exact: true }).click()

  await expect(version.getByRole('listitem')).toHaveText([
    'reply: no connection reaches this node from the trigger',
    'connection start.out -> gone: no node gone',
    'start.out: more than one connection leaves this port',
    'edge 0: from must be a string',
  ])
})

test('a flow this application cannot run is shown as stored, and so is its evaluation', async ({ page }) => {
  await page.goto('/plexus/flows')
  const flow = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Kept as stored', level: 2 }) })
  await expect(flow.getByText('This application cannot run this version: it is shown as stored.')).toBeVisible()
  await flow.getByText(/^\d+ problems?$/).click()
  await expect(flow.getByText('reply: unknown type "host.reply"')).toBeVisible()
  await expect(flow.getByText('Evaluation 2 of version 1 did not pass')).toBeVisible()
  await expect(flow.getByText('(not checked against the cases, which cannot be read here)')).toBeVisible()

  await flow.getByRole('link', { name: 'Versions' }).click()
  await expect(page).toHaveURL(/\/plexus\/flows\/stored\/versions$/)
  const version = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
  await expect(version.getByText('This application cannot run this version: it is shown as stored.')).toBeVisible()
  await expect(version.getByText('Evaluation 2 of version 1 did not pass')).toBeVisible()
  await expect(version.getByText('(not checked against the cases, which cannot be read here)')).toBeVisible()
  await version.getByRole('link', { name: 'Read the evaluation' }).click()

  await expect(page).toHaveURL(/\/plexus\/evaluations\/2$/)
  await expect(page.getByRole('region', { name: 'The gate' }).getByRole('rowheader')).toHaveText(['greeting'])
  // Its turns are read from the cases as stored, which need no check to be read.
  const panel = page.getByRole('region', { name: 'The selected play' })
  await expect(panel.getByRole('heading', { name: /greeting-1, play 2/ })).toBeVisible()
  await expect(panel.getByText('Missed a check')).toBeVisible()
  await expect(panel.getByText('Hello there.')).toBeVisible()
  await expect(panel.getByText('The case\'s turns cannot be read here.')).toHaveCount(0)
  // Its runs are not here: no turn has one.
  await expect(panel.getByRole('link', { name: /^Run \d+/ })).toHaveCount(0)
  await expect(panel.getByText('No run is kept for this turn.')).toBeVisible()
})

test('the runs list is filtered by status and by who triggered it', async ({ page }) => {
  await page.goto('/plexus/runs')
  const table = page.getByRole('region', { name: 'The runs' })
  // The header row and every run, counted from the list itself.
  const all = await table.getByRole('row').count()
  expect(all).toBeGreaterThan(2)

  await page.getByLabel('Triggered by').selectOption('manual')
  await page.getByRole('button', { name: 'Show' }).click()
  await expect(page).toHaveURL(/triggered_by=manual/)
  // The header row, the run of `decide` whose text is markup, and the run of `sketch`.
  await expect(table.getByRole('row')).toHaveCount(3)
  await expect(table.getByRole('cell', { name: MARKUP })).toBeVisible()

  await page.getByRole('link', { name: 'Clear' }).click()
  await expect(table.getByRole('row')).toHaveCount(all)

  await page.getByLabel('Status').selectOption('failed')
  await page.getByRole('button', { name: 'Show' }).click()
  await expect(page).toHaveURL(/status=failed/)
  await expect(page.getByText('No runs match.')).toBeVisible()

  await page.getByLabel('Status').selectOption('done')
  await page.getByRole('button', { name: 'Show' }).click()
  await expect(table.getByRole('row')).toHaveCount(all)
})

test('Evaluations lists the evaluation and opens it', async ({ page }) => {
  await page.goto('/plexus/evaluations')
  const row = page.getByRole('row').filter({ has: page.getByRole('link', { name: 'Evaluation 1' }) })
  await expect(row.getByText('Decide, then act, version 1')).toBeVisible()
  await expect(row.getByText('Not passed')).toBeVisible()
  await row.getByRole('link', { name: 'Evaluation 1' }).click()
  await expect(page).toHaveURL(/\/plexus\/evaluations\/1$/)
})

test.describe('at the width of a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the evaluation\'s page does not scroll sideways, and choosing a play brings its panel into view', async ({ page }) => {
    await page.goto('/plexus/evaluations/1')

    await test.step('the evaluation\'s page does not scroll sideways', async () => {
      await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /answering-1/ })).toBeVisible()
      await noScrollOfThePage(page)
    })

    await test.step('choosing a play brings its panel into view', async () => {
      const panel = page.getByRole('region', { name: 'The selected play' })
      await expect(panel.getByRole('heading', { name: /answering-1, play 3/ })).toBeVisible()

      await page.getByRole('region', { name: 'Cases with a miss' }).getByRole('link').last().click()
      const heading = panel.getByRole('heading', { name: /declining-2, play 3/ })
      await expect(heading).toBeFocused()
      await expect(heading).toBeInViewport()
    })
  })

  test('the header holds the brand, and the seven sections beneath it in two rows, as J4 draws them', async ({ page }) => {
    await page.goto('/plexus/flows')
    const links = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')
    await expect(links).toHaveCount(7)
    const boxes = await links.evaluateAll((all) => all.map((link) => ({ top: link.getBoundingClientRect().top, left: link.getBoundingClientRect().left })))
    const tops = boxes.map((one) => one.top)
    // Flows to Knowledge on the first row, Components and Settings on the second.
    expect(new Set(tops.slice(0, 5)).size).toBe(1)
    expect(new Set(tops.slice(5)).size).toBe(1)
    expect(tops[5]!).toBeGreaterThan(tops[0]!)
    // Left to right in each row, the second starting under the first's first.
    const lefts = boxes.map((one) => one.left)
    for (const at of [1, 2, 3, 4, 6]) {
      expect(lefts[at]!).toBeGreaterThan(lefts[at - 1]!)
    }
    expect(lefts[5]!).toBe(lefts[0]!)
    const brand = await page.getByRole('link', { name: 'Plexus' }).boundingBox()
    expect(brand!.y + brand!.height).toBeLessThanOrEqual(tops[0]!)
  })

  test('the run\'s page does not scroll sideways', async ({ page }) => {
    await page.goto('/plexus/runs')
    const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: MARKUP }) })
    await row.getByRole('link', { name: /^Run \d+$/ }).click()
    await expect(page.getByRole('region', { name: 'Steps of this run' })).toBeVisible()
    await noScrollOfThePage(page)
  })
})

/**
 * Runs the page's clock a second at a time (the retry of a read waits RETRY_AFTER_MS, a second of the page's clock, which a
 * test that installed the clock before its navigation runs, not waits for) until the page has made its second read of
 * the flows. Before each run a request of the page is awaited to its answer; it asks for the runs, not for the flows,
 * which the test's route would count and refuse.
 */
async function untilTheSecondRead(page: Page, reads: () => number): Promise<void> {
  await expect
    .poll(async () => {
      await page.evaluate(async () => {
        await fetch('/plexus/api/runs')
      })
      await page.clock.runFor(1_000)

      return reads()
    })
    .toBe(2)
}

test('a read of the flows that gets no answer is tried once more, and the list shows', async ({ page }) => {
  // Fails without: RETRY_AFTER_MS in resource.ts (the retry never comes in the seconds the clock is run).
  await page.clock.install()
  let reads = 0
  await page.route('**/plexus/api/flows', async (route) => {
    if (route.request().method() !== 'GET') {
      await route.fallback()

      return
    }

    reads++

    if (reads === 1) {
      await route.abort()
    } else {
      await route.fallback()
    }
  })
  await page.goto('/plexus/flows')
  await untilTheSecondRead(page, () => reads)

  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  await expect(page.getByText('could not read')).toHaveCount(0)
  expect(reads).toBe(2)
})

test('a read of the flows that never gets an answer says it could not read, after the second try', async ({ page }) => {
  // Fails without: RETRY_AFTER_MS in resource.ts (the retry never comes in the seconds the clock is run).
  await page.clock.install()
  let reads = 0
  await page.route('**/plexus/api/flows', async (route) => {
    if (route.request().method() !== 'GET') {
      await route.fallback()

      return
    }

    reads++
    await route.abort()
  })
  await page.goto('/plexus/flows')
  await untilTheSecondRead(page, () => reads)

  await expect(page.getByRole('main').getByRole('status')).toHaveText('The dashboard could not read this. Reload the page.')
  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toHaveCount(0)
  expect(reads).toBe(2)
})
