import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page, type Request, type Route } from '@playwright/test'

// "Run now", on the flow's page: the button in the box that says how the flow is started, and the dialog behind it. A run
// asked for is a paid call of a model on a live site, so no request of this file reaches the demo: every POST …/runs is
// answered with a made answer (the demo plays its queue with a worker, and a real one would play a run and add a row to
// every runs list). What the demo has no row for (an active version, a budget) is the real answer changed, never the HTML.

/** Answers a request with the real answer, changed. */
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

/** How far the document scrolls sideways: zero or less when it does not. */
async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

type Row = Record<string, unknown>
type Read = { version: number | null; calls_model: boolean | null; refusal: string | null; reason: string | null; spent: { amount: string; currency: string; day: string | null } }

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const FLOW = /\/plexus\/api\/flows\/decide$/
const RUNS = /\/plexus\/api\/flows\/decide\/runs$/
const ADA = 'ada@example.com'

const READY: Read = { version: 4, calls_model: true, refusal: null, reason: null, spent: { amount: '0.42', currency: 'EUR', day: '5.00' } }

/** What the flow's answer is made to say now: the test changes it between reads. */
interface Say {
  kind: string
  read: Read | null
  actor: string | null
  /** What the flow's answer says of the ability to run, when the test changes it. */
  run?: boolean
}

/** The flow's page, its answer about `decide` made one with an active version 4 started at `kind`, and what "Run now" reads. */
async function opened(page: Page, say: Partial<Say> = {}): Promise<Say & { reads: number }> {
  const now = { kind: 'trigger.schedule', read: READY, actor: ADA, reads: 0, ...say }

  await page.route(FLOW, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: Row; run_now: Read | null; actor: string | null; can: { run: boolean } }>(route, (body) => {
      now.reads += 1
      if (now.run !== undefined) {
        body.can = { ...body.can, run: now.run }
      }
      body.trigger = { kind: now.kind, schedules: [], hooks: { address: null, off: 'No address answers on this host.', tokens: [] }, asleep: [], queue: null }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 4 }
      body.run_now = now.read
      body.actor = now.actor
    }),
  )
  await page.goto('/plexus/flows/decide/versions')

  return now
}

// A failed press reads the box and the runs again, and a test that ends on its alert leaves those reads in flight: they are
// let go, as in the spec of the times, or their `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const box = (page: Page, kind = 'by a schedule') => page.getByRole('region', { name: `How this flow is started: ${kind}` })
const dialogOf = (page: Page) => page.getByRole('dialog', { name: 'Run decide now' })
const fieldOf = (page: Page) => page.getByRole('textbox', { name: 'What the run is given' })
const runButton = (scope: ReturnType<typeof box> | ReturnType<typeof dialogOf>) => scope.getByRole('button', { name: 'Run now', exact: true })

/** The dialog opened by the box's button. */
async function pressed(page: Page, kind = 'by a schedule'): Promise<void> {
  await runButton(box(page, kind)).click()
  await expect(dialogOf(page)).toBeVisible()
}

/** Every request to ask for a run, as it is sent; answered `answer` at once, or when the promise `wait` is kept, no request reaching the demo. */
function asked(page: Page, answer: { status: number; body: unknown }, wait: Promise<unknown> | null = null): Request[] {
  const sent: Request[] = []

  void page.route(RUNS, async (route) => {
    if (route.request().method() !== 'POST') {
      return route.fallback()
    }

    sent.push(route.request())

    if (wait !== null) {
      await wait
    }

    return route.fulfill({ status: answer.status, json: answer.body })
  })

  return sent
}

const QUEUED = { status: 202, body: { run: 9001, status: 'queued' } }

