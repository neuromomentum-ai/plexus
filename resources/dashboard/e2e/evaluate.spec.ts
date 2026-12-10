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
// three flows. Each play is a run, and the runs list shows 50, so this file has a demo and a database of its own,
// `demo-evaluating` (the project `evaluating` of playwright.config.ts): the runs it adds would push the seeded manual
// run off the list others read.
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

/** The evaluation page's own status line, the one a screen reader hears (the page's first: others, a play's or a gate's, come after it). */
/**
 * A request of the page that no route matches, awaited to its answer: the demo answers one request at a time, so when it
 * is back the page has applied any read made before it, and the clock may be run without ending that read at its limit.
 */
const applied = (page: Page): Promise<void> =>
  page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })

/**
 * What `applied` is, and two frames after it, for a test whose page runs no clock of the test's: the answer of the last
 * request is back, so any read made before it has been given to the page, and the page has drawn what it made of it.
 */
const drawn = async (page: Page): Promise<void> => {
  await applied(page)
  await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))))
}

const lineOf = (page: Page) => page.locator('p.sr-only[role="status"]').first()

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
  // The page's clock is the test's: the ten seconds to its read are run, not waited for.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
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

  // The page reads a running evaluation again every 10 seconds, and draws the gate once every play is in: the demo's
  // worker plays for real, and the clock is run only once the API says it ended.
  await expect.poll(async () => (await evaluationOf(page, id)).status, { timeout: 40_000 }).toBe('passed')
  await applied(page)
  await page.clock.runFor(10_000)
  await expect(page.getByRole('region', { name: 'The gate' })).toBeVisible()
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
  // The page's clock is the test's: the ten seconds to its read are run, not waited for.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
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
  await applied(page)
  await page.clock.runFor(10_000)
  await expect(page.getByRole('region', { name: 'The gate' })).toBeVisible()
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

const STORED = 'Every play is stored: nothing is played and nothing is spent.'

/** A real evaluation answered as an error that ended in the very last play: every play stored, the reason its own. */
const lastPlay = (evaluation: Record<string, unknown>) => {
  Object.assign(evaluation, { status: 'error', abandoned: false, missing: 0, ended_because: 'It was stopped.', finished_at: null, gate: null })
}

/** The replay estimate of the evaluation `id`, answered as the server answers one that lacks no play: no plays, no refusal. */
async function nothingToReplay(page: Page, id: number): Promise<void> {
  await page.route(`**/plexus/api/evaluations/${id}/replay-estimate`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as Estimate
    Object.assign(body, { plays: 0, estimate: null, elsewhere: null, refusal: null, worker: true })
    await route.fulfill({ response: answer, json: body })
  })
}

test('answered: an error with every play stored offers to settle it, and the settle is sent to the replay', async ({ page }) => {
  // Fails without: `settles` in mayReplay, the banner's line and the button of pages/Evaluation.vue (the page offers nothing).
  // As the server answers once the replay is handed on: being played, until the page's own read finds it ended.
  let handedOn = false
  await evaluationAnswered(page, limited, (evaluation) => (handedOn ? playing(evaluation) : lastPlay(evaluation)))
  await nothingToReplay(page, limited)
  const replayed: string[] = []
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    handedOn = true
    replayed.push(route.request().method())
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  const banner = bannerOf(page)
  await expect(banner.getByText(STORED, { exact: true })).toBeVisible()
  await expect(banner.getByRole('button', { name: 'Settle the evaluation', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Replay what is missing', exact: true })).toHaveCount(0)
  await expect(page.getByText(/are missing|is missing/)).toHaveCount(0)

  await banner.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()
  const dialog = dialogOf(page, `Settle evaluation ${limited}?`)
  await expect(dialog.getByText(STORED, { exact: true })).toBeVisible()
  await expect(dialog.getByText(/are missing|is missing/)).toHaveCount(0)
  await expect(dialog.getByText(/Estimated cost/)).toHaveCount(0)
  await expect(fieldOf(dialog)).toBeVisible()
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()

  await expect(dialog).toHaveCount(0)
  expect(replayed).toEqual(['POST'])
  await expect(lineOf(page)).toHaveText(`Evaluation ${limited} is being settled.`)
  await expect(headingOf(page, limited)).toBeFocused()
})

for (const [name, button, dialogTitle, answer, start, ended] of [
  ['a settle', 'Settle the evaluation', 'Settle evaluation', lastPlay, /^Settle the evaluation$/, ['passed', 'Evaluation %d ended: it passed.', 'is being settled.']],
  ['a replay', 'Replay what is missing', 'Replay evaluation', () => {}, /^Replay \d+ plays?$/, ['error', 'Evaluation %d ended in an error.', 'is being played again.']],
] as const) {
  test(`answered: ${name} whose own read finds the evaluation no longer being played says what it came to, once, and not that it is being played`, async ({ page }) => {
    // Fails without: wasReplayed in pages/Evaluation.vue taking the end's sentence of its own read (it would say "${ended[2]}").
    let sent = false
    await evaluationAnswered(page, limited, (evaluation) => {
      answer(evaluation)

      if (sent) {
        Object.assign(evaluation, { status: ended[0], abandoned: false })
      }
    })
    if (name === 'a settle') {
      await nothingToReplay(page, limited)
    }
    await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
      sent = true
      await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
    })
    await page.goto(`/plexus/evaluations/${limited}`)
    await page.evaluate(() => {
      const held: string[] = []
      ;(window as unknown as { held: string[] }).held = held
      document.querySelectorAll('p.sr-only[role="status"]').forEach((line) => {
        new MutationObserver(() => {
          const text = line.textContent ?? ''

          if (text !== '' && held[held.length - 1] !== text) {
            held.push(text)
          }
        }).observe(line, { childList: true, characterData: true, subtree: true })
      })
    })

    await page.getByRole('button', { name: button, exact: true }).click()
    const dialog = page.getByRole('dialog', { name: new RegExp(`^${dialogTitle} ${limited}\\?$`) })
    await fieldOf(dialog).fill('1.00')
    await dialog.getByRole('button', { name: start }).click()

    await expect(lineOf(page)).toHaveText(ended[1].replace('%d', String(limited)))
    await expect(headingOf(page, limited)).toBeFocused()
    await drawn(page)
    expect(await page.evaluate(() => (window as unknown as { held: string[] }).held)).toEqual([ended[1].replace('%d', String(limited))])
    await expect(page.getByRole('status').filter({ hasText: ended[2] })).toHaveCount(0)
  })
}

test('answered: a settle whose own read fails says it is being settled, and never that the evaluation ended', async ({ page }) => {
  // Fails without: the answer of `reload(true)` in wasReplayed (the old data would be taken for what the read found: "ended in an error.").
  let sent = false
  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    if (!sent) {
      const answer = await route.fetch()
      const body = (await answer.json()) as { evaluation: Record<string, unknown> }
      lastPlay(body.evaluation)
      await route.fulfill({ response: answer, json: body })

      return
    }

    await route.fulfill({ status: 500, json: { message: 'no' } })
  })
  await nothingToReplay(page, limited)
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    sent = true
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  await page.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()
  const dialog = dialogOf(page, `Settle evaluation ${limited}?`)
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()

  await expect(lineOf(page)).toHaveText(`Evaluation ${limited} is being settled.`)
  await expect(headingOf(page, limited)).toBeFocused()
  await expect(page.getByRole('status').filter({ hasText: 'ended in an error.' })).toHaveCount(0)
})

