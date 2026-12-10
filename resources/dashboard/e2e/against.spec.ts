import { expect, test, type Page, type Route } from '@playwright/test'

// One evaluation beside another, what a version's card says of its evaluations, and what a flow's card says of the
// last version with an evaluation, against the demo's seeded database (workbench/database/seeders/DemoSeeder.php): evaluations 1
// and 3 of `decide` failed, evaluation 2 is the only one of `stored`. What the seed holds no row for (a running
// evaluation, one closed as an error, a version evaluated four times) is the real answer changed in the test.
const MARKUP = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'
const PANEL = 'Against another evaluation'

const panelOf = (page: Page) => page.getByRole('region', { name: PANEL })
const isCompare = (url: string) => /\/api\/evaluations\/\d+\/compare\//.test(url)

/**
 * A request of the page that no route matches, awaited to its answer: the demo answers one request at a time, so when it
 * is back any request the page made before it has been sent and answered, and the page has had it. It is no comparison,
 * so it is never one of `asked`.
 */
const applied = (page: Page): Promise<void> =>
  page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })

/** Answers a request with the real answer, changed. */
async function changed<T>(route: Route, change: (body: T) => void): Promise<void> {
  const real = await route.fetch()
  const body = (await real.json()) as T
  change(body)
  await route.fulfill({ response: real, json: body })
}

type Detail = { evaluation: Record<string, unknown> }

const ended = (id: number, number: number, status = 'failed') => ({
  id,
  version: { id: 100 + number, number },
  status,
  finished_at: '2026-11-20T09:00:00+00:00',
})

/** Evaluation 1 as if two more of its flow had finished: 7 before it (of version 1), 8 after it (of version 2). */
async function withOthers(page: Page, against: Record<string, unknown> | null): Promise<void> {
  await page.route('**/plexus/api/evaluations/1', (route) =>
    changed<Detail>(route, ({ evaluation }) => {
      evaluation.against = against
      evaluation.others = [
        { id: 8, version: { number: 2 }, status: 'passed', finished_at: '2026-11-29T10:00:00+00:00' },
        { id: 1, version: { number: 1 }, status: 'failed', finished_at: '2026-11-28T10:00:00+00:00' },
        { id: 7, version: { number: 1 }, status: 'failed', finished_at: '2026-11-20T09:00:00+00:00' },
      ]
    }),
  )
}

