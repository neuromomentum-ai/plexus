import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request, type Route } from '@playwright/test'

// Evaluating from the browser, against the demo's seeded flows `evaluable`, `first-time` and `stoppable`
// (workbench/database/seeders/DemoSeeder.php). The demo plays an evaluation for real, with no model: its own caller
// (workbench/app/DemoCaller.php) answers every case rightly, slowly enough to be watched, and a queue worker beside the
// server (.docker/demo.sh) plays one play per job. `evaluable` (2 cases × 5 runs, judged) has one finished evaluation,
// so its dialog has an estimate; `first-time` has cases and was never evaluated; `stoppable` (2 cases × 20 runs, not
// judged) takes long enough to be stopped, and is the flow of the spending limit's test. The demo has no login: it
// allows evaluating unless a request carries a header that takes the ability away, and a stop names no one.
//
// The tests share one database and one queue, and they start, stop and replay evaluations: they run in the order
// written, and the file needs a demo that is fresh (`make ui-e2e` starts one). Nothing outside this file names these
// three flows. Each play is a run, and the runs list shows 50, so this file runs after every other one (the project
// `evaluating` of playwright.config.ts): the runs it adds would push the seeded manual run off the list others read.
// Where a test says "answered", the API's answer is changed in the browser; everything else is the demo's own.
test.describe.configure({ mode: 'serial' })

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const FORMAT = 'Write the limit as a number of USD with a point, such as 2.50.'
const CHANGED = 'The estimate has changed since it was shown: read it again.'
const NO_WORKER = 'This application has no queue worker to play an evaluation. Run it from the console:'
const HELP = 'The limit is checked between plays, so an evaluation can pass it by what one play costs.'
const ABANDONED = 'It is abandoned: no result has been stored for some time.'
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

test.use({ viewport: { width: 1280, height: 900 } })

type Estimate = {
  plays: number | null
  cases: number | null
  runs: number | null
  estimate: { usd: string; evaluation: number; on: string } | null
  elsewhere: string | null
  limit: { suggested: string | null; spent: string }
  month: { usd: string; evaluations: number; reserved: string; ceiling: string | null; left: string | null }
  worker: boolean
  command: string
  refusal: string | null
  unpriced: string[]
  running?: number
}

type Evaluation = { id: number; status: string; results: number; due: number | null; missing: number | null; ended_because: string | null; cost_usd: string | null }

const dialogOf = (page: Page, name: string) => page.getByRole('dialog', { name, exact: true })
const fieldOf = (dialog: Locator) => dialog.getByRole('textbox', { name: 'Spending limit, USD', exact: true })
const playOf = (dialog: Locator) => dialog.getByRole('button', { name: 'Play the evaluation', exact: true })
const headingOf = (page: Page, id: number) => page.getByRole('heading', { name: `Evaluation ${id}`, level: 1, exact: true })
const isStart = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/(versions\/\d+\/evaluations|evaluations\/\d+\/(replay|stop))$/.test(request.url())

/** The id of version 1 of one of this file's flows. */
async function versionOf(page: Page, flow: string): Promise<number> {
  const read = (await (await page.request.get(`/plexus/api/flows/${flow}/versions`)).json()) as { versions: { id: number; number: number }[] }

  return read.versions.find((version) => version.number === 1)!.id
}

async function estimateOf(page: Page, flow: string): Promise<Estimate> {
  return (await (await page.request.get(`/plexus/api/versions/${await versionOf(page, flow)}/evaluation-estimate`)).json()) as Estimate
}

/** A flow's evaluations, newest first. */
async function evaluationsOf(page: Page, flow: string): Promise<{ id: number; status: string }[]> {
  return ((await (await page.request.get(`/plexus/api/evaluations?flow=${flow}`)).json()) as { evaluations: { id: number; status: string }[] }).evaluations
}

async function evaluationOf(page: Page, id: number): Promise<Evaluation> {
  return ((await (await page.request.get(`/plexus/api/evaluations/${id}`)).json()) as { evaluation: Evaluation }).evaluation
}

/** Every start, replay and stop the page sends from now on. */
function startsOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => isStart(request) && sent.push(request))

  return sent
}

/** The day an estimate's evaluation was played, as the dialog writes it (UTC). */
function dayOf(iso: string): string {
  const at = new Date(iso)

  return `${at.getUTCDate()} ${MONTHS[at.getUTCMonth()]} ${at.getUTCFullYear()}`
}

/** The month's line, as the dialog writes it from the estimate's figures. */
function monthLine(month: Estimate['month']): string {
  return month.evaluations === 0
    ? 'No evaluation has been played this month.'
    : `Evaluations have cost ${month.usd} USD this month (${month.evaluations} ${month.evaluations === 1 ? 'evaluation' : 'evaluations'}).`
}

/** Answers the estimate of `flow`'s version 1 with what `change` makes of the real one. */
async function estimateAnswered(page: Page, flow: string, change: (estimate: Estimate) => void): Promise<void> {
  const id = await versionOf(page, flow)
  await page.route(`**/plexus/api/versions/${id}/evaluation-estimate`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as Estimate
    change(body)
    await route.fulfill({ response: answer, json: body })
  })
}

async function versionsOpened(page: Page, flow: string): Promise<void> {
  await page.goto(`/plexus/flows/${flow}/versions`)
  await expect(page.getByRole('heading', { name: 'Version 1', level: 2, exact: true })).toBeVisible()
}

