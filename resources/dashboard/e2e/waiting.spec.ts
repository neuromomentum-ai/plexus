import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type APIResponse, type Page, type Route } from '@playwright/test'
import { token } from './api'
import { NAME, VIEWER } from './demo'
import { saveCase } from './page'
import { pressLine } from './kept'

// Runs that wait, played for real on a demo of its own (`demo-waiting`, playwright.config.ts): the flows `reviewed` (waits for a
// person) and `paused` (waits a time) of workbench/database/seeders/DemoSeeder.php, started by Run now and played by the demo's
// queue worker. A run is waiting for good until someone answers or stops it, so every test ends by stopping the runs it started,
// also when it fails: the runs themselves stay, and every list of runs counts them. The case of `reviewed` says what the person
// answers; the demo is sent it only as it was read or as it refuses it, so the stored set stays as seeded. The last test stores
// the first case set of `first-draft`, which no other test reads: a stored set keeps one case at least, so it stays, and
// this file plays once on a demo.

test.use({ extraHTTPHeaders: NAME })

/**
 * A write to the demo's API, as the dashboard sends it: with the token the demo set in its cookie, which a read gives.
 */
async function write(api: APIRequestContext, address: string, data: object, headers: Record<string, string> = {}): Promise<APIResponse> {
  await api.get('/plexus/api/flows')
  return api.post(address, { data, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...headers } })
}

/** The runs this test started, stopped when it ends. */
const started: number[] = []

/**
 * Reads a run until it waits or has ended (a run still queued or playing would else wait after the stop), and throws
 * when it does neither within 20 seconds.
 */
async function settledStatus(api: APIRequestContext, id: number): Promise<string> {
  let status = ''

  for (let tries = 0; tries < 40; tries += 1) {
    const read = (await (await api.get(`/plexus/api/runs/${id}`)).json()) as { run: { status: string } }
    status = read.run.status

    if (['waiting', 'done', 'failed', 'refused'].includes(status)) {
      return status
    }

    await new Promise((resolve) => setTimeout(resolve, 500))
  }

  throw new Error(`Run ${id} neither waits nor has ended: it is ${status}.`)
}

// A read sent through a route may still be on its way when a test ends: it is let go of, or it throws into the next test.
test.afterEach(async ({ page, request }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  const faults: unknown[] = []

  for (const id of started.splice(0)) {
    try {
      if ((await settledStatus(request, id)) === 'waiting') {
        const stopped = await write(request, `/plexus/api/runs/${id}/stop`, {})
        expect([200, 409], await stopped.text()).toContain(stopped.status())
      }
    } catch (fault) {
      // Thrown once every other run has been stopped.
      faults.push(fault)
    }
  }

  if (faults.length > 0) {
    throw faults[0]
  }
})

/** Presses Run now in the box of the flow's page and returns the id of the run, which the answer to the press gives. */
async function startRun(page: Page, slug: string): Promise<number> {
  await page.goto(`/plexus/flows/${slug}/versions`)
  await page.getByRole('region', { name: /^How this flow is started/ }).getByRole('button', { name: 'Run now', exact: true }).click()

  const asked = page.waitForResponse((answer) => answer.request().method() === 'POST' && /\/plexus\/api\/flows\/[^/]+\/runs$/.test(answer.url()))
  await page.getByRole('dialog', { name: `Run ${slug} now` }).getByRole('button', { name: 'Run now', exact: true }).click()

  const id = ((await (await asked).json()) as { run: number }).run
  started.push(id)
  await expect(page).toHaveURL(new RegExp(`/plexus/runs/${id}$`))

  return id
}

// Fails without: the seeder has no flow `reviewed`, or its approval does not stop the run on the demo's queue.
test('the demo plays a run of reviewed to its wait', async ({ page, request }) => {
  const id = await startRun(page, 'reviewed')

  await expect(page.getByText('Waiting', { exact: true }).first()).toBeVisible({ timeout: 20_000 })

  const run = await runNow(request, id)
  expect(run.status).toBe('waiting')
  expect(run.waits).toHaveLength(1)
  expect(run.waits[0]!.answer).toBeNull()
})

interface RunSaid {
  run: { status: string; waits: { id: number; answer: string | null }[] }
}