const BEFORE = {
  with: ended(7, 1),
  same_version: true,
  same_cases: false,
  before: true,
  better: [{ id: 'answering-1', before: '1/3', after: '3/3' }],
  worse: [{ id: MARKUP, before: '3/3', after: '2/3' }],
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('the flow\'s first finished evaluation, with a later one of the flow, offers it and stands on none', async ({ page }) => {
  const asked: string[] = []
  page.on('request', (request) => isCompare(request.url()) && asked.push(request.url()))
  await page.goto('/plexus/evaluations/1')

  const panel = panelOf(page)
  await expect(panel.getByRole('heading', { name: PANEL, level: 2 })).toBeVisible()
  await expect(panel.getByRole('status')).toHaveText('No evaluation of this flow had finished when this one began.')
  const chooser = panel.getByRole('combobox', { name: 'Compare with' })
  await expect(chooser.locator('option:checked')).toHaveText('Choose an evaluation')
  await expect(chooser.getByRole('option')).toHaveText(['Choose an evaluation', 'Evaluation 3, version 1, not passed'])
  expect(asked).toEqual([])
})

test('the only finished evaluation of a flow says there is none to compare it with, and offers nothing to choose', async ({ page }) => {
  const asked: string[] = []
  page.on('request', (request) => isCompare(request.url()) && asked.push(request.url()))
  await page.goto('/plexus/evaluations/2')

  const panel = panelOf(page)
  await expect(panel.getByRole('heading', { name: PANEL, level: 2 })).toBeVisible()
  await expect(panel.getByText("This is the flow's first finished evaluation: there is none to compare it with.")).toBeVisible()
  await expect(panel.getByRole('combobox')).toHaveCount(0)
  await expect(panel.getByRole('button')).toHaveCount(0)
  // What the engine stored at the end stays where it was, saying what it said.
  await expect(page.getByRole('heading', { name: 'Against the active version' })).toBeVisible()
  await expect(page.getByText(/^Nothing to compare with: when this was played, Kept as stored had no active version with a finished evaluation of its own\./)).toBeVisible()
  expect(asked).toEqual([])
})

test('arrives against the evaluation before, asks nothing more, and a choice is compared only when "Compare" is pressed', async ({ page }) => {
  // Short enough that the page scrolls at the panel.
  await page.setViewportSize({ width: 1280, height: 500 })
  const asked: string[] = []
  page.on('request', (request) => isCompare(request.url()) && asked.push(request.url()))
  await withOthers(page, BEFORE)
  await page.route('**/plexus/api/evaluations/1/compare/8', (route) =>
    route.fulfill({ json: { comparison: { with: ended(8, 2, 'passed'), same_version: false, same_cases: true, before: false, better: [], worse: [] } } }),
  )
  await page.goto('/plexus/evaluations/1')

  const panel = panelOf(page)
  await expect(panel.getByRole('status')).toHaveText('Against evaluation 7, the same version played before')
  await expect(panel.getByText('It was played with a different case set, so this compares different questions.')).toBeVisible()
  await expect(panel.getByText('Each line reads: evaluation 7, then this one.', { exact: true })).toBeVisible()
  await expect(panel.getByRole('heading', { name: 'Better', level: 3 })).toBeVisible()
  await expect(panel.getByRole('listitem').filter({ hasText: 'answering-1' })).toHaveText('answering-1: 1/3 → 3/3')
  // A case's name is shown as the characters it is.
  await expect(panel.getByRole('listitem').filter({ hasText: 'Is this shown as text?' })).toHaveText(`${MARKUP}: 3/3 → 2/3`)
  await expect(page.locator('img[src="x"]')).toHaveCount(0)
  await expect(page).toHaveTitle('Evaluation 1 · Plexus')

  // The chooser offers the others, never this one, and stands on the one compared with.
  const chooser = panel.getByRole('combobox', { name: 'Compare with' })
  await expect(chooser).toHaveValue('7')
  await expect(chooser.getByRole('option')).toHaveText(['Evaluation 8, version 2, passed', 'Evaluation 7, version 1, not passed'])

  await chooser.selectOption({ label: 'Evaluation 8, version 2, passed' })
  await applied(page)
  expect(asked).toEqual([])
  await expect(page).toHaveURL(/\/evaluations\/1$/)

  // The page scrolls, and stands below its top with the button in view.
  const compare = panel.getByRole('button', { name: 'Compare' })
  await compare.evaluate((button) => window.scrollTo(0, button.getBoundingClientRect().top + window.scrollY - 150))
  const before = await page.evaluate(() => window.scrollY)
  expect(before).toBeGreaterThan(0)
  await compare.click()
  await expect(page).toHaveURL(/\/evaluations\/1\?with=8$/)
  await expect(panel.getByRole('status')).toHaveText('Against evaluation 8 of version 2')
  await expect(panel.getByText('No case moved.', { exact: true })).toBeVisible()
  await expect(panel.getByText(/^Each line reads:/)).toHaveCount(0)
  await expect(panel.getByText(/a different case set/)).toHaveCount(0)
  await expect(compare).toBeFocused()
  expect(await page.evaluate(() => window.scrollY)).toBe(before)
  expect(asked).toHaveLength(1)
  expect(asked[0]).toMatch(/\/evaluations\/1\/compare\/8$/)

  // Choosing a play keeps the evaluation it is compared with, and reads nothing again.
  await page.getByRole('link', { name: /^play 2, / }).first().click()
  await expect(page).toHaveURL(/\/plays\/\d+\?with=8$/)
  await expect(panel.getByRole('status')).toHaveText('Against evaluation 8 of version 2')
  expect(asked).toHaveLength(1)
})

test('a later evaluation of the same version is said to be of that version, never to have been played before', async ({ page }) => {
  await withOthers(page, BEFORE)
  await page.route('**/plexus/api/evaluations/1/compare/9', (route) =>
    route.fulfill({
      json: { comparison: { with: { ...ended(9, 1, 'passed'), finished_at: '2099-01-01T00:00:00+00:00' }, same_version: true, same_cases: true, before: false, better: [], worse: [] } },
    }),
  )
  await page.goto('/plexus/evaluations/1?with=9')

  await expect(panelOf(page).getByRole('status')).toHaveText('Against evaluation 9, also of version 1')
  await expect(panelOf(page).getByText(/played before/)).toHaveCount(0)
})

test('with nothing finished before it, the chooser offers the others and stands on none', async ({ page }) => {
  await withOthers(page, null)
  await page.goto('/plexus/evaluations/1')

  const panel = panelOf(page)
  await expect(panel.getByRole('status')).toHaveText('No evaluation of this flow had finished when this one began.')
  await expect(panel.getByRole('combobox', { name: 'Compare with' }).locator('option:checked')).toHaveText('Choose an evaluation')
  await expect(panel.getByRole('heading', { name: 'Better' })).toHaveCount(0)
})

for (const { name, asked, said } of [
  { name: 'itself', asked: '1', said: 'Choose another evaluation.' },
  { name: 'an evaluation of another flow', asked: '2', said: 'The two evaluations are of different flows.' },
  { name: 'an evaluation that is not there', asked: '999999', said: 'There is no evaluation 999999 to compare with.' },
  { name: 'what is not a number', asked: '1.5', said: 'There is no evaluation 1.5 to compare with.' },
  { name: 'markup', asked: MARKUP, said: `There is no evaluation ${MARKUP} to compare with.` },
]) {
  test(`an address asking to compare with ${name} says why it is not, and the page stays whole`, async ({ page }) => {
    await page.goto(`/plexus/evaluations/1?with=${encodeURIComponent(asked)}`)

    await expect(panelOf(page).getByRole('status')).toHaveText(said)
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Evaluation 1')
    await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /answering-1/ })).toBeVisible()
    await expect(page.locator('img[src="x"]')).toHaveCount(0)
    await expect(page).toHaveTitle('Evaluation 1 · Plexus')
  })
}

