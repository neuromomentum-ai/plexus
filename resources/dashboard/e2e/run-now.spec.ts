import { expect, test, type Page, type Request } from '@playwright/test'
import { tokenOfPage } from './api'
import { VIEWER } from './demo'
import { BY_A_MAIL, filledFromTheMail, KEPT_MAIL } from './mail'
import { changed, DECIDE_READ, FLOW_UNREAD, type Row, scan, sideways } from './page'

// "Run now", on the flow's page: the button in the box that says how the flow is started, and the dialog behind it. A run
// asked for is a paid call of a model on a live site, so no request of this file reaches the demo: every POST …/runs is
// answered with a made answer (the demo plays its queue with a worker, and a real one would play a run and add a row to
// every runs list). What the demo has no row for (an active version, a budget) is the real answer changed, never the HTML.

type Read = { version: number | null; calls_model: boolean | null; refusal: string | null; reason: string | null; spent: { amount: string; currency: string; day: string | null } }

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

  await page.route(DECIDE_READ, (route) =>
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

const startedBoxOf = (page: Page, kind = 'by a schedule') => page.getByRole('region', { name: `How this flow is started: ${kind}` })
const runDialogOf = (page: Page) => page.getByRole('dialog', { name: 'Run decide now' })
const givenFieldOf = (page: Page) => page.getByRole('textbox', { name: 'What the run is given' })
const runButton = (scope: ReturnType<typeof startedBoxOf> | ReturnType<typeof runDialogOf>) => scope.getByRole('button', { name: 'Run now', exact: true })

/** The dialog opened by the box's button. */
async function pressed(page: Page, kind = 'by a schedule'): Promise<void> {
  await runButton(startedBoxOf(page, kind)).click()
  await expect(runDialogOf(page)).toBeVisible()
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

  await expect(runButton(startedBoxOf(page))).toBeVisible()
  await runButton(startedBoxOf(page)).click()

  const dialog = runDialogOf(page)
  await expect(dialog).toBeVisible()
  await expect(dialog.getByText('Version 4, the active one, is run once on the queue, as a schedule would run it. It calls a model, and the call is paid for.')).toBeVisible()
  await expect(dialog.getByText('Spent today (UTC)', { exact: true })).toBeVisible()
  await expect(dialog.getByText("0.42 of 5.00 EUR, the flow's budget for a day")).toBeVisible()
  await expect(dialog.getByText('Credited to', { exact: true })).toBeVisible()
  await expect(dialog.getByText(ADA, { exact: true })).toBeVisible()
  await expect(givenFieldOf(page)).toBeFocused()

  await givenFieldOf(page).fill('Summarise last week.')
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
  await expect(runButton(startedBoxOf(page))).toBeVisible()
  now.read = { ...READY, refusal: "The flow's budget is spent.", reason: 'budget' }
  await runButton(startedBoxOf(page)).click()

  const dialog = runDialogOf(page)
  await expect(dialog).toBeVisible()
  await expect(dialog.getByRole('alert')).toHaveText("The flow's budget is spent.")
  await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
  await expect(runButton(dialog)).toHaveCount(0)
  await scan(page)

  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()
  // The box says it in place of its button.
  await expect(startedBoxOf(page).getByText("The flow's budget is spent.")).toBeVisible()
  await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
  expect(sent).toHaveLength(0)
})

test('when the flow cannot be read again, Run now opens nothing and the box says so; the next press that reads opens the dialog', async ({ page }) => {
  // Fails without: "if (!came)" in askToRun() of Versions.vue
  await opened(page)
  const sent = asked(page, QUEUED)
  // The flow's read answers a made 500 (a final answer, never tried again) while `failing` is set; otherwise the answer `opened` makes. This route is the later one, so it is asked first.
  let failing = false
  await page.route(DECIDE_READ, (route) => (failing ? route.fulfill({ status: 500, json: { message: 'no' } }) : route.fallback()))

  await expect(runButton(startedBoxOf(page))).toBeVisible()
  failing = true
  await runButton(startedBoxOf(page)).click()

  await expect(startedBoxOf(page).getByRole('alert')).toHaveText(FLOW_UNREAD)
  await expect(startedBoxOf(page).getByRole('alert')).toBeFocused()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(runButton(startedBoxOf(page))).toBeVisible()
  await scan(page)

  failing = false
  await runButton(startedBoxOf(page)).click()

  await expect(runDialogOf(page)).toBeVisible()
  await expect(page.getByText(FLOW_UNREAD, { exact: true })).toHaveCount(0)

  await runDialogOf(page).getByRole('button', { name: 'Cancel' }).click()
  await expect(runDialogOf(page)).toBeHidden()
  expect(sent).toHaveLength(0)
})