test('answered: an abandoned evaluation with every play stored offers to settle it, and not to replay what is missing', async ({ page }) => {
  // A pin: it passes before this test, since `settles` already counts an abandoned evaluation; it holds that branch of `settles` (evaluation.ts) in the browser.
  await evaluationAnswered(page, limited, (evaluation) => {
    abandon(evaluation)
    evaluation.missing = 0
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  const banner = bannerOf(page)
  await expect(banner.getByText(ABANDONED, { exact: true })).toBeVisible()
  await expect(banner.getByText(STORED, { exact: true })).toBeVisible()
  await expect(banner.getByRole('button', { name: 'Settle the evaluation', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Replay what is missing', exact: true })).toHaveCount(0)
  await expect(page.getByText(/are missing|is missing/)).toHaveCount(0)
})

test('answered: one who may not evaluate sees no line and no button of an error with every play stored', async ({ page }) => {
  // A pin: it passes before the page offers a settle at all; it holds the `can.evaluate` of the banner's line and of mayReplay once it does.
  await evaluationAnswered(page, limited, (evaluation) => {
    lastPlay(evaluation)
    evaluation.can = { ...(evaluation.can as Record<string, unknown>), evaluate: false }
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  await expect(bannerOf(page)).toBeVisible()
  await expect(page.getByText('Error', { exact: true })).toBeVisible()
  await expect(page.getByText(STORED, { exact: true })).toHaveCount(0)
  await expect(page.getByRole('button', { name: /^(Settle|Replay)/ })).toHaveCount(0)
})

test('answered: an error whose missing plays are not known offers neither a settle nor a replay', async ({ page }) => {
  // A pin: it passes before the page offers a settle at all; it holds the `=== 0` of `settles` (null is not known, not none).
  await evaluationAnswered(page, limited, (evaluation) => {
    lastPlay(evaluation)
    evaluation.missing = null
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  await expect(bannerOf(page)).toBeVisible()
  await expect(page.getByText('Error', { exact: true })).toBeVisible()
  await expect(page.getByText(STORED, { exact: true })).toHaveCount(0)
  await expect(page.getByRole('button', { name: /^(Settle|Replay)/ })).toHaveCount(0)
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

test("answered: a version's card and the flow's band say an abandoned evaluation is abandoned", async ({ page }) => {
  type Listed = { number: number; evaluation: Record<string, unknown> | null; latest_evaluation: Record<string, unknown> | null }
  // The seeded flow `overrulable`: its newest version, with the summary of its own evaluation, answered as running for some time.
  const read = (await (await page.request.get('/plexus/api/flows/overrulable/versions')).json()) as { versions: Listed[] }
  const newest = read.versions.reduce((one, other) => (other.number > one.number ? other : one))
  const own = newest.evaluation!
  const id = own.id as number
  const abandoned = { ...own, status: 'running', abandoned: true, gate: null }
  await page.route('**/plexus/api/flows/overrulable/versions', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { versions: Listed[] }
    body.versions.find((one) => one.number === newest.number)!.latest_evaluation = abandoned
    await route.fulfill({ response, json: body })
  })
  await page.route('**/plexus/api/flows', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { flows: { slug: string; latest_version: Listed | null }[] }
    body.flows.find((flow) => flow.slug === 'overrulable')!.latest_version!.latest_evaluation = abandoned
    await route.fulfill({ response, json: body })
  })

  await page.goto('/plexus/flows/overrulable/versions')
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${newest.number}`, level: 2, exact: true }) })
  await expect(card.getByText(`Evaluation ${id} is abandoned`, { exact: true })).toBeVisible()
  await expect(card.getByText('No result has been stored for some time.', { exact: true })).toBeVisible()
  await expect(card.getByRole('link', { name: 'Read the evaluation', exact: true })).toHaveAttribute('href', `/plexus/evaluations/${id}`)
  await expect(card.getByText(/being played/)).toHaveCount(0)

  await page.goto('/plexus/flows')
  const flow = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Overrulable', level: 2, exact: true }) })
  await expect(flow.getByText(`Evaluation ${id} is abandoned`, { exact: true })).toBeVisible()
  await expect(flow.getByText(/being played/)).toHaveCount(0)

  await page.setViewportSize({ width: 375, height: 812 })
  await page.goto('/plexus/flows/overrulable/versions')
  await expect(card.getByText(`Evaluation ${id} is abandoned`, { exact: true })).toBeVisible()
  expect(await sideways(page)).toBeLessThanOrEqual(0)
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('answered: a replay found abandoned is no longer said to be played again, and is said to be abandoned', async ({ page }) => {
  // The page's clock is the test's: the ten seconds to the next read are run, not waited for.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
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

  // The next read, 10 seconds on, finds it abandoned: the line that said it is being played is emptied.
  await page.clock.runFor(10_000)
  await expect(bannerOf(page).getByText(ABANDONED, { exact: true })).toBeVisible()
  await expect(status).toHaveCount(0)
  // In its place the line says that it is abandoned, as the read that found it so says it.
  await expect(lineOf(page)).toHaveText(`Evaluation ${limited} is abandoned: no result has been stored for some time.`)
})

test('answered: stopped while a play is in flight, the page reads on three times and until its figures agree twice, comes to show the play stored after the stop, then reads no more', async ({ page }) => {
  // The page's clock is the test's: each ten seconds to a read are run, not waited for.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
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

  // Without a reload: the next read, 10 seconds on, brings the play stored after the stop.
  await page.clock.runFor(10_000)
  await expect(bannerOf(page).getByText('27 plays are missing.', { exact: true })).toBeVisible()
  await expect(bannerOf(page).getByText('Spent 0.02 of 1.00 USD.', { exact: true })).toBeVisible()
  await expect(page.getByText('13 plays', { exact: false }).first()).toBeVisible()
  // Nothing new is said to a screen reader: the status line still says the stop, once.
  await expect(status).toHaveCount(1)

  // Three reads are made after the one that saw the end, though the second and third already agree; the third agrees
  // with the one before it, and then the page reads it no more: never more than five after the first.
  await page.clock.runFor(10_000)
  await expect.poll(() => afterStop).toBe(3)
  await applied(page)
  await page.clock.runFor(10_000)
  await expect.poll(() => afterStop).toBe(4)
  await applied(page)
  const readsSoFar = reads.length
  await page.clock.runFor(30_000)
  // Any read the clock made has reached the listener before the answer of this one.
  await applied(page)
  expect(reads.length).toBe(readsSoFar)
  expect(afterStop).toBe(4)
})

const ENDS: [string, Record<string, unknown>, string][] = [
  ['passed', { status: 'passed' }, 'ended: it passed.'],
  ['failed', { status: 'failed' }, 'ended: it did not pass.'],
  ['error', { status: 'error' }, 'ended in an error.'],
  ['abandoned', { status: 'running', abandoned: true }, 'is abandoned: no result has been stored for some time.'],
]

for (const [name, now, words] of ENDS) {
  test(`answered: the read that finds the evaluation ended says what it came to (${name})`, async ({ page }) => {
    // Fails without: the watcher of `evaluation` in Evaluation.vue that says endWords(before, one) (the status line stays empty).
    // The first read answers it being played, the next one as the row says; the page's clock is the test's.
    await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
    let reads = 0
    await evaluationAnswered(page, limited, (evaluation) => {
      reads += 1
      playing(evaluation)

      if (reads > 1) {
        Object.assign(evaluation, { abandoned: false, ended_because: null }, now)
      }
    })
    await page.goto(`/plexus/evaluations/${limited}`)
    await expect(page.getByText(/^Being played: /)).toBeVisible()
    expect(reads).toBe(1)
    await expect(lineOf(page)).toHaveText('')

    await page.clock.runFor(10_000)
    await expect.poll(() => reads).toBe(2)
    await expect(lineOf(page)).toHaveText(`Evaluation ${limited} ${words}`)
    await expect(page.getByRole('status').filter({ hasText: `Evaluation ${limited} ${words}` })).toHaveCount(1)
    await page.unrouteAll({ behavior: 'ignoreErrors' })
  })
}

test('answered: a page opened on an ended evaluation says nothing', async ({ page }) => {
  // A pin: it passes before any change, since an ended evaluation is not read again, and it holds the first read's null `before` of endWords. Seen failing by a made-up `before` given to endWords on a first read (the opening read would be said: "ended in an error.").
  await page.goto(`/plexus/evaluations/${limited}`)
  await expect(bannerOf(page)).toBeVisible()
  await expect(lineOf(page)).toHaveText('')
})

test('answered: a stop from the page says its reason and never the end\'s sentence', async ({ page }) => {
  // Fails without: the flag around the read of wasStopped (the end's sentence would be said before the reason).
  // The page's clock is the test's: the ten seconds to the next read are run, not waited for.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
  let stopped = false
  // The reads answered after the stop: the later ones find a play stored, which the page then shows.
  let afterStop = 0
  await evaluationAnswered(page, limited, (evaluation) => {
    if (!stopped) {
      playing(evaluation)
      Object.assign(evaluation, { results: 12, due: 40, limit_usd: '1.00', cost_usd: '0.012000', cost_partial: false })
    } else {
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
    }
  })
  await page.route(`**/plexus/api/evaluations/${limited}/stop`, async (route) => {
    stopped = true
    await route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)
  await expect(page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true })).toBeVisible()
  // Every text the status line comes to hold, from now on.
  await page.evaluate(() => {
    const held: string[] = []
    ;(window as unknown as { held: string[] }).held = held
    document.querySelectorAll('p.sr-only[role="status"]').forEach((line) => {
      new MutationObserver(() => {
        const text = line.textContent ?? ''

        if (text !== '' && held[held.length - 1] !== text) {
          held.push(text)
        }
      }).observe(line, { childList: true, characterData: true, subtree: true })
    })
  })

  await page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true }).click()
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Stop the evaluation', exact: true }).click()
  await expect(lineOf(page)).toHaveText('It was stopped.')
  await page.clock.runFor(10_000)
  await expect(bannerOf(page).getByText('27 plays are missing.', { exact: true })).toBeVisible()
  // `held` records only texts that are not empty: a later read that emptied the line would not show in it.
  await expect(lineOf(page)).toHaveText('It was stopped.')
  expect(await page.evaluate(() => (window as unknown as { held: string[] }).held)).toEqual(['It was stopped.'])
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('answered: a stop whose own read fails says its reason, and the later read that finds the end says nothing more', async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the reason kept against the end in the watcher of `evaluation` in Evaluation.vue (the end's sentence "ended in an error." would be said over the reason).
  // The stop is answered as the server answers it; the page's own read after it fails; the next, polled one finds the end.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
  let stopped = false
  let failed = false
  let later = 0
  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    if (stopped && !failed) {
      failed = true
      await route.fulfill({ status: 500, json: { message: 'no' } })

      return
    }

    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }

    if (!stopped) {
      playing(body.evaluation)
      Object.assign(body.evaluation, { results: 12, due: 40, limit_usd: '1.00', cost_usd: '0.012000', cost_partial: false })
    } else {
      later += 1
      Object.assign(body.evaluation, { status: 'error', abandoned: false, ended_because: 'It was stopped.', gate: null, results: 13, missing: 27 })
    }

    await route.fulfill({ response: answer, json: body })
  })
  await page.route(`**/plexus/api/evaluations/${limited}/stop`, async (route) => {
    stopped = true
    await route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)
  await expect(page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true })).toBeVisible()
  // Every text the status line comes to hold from now on, from the records themselves: two changes in successive microtasks collapse into one callback.
  await page.evaluate(() => {
    const held: string[] = []
    ;(window as unknown as { held: string[] }).held = held
    document.querySelectorAll('p.sr-only[role="status"]').forEach((line) => {
      new MutationObserver((records) => {
        for (const record of records) {
          const text = [...record.addedNodes].map((node) => node.textContent ?? '').join('')

          if (text !== '' && held[held.length - 1] !== text) {
            held.push(text)
          }
        }
      }).observe(line, { childList: true, characterData: true, subtree: true })
    })
  })

  await page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true }).click()
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Stop the evaluation', exact: true }).click()
  await expect(lineOf(page)).toHaveText('It was stopped.')
  expect(failed).toBe(true)

  await applied(page)
  await page.clock.runFor(10_000)
  await expect.poll(() => later).toBe(1)
  await expect(page.getByText('13 plays', { exact: false }).first()).toBeVisible()
  // The answer of a request made after the read that found the end is back: the page has applied that read and said what it says.
  await applied(page)
  await expect(lineOf(page)).toHaveText('It was stopped.')
  expect(await page.evaluate(() => (window as unknown as { held: string[] }).held)).toEqual(['It was stopped.'])
  await expect(page.getByRole('status').filter({ hasText: 'ended in an error.' })).toHaveCount(0)
})

test("answered: a settle whose own read is still in flight when the page moves to another evaluation says nothing of either", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the id taken at the start of wasReplayed in pages/Evaluation.vue (the other evaluation would be said to have ended).
  const other = (await evaluationsOf(page, 'evaluable'))[0]!.id
  let sent = false
  let release: () => void = () => {}
  const held = new Promise<void>((resolve) => (release = resolve))
  // Set once the answer that was held has been given to the page.
  let delivered = false
  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }

    if (!sent) {
      lastPlay(body.evaluation)
    } else {
      await held
      playing(body.evaluation)
    }

    await route.fulfill({ response: answer, json: body }).catch(() => undefined)

    if (sent) {
      delivered = true
    }
  })
  await nothingToReplay(page, limited)
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    sent = true
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)
  await page.evaluate(() => {
    const said: string[] = []
    ;(window as unknown as { said: string[] }).said = said
    // The page's own line, its first.
    new MutationObserver((records) => {
      for (const record of records) {
        const text = [...record.addedNodes].map((node) => node.textContent ?? '').join('')

        if (text !== '') {
          said.push(text)
        }
      }
    }).observe(document.querySelector('p.sr-only[role="status"]')!, { childList: true, characterData: true, subtree: true })
  })

  await page.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()
  const dialog = dialogOf(page, `Settle evaluation ${limited}?`)
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect(sent).toBe(true)

  // A move inside the application, while the page's own read of the settle is held.
  await page.evaluate((to) => {
    history.pushState({}, '', to)
    window.dispatchEvent(new PopStateEvent('popstate', { state: history.state }))
  }, `/plexus/evaluations/${other}`)
  await expect(headingOf(page, other)).toBeVisible()
  await expect(page.getByText(`Evaluation ${other}`, { exact: false }).first()).toBeVisible()
  release()
  // The held answer is given to the page, and a request made after it is answered: the page has had it and said what it says of it.
  await expect.poll(() => delivered).toBe(true)
  await drawn(page)

  await expect(lineOf(page)).toHaveText('')
  expect(await page.evaluate(() => (window as unknown as { said: string[] }).said)).toEqual([])
})

test("answered: a stop of one evaluation, answered after the page moved to another, keeps the page quiet of that one only: the other's end is said", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the id the quiet is for in pages/Evaluation.vue (`ownReadOf`; the page would keep the other's end quiet, and say the stop's reason of it).
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
  const other = (await evaluationsOf(page, 'evaluable'))[0]!.id
  let release: () => void = () => {}
  const held = new Promise<void>((resolve) => (release = resolve))
  let sent = 0

  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }

    playing(body.evaluation)
    await route.fulfill({ response: answer, json: body })
  })
  // The other is played at the page's first read of it; the second, which the page's own read after the stop makes, is held;
  // the third, a poll's, finds it ended.
  await page.route(`**/plexus/api/evaluations/${other}`, async (route) => {
    const mine = ++sent

    if (mine === 2) {
      await new Promise<void>(() => {})
    }

    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }

    playing(body.evaluation)

    if (mine > 2) {
      Object.assign(body.evaluation, { status: 'error', abandoned: false, ended_because: null, gate: null })
    }

    await route.fulfill({ response: answer, json: body })
  })
  // The stop's answer is held: the page moves to the other evaluation first.
  await page.route(`**/plexus/api/evaluations/${limited}/stop`, async (route) => {
    await held
    await route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)
  await expect(page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true })).toBeVisible()
  // The poll's timer is run to a tick first, so that the next tick is just under ten seconds off whenever the page's own read
  // of the stop starts, and always comes before that read's own limit of ten seconds.
  await applied(page)
  await page.clock.runFor(10_000)
  await applied(page)
  await page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true }).click()
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Stop the evaluation', exact: true }).click()

  // A move inside the application, which a client-side link makes: the page is not loaded again.
  await page.evaluate((to) => {
    history.pushState({}, '', to)
    window.dispatchEvent(new PopStateEvent('popstate', { state: history.state }))
  }, `/plexus/evaluations/${other}`)
  await expect(headingOf(page, other)).toBeVisible()
  await expect(page.getByText(/^Being played: /)).toBeVisible()
  expect(sent).toBe(1)

  release()
  await expect.poll(() => sent).toBe(2)

  // The poll's read comes inside the page's own read of the stop, which is still held: the next tick is due before that
  // read's limit (see the run to a tick above). The clock runs a second at a time, a request of the page before each.
  for (let step = 0; step < 9 && sent < 3; step++) {
    await applied(page)
    await page.clock.runFor(1_000)
  }

  await expect.poll(() => sent).toBe(3)
  await expect(lineOf(page)).toHaveText(`Evaluation ${other} ended in an error.`)
})

/**
 * `limited` answered as being played until the page sends its stop, and as ended by a stop after it; the stop's own
 * answer is held until `release` and then given by `answerStop`. A poll's read is made while the stop is out, finds the
 * evaluation ended and has been applied when this returns; every text the page's status line comes to hold is recorded,
 * and `said()` gives them.
 */
async function stopInFlight(
  page: Page,
  answerStop: (route: Route, post: number) => Promise<void>,
  change: (evaluation: Record<string, unknown>, read: number) => void = () => {},
  gate: (read: number) => Promise<void> | undefined = () => undefined,
): Promise<{ release: () => void; said: () => Promise<string[]>; answered: () => number }> {
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
  let posted = false
  let answered = 0
  let readsAfter = 0
  let posts = 0
  let release: () => void = () => {}
  const held = new Promise<void>((resolve) => (release = resolve))

  await page.route(`**/plexus/api/evaluations/${limited}`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { evaluation: Record<string, unknown> }
    const after = posted
    const nth = after ? ++readsAfter : 0

    if (after) {
      Object.assign(body.evaluation, { status: 'error', abandoned: false, ended_because: 'It was stopped.', gate: null, missing: 27 })
      change(body.evaluation, nth)
      await gate(nth)
    } else {
      playing(body.evaluation)
    }

    await route.fulfill({ response: answer, json: body }).catch(() => undefined)

    if (after) {
      answered += 1
    }
  })
  await page.route(`**/plexus/api/evaluations/${limited}/stop`, async (route) => {
    posted = true
    const post = ++posts

    if (post === 1) {
      await held
    }

    await answerStop(route, post)
  })
  await page.goto(`/plexus/evaluations/${limited}`)
  await expect(page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true })).toBeVisible()
  // Every text the status line comes to hold from now on, from the records themselves.
  await page.evaluate(() => {
    const held: string[] = []
    ;(window as unknown as { held: string[] }).held = held
    document.querySelectorAll('p.sr-only[role="status"]').forEach((line) => {
      new MutationObserver((records) => {
        for (const record of records) {
          const text = [...record.addedNodes].map((node) => node.textContent ?? '').join('')

          if (text !== '' && held[held.length - 1] !== text) {
            held.push(text)
          }
        }
      }).observe(line, { childList: true, characterData: true, subtree: true })
    })
  })

  await page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true }).click()
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Stop the evaluation', exact: true }).click()
  await expect.poll(() => posted).toBe(true)

  // The poll's read, made while the stop is out.
  await applied(page)
  await page.clock.runFor(10_000)
  await expect.poll(() => answered).toBeGreaterThan(0)
  await applied(page)
  await expect(page.getByText('Error', { exact: true })).toBeVisible()

  return { release, answered: () => answered, said: () => page.evaluate(() => (window as unknown as { held: string[] }).held) }
}

const ENDED = () => `Evaluation ${limited} ended in an error.`

test("answered: a poll's read that finds the end while a stop is out says nothing, and the stop's reason is the one sentence", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: `@sending="stopSending"` on the StopEvaluation of pages/Evaluation.vue (the end's sentence is said at the poll's read, before the reason).
  const stop = await stopInFlight(page, (route) => route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } }))

  await expect(lineOf(page)).toHaveText('')
  stop.release()
  await expect(lineOf(page)).toHaveText('It was stopped.')
  await applied(page)
  expect(await stop.said()).toEqual(['It was stopped.'])
  await expect(page.getByRole('status').filter({ hasText: 'ended in an error.' })).toHaveCount(0)
})

for (const [way, answerStop] of [
  ['refused', (route: Route) => route.fulfill({ status: 409, json: { message: 'It has ended already.' } })],
  ['not sent', (route: Route) => route.abort()],
] as const) {
  test(`answered: a stop that is ${way}, after a poll's read found the end, has the end said, once, when the quiet is lifted`, async ({ page }) => {
    test.setTimeout(60_000)
    // Fails without: the quiet kept while the stop is out, in pages/Evaluation.vue (the end would be said at the poll's read, not after the refusal).
    const stop = await stopInFlight(page, answerStop)

    await expect(lineOf(page)).toHaveText('')
    stop.release()
    await expect(lineOf(page)).toHaveText(ENDED())
    await applied(page)
    expect(await stop.said()).toEqual([ENDED()])
  })
}

test('answered: a stop whose dialog goes while it is out, as the page stops offering it, has the end said and the quiet lifted', async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the watcher of `can.evaluate` that lifts the quiet in pages/Evaluation.vue (the end would never be said).
  const stop = await stopInFlight(page, (route) => route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } }), (evaluation) => {
    evaluation.can = { evaluate: false, overrule: false }
  })

  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(lineOf(page)).toHaveText(ENDED())
  stop.release()
  await applied(page)
  expect(await stop.said()).toEqual([ENDED()])
})

test("answered: a stop that was asked and not sent holds no quiet: a poll's read that finds the end says it", async ({ page }) => {
  test.setTimeout(60_000)
  // A pin: it passes before any change; it holds that the quiet begins with the send and not with the dialog.
  await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
  let ended = false
  await evaluationAnswered(page, limited, (evaluation) => (ended ? Object.assign(evaluation, { status: 'error', abandoned: false, gate: null, missing: 27 }) : playing(evaluation)))
  await page.goto(`/plexus/evaluations/${limited}`)
  await page.getByRole('button', { name: `Stop evaluation ${limited}`, exact: true }).click()
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialogOf(page, `Stop evaluation ${limited}?`)).toHaveCount(0)

  ended = true
  await applied(page)
  await page.clock.runFor(10_000)
  await expect(lineOf(page)).toHaveText(ENDED())
})

test("answered: a second stop pressed while the first one's refusal is being read again does not lose the end a poll found, which is said once the second is refused", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the generation of `stopSending` and `stopUnsent`, and the `swallowed` that `stopSending` keeps, in pages/Evaluation.vue (the end the poll found is dropped and never said).
  let release: () => void = () => {}
  const read = new Promise<void>((resolve) => (release = resolve))
  let second: () => void = () => {}
  const answerSecond = new Promise<void>((resolve) => (second = resolve))
  let gated = false
  const stop = await stopInFlight(
    page,
    async (route, post) => {
      if (post === 1) {
        await route.fulfill({ status: 409, json: { message: 'It has ended already.' } })

        return
      }

      await answerSecond
      await route.fulfill({ status: 409, json: { message: 'It has ended already.' } })
    },
    undefined,
    // The poll's read comes first and goes through; the read after the refusal is held.
    (nth) => {
      if (nth === 2) {
        gated = true

        return read
      }
    },
  )

  stop.release()
  await expect.poll(() => gated).toBe(true)
  await dialogOf(page, `Stop evaluation ${limited}?`).getByRole('button', { name: 'Stop the evaluation', exact: true }).click()
  release()
  await expect.poll(() => stop.answered()).toBe(2)
  await applied(page)
  await expect(lineOf(page)).toHaveText('')

  // The second stop is refused as well: the end the poll found while they were out is said now, once.
  second()
  await expect(lineOf(page)).toHaveText(ENDED())
  await applied(page)
  expect(await stop.said()).toEqual([ENDED()])
})

test("answered: a read of the stop's own that takes the ability away says the stop's reason and not the end before it", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the `stopOut` check in the watcher of `can.evaluate` in pages/Evaluation.vue (the end the poll's read found is said, then the reason).
  const stop = await stopInFlight(
    page,
    (route) => route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } }),
    (evaluation, nth) => {
      if (nth >= 2) {
        evaluation.can = { evaluate: false, overrule: false }
      }
    },
  )

  stop.release()
  await expect(lineOf(page)).toHaveText('It was stopped.')
  await applied(page)
  expect(await stop.said()).toEqual(['It was stopped.'])
})