/** Opens the dialog of `flow`'s version 1 from Versions, and waits for its estimate to be read. */
async function dialogOpened(page: Page, flow: string): Promise<Locator> {
  await versionsOpened(page, flow)
  await page.getByRole('button', { name: 'Evaluate version 1', exact: true }).click()
  const dialog = dialogOf(page, 'Evaluate version 1?')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByText('Reading the estimate…')).toHaveCount(0)

  return dialog
}

/** What an axe scan finds against WCAG 2.1 A and AA; as the suite's other scans do. */
async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** A stored cost to the nearest cent, from its digits as the page rounds it, with no float in between. */
function centsOf(usd: string): string {
  const [whole, part = ''] = usd.split('.')
  const amount = Math.floor((Number(whole) * 1_000_000 + Number(part.slice(0, 6).padEnd(6, '0')) + 5_000) / 10_000)

  return `${Math.floor(amount / 100)}.${String(amount % 100).padStart(2, '0')}`
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

/** The box under the verdict row: what is said of the evaluation, and Stop or Replay. */
const bannerOf = (page: Page) => page.locator('main').locator('div.rounded-xl.border', { has: page.locator('p') }).first()

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('the dialog of evaluable, from Versions: what it plays and costs, the month, the suggested limit; focus on Cancel, and Escape gives it back', async ({ page }) => {
  const sent = startsOf(page)
  const read = await estimateOf(page, 'evaluable')
  const seeded = (await evaluationsOf(page, 'evaluable'))[0]!
  expect(read.estimate!.evaluation).toBe(seeded.id)

  const dialog = await dialogOpened(page, 'evaluable')

  await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await expect(dialog.getByText('2 cases × 5 runs = 10 plays.', { exact: true })).toBeVisible()
  await expect(dialog.getByText(`Estimated cost: about 0.07 USD, from evaluation ${seeded.id} of ${dayOf(read.estimate!.on)}.`, { exact: true })).toBeVisible()
  await expect(dialog.getByText(monthLine(read.month), { exact: true })).toBeVisible()
  // The demo sets no ceiling for a month.
  await expect(dialog.getByText(/^The ceiling for a month/)).toHaveCount(0)
  await expect(fieldOf(dialog)).toHaveValue('0.11')
  await expect(fieldOf(dialog)).toHaveAttribute('required', '')
  await expect(dialog.getByText(HELP, { exact: true })).toBeVisible()
  await expect(playOf(dialog)).toBeVisible()

  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Evaluate version 1', exact: true })).toBeFocused()
  expect(sent).toEqual([])
})

test('the dialog of evaluable, from the canvas: the same lines; Cancel closes it and gives focus back', async ({ page }) => {
  const sent = startsOf(page)
  await page.goto('/plexus/flows/evaluable/versions/1')
  await expect(page.getByRole('heading', { name: 'Evaluable, version 1', level: 1 })).toBeVisible()

  await page.getByRole('button', { name: 'Evaluate', exact: true }).click()
  const dialog = dialogOf(page, 'Evaluate version 1?')
  await expect(dialog.getByText('2 cases × 5 runs = 10 plays.', { exact: true })).toBeVisible()
  await expect(dialog.getByText(/^Estimated cost: about 0\.07 USD, from evaluation \d+ of /)).toBeVisible()
  await expect(fieldOf(dialog)).toHaveValue('0.11')
  await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()

  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Evaluate', exact: true })).toBeFocused()
  expect(sent).toEqual([])
})

test('first-time has no estimate: the dialog says so and its required field is empty; played empty, it says how to write a limit and sends nothing', async ({ page }) => {
  const sent = startsOf(page)
  const dialog = await dialogOpened(page, 'first-time')

  await expect(dialog.getByText('2 cases × 2 runs = 4 plays.', { exact: true })).toBeVisible()
  await expect(dialog.getByText('No estimate: this flow has not been evaluated here before.', { exact: true })).toBeVisible()
  await expect(dialog.getByText(/^Estimated cost/)).toHaveCount(0)
  await expect(fieldOf(dialog)).toHaveValue('')
  await expect(fieldOf(dialog)).toHaveAttribute('required', '')

  await playOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText(FORMAT)
  await expect(fieldOf(dialog)).toBeFocused()
  expect(sent).toEqual([])
  expect(await evaluationsOf(page, 'first-time')).toEqual([])
})

test('Enter in the field with 1,50: an alert says how to write a limit, the field keeps the focus and is invalid, nothing is sent; Enter again says it anew', async ({ page }) => {
  const sent = startsOf(page)
  const dialog = await dialogOpened(page, 'evaluable')
  const field = fieldOf(dialog)

  await field.fill('1,50')
  await field.press('Enter')
  const alert = dialog.getByRole('alert')
  await expect(alert).toHaveText(FORMAT)
  await expect(field).toBeFocused()
  await expect(field).toHaveAttribute('aria-invalid', 'true')
  expect(((await field.getAttribute('aria-describedby')) ?? '').split(' ')[0]).toBe(await alert.getAttribute('id'))

  await alert.evaluate((element) => element.setAttribute('data-first', ''))
  await field.press('Enter')
  await expect(alert).toHaveText(FORMAT)
  // A new alert, which a screen reader says again: the one marked is gone.
  await expect(dialog.locator('[data-first]')).toHaveCount(0)
  await expect(field).toBeFocused()
  await expect(field).toHaveAttribute('aria-invalid', 'true')
  expect(sent).toEqual([])
})

test('answered: a 409 that carries a new estimate replaces the lines, says so in an alert, and keeps the limit the person wrote', async ({ page }) => {
  const sent = startsOf(page)
  const real = await estimateOf(page, 'evaluable')
  await page.route('**/plexus/api/versions/*/evaluations', (route) =>
    route.fulfill({
      status: 409,
      json: { message: CHANGED, ...real, runs: 6, plays: 12, estimate: { ...real.estimate!, usd: '0.09' }, limit: { suggested: '0.14', spent: '0.00' } },
    }),
  )
  const dialog = await dialogOpened(page, 'evaluable')
  await fieldOf(dialog).fill('0.50')

  await playOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText(CHANGED)
  await expect(dialog.getByText('2 cases × 6 runs = 12 plays.', { exact: true })).toBeVisible()
  await expect(dialog.getByText('2 cases × 5 runs = 10 plays.', { exact: true })).toHaveCount(0)
  await expect(dialog.getByText(/^Estimated cost: about 0\.09 USD, from evaluation \d+ of /)).toBeVisible()
  await expect(fieldOf(dialog)).toHaveValue('0.50')
  await expect(playOf(dialog)).toBeVisible()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ limit: '0.50', estimate: '0.07' })
})