test('a flow that names no field is given its text, and no button offers a JSON object', async ({ page }) => {
  await opened(page)
  const sent = asked(page, QUEUED)
  await pressed(page)

  const dialog = runDialogOf(page)
  await expect(dialog.getByRole('button', { name: 'Give a JSON object instead' })).toHaveCount(0)
  await givenFieldOf(page).fill('Order 1042')
  await runButton(dialog).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/9001$/)
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: { text: 'Order 1042' } })
})

test('an empty text sends an empty input', async ({ page }) => {
  await opened(page)
  const sent = asked(page, QUEUED)
  await pressed(page)
  await expect(runDialogOf(page).getByText("Sent as the run's text.")).toBeVisible()
  await runButton(runDialogOf(page)).click()

  await expect.poll(() => sent.length).toBe(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: {} })
})

test('one press at a time: three presses and Escape send one request, and the dialog stays until the answer', async ({ page }) => {
  await opened(page)
  // The answer is held until the test lets it go: a timed wait is gone on a slow machine before the scan and
  // the presses are done, the page has left for the run, and the button pressed is no longer there.
  let answer!: () => void
  const sent = asked(page, QUEUED, new Promise<void>((done) => (answer = done)))
  await pressed(page)

  const dialog = runDialogOf(page)
  await givenFieldOf(page).fill('Once.')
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
    await runButton(runDialogOf(page)).click()

    const dialog = runDialogOf(page)
    await expect(dialog.getByRole('alert')).toHaveText("The flow's budget is spent.")
    await expect(dialog.getByRole('alert')).toBeFocused()
    await expect(runButton(dialog)).toHaveCount(0)
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeVisible()
    await expect(startedBoxOf(page).getByText("The flow's budget is spent.")).toBeVisible()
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

  await runButton(runDialogOf(page)).click()

  const dialog = runDialogOf(page)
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

  const dialog = runDialogOf(page)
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
  await runButton(runDialogOf(page)).click()
  await expect.poll(() => sent.length).toBe(3)

  expect(sent[2]!.headers()['idempotency-key']).toMatch(KEY)
  expect(sent[2]!.headers()['idempotency-key']).not.toBe(first)
})

test('a 200 says the run was already asked for, with a link to it, and asks for nothing more', async ({ page }) => {
  await opened(page)
  const sent = asked(page, { status: 200, body: { run: 9001, status: 'queued' } })
  await pressed(page)

  const dialog = runDialogOf(page)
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

    const dialog = runDialogOf(page)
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
  await runButton(runDialogOf(page)).click()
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
  await runButton(runDialogOf(page)).click()

  const dialog = runDialogOf(page)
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
  await runButton(runDialogOf(page)).click()

  await expect(runDialogOf(page).getByRole('alert')).toHaveText('You may not run this flow from here.')
  await expect(runButton(runDialogOf(page))).toBeVisible()
})