/** A run as the demo gives it now. */
const runNow = async (api: APIRequestContext, id: number): Promise<RunSaid['run']> => ((await (await api.get(`/plexus/api/runs/${id}`)).json()) as RunSaid).run

/** How many runs wait for a person, by the demo and by the head. */
const waitingNow = async (api: APIRequestContext): Promise<number> => ((await (await api.get('/plexus/api/waits?kind=person')).json()) as { total: number }).total
const countOf = (page: Page) => page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: /^[\d,]+ runs? waits? for a person$/ })

const personBox = (page: Page) => page.getByRole('region', { name: 'Waiting for a person', exact: true })
const roundsOf = (page: Page) => page.getByRole('region', { name: 'Earlier rounds', exact: true }).getByRole('listitem')
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })

/** The page's own pace, 10 seconds while a run waits or is queued, and the worker's play. */
const PLAYED = { timeout: 25_000 }

// Fails without: the answer sent, the run taken on by the queue, and the page reading itself again while the run waits.
test('a person refused a no without a note answers no with one, and the run waits again in round 2', async ({ page, request }) => {
  test.setTimeout(120_000)
  const before = await waitingNow(request)
  const id = await startRun(page, 'reviewed')

  const box = personBox(page)
  await expect(box.getByRole('heading', { name: 'Publish this?' })).toBeVisible(PLAYED)
  await expect(box.getByRole('region', { name: 'What the person reads' })).toHaveText(/^Runs can now wait for a person\. .+ a note that says what should change\.$/)
  await expect(box.getByText('Round 1 of 4', { exact: true })).toBeVisible()
  await expect(countOf(page)).toHaveText(String(before + 1), PLAYED)

  await button(page, 'No').click()
  await expect(box.getByRole('alert')).toHaveText('A no needs a note that says what should change.')
  expect((await runNow(request, id)).waits.map((wait) => wait.answer)).toEqual([null])

  await box.getByLabel('Note').fill('Shorter.')
  await button(page, 'No').click()
  await expect(box.getByText('Round 2 of 4', { exact: true })).toBeVisible(PLAYED)
  await expect(roundsOf(page)).toHaveText([/^Round 1 · Answered no by ada@example\.com, \d+ \w+ \d\d:\d\d\s*"Shorter\."$/])
  await expect(page.getByRole('region', { name: 'Steps of this run' }).getByRole('row').nth(3).getByRole('cell').nth(4)).toHaveText(/^waited /)
  await expect(countOf(page)).toHaveText(String(before + 1), PLAYED)

  await button(page, 'Yes').click()
  await expect(page.getByRole('heading', { name: 'Answered at published', exact: true })).toBeVisible(PLAYED)
  await expect(page.getByText('Done', { exact: true }).first()).toBeVisible()
  await expect(roundsOf(page)).toHaveText([/^Round 1 · Answered no /, /^Round 2 · Answered yes by ada@example\.com, /])
  await expect(countOf(page)).toHaveText(before === 0 ? [] : [String(before)], PLAYED)
})

// Fails without: the box given with no control to one whom the demo refuses the ability.
test('one without approvePlexus reads the wait and cannot answer or stop it', async ({ page, browser }) => {
  test.setTimeout(60_000)
  const id = await startRun(page, 'reviewed')
  await expect(personBox(page)).toBeVisible(PLAYED)

  const context = await browser.newContext({ extraHTTPHeaders: VIEWER })
  const viewer = await context.newPage()
  await viewer.goto(`/plexus/runs/${id}`)
  const box = personBox(viewer)
  await expect(box.getByRole('heading', { name: 'Publish this?' })).toBeVisible()
  await expect(box.getByText('You can read this, but only someone allowed to approve can answer or stop it.', { exact: true })).toBeVisible()
  await expect(box.getByRole('button')).toHaveCount(0)
  await expect(box.getByRole('textbox')).toHaveCount(0)
  await context.close()
})

