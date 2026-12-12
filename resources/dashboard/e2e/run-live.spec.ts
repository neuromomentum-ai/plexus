import AxeBuilder from '@axe-core/playwright'
import { expect, test, webkit, type Locator, type Page } from '@playwright/test'

// A run's page while the run is played, and a connection back, over the demo's seeded flow `checked`
// (workbench/database/seeders/DemoSeeder.php): a draft checked by a judge, whose "fail" goes back to the draft. The flow
// has no run of its own, so that no list of runs changes: each test answers the first run listed as a run of `checked`,
// its graph read for real. Nothing here is stored.
test.use({ extraHTTPHeaders: { 'X-Plexus-Demo-Viewer': '1' } })

// The page reads a run being played every 2 seconds: a read on its way when a test ends is let go of, so that it throws
// into no other test.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

type Step = Record<string, unknown>

/**
 * A request of the page that no route matches, awaited to its answer: the demo answers one request at a time, so when it
 * is back the answer of any read made before it is back too, and a moment later the page has applied it.
 */
const applied = (page: Page): Promise<void> =>
  page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })

const step = (sequence: number, node: string, type: string, port: string | null, duration: number | null, calls: boolean, running: number | null = null): Step => ({
  sequence, node_id: node, type, port, duration_ms: duration, cost_usd: calls ? '0.000100' : null, provider: calls ? 'demo' : null,
  model: calls ? 'demo-model' : null, input_tokens: calls ? 400 : 0, output_tokens: calls ? 60 : 0, cache_read_tokens: 0, cache_write_tokens: 0,
  input: null, output: null, error: null, failure: null, loaded_skills: [], turns: null, kept_skills: [], running_ms: running,
})

/**
 * Opens the first run listed, answered as a run of `checked` with what `change` makes of each read (given how many
 * milliseconds have passed since the first), and gives its id and how many times the page read it. A test that runs the
 * page's clock runs it by `runFor`, so that what the server says of the time goes on with the page's own (the clock is
 * run without the real time passing); `settled` waits until every read the page made has been answered and applied.
 */
async function asRun(
  page: Page,
  change: (since: number) => Record<string, unknown>,
): Promise<{ id: number; reads: () => number; runFor: (ms: number) => Promise<void>; settled: () => Promise<void> }> {
  const listed = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }
  const id = listed.runs[0]!.id
  const versions = (await (await page.request.get('/plexus/api/flows/checked/versions')).json()) as { versions: { id: number; number: number; hash: string }[] }
  const version = versions.versions[0]!
  let reads = 0
  let fulfilled = 0
  let first: number | null = null
  // The milliseconds the page's clock has been run, which no real time has passed for.
  let skipped = 0

  await page.route(`**/plexus/api/runs/${id}`, async (route) => {
    reads += 1
    first ??= Date.now()
    const response = await route.fetch()
    const body = (await response.json()) as { run: Record<string, unknown> }
    Object.assign(body.run, {
      flow: { slug: 'checked', name: 'Checked' }, version: { id: version.id, number: version.number, hash: version.hash },
      input: { text: 'Can I change my booking?' }, asked: 'Can I change my booking?', thread: null, thread_id: null, evaluation: null,
      expired: false, expired_error: null, error: null, failure: null, fixed: null, abandoned: false, called_model: true,
      ...change(Date.now() - first + skipped),
    })
    await route.fulfill({ response, json: body })
    fulfilled += 1
  })
  await page.goto(`/plexus/runs/${id}`)

  return {
    id,
    reads: () => reads,
    // The time is added before the clock is run, so that a read made by a tick of that run is answered with it.
    runFor: async (ms) => {
      skipped += ms
      await page.clock.runFor(ms)
    },
    // Every read that reached this route has been given to the page, and a request of the page, sent after them and
    // answered after them, is back: the page has applied them, and the clock may be run without ending one at its limit.
    settled: async () => {
      await expect.poll(() => fulfilled === reads).toBe(true)
      await applied(page)
    },
  }
}

/** A run being played: its check has been at work for 12 seconds when it is first read, and the time goes on. */
const playing = (since: number) => ({
  status: 'running', duration_ms: null, finished_at: null, output: null, answered: null, ended_at: null, cost_usd: '0.000100',
  running_ms: 41_000 + since,
  steps: [step(1, 'start', 'trigger.manual', 'out', 0, false), step(2, 'draft', 'agent', 'out', 29_000, true), step(3, 'check', 'judge', null, null, false, 12_000 + since)],
})