test('the API\'s refusal of an evaluation still being played is said as it is', async ({ page }) => {
  await withOthers(page, BEFORE)
  await page.route('**/plexus/api/evaluations/1/compare/9', (route) =>
    route.fulfill({ status: 422, json: { message: 'An evaluation that has not ended as passed or failed cannot be compared.' } }),
  )
  await page.goto('/plexus/evaluations/1?with=9')

  const panel = panelOf(page)
  await expect(panel.getByRole('status')).toHaveText('An evaluation that has not ended as passed or failed cannot be compared.')
  await expect(panel.getByRole('heading', { name: 'Better' })).toHaveCount(0)
  // Nothing in the chooser is the one refused: it waits for a choice.
  await expect(panel.getByRole('combobox', { name: 'Compare with' }).locator('option:checked')).toHaveText('Choose an evaluation')
})

for (const { status, said } of [
  { status: 'running', said: 'The comparison is made when the evaluation ends.' },
  { status: 'error', said: 'An evaluation that has not ended as passed or failed cannot be compared.' },
]) {
  test(`an evaluation ${status === 'running' ? 'being played' : 'closed as an error'} offers no comparison and asks for none`, async ({ page }) => {
    const asked: string[] = []
    page.on('request', (request) => isCompare(request.url()) && asked.push(request.url()))
    await page.route('**/plexus/api/evaluations/1', (route) =>
      changed<Detail>(route, ({ evaluation }) => {
        evaluation.status = status
        evaluation.against = null
        evaluation.others = [{ id: 7, version: { number: 1 }, status: 'failed', finished_at: '2026-11-20T09:00:00+00:00' }]
      }),
    )
    await page.goto('/plexus/evaluations/1?with=7')

    const panel = panelOf(page)
    await expect(panel.getByText(said)).toBeVisible()
    await expect(panel.getByRole('combobox')).toHaveCount(0)
    await expect(panel.getByRole('status')).toHaveCount(0)
    await applied(page)
    expect(asked).toEqual([])
  })
}