// Fails without: the second of two answers refused by the server, said on the page, and the page read again.
test('a stale page is told the answer that was kept', async ({ page, request }) => {
  test.setTimeout(90_000)
  const id = await startRun(page, 'reviewed')
  await expect(personBox(page)).toBeVisible(PLAYED)

  // Until its own press is answered the page reads the run as it stood: the run goes on at once, and would take the box away.
  const stood = (await (await request.get(`/plexus/api/runs/${id}`)).json()) as RunSaid
  let pressed = false
  await page.route(`**/plexus/api/runs/${id}`, (route) => (pressed ? route.continue() : route.fulfill({ json: stood })))
  await page.route('**/plexus/api/waits/*/answer', async (route) => {
    const real = await route.fetch()
    pressed = true
    await route.fulfill({ response: real })
  })

  const kept = await write(request, `/plexus/api/waits/${stood.run.waits[0]!.id}/answer`, { answer: 'yes' }, { 'X-Plexus-Demo-Name': 'bob@example.com' })
  expect(kept.status(), await kept.text()).toBe(200)

  await personBox(page).getByLabel('Note').fill('Shorter.')
  await button(page, 'No').click()
  const alert = page.getByRole('alert')
  await expect(alert).toContainText('The wait was already answered yes by bob@example.com at ')
  await expect(alert).toContainText('This page has read itself again: it shows the answer that was kept.')

  await expect(page.getByRole('heading', { name: 'Answered at published', exact: true })).toBeVisible(PLAYED)
  await expect(roundsOf(page)).toHaveText([/^Round 1 · Answered yes by bob@example\.com, \d+ \w+ \d\d:\d\d$/])
  await expect(alert).toBeVisible()
})

// Fails without: the question before a stop, the way back from it, and who stopped the run kept with the note.
test('Stop asks once, Keep waiting keeps it, and a stopped run says who stopped it', async ({ page, request }) => {
  test.setTimeout(60_000)
  const id = await startRun(page, 'paused')
  const heading = page.getByRole('heading', { name: /^Waiting until \d+ \w+, \d\d:\d\d\. \(in 1 day\)$/ })
  await expect(heading).toBeVisible(PLAYED)

  await button(page, 'Stop this run').click()
  await expect(page.getByText(`Stop run ${id}? It ends as failed and cannot go on.`, { exact: true })).toBeVisible()
  await button(page, 'Keep waiting').click()
  await expect(button(page, 'Stop the run')).toHaveCount(0)
  expect((await runNow(request, id)).status).toBe('waiting')

  await button(page, 'Stop this run').click()
  await page.getByLabel('Note').fill('Not this week.')
  await button(page, 'Stop the run').click()
  await expect(page.getByRole('heading', { name: 'Failed: stopped', exact: true })).toBeVisible()
  await expect(page.getByText('Failed', { exact: true }).locator('..')).toHaveText(/^Failed\s*stopped$/)
  const ended = page.getByRole('region', { name: 'What was asked and what was answered', exact: true })
  await expect(ended.getByText('The run was stopped by ada@example.com.', { exact: true })).toBeVisible()
  await expect(ended.getByText(/^Stopped by ada@example\.com, \d+ \w+ \d\d:\d\d$/)).toBeVisible()
  await expect(ended.getByText('"Not this week."', { exact: true })).toBeVisible()
  await expect(button(page, 'Stop this run')).toHaveCount(0)
})

const CASES = '/plexus/flows/reviewed/cases'
const CASE = 'published-at-the-second-draft'
const CASES_READ = /\/plexus\/api\/flows\/reviewed\/cases$/
const ANSWERS = { review: [{ answer: 'no', note: 'Shorter.' }, { answer: 'yes' }] }

interface CasesSaid {
  set: { cases: { approvals?: unknown }[] } | null
  stamp: string | null
  can_change: boolean
}

const partOf = (page: Page) => page.getByRole('region', { name: 'What the person answers', exact: true })
const partGroupOf = (page: Page, name: string) => partOf(page).getByRole('group', { name, exact: true })
const answerOf = (page: Page, name: string) => partGroupOf(page, name).getByRole('combobox', { name: 'Answer', exact: true })
const answerNoteOf = (page: Page, name: string) => partGroupOf(page, name).getByRole('textbox', { name: 'Note', exact: true })
const addAnswerOf = (page: Page) => partOf(page).getByRole('button', { name: 'Add an answer', exact: true })
/** The cases of `reviewed` as the demo gives them now. */
const storedCases = async (api: APIRequestContext): Promise<CasesSaid> => (await (await api.get('/plexus/api/flows/reviewed/cases')).json()) as CasesSaid