const NO_ANSWER = 'No answer came: the evaluation may have been stopped. This page reads it again.'

/** The page's clock run on by `seconds`, 5 at a time, a request of the page awaited before each: no read of the page is ended at its own limit meanwhile. */
async function clockRun(page: Page, seconds: number): Promise<void> {
  for (let done = 0; done < seconds; done += 5) {
    await applied(page)
    await page.clock.runFor(Math.min(5, seconds - done) * 1_000)
  }
}

test("answered: a stop that gets no answer is given up after 30 seconds: the dialog says so as an alert with the focus on it, Cancel closes it, and the end a poll's read found is said once, after it", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the limit of the stop's request in components/StopEvaluation.vue (STOP_LIMIT_MS; the dialog stays busy for good, and the end is never said).
  // The stop's POST is held for good; the poll's read, made while it is out, finds the end and the page keeps it quiet.
  const stop = await stopInFlight(page, (route) => route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } }))
  const dialog = dialogOf(page, `Stop evaluation ${limited}?`)

  await expect(lineOf(page)).toHaveText('')
  // The helper has run 10 of the 30 seconds.
  await clockRun(page, 25)

  await expect(dialog.getByRole('alert')).toHaveText(NO_ANSWER)
  await expect(dialog.getByRole('alert')).toBeFocused()
  await expect(dialog.getByRole('button', { name: 'Stop the evaluation', exact: true })).not.toHaveAttribute('aria-disabled', 'true')
  // The page read again and is no longer quiet: the end the poll found is said, once.
  await expect(lineOf(page)).toHaveText(ENDED())
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await applied(page)
  expect(await stop.said()).toEqual([ENDED()])
})