test('answered: a 503 says the queue\'s message and offers the evaluation it made, which the link opens', async ({ page }) => {
  const seeded = (await evaluationsOf(page, 'evaluable'))[0]!
  const message = 'The evaluation could not be handed to the queue, so nothing was played: Connection refused [tcp://queue:6379].'
  await page.route('**/plexus/api/versions/*/evaluations', (route) => route.fulfill({ status: 503, json: { message, evaluation: { id: seeded.id, status: 'error' } } }))
  const dialog = await dialogOpened(page, 'evaluable')

  await playOf(dialog).click()
  await expect(dialog.getByRole('alert')).toContainText(message)
  await dialog.getByRole('link', { name: `Open evaluation ${seeded.id}`, exact: true }).click()

  await expect(page).toHaveURL(new RegExp(`/plexus/evaluations/${seeded.id}$`))
  await expect(headingOf(page, seeded.id)).toBeVisible()
  await expect(page.getByRole('dialog')).toHaveCount(0)
})

test('answered: closed while its estimate is being read and opened for another version, the dialog never shows the first answer, which comes late', async ({ page }) => {
  const real = await estimateOf(page, 'first-time')
  const read = (await (await page.request.get('/plexus/api/flows/first-time/versions')).json()) as { versions: { id: number; number: number }[] }
  const one = read.versions.find((version) => version.number === 1)!.id
  // Version 1's estimate is held until the dialog has been opened for version 2, then answered with plays of its own.
  let release = () => {}
  const held = new Promise<void>((done) => (release = done))
  let answered: Promise<void> = Promise.resolve()
  await page.route(`**/plexus/api/versions/${one}/evaluation-estimate`, (route: Route) => {
    answered = (async () => {
      await held
      await route.fulfill({ json: { ...real, cases: 7, runs: 7, plays: 49 } })
    })()
  })
  await page.goto('/plexus/flows/first-time/versions')
  await expect(page.getByRole('heading', { name: 'Version 2', level: 2, exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Evaluate version 1', exact: true }).click()
  const first = dialogOf(page, 'Evaluate version 1?')
  await expect(first.getByText('Reading the estimate…')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(first).toHaveCount(0)

  await page.getByRole('button', { name: 'Evaluate version 2', exact: true }).click()
  const second = dialogOf(page, 'Evaluate version 2?')
  await expect(second.getByText('2 cases × 2 runs = 4 plays.', { exact: true })).toBeVisible()

  release()
  await answered
  // Two frames: an answer the dialog took would be drawn by then.
  await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
  await expect(second.getByText('2 cases × 2 runs = 4 plays.', { exact: true })).toBeVisible()
  await expect(page.getByText('7 cases × 7 runs = 49 plays.', { exact: true })).toHaveCount(0)
  await expect(first).toHaveCount(0)
})

test('answered: with no queue worker, the dialog says what would be played and its cost, then that it is run from the console, with the command and no button to play', async ({ page }) => {
  const sent = startsOf(page)
  await estimateAnswered(page, 'evaluable', (estimate) => {
    estimate.worker = false
    // A ceiling binds a start from the dashboard and not the console, so it is not said beside the console's command.
    Object.assign(estimate.month as Record<string, unknown>, { usd: '3.90', evaluations: 2, reserved: '0.00', ceiling: '10.00', left: '6.10' })
  })
  const dialog = await dialogOpened(page, 'evaluable')

  await expect(dialog.getByText(NO_WORKER, { exact: true })).toBeVisible()
  await expect(dialog.locator('code')).toHaveText('php artisan plexus:eval evaluable 1')
  // One who goes to the console next reads here what he is about to spend: the plays, the estimate, the month so far.
  const plays = dialog.getByText('2 cases × 5 runs = 10 plays.', { exact: true })
  const estimate = dialog.getByText(/^Estimated cost: about \d+\.\d\d USD, from evaluation \d+ of \d+ \w+ \d{4}\.$/)
  const month = dialog.getByText('Evaluations have cost 3.90 USD this month (2 evaluations).', { exact: true })
  await expect(plays).toBeVisible()
  await expect(estimate).toBeVisible()
  await expect(month).toBeVisible()
  await expect(dialog.getByText(/The ceiling for a month/)).toHaveCount(0)
  // In reading order: the plays, the estimate, the month, then the sentence and its command.
  const tops = await Promise.all(
    [plays, estimate, month, dialog.getByText(NO_WORKER, { exact: true }), dialog.locator('code')].map(async (line) => (await line.boundingBox())!.y),
  )
  expect(tops).toEqual([...tops].sort((a, b) => a - b))
  expect(new Set(tops).size).toBe(tops.length)
  await expect(playOf(dialog)).toHaveCount(0)
  await expect(fieldOf(dialog)).toHaveCount(0)
  await expect(dialog.getByRole('button')).toHaveText(['Cancel'])
  expect(sent).toEqual([])
})

test('answered: with the month\'s ceiling reached, the dialog says nothing is left, and refuses any limit itself, sending nothing', async ({ page }) => {
  const sent = startsOf(page)
  await estimateAnswered(page, 'evaluable', (estimate) => {
    estimate.month = { usd: '10.00', evaluations: 3, reserved: '0.00', ceiling: '10.00', left: '0.00' }
  })
  const dialog = await dialogOpened(page, 'evaluable')

  await expect(dialog.getByText('Evaluations have cost 10.00 USD this month (3 evaluations).', { exact: true })).toBeVisible()
  await expect(dialog.getByText('The ceiling for a month is 10.00 USD: 0.00 USD is left.', { exact: true })).toBeVisible()

  await playOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText("A limit of 0.11 USD would pass the month's ceiling: 0.00 USD is left of 10.00 USD.")
  await expect(fieldOf(dialog)).toHaveAttribute('aria-invalid', 'true')
  await fieldOf(dialog).fill('0.01')
  await fieldOf(dialog).press('Enter')
  await expect(dialog.getByRole('alert')).toHaveText("A limit of 0.01 USD would pass the month's ceiling: 0.00 USD is left of 10.00 USD.")
  expect(sent).toEqual([])
})

test('answered: with something held for evaluations being played, the ceiling\'s line says how much', async ({ page }) => {
  await estimateAnswered(page, 'evaluable', (estimate) => {
    estimate.month = { usd: '3.90', evaluations: 2, reserved: '2.50', ceiling: '10.00', left: '3.60' }
  })
  const dialog = await dialogOpened(page, 'evaluable')

  await expect(dialog.getByText('The ceiling for a month is 10.00 USD: 3.60 USD is left, with 2.50 USD held for evaluations being played.', { exact: true })).toBeVisible()
  await expect(dialog.getByText('Evaluations have cost 3.90 USD this month (2 evaluations).', { exact: true })).toBeVisible()
})

test('evaluable is played: two fast presses start it once, its page shows it being played, the dialog of its version refuses meanwhile, and the gate is drawn without a reload', async ({ page, context }) => {
  test.setTimeout(90_000)
  const sent = startsOf(page)
  const before = (await evaluationsOf(page, 'evaluable')).map((one) => one.id)
  const dialog = await dialogOpened(page, 'evaluable')

  await playOf(dialog).dblclick()
  await expect(page).toHaveURL(/\/plexus\/evaluations\/\d+$/)
  const id = Number(new URL(page.url()).pathname.split('/').pop())
  expect(before).not.toContain(id)
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ limit: '0.11', estimate: '0.07' })
  // Kept on the window: a reload would lose it.
  await page.evaluate(() => ((window as unknown as { kept: boolean }).kept = true))

  await expect(headingOf(page, id)).toBeVisible()
  await expect(page.getByText('Being played', { exact: true })).toBeVisible()
  await expect(page.getByText(/^Being played: \d+ of 10 plays\.$/)).toBeVisible()
  await expect(page.getByText(/^Spent \d+\.\d\d of 0\.11 USD\.$/)).toBeVisible()
  await expect(page.getByRole('button', { name: `Stop evaluation ${id}`, exact: true })).toBeVisible()
  await expect(page.getByText('The gate is drawn when every play is in.', { exact: true })).toBeVisible()

  // Meanwhile, elsewhere, the dialog of the same version refuses, and names the evaluation being played.
  const other = await context.newPage()
  const refusing = await dialogOpened(other, 'evaluable')
  await expect(refusing.getByText(`Evaluation ${id} of this version is being played.`, { exact: true })).toBeVisible()
  await expect(playOf(refusing)).toHaveCount(0)
  await refusing.getByRole('link', { name: `Open evaluation ${id}`, exact: true }).click()
  await expect(other).toHaveURL(new RegExp(`/plexus/evaluations/${id}$`))
  await other.close()

  // The page reads a running evaluation again every 10 seconds, and draws the gate once every play is in.
  await expect(page.getByRole('region', { name: 'The gate' })).toBeVisible({ timeout: 40_000 })
  await expect(page.getByText('Passed', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('Every group is at or above its threshold.', { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: /^Stop/ })).toHaveCount(0)
  expect(await page.evaluate(() => (window as unknown as { kept?: boolean }).kept)).toBe(true)
  expect(sent).toHaveLength(1)
  expect((await evaluationOf(page, id)).results).toBe(10)
})

/** The evaluation of `stoppable` stopped in the next test, kept for the tests after it. */
let stopped = 0

test('a stop asks first, Cancel and Escape change nothing; stopped, the page says so where Stop was and in its status line, the focus goes to the heading, Replay is offered, and its figures come to agree with the row', async ({ page }) => {
  test.setTimeout(60_000)
  const dialog = await dialogOpened(page, 'stoppable')
  await expect(dialog.getByText('2 cases × 20 runs = 40 plays.', { exact: true })).toBeVisible()
  await fieldOf(dialog).fill('1.00')
  await playOf(dialog).click()
  await expect(page).toHaveURL(/\/plexus\/evaluations\/\d+$/)
  stopped = Number(new URL(page.url()).pathname.split('/').pop())
  const stop = page.getByRole('button', { name: `Stop evaluation ${stopped}`, exact: true })
  const asking = dialogOf(page, `Stop evaluation ${stopped}?`)
  // Three plays in, it has spent a cent (0.0035 USD a play), which the replay's dialog says.
  await expect.poll(async () => (await evaluationOf(page, stopped)).results, { timeout: 20_000 }).toBeGreaterThanOrEqual(3)

  await stop.click()
  await expect(asking.getByText('What it has played stays, and what is missing can be replayed.', { exact: true })).toBeVisible()
  await expect(asking.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await asking.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(asking).toHaveCount(0)
  await expect(stop).toBeFocused()
  await stop.click()
  await expect(asking).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(asking).toHaveCount(0)
  await expect(stop).toBeFocused()
  expect((await evaluationOf(page, stopped)).status).toBe('running')

  await stop.click()
  await asking.getByRole('button', { name: 'Stop the evaluation', exact: true }).click()

  // The demo has no login, so the stop names no one.
  const said = page.getByRole('status').filter({ hasText: /^It was stopped\.$/ })
  await expect(said).toHaveCount(1)
  const reason = (await said.textContent())!
  // To the eye where Stop was, in the box under the verdict, and to a screen reader in the status line.
  await expect(bannerOf(page).getByText(reason, { exact: true })).toBeVisible()
  await expect(headingOf(page, stopped)).toBeFocused()
  await expect(stop).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Replay what is missing', exact: true })).toBeVisible()
  await expect(page.getByText('Error', { exact: true })).toBeVisible()

  const read = await evaluationOf(page, stopped)
  expect(read.status).toBe('error')
  expect(read.ended_because).toBe(reason)
  expect(reason).not.toMatch(/fail/i)
  // A play in flight when the stop came is still stored after it: once the page has done reading, what it says is
  // what the row holds, without a reload.
  const lines = async () => [
    await bannerOf(page).getByText(/ plays? (are|is) missing\.$/).textContent(),
    await bannerOf(page).getByText(/^Spent /).textContent(),
  ]
  const row = async () => {
    const now = await evaluationOf(page, stopped)

    return [`${now.missing} ${now.missing === 1 ? 'play is' : 'plays are'} missing.`, `Spent ${centsOf(now.cost_usd!)} of 1.00 USD.`]
  }
  await expect.poll(async () => JSON.stringify(await lines()) === JSON.stringify(await row()), { timeout: 40_000 }).toBe(true)
})

test('the list of evaluations says why the stopped one ended, under its result', async ({ page }) => {
  const reason = (await evaluationOf(page, stopped)).ended_because!
  await page.goto('/plexus/evaluations')
  const row = page.getByRole('row').filter({ has: page.getByRole('link', { name: `Evaluation ${stopped}`, exact: true }) })

  // The cell also says the start of the version's hash, after its text.
  await expect(row.getByText('Stoppable, version 1')).toBeVisible()
  await expect(row.getByText('Error', { exact: true })).toBeVisible()
  await expect(row.getByText(reason, { exact: true })).toBeVisible()
})

test('Replay what is missing opens the dialog as a replay, and the replay plays what is missing to the end', async ({ page }) => {
  test.setTimeout(120_000)
  const before = await evaluationOf(page, stopped)
  const replay = (await (await page.request.get(`/plexus/api/evaluations/${stopped}/replay-estimate`)).json()) as Estimate
  await page.goto(`/plexus/evaluations/${stopped}`)

  await page.getByRole('button', { name: 'Replay what is missing', exact: true }).click()
  const dialog = dialogOf(page, `Replay evaluation ${stopped}?`)
  await expect(dialog.getByText(`2 cases × 20 runs = 40 plays: ${before.missing} are missing.`, { exact: true })).toBeVisible()
  await expect(dialog.getByText(`It has spent ${replay.limit.spent} USD so far; the limit is for the whole evaluation.`, { exact: true })).toBeVisible()
  const button = dialog.getByRole('button', { name: `Replay ${before.missing} plays`, exact: true })
  await expect(button).toBeVisible()
  await fieldOf(dialog).fill('1.00')
  await button.click()

  await expect(dialog).toHaveCount(0)
  await expect(page.getByRole('status').filter({ hasText: `Evaluation ${stopped} is being played again.` })).toHaveCount(1)
  await expect(headingOf(page, stopped)).toBeFocused()
  await expect(page).toHaveURL(new RegExp(`/plexus/evaluations/${stopped}$`))
  await expect(page.getByRole('button', { name: `Stop evaluation ${stopped}`, exact: true })).toBeVisible()

  await expect.poll(async () => (await evaluationOf(page, stopped)).status, { timeout: 90_000 }).toBe('passed')
  await expect(page.getByRole('region', { name: 'The gate' })).toBeVisible({ timeout: 15_000 })
  await expect(page.getByText('Passed', { exact: true }).first()).toBeVisible()
  expect((await evaluationOf(page, stopped)).results).toBe(40)
})

/** The evaluation of `stoppable` that reached its limit, kept for the tests after it. */
let limited = 0

test('a limit of 0.01 ends the evaluation on the limit\'s sentence, which never says it failed', async ({ page }) => {
  test.setTimeout(60_000)
  const dialog = await dialogOpened(page, 'stoppable')
  await fieldOf(dialog).fill('0.01')
  await playOf(dialog).click()
  await expect(page).toHaveURL(/\/plexus\/evaluations\/\d+$/)
  limited = Number(new URL(page.url()).pathname.split('/').pop())

  await expect.poll(async () => (await evaluationOf(page, limited)).status, { timeout: 30_000 }).toBe('error')
  await page.reload()
  const sentence = /^It reached its spending limit of 0\.01 USD after \d+ of 40 plays\.$/
  await expect(bannerOf(page).getByText(sentence)).toBeVisible()
  await expect(page.getByText(sentence)).toHaveCount(1)
  await expect(page.getByText('Error', { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Replay what is missing', exact: true })).toBeVisible()
  // Its verdict is Error, and what is said of it never calls it failed.
  expect(await bannerOf(page).textContent()).not.toMatch(/fail/i)
})

/** Answers the evaluation `id` with what `change` makes of it. */
async function evaluationAnswered(page: Page, id: number, change: (evaluation: Record<string, unknown>) => void): Promise<void> {
  await page.route(`**/plexus/api/evaluations/${id}`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }
    change(body.evaluation)
    await route.fulfill({ response: answer, json: body })
  })
}

/** A real evaluation answered as still marked running though nothing has been stored for some time. */
const abandon = (evaluation: Record<string, unknown>) => {
  Object.assign(evaluation, { status: 'running', abandoned: true, ended_because: null, finished_at: null, gate: null })
}

/** A real evaluation answered as being played. */
const playing = (evaluation: Record<string, unknown>) => {
  Object.assign(evaluation, { status: 'running', abandoned: false, ended_because: null, finished_at: null, gate: null, missing: null })
}

test('answered: an abandoned evaluation says so, and offers the replay, with no Stop and no progress', async ({ page }) => {
  await evaluationAnswered(page, limited, abandon)
  await page.goto(`/plexus/evaluations/${limited}`)

  await expect(bannerOf(page).getByText(ABANDONED, { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Replay what is missing', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: /^Stop/ })).toHaveCount(0)
  await expect(page.getByText(/^Being played: /)).toHaveCount(0)
  // Its verdict at the page's head is Abandoned: it is no longer being played.
  await expect(page.getByText('Abandoned', { exact: true })).toBeVisible()
  await expect(page.getByText('Being played', { exact: true })).toHaveCount(0)
})

test("answered: a running evaluation's read that gets no answer is waited for, not read over, and after ten seconds the page says reading failed; the next read's answer takes the sentence away", async ({ page }) => {
  // Fails without: () => reload(true) as the tick in Evaluation.vue (with a tick that does not return its read, a third read starts at the second tick and supersedes the held one before its limit ends it: the page shows 55 and never the sentence).
  // Fails without: the limit's timer of a quiet read in read() (resource.ts) (without it the held read never ends, and no sentence comes).
  // The first read answers 21 plays, the second is held and never delivered, and any later read answers 55. The tick that
  // finds the second read in flight starts none, and the limit of 10 seconds ends the read: the page says reading failed
  // and keeps its 21. The third read, at the next tick, answers 55 and takes the sentence away.
  await page.clock.install({ time: new Date('2026-12-08T10:00:00Z') })
  let reads = 0
  let letGo: () => void = () => {}
  const held = new Promise<void>((resolve) => (letGo = resolve))
  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    reads += 1
    const mine = reads

    if (mine === 2) {
      await held
      try {
        await route.abort()
      } catch {
        // The page ended this read at its limit.
      }

      return
    }

    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }
    playing(body.evaluation)
    Object.assign(body.evaluation, { results: mine === 1 ? 21 : 55, due: 60, cost_usd: '0.012000', cost_partial: false })
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  const sentence = page.getByText(/^What this page shows was read at \d\d:\d\d\. Reading it again failed, so it may be out of date\.$/)
  await expect(page.getByText('Being played: 21 of 60 plays.', { exact: true })).toBeVisible()
  expect(reads).toBe(1)
  await expect(sentence).toHaveCount(0)

  // The second read starts at the first tick and is held.
  await page.clock.runFor(10_000)
  await expect.poll(() => reads).toBe(2)
  await expect(sentence).toHaveCount(0)

  // The tick after it finds the read in flight and starts none, and the read's limit ends it.
  await page.clock.runFor(10_000)
  await expect(sentence).toBeVisible()
  await expect(page.getByText('Being played: 21 of 60 plays.', { exact: true })).toBeVisible()
  expect(reads).toBe(2)

  // The third read answers.
  letGo()
  await page.clock.runFor(10_000)
  await expect(page.getByText('Being played: 55 of 60 plays.', { exact: true })).toBeVisible()
  await expect(sentence).toHaveCount(0)
  expect(reads).toBe(3)
  // No test ends with a read in flight: the route is let go of, and the held read has been given up.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('answered: a running evaluation whose reads start failing says when it was read and keeps what it showed; the next answer takes the sentence away', async ({ page }) => {
  // Fails without: <StaleLine> in Evaluation.vue.
  // Modelled on the test above: the page's clock is the test's, so a read is made by running it for 10 seconds.
  await page.clock.install({ time: new Date('2026-12-08T10:00:00Z') })
  let failing = false
  let answers = 0
  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    if (failing) {
      await route.fulfill({ status: 500, json: { message: 'no' } })

      return
    }

    answers += 1
    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }
    playing(body.evaluation)
    Object.assign(body.evaluation, { results: answers === 1 ? 21 : 40, due: 60, cost_usd: '0.012000', cost_partial: false })
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  const sentence = page.getByText(/^What this page shows was read at \d\d:\d\d\. Reading it again failed, so it may be out of date\.$/)
  await expect(page.getByText('Being played: 21 of 60 plays.', { exact: true })).toBeVisible()
  await expect(sentence).toHaveCount(0)

  failing = true
  await page.clock.runFor(10_000)
  await expect(sentence).toBeVisible()
  // The page keeps what it showed.
  await expect(page.getByText('Being played: 21 of 60 plays.', { exact: true })).toBeVisible()

  failing = false
  await page.clock.runFor(10_000)
  await expect(page.getByText('Being played: 40 of 60 plays.', { exact: true })).toBeVisible()
  await expect(sentence).toHaveCount(0)
  // No test ends with a read in flight: the answer that took the sentence away has been delivered.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('answered: in the list, an abandoned evaluation\'s result is Abandoned, said once', async ({ page }) => {
  await page.route(/\/plexus\/api\/evaluations(\?.*)?$/, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluations: Record<string, unknown>[] }
    body.evaluations.filter((one) => one.id === limited).forEach(abandon)
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto('/plexus/evaluations')
  const row = page.getByRole('row').filter({ has: page.getByRole('link', { name: `Evaluation ${limited}`, exact: true }) })

  await expect(row.getByText('Abandoned', { exact: true })).toBeVisible()
  await expect(row.getByText(/Abandoned\./)).toHaveCount(0)
  await expect(row.getByText('Being played', { exact: true })).toHaveCount(0)
})

test('answered: replayed, then found abandoned, the page empties its status line', async ({ page }) => {
  test.setTimeout(60_000)
  // The evaluation as it really is (an error) until the replay is answered; then being played, then abandoned.
  let state: 'real' | 'playing' | 'abandoned' = 'real'
  await evaluationAnswered(page, limited, (evaluation) => {
    if (state === 'playing') {
      playing(evaluation)
      state = 'abandoned'
    } else if (state === 'abandoned') {
      abandon(evaluation)
    }
  })
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    state = 'playing'
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  await page.getByRole('button', { name: 'Replay what is missing', exact: true }).click()
  const dialog = dialogOf(page, `Replay evaluation ${limited}?`)
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: /^Replay \d+ plays?$/ }).click()
  const status = page.getByRole('status').filter({ hasText: `Evaluation ${limited} is being played again.` })
  await expect(status).toHaveCount(1)

  // The next read, at most 10 seconds on, finds it abandoned: the line that said it is being played is emptied.
  await expect(bannerOf(page).getByText(ABANDONED, { exact: true })).toBeVisible({ timeout: 12_000 })
  await expect(status).toHaveCount(0)
  await expect(page.getByRole('status').filter({ hasText: /\S/ })).toHaveCount(0)
})

test('answered: stopped while a play is in flight, the page reads on three times and until its figures agree twice, comes to show the play stored after the stop, then reads no more', async ({ page }) => {
  test.setTimeout(120_000)
  const path = new RegExp(`/plexus/api/evaluations/${limited}$`)
  // Each read of the evaluation from the moment Stop is answered: the first finds it ended with 12 plays stored, every
  // later one with the play that was in flight stored too, and its cost.
  let afterStop: number | null = null
  await evaluationAnswered(page, limited, (evaluation) => {
    if (afterStop === null) {
      playing(evaluation)
      Object.assign(evaluation, { results: 12, due: 40, limit_usd: '1.00', cost_usd: '0.012000', cost_partial: false })

      return
    }

    const late = afterStop++ > 0
    Object.assign(evaluation, {
      status: 'error',
      abandoned: false,
      ended_because: 'It was stopped.',
      gate: null,
      limit_usd: '1.00',
      cost_partial: false,
      results: late ? 13 : 12,
      missing: late ? 27 : 28,
      cost_usd: late ? '0.023000' : '0.012000',
    })
  })
  await page.route(`**/plexus/api/evaluations/${limited}/stop`, async (route) => {
    afterStop = 0
    await route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } })
  })
  const reads: number[] = []
  page.on('request', (request) => request.method() === 'GET' && path.test(new URL(request.url()).pathname) && reads.push(Date.now()))
  await page.goto(`/plexus/evaluations/${limited}`)

  await page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true }).click()
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Stop the evaluation', exact: true }).click()
  const status = page.getByRole('status').filter({ hasText: /^It was stopped\.$/ })
  await expect(status).toHaveCount(1)
  await expect(bannerOf(page).getByText('28 plays are missing.', { exact: true })).toBeVisible()
  await expect(bannerOf(page).getByText('Spent 0.01 of 1.00 USD.', { exact: true })).toBeVisible()

  // Without a reload: the next read, at most 10 seconds on, brings the play stored after the stop.
  await expect(bannerOf(page).getByText('27 plays are missing.', { exact: true })).toBeVisible({ timeout: 12_000 })
  await expect(bannerOf(page).getByText('Spent 0.02 of 1.00 USD.', { exact: true })).toBeVisible()
  await expect(page.getByText('13 plays', { exact: false }).first()).toBeVisible()
  // Nothing new is said to a screen reader: the status line still says the stop, once.
  await expect(status).toHaveCount(1)

  // Three reads are made after the one that saw the end, though the second and third already agree; the third agrees
  // with the one before it, and then the page reads it no more: never more than five after the first.
  await expect.poll(() => afterStop, { timeout: 25_000 }).toBe(4)
  const settled = reads.length
  await page.waitForTimeout(25_000)
  expect(reads.length).toBe(settled)
  expect(afterStop).toBe(4)
})