test('the box offers Run now; the dialog says what is run, the spend and who is credited; a text goes, and the run\'s page is next', async ({ page }) => {
  await opened(page)
  const sent = asked(page, QUEUED)

  // The run's page, made of the first real run: waiting on the queue, asked for in the dashboard by the one who pressed.
  const first = ((await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }).runs[0]!.id
  const real = (await (await page.request.get(`/plexus/api/runs/${first}`)).json()) as { run: Row }
  await page.route('**/plexus/api/runs/9001', (route) =>
    route.fulfill({
      json: {
        ...real,
        run: {
          ...real.run, id: 9001, status: 'queued', failure: null, finished_at: null, output: null, answered: null, error: null, duration_ms: null, cost_usd: null,
          ended_at: null, fixed: null, thread: null, thread_id: null, evaluation: null, called_model: false, steps: [],
          triggered_by: 'manual', caller: `dashboard:${ADA}`, queued_at: '2026-12-05T08:00:00+00:00', expires_at: '2026-12-05T08:15:00+00:00',
        },
      },
    }),
  )

  await expect(runButton(box(page))).toBeVisible()
  await runButton(box(page)).click()

  const dialog = dialogOf(page)
  await expect(dialog).toBeVisible()
  await expect(dialog.getByText('Version 4, the active one, is run once on the queue, as a schedule would run it. It calls a model, and the call is paid for.')).toBeVisible()
  await expect(dialog.getByText('Spent today (UTC)', { exact: true })).toBeVisible()
  await expect(dialog.getByText("0.42 of 5.00 EUR, the flow's budget for a day")).toBeVisible()
  await expect(dialog.getByText('Credited to', { exact: true })).toBeVisible()
  await expect(dialog.getByText(ADA, { exact: true })).toBeVisible()
  await expect(fieldOf(page)).toBeFocused()

  await fieldOf(page).fill('Summarise last week.')
  await runButton(dialog).click()

  await expect(page).toHaveURL(/\/plexus\/runs\/9001$/)
  await expect(page.getByText('This run waits on the queue.')).toBeVisible()
  await expect(page.getByText('from the dashboard by ada@example.com')).toBeVisible()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: { text: 'Summarise last week.' } })
})

test('the flow is read again before the dialog opens: a refusal read now is the dialog\'s alert, with no Run now', async ({ page }) => {
  const now = await opened(page)
  const sent = asked(page, QUEUED)

  // The box drew the button from the first read; the reader who presses it meets what is read now.
  await expect(runButton(box(page))).toBeVisible()
  now.read = { ...READY, refusal: "The flow's budget is spent.", reason: 'budget' }
  await runButton(box(page)).click()

  const dialog = dialogOf(page)
  await expect(dialog).toBeVisible()
  await expect(dialog.getByRole('alert')).toHaveText("The flow's budget is spent.")
  await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
  await expect(runButton(dialog)).toHaveCount(0)
  await scan(page)

  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()
  // The box says it in place of its button.
  await expect(box(page).getByText("The flow's budget is spent.")).toBeVisible()
  await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
  expect(sent).toHaveLength(0)
})

test('when the flow cannot be read again, Run now opens nothing and the box says so; the next press that reads opens the dialog', async ({ page }) => {
  // Fails without: "if (!came)" in askToRun() of Versions.vue
  const UNREAD = 'The flow could not be read again: try once more, or reload the page.'
  await opened(page)
  const sent = asked(page, QUEUED)
  // The flow's read answers a made 500 (a final answer, never tried again) while `failing` is set; otherwise the answer `opened` makes. This route is the later one, so it is asked first.
  let failing = false
  await page.route(FLOW, (route) => (failing ? route.fulfill({ status: 500, json: { message: 'no' } }) : route.fallback()))

  await expect(runButton(box(page))).toBeVisible()
  failing = true
  await runButton(box(page)).click()

  await expect(box(page).getByRole('alert')).toHaveText(UNREAD)
  await expect(box(page).getByRole('alert')).toBeFocused()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(runButton(box(page))).toBeVisible()
  await scan(page)

  failing = false
  await runButton(box(page)).click()

  await expect(dialogOf(page)).toBeVisible()
  await expect(page.getByText(UNREAD, { exact: true })).toHaveCount(0)

  await dialogOf(page).getByRole('button', { name: 'Cancel' }).click()
  await expect(dialogOf(page)).toBeHidden()
  expect(sent).toHaveLength(0)
})