test('nothing can be run, as read: the box says why in the button\'s place, and no Run now is on the page', async ({ page }) => {
  await opened(page, { read: { ...READY, refusal: 'No worker runs here.', reason: 'host' } })

  await expect(startedBoxOf(page).getByText('No worker runs here.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
  await scan(page)
})

test('a flow started by a chat has Run now too, and its intro does not say a schedule would run it', async ({ page }) => {
  await opened(page, { kind: 'trigger.chat' })
  await pressed(page, 'by a chat')

  await expect(runDialogOf(page).getByText('Version 4, the active one, is run once on the queue. It calls a model, and the call is paid for.')).toBeVisible()
  await expect(runDialogOf(page).getByText('as a schedule would run it')).toHaveCount(0)
})

test('with no name read, nobody is credited; with no budget, the day is said in USD with none set', async ({ page }) => {
  await opened(page, { actor: null, read: { ...READY, spent: { amount: '0.42', currency: 'USD', day: null } } })
  await pressed(page)

  await expect(runDialogOf(page).getByText('Nobody: your name could not be read.')).toBeVisible()
  await expect(runDialogOf(page).getByText('0.42 USD; the flow sets no budget')).toBeVisible()
})

test.describe('one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('sees no Run now, and a request for a run is refused with nothing written', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions')
    await expect(page.getByRole('heading', { name: 'Version 1', level: 2 })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Run now' })).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)

    const token = await tokenOfPage(page)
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

  await expect(runButton(startedBoxOf(page))).toBeVisible()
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

  const frame = await runDialogOf(page).boundingBox()
  expect(frame!.x).toBeGreaterThanOrEqual(0)
  expect(frame!.x + frame!.width).toBeLessThanOrEqual(375)
})

// The seeded flows order-note and tenders (DemoSeeder::taking()), whose manual triggers name fields: their reads are the
// demo's own, changed only where the demo would refuse a press now, and every POST of their runs is answered with a made answer.
const noteDialogOf = (page: Page, slug = 'order-note') => page.getByRole('dialog', { name: `Run ${slug} now` })

/** The page of a seeded flow that takes fields, and its dialog opened. */
async function noteOpened(page: Page, slug = 'order-note', kind = "by hand, from the application's code or the console"): Promise<void> {
  await page.route(new RegExp(`/plexus/api/flows/${slug}$`), (route) =>
    changed<{ run_now: Read | null }>(route, (body) => {
      if (body.run_now !== null) {
        Object.assign(body.run_now, { refusal: null, reason: null })
      }
    }),
  )
  await page.goto(`/plexus/flows/${slug}/versions`)
  await runButton(startedBoxOf(page, kind)).click()
  await expect(noteDialogOf(page, slug)).toBeVisible()
}

/** Every request to ask for a run of a seeded flow, as it is sent, answered `answer`. */
function noteAsked(page: Page, answer: { status: number; body: unknown }, slug = 'order-note'): Request[] {
  const sent: Request[] = []

  void page.route(new RegExp(`/plexus/api/flows/${slug}/runs$`), async (route) => {
    if (route.request().method() !== 'POST') {
      return route.fallback()
    }

    sent.push(route.request())

    return route.fulfill({ status: answer.status, json: answer.body })
  })

  return sent
}

const REFUSED = { status: 422, body: { message: 'The input does not fit what the flow takes.', problems: { 'input.order': ['order is required'] } } }

// Fails without: the form of the active version's list in the place of the text box, and a 422's sentence under its field.
test('a flow whose trigger names fields asks for each, and a refused press puts the sentence under its field', async ({ page }) => {
  const sent = noteAsked(page, REFUSED)
  await noteOpened(page)

  const dialog = noteDialogOf(page)
  const order = dialog.getByRole('textbox', { name: /^order/ })
  await expect(order).toBeFocused()
  await expect(dialog.getByRole('combobox', { name: /^tone/ })).toHaveValue('')
  await expect(dialog.getByText('tags', { exact: true })).toBeVisible()
  await expect(dialog.getByRole('textbox', { name: 'What the run is given' })).toHaveCount(0)

  await runButton(dialog).click()
  await expect(order).toHaveAttribute('aria-invalid', 'true')
  await expect(order).toHaveAccessibleDescription(/order is required/)
  await expect(order).toBeFocused()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: {} })

  await order.fill('1042')
  await expect(order).not.toHaveAttribute('aria-invalid', 'true')
})