for (const width of [375, 1280, 1920]) {
  test(`at ${width} px, the dialog as a form, as a refusal and with no worker, and the page being played, stopped and abandoned, pass axe and do not scroll sideways`, async ({ page }) => {
    test.setTimeout(60_000)
    await page.setViewportSize({ width, height: 900 })
    let shape: (estimate: Estimate) => void = () => {}
    await estimateAnswered(page, 'evaluable', (estimate) => shape(estimate))

    const dialogs: [string, (estimate: Estimate) => void, (dialog: Locator) => Locator][] = [
      ['form', () => {}, (dialog) => fieldOf(dialog)],
      [
        'refusal',
        (estimate) => Object.assign(estimate, { refusal: 'Evaluation 99 of this version is being played.', running: 99 }),
        (dialog) => dialog.getByRole('link', { name: 'Open evaluation 99', exact: true }),
      ],
      ['no worker', (estimate) => Object.assign(estimate, { worker: false }), (dialog) => dialog.locator('code')],
    ]
    for (const [state, change, shows] of dialogs) {
      shape = change
      const dialog = await dialogOpened(page, 'evaluable')
      await expect(shows(dialog), state).toBeVisible()
      await scan(page)
      expect(await sideways(page), state).toBeLessThanOrEqual(0)
      expect(await dialog.evaluate((element) => element.scrollWidth - element.clientWidth), state).toBeLessThanOrEqual(0)
    }

    const pages: [string, (evaluation: Record<string, unknown>) => void, Locator][] = [
      ['being played', playing, page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true })],
      ['stopped', () => {}, page.getByRole('button', { name: 'Replay what is missing', exact: true })],
      ['abandoned', abandon, page.getByText(ABANDONED, { exact: true })],
    ]
    for (const [state, change, shows] of pages) {
      await page.unroute(`**/plexus/api/evaluations/${limited}`)
      await evaluationAnswered(page, limited, change)
      await page.goto(`/plexus/evaluations/${limited}`)
      await expect(shows, state).toBeVisible()
      await scan(page)
      expect(await sideways(page), state).toBeLessThanOrEqual(0)
    }
  })
}

