import { expect, test as base, type Page } from '@playwright/test'

// What the first reading of real data asked for, read from the demo's seeded rows
// (workbench/database/seeders/DemoSeeder.php) and from nothing stubbed but the save answered 401:
// - evaluation 3 is the second evaluation of `decide`'s version 1, with declining-2 better than in evaluation 1 (2 of 3,
//   then 3 of 3) and answering-2 worse (3 of 3, then 2 of 3);
// - evaluation 4 is `contact`'s, a case of three turns played twice, each play ending in a draft: a text with a
//   `kind` and a `subject` beside it; `contact` has a second version that has not been evaluated;
// - `revised` has a condition whose ports lead to nodes in another order than the graph lists them.
// Every page opened here sends nothing but GETs, the stubbed save apart.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

/** The requests that were not a GET, noted for the test to hold; a test that expects one empties the list. */
const test = base.extend<{ writes: string[] }>({
  writes: [
    async ({ page }, use) => {
      const seen: string[] = []
      page.on('request', (request) => {
        if (request.method() !== 'GET') {
          seen.push(`${request.method()} ${request.url()}`)
        }
      })
      await use(seen)
      expect(seen, 'a page of the first reading sent more than a GET').toEqual([])
    },
    { auto: true },
  ],
})

const panelOf = (page: Page) => page.getByRole('region', { name: 'The selected play' })
const againstOf = (page: Page) => page.getByRole('region', { name: 'Against another evaluation' })

/** Evaluation 4's first play of the case, open in its panel. */
async function openedDraft(page: Page): Promise<void> {
  await page.goto('/plexus/evaluations/4')
  await page.getByRole('button', { name: /^Show all \d+ cases$/ }).click()
  await page.getByRole('link', { name: /^play 1, / }).click()
  await expect(panelOf(page).getByRole('heading', { name: /drafting-1, play 1/ })).toBeVisible()
}

test('a draft is read with its subject, and a case of three turns with each turn\'s run and its other input, and a run of a thread says its place in it and reaches the runs before and after', async ({ page }) => {
  await openedDraft(page)

  await test.step('a draft is read with its subject, and a case of three turns with each turn\'s run and its other input', async () => {
    const panel = panelOf(page)
    await expect(panel.getByRole('heading', { name: "The case's turns", exact: true })).toBeVisible()
    const turns = panel.getByRole('list').first().getByRole('listitem')
    await expect(turns).toHaveCount(3)
    await expect(turns.nth(0).getByText('Hello, I would like to talk about a project.')).toBeVisible()
    await expect(turns.nth(1).getByText('It is for a school.')).toBeVisible()
    // The turn's other input is a list of labelled values, not raw JSON.
    await expect(turns.nth(1).getByRole('term')).toHaveText(['channel', 'page'])
    await expect(turns.nth(1).getByRole('definition').first()).toHaveText('web')
    await expect(turns.nth(1).getByText('"path": "/contact"')).toBeVisible()
    await expect(turns.nth(2).getByText('Please send me a draft of your answer.')).toBeVisible()
    for (const turn of [0, 1, 2]) {
      await expect(turns.nth(turn).getByRole('link', { name: /^Run \d+, ended at drafted$/ })).toBeVisible()
    }
    await expect(panel.getByText('No run is kept for this turn.')).toHaveCount(0)

    // The reply: the text, whose words they are, and the output's other fields, the subject among them.
    await expect(panel.getByRole('heading', { name: 'The reply', exact: true })).toBeVisible()
    await expect(panel.getByText("Some of this is the model's own words.")).toBeVisible()
    await expect(panel.getByText(/^Dear visitor,/)).toBeVisible()
    await expect(panel.getByRole('heading', { name: 'The rest of the output' })).toBeVisible()
    await expect(panel.getByRole('term')).toHaveText(['channel', 'page', 'kind', 'subject'])
    await expect(panel.getByRole('definition').filter({ hasText: /^draft$/ })).toBeVisible()
    await expect(panel.getByRole('definition').filter({ hasText: /^Your project, a draft$/ })).toBeVisible()
  })

  await test.step('a run of a thread says its place in it and reaches the runs before and after', async () => {
    await panelOf(page).getByRole('link', { name: /^Run \d+, ended at drafted$/ }).nth(1).click()
    await expect(page).toHaveURL(/\/plexus\/runs\/\d+$/)

    const thread = page.getByRole('navigation', { name: 'Its thread' })
    await expect(thread.getByText(/^Run 2 of 3 in the conversation [0-9a-f]{8}$/)).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Answered at drafted' })).toBeVisible()

    // What the run was asked, with its other input, and what it answered, with the output's other fields.
    const told = page.getByRole('region', { name: 'What was asked and what was answered' })
    await expect(told.getByText('It is for a school.')).toBeVisible()
    await expect(told.getByRole('term')).toHaveText(['channel', 'page', 'kind', 'subject'])
    await expect(told.getByRole('definition').filter({ hasText: /^Your project$/ })).toBeVisible()

    await thread.getByRole('link', { name: 'Run after' }).click()
    await expect(page.getByRole('navigation', { name: 'Its thread' }).getByText(/^Run 3 of 3 in the conversation [0-9a-f]{8}$/)).toBeVisible()
    await expect(page.getByRole('link', { name: 'Run after' })).toHaveCount(0)
    await expect(page.getByRole('region', { name: 'What was asked and what was answered' }).getByRole('definition').filter({ hasText: /^Your project, a draft$/ })).toBeVisible()

    await page.getByRole('link', { name: 'Run before' }).click()
    await page.getByRole('link', { name: 'Run before' }).click()
    await expect(page.getByRole('navigation', { name: 'Its thread' }).getByText(/^Run 1 of 3 in the conversation [0-9a-f]{8}$/)).toBeVisible()
    await expect(page.getByRole('link', { name: 'Run before' })).toHaveCount(0)

    // The thread's runs, listed by the thread's id: the three of this play.
    await page.getByRole('navigation', { name: 'Its thread' }).getByRole('link', { name: 'The runs of this thread' }).click()
    await expect(page).toHaveURL(/\/plexus\/runs\?thread=[0-9a-f-]{36}$/)
    const id = new URL(page.url()).searchParams.get('thread')
    await expect(page.getByText(`Runs of thread ${id}.`, { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'The runs' }).getByRole('row')).toHaveCount(4)
  })
})