// Fails without: the form held to the dialog's width; a field's box, a group's box or a sentence would scroll the page sideways.
for (const width of [375, 768, 1280, 1920, 2560]) {
  test(`at ${width} px the forms of order-note, refused or not, and of tenders, with its group, stand in the dialog`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    noteAsked(page, REFUSED)
    await noteOpened(page)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/run-now/order-note-${width}.png`, animations: 'disabled' })

    await runButton(noteDialogOf(page)).click()
    await expect(noteDialogOf(page).getByText('order is required', { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/run-now/order-note-refused-${width}.png`, animations: 'disabled' })

    await noteOpened(page, 'tenders')
    const dialog = noteDialogOf(page, 'tenders')
    await expect(dialog.getByRole('group', { name: /^notice/ })).toBeVisible()
    await expect(dialog.getByRole('textbox', { name: /^title/ })).toBeFocused()
    // A text box drawn as the dialog opens is one control high, measured once the dialog is shown.
    expect(Math.abs((await dialog.getByRole('textbox', { name: /^title/ }).boundingBox())!.height - 32)).toBeLessThanOrEqual(2)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/run-now/tenders-${width}.png`, animations: 'disabled' })
  })
}

/** The news example's list, a text and a list of groups, which no seeded flow takes. */
const NEWS_FIELDS = [
  { name: 'text', type: 'string' },
  { name: 'items', type: 'group', list: true, fields: [
    { name: 'feed', type: 'string' },
    { name: 'title', type: 'string', required: true },
    { name: 'link', type: 'string', required: true },
    { name: 'published', type: 'string' },
    { name: 'summary', type: 'string' },
  ] },
]

// Fails without: a list of groups held to the dialog's width; an item's box or its buttons would scroll the page sideways.
for (const width of [375, 768, 1280, 1920, 2560]) {
  test(`at ${width} px a list of groups with two items stands in the dialog of Run now`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await page.route(/\/plexus\/api\/flows\/order-note$/, (route) =>
      changed<{ run_now: (Read & { takes: { fields: unknown[] | null } }) | null }>(route, (body) => {
        Object.assign(body.run_now!, { refusal: null, reason: null })
        body.run_now!.takes.fields = NEWS_FIELDS
      }),
    )
    await page.goto('/plexus/flows/order-note/versions')
    await runButton(startedBoxOf(page, "by hand, from the application's code or the console")).click()
    const dialog = noteDialogOf(page)
    await dialog.getByRole('button', { name: 'Add an item to items', exact: true }).click()
    await dialog.getByRole('button', { name: 'Add an item to items', exact: true }).click()
    await expect(dialog.getByRole('group', { name: /^Item \d$/ })).toHaveCount(2)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    // An item's three buttons stand on one line.
    const first = dialog.getByRole('group', { name: 'Item 1', exact: true })
    const tops = await Promise.all(['Move up item 1', 'Move down item 1', 'Remove item 1'].map(async (name) => (await first.getByRole('button', { name, exact: true }).boundingBox())!.y))
    expect(new Set(tops).size).toBe(1)
    await scan(page)
    await page.screenshot({ path: `test-results/run-now/news-items-${width}.png`, animations: 'disabled' })
  })
}

const RECORD_BOX = "by a record's event"

// Fails without: the form of what a record gives, filled from a firing the trigger caught, and that input sent whole.
test('a flow that starts at a record is filled from a firing, and sends what it held', async ({ page }) => {
  const sent = noteAsked(page, QUEUED, 'order-follow-up')
  const starts = page.waitForResponse(/\/plexus\/api\/flows\/order-follow-up\/starts$/)
  await noteOpened(page, 'order-follow-up', RECORD_BOX)
  const caught = ((await (await starts).json()) as { starts: { input: Row }[] }).starts[0]!.input
  const dialog = noteDialogOf(page, 'order-follow-up')

  await dialog.getByRole('combobox', { name: 'Fill it from a firing', exact: true }).selectOption({ index: 1 })
  await expect(dialog.getByRole('textbox', { name: /^key/ })).toHaveValue(String(caught.key))
  await runButton(dialog).click()
  await expect.poll(() => sent.length).toBe(1)
  expect(sent[0]!.postDataJSON()).toEqual({ input: caught })
})

// Fails without: a mail's four fields in the dialog, filled from the kept mail with its text whole, though longer than the 255 characters the page shows of it.
test('a flow a mail starts asks for the four fields of a mail, filled from the kept mail, and sends them whole', async ({ page }) => {
  const sent = noteAsked(page, QUEUED, 'support-mail')
  await noteOpened(page, 'support-mail', BY_A_MAIL)
  const dialog = noteDialogOf(page, 'support-mail')
  await expect(dialog.getByRole('textbox')).toHaveCount(4)

  await filledFromTheMail(page, dialog)
  await runButton(dialog).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/9001$/)
  expect(sent.map((request) => request.postDataJSON())).toEqual([{ input: { mailbox: 'support', fields: KEPT_MAIL } }])
})

// Fails without: the sentence that nothing names the event's fields, in the place of a form or a box to type JSON in, and a button that is off.
test('a flow that starts at an event nothing names the fields of says so, and its button is off', async ({ page }) => {
  const sent = noteAsked(page, QUEUED, 'thanks-note')
  await noteOpened(page, 'thanks-note', 'by an event')
  const dialog = noteDialogOf(page, 'thanks-note')

  await expect(dialog.getByText(/^Nothing says which fields the event order-paid holds: /)).toBeVisible()
  await expect(dialog.getByRole('textbox')).toHaveCount(0)
  await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await expect(runButton(dialog)).toHaveAttribute('aria-disabled', 'true')
  await runButton(dialog).click({ force: true })
  await expect(dialog).toBeVisible()
  expect(sent).toHaveLength(0)
})

// Fails without: the form of a record's firing, and the sentence of an event nothing names, held to the dialog's width.
for (const width of [375, 768, 1280, 1920, 2560]) {
  test(`at ${width} px the dialogs of a flow that starts at a record and one that starts at an event stand in the window`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await noteOpened(page, 'order-follow-up', RECORD_BOX)
    await noteDialogOf(page, 'order-follow-up').getByRole('combobox', { name: 'Fill it from a firing', exact: true }).selectOption({ index: 1 })
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/run-now/order-follow-up-${width}.png`, animations: 'disabled' })

    await noteOpened(page, 'thanks-note', 'by an event')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/run-now/thanks-note-${width}.png`, animations: 'disabled' })
  })
}