test('answered: a stop answered inside the limit, 20 seconds after it was sent, says its reason and nothing of a missing answer', async ({ page }) => {
  test.setTimeout(60_000)
  // A pin: it passes before the limit exists; it holds that an answer inside the 30 seconds is taken as before.
  const stop = await stopInFlight(page, (route) => route.fulfill({ json: { evaluation: { id: limited, status: 'error', ended_because: 'It was stopped.' } } }))

  // The helper has run 10 seconds; the clock keeps flowing, so the margin to the limit is ten seconds less what the test's own time takes.
  await clockRun(page, 10)
  await expect(page.getByText('No answer came', { exact: false })).toHaveCount(0)
  stop.release()
  await expect(lineOf(page)).toHaveText('It was stopped.')
  await applied(page)
  expect(await stop.said()).toEqual(['It was stopped.'])
  await expect(page.getByText('No answer came', { exact: false })).toHaveCount(0)
})

test("answered: a replay started while a refused stop's read is still out says one sentence: it is being played again, and never the end the poll found", async ({ page }) => {
  test.setTimeout(60_000)
  // A pin: it passes before any change, and with the two nulls of wasReplayed's finally removed as well. The replay's read aborts and supersedes the refusal's
  // (a superseded read answers what the newest answers), so `stopUnsent` goes on only after `wasReplayed`; and the replay's read finds the evaluation
  // running, so the end the poll found no longer holds (`stillSaid`) and `liftQuiet` has nothing to say. The twin below, a settle, is what the nulls guard.
  let release: () => void = () => {}
  const read = new Promise<void>((resolve) => (release = resolve))
  let gated = false
  const stop = await stopInFlight(
    page,
    (route) => route.fulfill({ status: 409, json: { message: 'It has ended already.' } }),
    // The read of the replay, after the refusal's, finds the evaluation being played.
    (evaluation, nth) => {
      if (nth >= 3) {
        playing(evaluation)
      }
    },
    // The poll's read goes through; the read after the refusal is held.
    (nth) => {
      if (nth === 2) {
        gated = true

        return read
      }
    },
  )
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })

  stop.release()
  await expect.poll(() => gated).toBe(true)
  const stopDialog = dialogOf(page, `Stop evaluation ${limited}?`)
  await expect(stopDialog.getByRole('alert')).toHaveText('It has ended already.')
  await stopDialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(stopDialog).toHaveCount(0)

  // The refusal's read is still out: the person presses Replay and starts it.
  await page.getByRole('button', { name: 'Replay what is missing', exact: true }).click()
  const dialog = dialogOf(page, `Replay evaluation ${limited}?`)
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: /^Replay \d+ plays?$/ }).click()
  await expect(lineOf(page)).toHaveText(`Evaluation ${limited} is being played again.`)

  // The refusal's request was aborted when the replay's read superseded it: this only lets the held route go.
  release()
  await applied(page)
  expect(await stop.said()).toEqual([`Evaluation ${limited} is being played again.`])
})