test('the runs of an evaluation are listed from its page, with where each ended', async ({ page }) => {
  await page.goto('/plexus/evaluations/4')
  await page.getByRole('link', { name: 'The runs of this evaluation' }).click()
  await expect(page).toHaveURL(/\/plexus\/runs\?evaluation=4$/)
  await expect(page.getByText('Runs played by evaluation 4.', { exact: true })).toBeVisible()

  const table = page.getByRole('region', { name: 'The runs' })
  await expect(table.getByRole('columnheader', { name: 'Ended at' })).toBeVisible()
  // Two plays of three turns: six runs, and the header row.
  await expect(table.getByRole('row')).toHaveCount(7)
  await expect(table.getByRole('cell', { name: 'drafted', exact: true })).toHaveCount(6)

  await page.getByRole('link', { name: "Clear the evaluation's filter" }).click()
  await expect(page).toHaveURL(/\/plexus\/runs$/)
  await expect(page.getByText('Runs played by evaluation 4.')).toHaveCount(0)
  await expect(table.getByRole('cell', { name: 'drafted', exact: true })).toHaveCount(6)
})

test('the second evaluation of a version opens against the first, naming the case that got better and the one that got worse, and "Compare" always answers', async ({ page }) => {
  await page.goto('/plexus/evaluations/3')
  const panel = againstOf(page)

  await test.step('the second evaluation of a version opens against the first, naming the case that got better and the one that got worse', async () => {
    // The second may have begun in the very second the first finished: the first is still the one before.
    await expect(panel.getByRole('status')).toHaveText('Against evaluation 1, the same version played before')
    await expect(panel.getByText('Each line reads: evaluation 1, then this one.', { exact: true })).toBeVisible()
    await expect(panel.getByText(/a different case set/)).toHaveCount(0)
    await expect(panel.getByRole('heading', { name: 'Better', level: 3 })).toBeVisible()
    await expect(panel.getByRole('listitem').filter({ hasText: 'declining-2' })).toHaveText('declining-2: 2/3 → 3/3')
    await expect(panel.getByRole('heading', { name: 'Worse', level: 3 })).toBeVisible()
    await expect(panel.getByRole('listitem').filter({ hasText: 'answering-2' })).toHaveText('answering-2: 3/3 → 2/3')
    const chooser = panel.getByRole('combobox', { name: 'Compare with' })
    await expect(chooser).toHaveValue('1')
    await expect(chooser.getByRole('option')).toHaveText(['Evaluation 1, version 1, not passed'])
    // What the engine stored is still there, saying what it said.
    await expect(page.getByRole('heading', { name: 'Against the active version' })).toBeVisible()
  })

  await test.step('"Compare" always answers: with no choice, and with the choice already shown', async () => {
    await expect(panel.getByRole('status')).toHaveText('Against evaluation 1, the same version played before')
    await panel.getByRole('button', { name: 'Compare' }).click()
    await expect(panel.getByRole('status')).toHaveText('That is the evaluation shown.')
    await expect(page).toHaveURL(/\/plexus\/evaluations\/3$/)
    await expect(panel.getByRole('listitem').filter({ hasText: 'declining-2' })).toHaveText('declining-2: 2/3 → 3/3')

    await page.goto('/plexus/evaluations/3?with=99')
    await expect(panel.getByRole('status')).toHaveText('There is no evaluation 99 to compare with.')
    await panel.getByRole('button', { name: 'Compare' }).click()
    await expect(panel.getByRole('status')).toHaveText('Choose an evaluation to compare with.')
    await expect(page).toHaveURL(/\/plexus\/evaluations\/3\?with=99$/)
  })
})