/** A run that went back once: draft and check twice each. */
const wentBack = () => ({
  status: 'done', duration_ms: 5_600, output: { text: 'Yes, gladly.', ended_at: 'sent' }, answered: 'Yes, gladly.', ended_at: 'sent', cost_usd: '0.000400',
  running_ms: null,
  steps: [
    step(1, 'start', 'trigger.manual', 'out', 0, false), step(2, 'draft', 'agent', 'out', 2_100, true), step(3, 'check', 'judge', 'fail', 900, true),
    step(4, 'draft', 'agent', 'out', 1_800, true), step(5, 'check', 'judge', 'pass', 800, true), step(6, 'sent', 'output', null, 0, false),
  ],
})

async function box(locator: Locator): Promise<{ x: number; y: number; width: number; height: number }> {
  const found = await locator.boundingBox()
  expect(found, 'the element is drawn').not.toBeNull()

  return found!
}

/** What an axe scan finds against WCAG 2.1 A and AA; as the suite's other scans do. */
async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const map = (page: Page) => page.getByRole('region', { name: 'The route on the graph' })
const node = (page: Page, id: string) => map(page).locator(`.vue-flow__node[data-id="${id}"]`)
const stepRow = (page: Page, node: string) => page.getByRole('region', { name: 'Steps of this run' }).getByRole('row').filter({ hasText: node })

/** The whole seconds a "… 12 s" or "… 1 min 5 s" says. */
function seconds(words: string): number {
  const minutes = /(\d+) min/.exec(words)
  const rest = /(\d+) s\b/.exec(words)

  return (minutes === null ? 0 : Number(minutes[1]) * 60) + (rest === null ? 0 : Number(rest[1]))
}

test('a run being played names its step at work, counts its time and reads itself again every 2 seconds', async ({ page }) => {
  // Fails without: RUNNING_POLL_MS in runs.ts (the page's clock is run past 2 seconds and no read comes).
  // The page's clock is the test's: the two seconds to its next read are run, not waited for.
  await page.clock.install()
  const run = await asRun(page, playing)

  await expect(page.getByText('This run has not finished. This page reads itself again every 2 seconds while it runs.')).toBeVisible()
  const sentence = page.getByText(/^3 of 5 nodes were visited\. Now running: step 3, check, for \d+ s\.$/)
  await expect(sentence).toBeVisible()
  await expect(page.getByRole('caption')).toHaveText('The route, 3 steps so far')
  await expect(page.getByText(/^\d+ s so far$/)).toBeVisible()

  // The row of the step at work, and the panel, which follows it.
  await expect(stepRow(page, 'check')).toContainText('Running')
  await expect(page.getByRole('heading', { name: 'Step 3, check', level: 2 })).toBeVisible()
  await expect(page.getByText(/^Running for \d+ s\.$/)).toBeVisible()
  await expect(page.getByText('Written when the step ends.')).toBeVisible()

  // On the map: the check's chip, and the connection into it flows.
  await expect(node(page, 'check')).toContainText(/running \d+ s/)
  await expect(map(page).locator('.vue-flow__edge.is-flowing')).toHaveCount(1)

  // The page reads the run again when 2 seconds of its clock have passed, and the time counts on.
  const before = seconds((await sentence.textContent()) ?? '')
  await run.settled()
  const reads = run.reads()
  await run.runFor(2_000)
  await expect.poll(() => run.reads()).toBeGreaterThan(reads)
  await expect.poll(async () => seconds((await sentence.textContent()) ?? '')).toBeGreaterThan(before)
})

// A made 500 and a made 401 (a session that ended) are both an answer with a status that is no read of the run.
for (const status of [500, 401]) {
  test(`a run being played whose reads start failing (${status}) says when it was read and stops its clock; the next read that answers takes the sentence away`, async ({ page }) => {
    // Fails without: <StaleLine> in Run.vue.
    // Fails without: the ticker's "&& quietFailedAt.value === null" in Run.vue.
    // Modelled on the first test of this file; the `failing` flag in a route is as starting.spec.ts has it. A route made after
    // asRun's is asked first and lets the read through to it when nothing fails. The page's clock is the test's, as in the test
    // after this loop: the 2 seconds to each read and the 3 seconds the time stands are run, not waited for, each once the
    // reads made before have been applied.
    await page.clock.install()
    const run = await asRun(page, playing)
    let failing = false
    await page.route(`**/plexus/api/runs/${run.id}`, (route) => (failing ? route.fulfill({ status, json: { message: 'no' } }) : route.fallback()))

    const sentence = page.getByText(/^What this page shows was read at \d\d:\d\d\. Reading it again failed, so it may be out of date\.$/)
    const now = page.getByText(/^3 of 5 nodes were visited\. Now running: step 3, check, for \d+ s\.$/)
    await expect(now).toBeVisible()
    await expect(sentence).toHaveCount(0)

    failing = true
    await run.settled()
    await run.runFor(2_000)
    await expect(sentence).toBeVisible()
    // It is still a run being played, and the time of its step stands for three seconds (the clock ticks once a second).
    await expect(now).toBeVisible()
    const stood = (await now.textContent()) ?? ''
    await applied(page)
    await run.runFor(3_000)
    expect(await now.textContent()).toBe(stood)
    await expect(sentence).toBeVisible()
    await scan(page)

    // The reads went on meanwhile: the first that answers takes the sentence away, and the time moves again.
    failing = false
    await applied(page)
    await run.runFor(2_000)
    await expect(sentence).toHaveCount(0)
    const moving = seconds((await now.textContent()) ?? '')
    await run.settled()
    await run.runFor(3_000)
    await expect.poll(async () => seconds((await now.textContent()) ?? '')).toBeGreaterThan(moving)
  })
}