test("answered: a settle started while a refused stop's read is still out, whose own read finds it passed, says that and not the end the poll found after it", async ({ page }) => {
  test.setTimeout(60_000)
  // Fails without: the two nulls of wasReplayed's finally in pages/Evaluation.vue (`ownReadOf` and `swallowed`; the end the poll found, held, is said after the settle's).
  let release: () => void = () => {}
  const read = new Promise<void>((resolve) => (release = resolve))
  let gated = false
  const stop = await stopInFlight(
    page,
    (route) => route.fulfill({ status: 409, json: { message: 'It has ended already.' } }),
    // Every play is stored, so the page offers to settle; the settle's own read, the third, finds the evaluation passed.
    (evaluation, nth) => {
      lastPlay(evaluation)

      if (nth >= 3) {
        Object.assign(evaluation, { status: 'passed', abandoned: false })
      }
    },
    (nth) => {
      if (nth === 2) {
        gated = true

        return read
      }
    },
  )
  await nothingToReplay(page, limited)
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })

  stop.release()
  await expect.poll(() => gated).toBe(true)
  const stopDialog = dialogOf(page, `Stop evaluation ${limited}?`)
  await expect(stopDialog.getByRole('alert')).toHaveText('It has ended already.')
  await stopDialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(stopDialog).toHaveCount(0)

  await page.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()
  const dialog = dialogOf(page, `Settle evaluation ${limited}?`)
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: /^Settle the evaluation$/ }).click()
  await expect(lineOf(page)).toHaveText(`Evaluation ${limited} ended: it passed.`)

  release()
  await applied(page)
  expect(await stop.said()).toEqual([`Evaluation ${limited} ended: it passed.`])
})