test('a JSON object is sent as it stands, a list is refused under the field, and an empty text is an empty input', async ({ page }) => {
  await opened(page)
  const sent = asked(page, QUEUED)
  await pressed(page)

  const dialog = dialogOf(page)
  await dialog.getByRole('button', { name: 'Give a JSON object instead' }).click()
  await expect(dialog.getByText("Sent as the run's input, as it stands.")).toBeVisible()
  await fieldOf(page).fill('[1]')
  await runButton(dialog).click()
  await expect(dialog.getByText('This is not a JSON object.')).toBeVisible()
  await expect(fieldOf(page)).toHaveAttribute('aria-invalid', 'true')
  expect(sent).toHaveLength(0)

  await fieldOf(page).fill('{"order": 1042}')
  await runButton(dialog).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/9001$/)
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: { order: 1042 } })
})

test('an empty text sends an empty input', async ({ page }) => {
  await opened(page)
  const sent = asked(page, QUEUED)
  await pressed(page)
  await expect(dialogOf(page).getByText("Sent as the run's text.")).toBeVisible()
  await runButton(dialogOf(page)).click()

  await expect.poll(() => sent.length).toBe(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: {} })
})

test('one press at a time: three presses and Escape send one request, and the dialog stays until the answer', async ({ page }) => {
  await opened(page)
  // The answer is held until the test lets it go: a time (it was a second) is gone on a slow machine before the scan and
  // the presses are done, the page has left for the run, and the button pressed is no longer there.
  let answer!: () => void
  const sent = asked(page, QUEUED, new Promise<void>((done) => (answer = done)))
  await pressed(page)

  const dialog = dialogOf(page)
  await fieldOf(page).fill('Once.')
  await runButton(dialog).click()
  await expect(dialog.getByRole('button', { name: 'Asking…' })).toHaveAttribute('aria-disabled', 'true')
  await expect(dialog.getByRole('button', { name: 'Cancel' })).toHaveAttribute('aria-disabled', 'true')
  await scan(page)

  await dialog.getByRole('button', { name: 'Asking…' }).click({ force: true })
  await dialog.getByRole('button', { name: 'Asking…' }).click({ force: true })
  await page.keyboard.press('Escape')
  await dialog.getByRole('button', { name: 'Cancel' }).click({ force: true })
  await expect(dialog).toBeVisible()

  answer()
  await expect(page).toHaveURL(/\/plexus\/runs\/9001$/)
  expect(sent).toHaveLength(1)
})

for (const [status, reason] of [
  [503, 'budget'],
  [429, 'rate'],
] as const) {
  test(`a ${status} says its sentence in the dialog, takes Run now away, and the box says it in place of its button`, async ({ page }) => {
    const now = await opened(page)
    asked(page, { status, body: { message: "The flow's budget is spent.", reason } })
    await pressed(page)

    // What the box reads again after the press.
    now.read = { ...READY, refusal: "The flow's budget is spent.", reason }
    await runButton(dialogOf(page)).click()

    const dialog = dialogOf(page)
    await expect(dialog.getByRole('alert')).toHaveText("The flow's budget is spent.")
    await expect(dialog.getByRole('alert')).toBeFocused()
    await expect(runButton(dialog)).toHaveCount(0)
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeVisible()
    await expect(box(page).getByText("The flow's budget is spent.")).toBeVisible()
    await scan(page)

    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
  })
}