test('a version evaluated several times says each evaluation in order, and when a component changed since', async ({ page }) => {
  await page.route('**/plexus/api/flows/decide/versions', (route) =>
    changed<{ versions: Record<string, unknown>[] }>(route, ({ versions }) => {
      versions[0]!.evaluations = [
        { id: 1, status: 'failed' },
        { id: 5, status: 'passed' },
        { id: 6, status: 'error' },
        { id: 9, status: 'running' },
      ]
      versions[0]!.evaluations_count = 4
      versions[0]!.components_changed = true
    }),
  )
  await page.goto('/plexus/flows/decide/versions')

  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
  await expect(card.getByText('Evaluated 4 times: not passed, then passed, then ended in an error, then being played.')).toBeVisible()
  // One thought, in one line: the change, then what it means for an evaluation played before it.
  await expect(card.locator('p').filter({ hasText: 'A component this version uses' })).toHaveText(
    'A component this version uses has changed since it was made. An evaluation played before that change does not describe what would run now.',
  )
  await expect(card.getByText(/since this evaluation was played/)).toHaveCount(0)
})

test('a version evaluated twice says both, and its export says the file carries no evaluation', async ({ page }) => {
  await page.goto('/plexus/flows/decide/versions')

  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
  await expect(card.getByText(/^Evaluation 3 of version 1 did not pass$/)).toBeVisible()
  await expect(card.getByText('Evaluated 2 times: not passed, then not passed.')).toBeVisible()
  await expect(card.getByText(/An evaluation played before that change/)).toHaveCount(0)
  await expect(card.getByRole('link', { name: 'Export to a file' })).toBeVisible()
  await expect(card.getByText('The file carries no evaluation: only one that passed and still counts goes with it.')).toBeVisible()
})

test('a version whose evaluation passed and counts exports without the line', async ({ page }) => {
  await page.route('**/plexus/api/flows/decide/versions', (route) =>
    changed<{ versions: { evaluation: Record<string, unknown> }[] }>(route, ({ versions }) => {
      versions[0]!.evaluation.status = 'passed'
    }),
  )
  await page.goto('/plexus/flows/decide/versions')

  await expect(page.getByRole('link', { name: 'Export to a file' })).toBeVisible()
  await expect(page.getByText(/^The file carries no evaluation/)).toHaveCount(0)
})

test('a flow whose newest version is not evaluated names the last one that was, and leads to its evaluation', async ({ page }) => {
  await page.route('**/plexus/api/flows', (route) =>
    changed<{ flows: { slug: string; latest_version: Record<string, unknown> & { id: number }; last_evaluated: unknown }[] }>(route, ({ flows }) => {
      const decide = flows.find((flow) => flow.slug === 'decide')!
      decide.last_evaluated = { version: { id: decide.latest_version.id, number: 1 }, evaluation: decide.latest_version.evaluation }
      decide.latest_version = { ...decide.latest_version, id: 999, number: 2, evaluation: null, latest_evaluation: null }
    }),
  )
  await page.goto('/plexus/flows')

  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
  await expect(card.getByText('Version 2 has not been evaluated.')).toBeVisible()
  await expect(card.getByText('The last version with an evaluation is version 1: evaluation 3 of version 1 did not pass.')).toBeVisible()
  const read = card.getByRole('link', { name: 'Read the evaluation' })
  await expect(read).toHaveCount(1)
  await read.click()
  await expect(page).toHaveURL(/\/evaluations\/3$/)
})

test('a flow whose newest version has an evaluation of its own says nothing of an earlier one', async ({ page }) => {
  await page.goto('/plexus/flows')
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
  await expect(card).toBeVisible()
  await expect(card.getByText(/^The last version with an evaluation is/)).toHaveCount(0)
})