/** The cases' answer changed as `change` says. */
async function casesSaid(page: Page, change: (answer: CasesSaid) => void): Promise<void> {
  await page.route(CASES_READ, async (route) => {
    if (route.request().method() !== 'GET') {
      return route.fallback()
    }

    const real = await route.fetch()
    const body = (await real.json()) as CasesSaid
    change(body)

    return route.fulfill({ response: real, json: body })
  })
}

/** The bodies of the writes of the flow's cases, answered as saved without reaching the demo. */
async function savesHeld(page: Page): Promise<{ case: Record<string, unknown> }[]> {
  const sent: { case: Record<string, unknown> }[] = []

  await page.route(/\/plexus\/api\/flows\/reviewed\/cases(-set|\/[^/]+)?$/, async (route) => {
    if (route.request().method() === 'GET') {
      return route.fallback()
    }

    sent.push(route.request().postDataJSON() as { case: Record<string, unknown> })

    return route.fulfill({ json: { saved: true, stamp: 'b'.repeat(64) } })
  })

  return sent
}

// Fails without: the part drawn from the active version's approvals, the answers sent back as read, or a refusal said at its answer.
test('a case says what the person answers at each approval, and a save keeps it', async ({ page, request }) => {
  const before = await storedCases(request)
  expect(before.set!.cases[0]!.approvals).toEqual(ANSWERS)

  await page.goto(`${CASES}/${CASE}`)
  await expect(partOf(page).getByText('An evaluation has nobody to ask, so the case says what the person answers at each approval, in order.', { exact: false })).toBeVisible()
  await expect(partOf(page).getByRole('heading', { name: 'review', level: 3 })).toBeVisible()
  await expect(partOf(page).getByText('Approval', { exact: true })).toBeVisible()
  await expect(answerOf(page, '1. No')).toHaveValue('no')
  await expect(answerNoteOf(page, '1. No')).toHaveValue('Shorter.')
  await expect(answerOf(page, '2. Yes')).toHaveValue('yes')
  await expect(answerNoteOf(page, '2. Yes')).toHaveValue('')
  await expect(partOf(page).getByRole('button')).toHaveCount(3)
  await expect(partOf(page).getByRole('button', { name: 'Remove answer 2 for review', exact: true })).toBeVisible()
  await expect(addAnswerOf(page)).toBeVisible()

  await saveCase(page).click()
  await expect(page.getByText(`The case ${CASE} is saved.`, { exact: true })).toBeVisible()
  const after = await storedCases(request)
  expect(after.set!.cases[0]!.approvals).toEqual(ANSWERS)
  expect(after.stamp).toBe(before.stamp)

  await page.goto(`${CASES}/${CASE}`)
  await answerNoteOf(page, '1. No').fill('')
  await saveCase(page).click()
  const refused = page.getByRole('alert').filter({ has: page.getByRole('heading', { name: 'The case was not saved' }) })
  await expect(refused.getByRole('listitem')).toHaveText('Answer 1 for review: answer 1 for review is a no, which needs a note.')
  await expect(answerNoteOf(page, '1. No')).toHaveAccessibleDescription('Answer 1 for review is a no, which needs a note.')
  await expect(partGroupOf(page, '1. No').getByText('Answer 1 for review is a no, which needs a note.', { exact: true })).toBeVisible()

  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  expect(found.violations.map((violation) => `${violation.id}: ${violation.help}`)).toEqual([])

  await refused.getByRole('link', { name: 'Answer 1 for review', exact: true }).click()
  await expect(answerNoteOf(page, '1. No')).toBeFocused()
  await answerOf(page, '1. No').selectOption('none')
  await expect(partGroupOf(page, '1. No answer')).toBeVisible()
  await expect(refused.getByRole('listitem')).toHaveCount(0)
})

const FLOW_READ = /\/plexus\/api\/flows\/reviewed$/
const staleOf = (page: Page) => page.getByRole('alert').filter({ has: page.getByRole('heading', { name: 'The case was not saved' }) })

/**
 * Opens the case, types a note and saves it, refused because the cases have changed meanwhile. From then on the flow's
 * reads are answered by `flow`, and its active version, the newest too, is another one, whose approval is `sign-off` in place of
 * `review`.
 */