test('a run being played whose reads get no answer says so after ten seconds and stops its clock; the next read that answers takes the sentence away', async ({ page }) => {
  // Fails without: the limit's timer of a quiet read in read() (resource.ts)
  // Modelled on the tests above and on the evaluation's late read in evaluate.spec.ts: the page's clock is the test's, so
  // the ten seconds are run, not waited for. A route made after asRun's is asked first; while `holding` it keeps the
  // answer back, and the page gives each read up at its limit (the abort here is tried and let fail).
  await page.clock.install()
  const run = await asRun(page, playing)
  let holding = false
  let letGo: () => void = () => {}
  const held = new Promise<void>((resolve) => (letGo = resolve))
  await page.route(`**/plexus/api/runs/${run.id}`, async (route) => {
    if (!holding) {
      await route.fallback()

      return
    }

    await held
    try {
      await route.abort()
    } catch {
      // The page has ended the earlier reads at their limit; the reads still in flight when the hold is let go are aborted by this test itself, and a request already ended fails this abort, which is let fail.
    }
  })

  const sentence = page.getByText(/^What this page shows was read at \d\d:\d\d\. Reading it again failed, so it may be out of date\.$/)
  const now = page.getByText(/^3 of 5 nodes were visited\. Now running: step 3, check, for \d+ s\.$/)
  await expect(now).toBeVisible()
  await expect(sentence).toHaveCount(0)

  // A read is sent within 2 seconds of the hold, and ends ten seconds after it was sent.
  holding = true
  await page.clock.runFor(9_000)
  await expect(sentence).toHaveCount(0)
  await page.clock.runFor(4_000)
  await expect(sentence).toBeVisible()

  // The time of the step stands.
  await expect(now).toBeVisible()
  const stood = (await now.textContent()) ?? ''
  await page.clock.runFor(3_000)
  expect(await now.textContent()).toBe(stood)

  // The next read that is let through answers, and takes the sentence away.
  holding = false
  letGo()
  await page.clock.runFor(6_000)
  await expect(sentence).toHaveCount(0)
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('the panel keeps to the step it followed when the run ends', async ({ page }) => {
  // Fails without: readsAgain in runs.ts (the run is never read again, and "Done" never comes).
  // The page's clock is the test's: the 2 seconds to the read that finds the end are run, not waited for.
  await page.clock.install()
  let ended = false
  const run = await asRun(page, (since) =>
    ended
      ? { ...wentBack(), steps: [...playing(since).steps.slice(0, 2), step(3, 'check', 'judge', 'pass', 12_500, true), step(4, 'sent', 'output', null, 0, false)] }
      : playing(since),
  )
  await expect(page.getByRole('heading', { name: 'Step 3, check', level: 2 })).toBeVisible()

  ended = true
  await run.settled()
  await run.runFor(2_000)
  await expect(page.getByText(/^Done/)).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Step 3, check', level: 2 })).toBeVisible()
  await expect(page.getByText('Now running')).toHaveCount(0)
})

test('a run that went back once draws the connection back under the cards, lit, and counts the nodes visited twice', async ({ page }) => {
  await asRun(page, wentBack)
  await expect(node(page, 'draft')).toBeVisible()

  const back = map(page).locator('.vue-flow__edge').filter({ hasText: 'fail' })
  await expect(back).toHaveCount(1)
  await expect(back).toHaveClass(/is-lit/)

  // The line runs back under every card in its way, and the map shows it whole.
  const line = await box(back.locator('.vue-flow__edge-path'))
  for (const card of ['draft', 'check']) {
    const drawn = await box(node(page, card))
    expect(line.y + line.height, `the line passes under ${card}`).toBeGreaterThan(drawn.y + drawn.height)
  }
  const frame = await box(map(page).locator('.vue-flow'))
  const label = await box(back.locator('.vue-flow__edge-textwrapper'))
  expect(label.y + label.height).toBeLessThanOrEqual(frame.y + frame.height)

  await expect(node(page, 'draft')).toContainText('2×')
  await expect(node(page, 'check')).toContainText('2×')
  await expect(node(page, 'start')).not.toContainText('×')
  await expect(map(page).locator('.vue-flow__edge.is-flowing')).toHaveCount(0)
  await expect(page.getByText('Now running')).toHaveCount(0)
})

for (const width of [375, 768, 1280, 1920, 2560]) {
  test(`a run being played fits a window ${width} px wide`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await asRun(page, playing)
    await expect(node(page, 'check')).toContainText(/running \d+ s/)

    const sideways = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect(sideways).toBeLessThanOrEqual(0)

    // The chip under the check and the connection back stay inside the map's box, and the line runs under the chip.
    const frame = await box(map(page).locator('.vue-flow'))
    const chip = await box(node(page, 'check').getByText(/running \d/))
    const back = await box(map(page).locator('.vue-flow__edge').filter({ hasText: 'fail' }).locator('.vue-flow__edge-path'))
    expect(chip.y + chip.height).toBeLessThanOrEqual(frame.y + frame.height)
    expect(back.y + back.height).toBeLessThanOrEqual(frame.y + frame.height)
    expect(back.y + back.height).toBeGreaterThan(chip.y + chip.height)
  })
}

/** The columns of the steps' table that are drawn, by their headings. */
const columns = (page: Page) => page.getByRole('region', { name: 'Steps of this run' }).getByRole('columnheader')

for (const width of [375, 390, 639]) {
  // Fails without: the columns of types and costs left out under 640 px, the cost said in the step's panel there, and a map
  // whose height is taken from what it draws.
  test(`on a phone ${width} px wide the steps say how each was left and its time without scrolling, and the map is as low as its drawing`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 })
    await asRun(page, wentBack)
    await expect(columns(page)).toHaveText(['Step', 'Node', 'Left by', 'Time'])
    const steps = page.getByRole('region', { name: 'Steps of this run' })
    expect(await steps.evaluate((table) => table.scrollWidth - table.clientWidth)).toBe(0)
    await stepRow(page, 'draft').first().getByRole('button').click()
    await expect(page.getByRole('region', { name: /^Step 2, draft/ }).getByRole('definition').last()).toHaveText(/^0\.\d+ USD$/)
    const time = await box(columns(page).filter({ hasText: 'Time' }))
    expect(time.x + time.width).toBeLessThanOrEqual(width - 16)

    const back = map(page).locator('.vue-flow__edge').filter({ hasText: 'fail' }).locator('.vue-flow__edge-path')
    await expect(back).toBeAttached()
    await expect(async () => {
      const frame = await box(map(page).locator('.vue-flow'))
      const nodes = await Promise.all(['start', 'draft', 'check', 'sent'].map((id) => box(node(page, id))))
      const line = await box(back)
      const above = Math.min(...nodes.map((one) => one.y)) - frame.y
      const below = frame.y + frame.height - Math.max(line.y + line.height, ...nodes.map((one) => one.y + one.height))
      for (const room of [above, below]) {
        expect(room).toBeGreaterThanOrEqual(0)
        // The room at each side, and under the run back its port's name.
        expect(room).toBeLessThanOrEqual(width * 0.07)
      }
    }).toPass({ timeout: 5_000 })
  })
}