test('a lost answer (a 502 with an HTML body) is not said to be a run not asked for: the runs and the box are read again', async ({ page }) => {
  const now = await opened(page)
  const posts: Request[] = []
  const reads: URL[] = []
  // The answer of a proxy: a 502 with its own page, no JSON. No request reaches the demo.
  await page.route(RUNS, (route) => {
    if (route.request().method() !== 'POST') {
      return route.fallback()
    }

    posts.push(route.request())

    return route.fulfill({ status: 502, contentType: 'text/html', body: '<html><body>Bad gateway</body></html>' })
  })
  await pressed(page)

  page.on('request', (request) => {
    const url = new URL(request.url())

    if (request.method() === 'GET' && url.pathname === '/plexus/api/runs' && url.searchParams.get('flow') === 'decide') {
      reads.push(url)
    }
  })
  const before = { runs: reads.length, flow: now.reads }

  await runButton(dialogOf(page)).click()

  const dialog = dialogOf(page)
  await expect(dialog.getByRole('alert')).toHaveText('No answer came. Pressing again asks for no second run: it is told of the first one, if it was asked for.')
  await expect(dialog.getByRole('alert')).toBeFocused()
  await expect(runButton(dialog)).toBeVisible()
  await expect.poll(() => reads.length).toBe(before.runs + 1)
  await expect.poll(() => now.reads).toBe(before.flow + 1)
  expect(posts).toHaveLength(1)
})

const KEY = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/

test('two presses after a lost answer send the same key, and reopening sends a new one', async ({ page }) => {
  await opened(page)
  const sent = asked(page, { status: 502, body: {} })
  await pressed(page)

  const dialog = dialogOf(page)
  await runButton(dialog).click()
  await expect(dialog.getByRole('alert')).toBeFocused()
  await runButton(dialog).click()
  await expect.poll(() => sent.length).toBe(2)

  const first = sent[0]!.headers()['idempotency-key']
  expect(first).toMatch(KEY)
  expect(sent[1]!.headers()['idempotency-key']).toBe(first)

  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()
  await pressed(page)
  await runButton(dialogOf(page)).click()
  await expect.poll(() => sent.length).toBe(3)

  expect(sent[2]!.headers()['idempotency-key']).toMatch(KEY)
  expect(sent[2]!.headers()['idempotency-key']).not.toBe(first)
})

test('a 200 says the run was already asked for, with a link to it, and asks for nothing more', async ({ page }) => {
  await opened(page)
  const sent = asked(page, { status: 200, body: { run: 9001, status: 'queued' } })
  await pressed(page)

  const dialog = dialogOf(page)
  await runButton(dialog).click()

  await expect(dialog.getByRole('status')).toHaveText('This run was already asked for: run 9001.')
  await expect(dialog.getByRole('link', { name: 'run 9001' })).toHaveAttribute('href', '/plexus/runs/9001')
  await expect(runButton(dialog)).toHaveCount(0)
  // The button that was pressed is gone: the focus is on the line that says so, inside the dialog, not on the body.
  await expect(dialog.getByRole('status')).toBeFocused()
  await expect(page).toHaveURL(/\/plexus\/flows\/decide\/versions$/)
  await scan(page)
  expect(sent).toHaveLength(1)
})

// A held run that is `expired` is told by the same predicate (notStarted() of runNow.ts, whose test holds both statuses): the page's reading is the same.
for (const held of ['failed']) {
  test(`a 200 for a held run that is ${held} says it did not start, and how to ask anew`, async ({ page }) => {
    await opened(page)
    const sent = asked(page, { status: 200, body: { run: 9002, status: held } })
    await pressed(page)

    const dialog = dialogOf(page)
    await runButton(dialog).click()

    await expect(dialog.getByRole('status')).toHaveText('This run was already asked for: run 9002, which did not start. Open the dialog again to ask anew.')
    await expect(dialog.getByRole('link', { name: 'run 9002' })).toHaveAttribute('href', '/plexus/runs/9002')
    await expect(dialog.getByRole('status')).toBeFocused()
    await expect(runButton(dialog)).toHaveCount(0)
    expect(sent).toHaveLength(1)
  })
}