async function staleCase(page: Page, flow: (route: Route) => Promise<void> = (route) => route.fallback()): Promise<void> {
  const NEXT = 990_001
  const { flow: read } = (await (await page.request.get('/plexus/api/flows/reviewed')).json()) as { flow: { active_version: { id: number } } }
  const version = await (await page.request.get(`/plexus/api/versions/${read.active_version.id}`)).text()
  await page.goto(`${CASES}/${CASE}`)
  await answerNoteOf(page, '1. No').fill('Typed here.')

  await page.route(`**/plexus/api/versions/${NEXT}`, (route) => route.fulfill({ json: JSON.parse(version.replaceAll('"review"', '"sign-off"').replace(`"id":${read.active_version.id}`, `"id":${NEXT}`)) }))
  await page.route(FLOW_READ, async (route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { flow: typeof read & { latest_version: object } }
    Object.assign(body.flow.active_version, { id: NEXT })
    Object.assign(body.flow.latest_version, { id: NEXT })
    await route.fulfill({ response: real, json: body })
  })
  await page.route(FLOW_READ, flow)
  await page.route(`**/plexus/api/flows/reviewed/cases/${CASE}`, (route) => route.fulfill({ status: 409, json: { message: 'The cases of this flow have been changed since the page read them: read them again.' } }))
  await saveCase(page).click()
  await expect(staleOf(page)).toBeVisible()
}

// Fails without: the flow read again with the cases, and the form made anew only once both are there.
test('read again after another change, a case asks the answers of the version activated meanwhile', async ({ page }) => {
  let answer: () => void = () => undefined
  const held = new Promise<void>((resolve) => (answer = resolve))
  await staleCase(page, async (route) => {
    await held
    await route.fallback()
  })

  const asked = page.waitForRequest(FLOW_READ)
  await staleOf(page).getByRole('button', { name: 'Read them again', exact: true }).click()
  await asked
  await expect(answerNoteOf(page, '1. No')).toHaveValue('Typed here.')
  await expect(staleOf(page)).toBeVisible()

  answer()
  // What was typed is offered over the case as it is stored: continued, the form is drawn from what is read now.
  await pressLine(page, 'Continue')
  await expect(partOf(page).getByRole('heading', { level: 3 })).toHaveText(['sign-off'])
  await expect(partOf(page).getByRole('group')).toHaveCount(1)
  await expect(staleOf(page)).toHaveCount(0)
  await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
})

for (const [gone, address] of [['the flow', FLOW_READ], ['the cases', CASES_READ]] as const) {
  // Fails without: what was typed kept, with "Read them again", until the cases and the flow have both been read.
  test(`read again without ${gone}, a case keeps what was typed and says so`, async ({ page }) => {
    await staleCase(page)
    await page.route(address, (route) => route.fulfill({ status: 500, json: { message: 'Server Error' } }))
    await staleOf(page).getByRole('button', { name: 'Read them again', exact: true }).click()

    await expect(staleOf(page).getByText('The cases could not be read again: try once more, or reload the page.', { exact: true })).toBeVisible()
    await expect(partOf(page).getByRole('heading', { level: 3 })).toHaveText(['review'])
    await expect(answerNoteOf(page, '1. No')).toHaveValue('Typed here.')

    await page.unroute(address)
    await staleOf(page).getByRole('button', { name: 'Read them again', exact: true }).click()
    await expect(staleOf(page)).toHaveCount(0)
  })
}

// Fails without: a new case asking the answers of the version's approvals, and the focus following a row added or removed.
test('a new case says what the person answers', async ({ page }) => {
  const sent = await savesHeld(page)
  await page.goto(`${CASES}/new`)
  await expect(partOf(page).getByRole('group')).toHaveCount(1)

  await addAnswerOf(page).click()
  await expect(answerOf(page, '1. Yes')).toBeFocused()
  await answerOf(page, '1. Yes').selectOption('no')
  await answerNoteOf(page, '1. No').fill('Shorter.')
  await addAnswerOf(page).click()
  await addAnswerOf(page).click()
  await page.getByRole('button', { name: 'Remove answer 3 for review', exact: true }).click()
  await expect(addAnswerOf(page)).toBeFocused()

  await saveCase(page).click()
  await expect(page).toHaveURL(new RegExp(`${CASES}$`))
  expect(sent.map((body) => body.case.approvals)).toEqual([ANSWERS])
})