// Fails without: the map held by its box's edges: WebKit draws it taller than the box, with most of its nodes out of sight.
test('on a phone the map of a tall graph fits its box in WebKit too', async ({ baseURL }) => {
  const browser = await webkit.launch()

  try {
    const page = await browser.newPage({ viewport: { width: 375, height: 844 }, baseURL })
    await page.route('**/api/versions/*', async (route) => {
      const answer = await route.fetch()
      const body = await answer.json()
      body.version.positions = Object.fromEntries(body.version.graph.nodes.map((one: { id: string }, at: number) => [one.id, { x: 0, y: at * 500 }]))
      await route.fulfill({ response: answer, json: body })
    })
    await asRun(page, wentBack)
    await expect(node(page, 'sent')).toBeVisible()
    await expect.poll(async () => (await box(map(page).locator('.vue-flow'))).height).toBeLessThanOrEqual(380)
  } finally {
    await browser.close()
  }
})

// Fails without: the columns of types and costs, and the map's one height, kept from 640 px up.
test('from 640 px the steps say each type and cost, and the map keeps its height', async ({ page }) => {
  await page.setViewportSize({ width: 640, height: 844 })
  await asRun(page, wentBack)
  await expect(columns(page)).toHaveText(['Step', 'Node', 'Type', 'Left by', 'Time', 'USD'])
  // 30% of the window's height, less the frame's border.
  await expect.poll(async () => Math.round((await box(map(page).locator('.vue-flow'))).height)).toBe(251)
})