test('answered: a replay whose estimate says no play is missing is a settle in the dialog and in the sentence after it, whatever the page offered', async ({ page }) => {
  // Fails without: the heading and the page's sentence following the estimate, in components/EvaluateVersion.vue and pages/Evaluation.vue (the heading would say "Replay evaluation N?" over the button "Settle the evaluation", then "is being played again.").
  // The page shows the error with plays missing, and offers "Replay what is missing"; the estimate it then reads says there are none.
  let sent = false
  await evaluationAnswered(page, limited, (evaluation) => {
    if (sent) {
      playing(evaluation)
    }
  })
  await nothingToReplay(page, limited)
  await page.route(`**/plexus/api/evaluations/${limited}/replay`, async (route) => {
    sent = true
    await route.fulfill({ json: { evaluation: { id: limited, status: 'running' } } })
  })
  await page.goto(`/plexus/evaluations/${limited}`)

  await page.getByRole('button', { name: 'Replay what is missing', exact: true }).click()
  const dialog = dialogOf(page, `Settle evaluation ${limited}?`)
  await expect(dialog).toBeVisible()
  await fieldOf(dialog).fill('1.00')
  await dialog.getByRole('button', { name: 'Settle the evaluation', exact: true }).click()

  await expect(dialog).toHaveCount(0)
  await expect(lineOf(page)).toHaveText(`Evaluation ${limited} is being settled.`)
  await expect(headingOf(page, limited)).toBeFocused()
})