for (const [who, headers] of [
  ['one who may only view', VIEWER],
  ['one who may only arrange', ARRANGER],
] as const) {
  test.describe(who, () => {
    test.use({ extraHTTPHeaders: headers })

    test('sees no Evaluate, no Stop and no Replay anywhere, and is refused by each of the five routes', async ({ page }) => {
      await versionsOpened(page, 'evaluable')
      await expect(page.getByRole('button', { name: /^Evaluate/ })).toHaveCount(0)
      await page.goto('/plexus/flows/evaluable/versions/1')
      await expect(page.getByRole('heading', { name: 'Evaluable, version 1', level: 1 })).toBeVisible()
      await expect(page.getByRole('status', { name: "The graph's state", exact: true })).toHaveText(/^The graph is valid: /)
      await expect(page.getByRole('button', { name: /^Evaluate/ })).toHaveCount(0)

      // An evaluation that ended in an error with plays missing, the same answered as being played, and as abandoned.
      const replayOrStop = page.getByRole('button', { name: /^(Replay|Stop)/ })
      await page.goto(`/plexus/evaluations/${limited}`)
      await expect(page.getByText('Error', { exact: true })).toBeVisible()
      await expect(replayOrStop).toHaveCount(0)
      await evaluationAnswered(page, limited, playing)
      await page.goto(`/plexus/evaluations/${limited}`)
      await expect(page.getByText(/^Being played: /)).toBeVisible()
      await expect(replayOrStop).toHaveCount(0)
      await page.unroute(`**/plexus/api/evaluations/${limited}`)
      await evaluationAnswered(page, limited, abandon)
      await page.goto(`/plexus/evaluations/${limited}`)
      await expect(page.getByText(ABANDONED, { exact: true })).toBeVisible()
      await expect(replayOrStop).toHaveCount(0)

      const version = await versionOf(page, 'evaluable')
      const newest = (await evaluationsOf(page, 'evaluable'))[0]!.id
      const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
      const json = { Accept: 'application/json' }
      const post = (path: string) => page.request.post(path, { data: { limit: '1.00', estimate: null }, headers: { ...json, 'X-XSRF-TOKEN': token } })
      const before = await evaluationsOf(page, 'evaluable')

      expect((await page.request.get(`/plexus/api/versions/${version}/evaluation-estimate`, { headers: json })).status()).toBe(403)
      expect((await post(`/plexus/api/versions/${version}/evaluations`)).status()).toBe(403)
      expect((await page.request.get(`/plexus/api/evaluations/${limited}/replay-estimate`, { headers: json })).status()).toBe(403)
      expect((await post(`/plexus/api/evaluations/${limited}/replay`)).status()).toBe(403)
      expect((await post(`/plexus/api/evaluations/${newest}/stop`)).status()).toBe(403)
      expect(await evaluationsOf(page, 'evaluable')).toEqual(before)
      expect((await evaluationOf(page, limited)).status).toBe('error')
    })
  })
}