test('the key is in no address and no storage', async ({ page }) => {
  await opened(page)
  const sent = asked(page, QUEUED)
  const urls: string[] = []
  page.on('request', (request) => urls.push(request.url()))
  await pressed(page)
  await runButton(dialogOf(page)).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/9001$/)

  const key = sent[0]!.headers()['idempotency-key']!
  expect(key).toMatch(KEY)
  expect(urls.filter((url) => url.includes(key))).toEqual([])
  expect(page.url()).not.toContain(key)
  expect(await page.evaluate(() => JSON.stringify([{ ...localStorage }, { ...sessionStorage }, document.cookie]))).not.toContain(key)
  expect(sent[0]!.postData() ?? '').not.toContain(key)
})

test('a 403 whose re-read says the reader no longer may run keeps the dialog, its alert and its focus; closed, the box has no button', async ({ page }) => {
  const now = await opened(page)
  asked(page, { status: 403, body: { message: 'This action is unauthorized.' } })
  await pressed(page)

  // The ability is taken away: the flow read after the press says so.
  now.run = false
  await runButton(dialogOf(page)).click()

  const dialog = dialogOf(page)
  await expect(dialog.getByRole('alert')).toHaveText('You may not run this flow from here.')
  await expect(dialog.getByRole('alert')).toBeFocused()
  await expect.poll(() => now.reads).toBeGreaterThan(1)
  await expect(dialog.getByRole('alert')).toBeFocused()
  await expect(dialog).toBeVisible()

  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()
  await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
})

test('a 403 says that the reader may not run, and the button stays', async ({ page }) => {
  await opened(page)
  asked(page, { status: 403, body: { message: 'This action is unauthorized.' } })
  await pressed(page)
  await runButton(dialogOf(page)).click()

  await expect(dialogOf(page).getByRole('alert')).toHaveText('You may not run this flow from here.')
  await expect(runButton(dialogOf(page))).toBeVisible()
})

test('nothing can be run, as read: the box says why in the button\'s place, and no Run now is on the page', async ({ page }) => {
  await opened(page, { read: { ...READY, refusal: 'No worker runs here.', reason: 'host' } })

  await expect(box(page).getByText('No worker runs here.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
  await scan(page)
})

test('a flow started by a chat has Run now too, and its intro does not say a schedule would run it', async ({ page }) => {
  await opened(page, { kind: 'trigger.chat' })
  await pressed(page, 'by a chat')

  await expect(dialogOf(page).getByText('Version 4, the active one, is run once on the queue. It calls a model, and the call is paid for.')).toBeVisible()
  await expect(dialogOf(page).getByText('as a schedule would run it')).toHaveCount(0)
})

test('with no name read, nobody is credited; with no budget, the day is said in USD with none set', async ({ page }) => {
  await opened(page, { actor: null, read: { ...READY, spent: { amount: '0.42', currency: 'USD', day: null } } })
  await pressed(page)

  await expect(dialogOf(page).getByText('Nobody: your name could not be read.')).toBeVisible()
  await expect(dialogOf(page).getByText('0.42 USD; the flow sets no budget')).toBeVisible()
})

test.describe('one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('sees no Run now, and a request for a run is refused with nothing written', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions')
    await expect(page.getByRole('heading', { name: 'Version 1', level: 2 })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)

    const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
    const answer = await page.request.post('/plexus/api/flows/decide/runs', {
      data: { input: {} },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    })
    expect(answer.status()).toBe(403)
  })
})

// The box with its button, and the dialog as it opens, are scanned here. The dialog while it asks ("Asking…") is scanned in
// "one press at a time", where the answer is held for it; the box with its refusal is read by the tests of a refusal.
test('the box with its button and the dialog as it opens are scanned', async ({ page }) => {
  await opened(page)

  await expect(runButton(box(page))).toBeVisible()
  await scan(page)

  await pressed(page)
  await scan(page)
})

test('at 375 px nothing scrolls sideways, the dialog included', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await opened(page)
  expect(await sideways(page)).toBeLessThanOrEqual(0)

  await pressed(page)
  expect(await sideways(page)).toBeLessThanOrEqual(0)

  const frame = await dialogOf(page).boundingBox()
  expect(frame!.x).toBeGreaterThanOrEqual(0)
  expect(frame!.x + frame!.width).toBeLessThanOrEqual(375)
})