// 1280 px is not run: the evaluation's page and its dialogs have no rule between 1280 and 1920 px (`lg` and the page's containers `@min-[980px]` and `@min-[1040px]` are passed at both, the dialogs are `min(100vw - 2rem, 520px)`), so 1280 px is 1920 px.
for (const width of [375, 1920]) {
  test(`at ${width} px, the dialog as a form, as a refusal and with no worker, and the page being played, stopped, abandoned and with the settle's banner and dialog, pass axe and do not scroll sideways`, async ({ page }) => {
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

    // An error that lacks no play: the banner's line and its button, then the settle's dialog, which says the same line.
    await page.unroute(`**/plexus/api/evaluations/${limited}`)
    await evaluationAnswered(page, limited, lastPlay)
    await nothingToReplay(page, limited)
    await page.goto(`/plexus/evaluations/${limited}`)
    await expect(bannerOf(page).getByText(STORED, { exact: true }), 'settle banner').toBeVisible()
    const settle = bannerOf(page).getByRole('button', { name: 'Settle the evaluation', exact: true })
    await expect(settle, 'settle banner').toBeVisible()
    await scan(page)
    expect(await sideways(page), 'settle banner').toBeLessThanOrEqual(0)

    await settle.click()
    const settling = dialogOf(page, `Settle evaluation ${limited}?`)
    await expect(settling.getByText(STORED, { exact: true }), 'settle dialog').toBeVisible()
    await expect(fieldOf(settling), 'settle dialog').toBeVisible()
    await scan(page)
    expect(await sideways(page), 'settle dialog').toBeLessThanOrEqual(0)
    expect(await settling.evaluate((element) => element.scrollWidth - element.clientWidth), 'settle dialog').toBeLessThanOrEqual(0)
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