// Fails without: the first case of a flow, made with its set, asking the answers too.
test("a flow's first case says what the person answers", async ({ page }) => {
  const sent = await savesHeld(page)
  await casesSaid(page, (answer) => {
    Object.assign(answer, { set: null, stamp: null })
  })
  await page.goto('/plexus/flows/reviewed/case-set')

  await addAnswerOf(page).click()
  await answerOf(page, '1. Yes').selectOption('none')
  await page.getByRole('button', { name: 'Save runs, groups and judge', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`${CASES}$`))
  expect(sent.map((body) => body.case.approvals)).toEqual([{ review: [{ answer: 'none' }] }])
})

// Fails without: the answers kept, and the form still given, when the version's graph cannot be read.
test('a case whose version cannot be read keeps its answers without drawing them', async ({ page }) => {
  const sent = await savesHeld(page)
  await page.route(/\/plexus\/api\/versions\/\d+$/, (route) => route.fulfill({ status: 500, json: { message: 'Server Error' } }))
  await page.goto(`${CASES}/${CASE}`)

  await page.getByRole('textbox', { name: 'Turn 1', exact: true }).fill('Draft it.')
  await expect(partOf(page)).toHaveCount(0)
  await saveCase(page).click()
  await expect(page).toHaveURL(new RegExp(`${CASES}$`))
  expect(sent.map((body) => body.case.approvals)).toEqual([ANSWERS])
})

// Fails without: one who may read a case and not change it reading what the person answers.
test('a case read-only says what the person answers', async ({ page }) => {
  await casesSaid(page, (answer) => {
    answer.can_change = false
  })
  await page.goto(`${CASES}/${CASE}`)

  await expect(partOf(page)).toHaveText(/^What the person answers\s*review\s*1\. No\s*Shorter\.\s*2\. Yes$/)
  await expect(page.getByRole('textbox')).toHaveCount(0)
})

// Fails without: the newest version's approvals asked where none is active, and the answer stored with the set.
test('a flow with no active version asks what the person answers', async ({ page }) => {
  await page.goto('/plexus/flows/first-draft/case-set')
  await expect(partOf(page).getByRole('heading', { level: 3 })).toHaveText(['review'])
  await expect(partOf(page).getByRole('group')).toHaveCount(1)

  const group = page.getByRole('group', { name: 'Group 1', exact: true })
  await group.getByRole('textbox', { name: 'Name', exact: true }).fill('publishing')
  await group.getByRole('textbox', { name: 'Share that must pass', exact: true }).fill('0.9')
  await page.getByRole('textbox', { name: 'Its id', exact: true }).fill('published')
  await page.getByRole('textbox', { name: 'Turn 1', exact: true }).fill('Publish the news.')
  await addAnswerOf(page).click()
  await expect(answerOf(page, '1. Yes')).toHaveValue('yes')
  await page.getByRole('button', { name: 'Add a check', exact: true }).click()
  const check = page.getByRole('group', { name: 'Check 1', exact: true })
  await check.getByRole('combobox', { name: 'Check', exact: true }).selectOption('contains_any')
  await check.getByRole('group', { name: 'Phrases', exact: true }).getByRole('button', { name: 'Add a phrase', exact: true }).click()
  await check.getByRole('textbox', { name: 'Phrases, value 1', exact: true }).fill('Published')
  await page.getByRole('group', { name: 'Good example 1', exact: true }).getByRole('textbox', { name: 'Its text', exact: true }).fill('Published.')
  await page.getByRole('group', { name: 'Bad example 1', exact: true }).getByRole('textbox', { name: 'Its text', exact: true }).fill('Dropped.')
  await page.getByRole('button', { name: 'Save runs, groups and judge', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/flows\/first-draft\/cases$/)

  await page.goto('/plexus/flows/first-draft/cases/published')
  await expect(partOf(page).getByRole('heading', { level: 3 })).toHaveText(['review'])
  await expect(answerOf(page, '1. Yes')).toHaveValue('yes')
})