test('choosing the other evaluation and pressing "Compare" keeps the reader\'s place', async ({ page }) => {
  // Short enough that the page scrolls at the panel.
  await page.setViewportSize({ width: 1280, height: 500 })
  await page.goto('/plexus/evaluations/1')

  const panel = againstOf(page)
  // Evaluation 3 may have finished in the very second this one began: it began after, so it is not before this one.
  await expect(panel.getByRole('status')).toHaveText('No evaluation of this flow had finished when this one began.')
  await panel.getByRole('combobox', { name: 'Compare with' }).selectOption({ label: 'Evaluation 3, version 1, not passed' })

  const compare = panel.getByRole('button', { name: 'Compare' })
  await compare.evaluate((button) => window.scrollTo(0, button.getBoundingClientRect().top + window.scrollY - 150))
  const before = await page.evaluate(() => window.scrollY)
  expect(before).toBeGreaterThan(0)
  await compare.click()

  await expect(page).toHaveURL(/\/plexus\/evaluations\/1\?with=3$/)
  // Evaluation 3 was played after this one: it is of the same version, and was not "played before".
  await expect(panel.getByRole('status')).toHaveText('Against evaluation 3, also of version 1')
  await expect(panel.getByRole('listitem').filter({ hasText: 'answering-2' })).toHaveText('answering-2: 2/3 → 3/3')
  await expect(panel.getByRole('listitem').filter({ hasText: 'declining-2' })).toHaveText('declining-2: 3/3 → 2/3')
  await expect(compare).toBeFocused()
  expect(await page.evaluate(() => window.scrollY)).toBe(before)
})

test('a version\'s card says how often it was evaluated, and one who may only view reads it the same, without the export', async ({ page, browser }) => {
  await page.goto('/plexus/flows/decide/versions')
  let card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
  await expect(card.getByText('Evaluated 2 times: not passed, then not passed.')).toBeVisible()
  await expect(card.getByText('Evaluation 3 of version 1 did not pass')).toBeVisible()
  await expect(card.getByRole('link', { name: 'Export to a file' })).toBeVisible()

  const viewer = await browser.newContext({ extraHTTPHeaders: VIEWER })
  const reader = await viewer.newPage()
  await reader.goto('/plexus/flows/decide/versions')
  card = reader.getByRole('article').filter({ has: reader.getByRole('heading', { name: 'Version 1', level: 2 }) })
  await expect(card.getByText('Evaluated 2 times: not passed, then not passed.')).toBeVisible()
  await expect(card.getByRole('link', { name: 'Export to a file' })).toHaveCount(0)
  await expect(reader.getByText('Exporting a version to a file needs a permission you do not have.')).toHaveCount(1)
  await viewer.close()
})

test('a flow whose newest version is not evaluated names the last one that was', async ({ page }) => {
  await page.goto('/plexus/flows')

  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Contact, drafted', level: 2 }) })
  await expect(card.getByText('Version 2 has not been evaluated.')).toBeVisible()
  await expect(card.getByText('The last version with an evaluation is version 1: evaluation 4 of version 1 passed.')).toBeVisible()
  await card.getByRole('link', { name: 'Read the evaluation' }).click()
  await expect(page).toHaveURL(/\/plexus\/evaluations\/4$/)
  await expect(page.getByRole('heading', { name: 'Evaluation 4', level: 1 })).toBeVisible()

  // A flow whose newest version has an evaluation of its own says nothing of an earlier one.
  await page.goto('/plexus/flows')
  const decide = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
  await expect(decide.getByText(/^The last version with an evaluation is/)).toHaveCount(0)
})

test('the list of nodes starts with the trigger and follows the route, not the order the graph lists them in', async ({ page }) => {
  await page.setExtraHTTPHeaders(VIEWER)
  await page.goto('/plexus/flows/revised/versions/1')
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()

  // The graph lists start, check, loud, quiet, legacy; the condition's ports lead to loud, legacy and quiet in that order.
  const heads = page.locator('ol > li [data-row]')
  await expect(heads).toHaveCount(5)
  await expect(heads.locator('span.font-mono')).toHaveText(['start', 'check', 'loud', 'legacy', 'quiet'])
})

test('a save answered 401 says the session has ended', async ({ page, writes }) => {
  await page.route('**/plexus/api/versions/*/layout', (route) => route.fulfill({ status: 401, json: { message: 'Unauthenticated.' } }))
  // A layout is asked only when the places of the stored nodes change, and another spec may have stored this version's
  // arrangement as the very one "Tidy up" gives: the version arrives here as one nobody has arranged, whatever is stored.
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { version: Record<string, unknown> }
    await route.fulfill({ response, json: { ...body, version: { ...body.version, positions: {} } } })
  })
  await page.goto('/plexus/flows/sketch/versions/1')
  await expect(page.locator('.vue-flow__node')).toHaveCount(2)
  await page.getByRole('button', { name: 'Tidy up' }).click()

  // The graph's own sentence is a status of the region too: the layout's line is found by its name.
  await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })).toHaveText('Your session has ended: reload the page to save a layout.')
  // The only requests that were not a GET are the save, answered in the browser: they reached no server.
  expect(writes.length).toBeGreaterThan(0)
  for (const write of writes) {
    expect(write).toMatch(/^PUT .*\/plexus\/api\/versions\/\d+\/layout$/)
  }
  writes.length = 0
})
