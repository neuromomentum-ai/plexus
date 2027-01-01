import { expect, test, type Locator, type Page } from '@playwright/test'
import { step } from './faked-run'
import { applied, articleNamed, box, changed, EVERY_FLOW, flowsWith, pastTheMinute, type Row, scan, sideways } from './page'

// A run that waits on the queue and a stored refusal, on the pages that exist: the runs' list, a run's page and a flow's
// card. The rows a test needs are the demo's real answer changed in the test, never the HTML. It writes nothing.

/** The runs' list with its first row a waiting run and its second a refused one. */
async function listed(page: Page): Promise<void> {
  await page.route(/\/plexus\/api\/runs(\?[^/]*)?$/, (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      Object.assign(body.runs[0]!, { status: 'queued', failure: null, triggered_by: 'manual', duration_ms: null, cost_usd: null, answered: null, ended_at: null, called_model: false })
      Object.assign(body.runs[1]!, { status: 'refused', failure: 'budget', triggered_by: 'schedule', duration_ms: null, cost_usd: null, answered: 'Closed for today.', ended_at: null, called_model: false })
    }),
  )
}

/** The runs' list with its third row a run refused as an overlap, as a schedule's tick stores it. */
async function listedWithOverlap(page: Page): Promise<void> {
  await page.route(/\/plexus\/api\/runs(\?[^/]*)?$/, (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      Object.assign(body.runs[2]!, { status: 'refused', failure: 'overlap', triggered_by: 'schedule', duration_ms: null, cost_usd: null, answered: '', ended_at: null, called_model: false })
    }),
  )
}

/** The runs' list with its third row a run a webhook asked for, still waiting on the queue. */
async function listedWithHook(page: Page): Promise<void> {
  await page.route(/\/plexus\/api\/runs(\?[^/]*)?$/, (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      Object.assign(body.runs[2]!, { status: 'queued', failure: null, triggered_by: 'webhook', duration_ms: null, cost_usd: null, asked: null, answered: null, ended_at: null, called_model: false })
    }),
  )
}

/** The id of the first run listed, read before any answer is changed. */
async function firstRun(page: Page): Promise<number> {
  const body = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }

  return body.runs[0]!.id
}

/** What a run's page is made of when the first run listed is made into one that waits. */
const waiting: Row = {
  status: 'queued', failure: null, finished_at: null, output: null, answered: null, error: null, duration_ms: null, cost_usd: null,
  ended_at: null, fixed: null, thread: null, thread_id: null, evaluation: null, called_model: false, steps: [],
}

/** A run's page, the first run listed made into a waiting run, with what is given changed over it. */
async function opened(page: Page, change: Row): Promise<void> {
  const id = await firstRun(page)
  await page.route(`**/plexus/api/runs/${id}`, (route) =>
    changed<{ run: Row }>(route, (body) => {
      Object.assign(body.run, waiting, change)
    }),
  )
  await page.goto(`/plexus/runs/${id}`)
}

/**
 * A run's page whose nth read of the run is answered by the nth change over a waiting run (the last answers every
 * read after it). Counts the page's own `fetch` calls for the run's address, in the page, so no route wait stands
 * between the clock and the count. The test installs its clock first.
 */
async function readAgain(page: Page, reads: Row[]): Promise<{ id: number; count: () => Promise<number> }> {
  const id = await firstRun(page)
  let made = 0
  await page.addInitScript((path) => {
    const counted = window as unknown as { __runReads: number }
    const real = window.fetch.bind(window)
    counted.__runReads = 0
    window.fetch = (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url

      if (new URL(url, window.location.href).pathname === path) {
        counted.__runReads += 1
      }

      return real(input, init)
    }
  }, `/plexus/api/runs/${id}`)
  await page.route(`**/plexus/api/runs/${id}`, (route) => {
    const change = reads[Math.min(made, reads.length - 1)]!
    made += 1

    return changed<{ run: Row }>(route, (body) => {
      Object.assign(body.run, waiting, change)
    })
  })
  await page.goto(`/plexus/runs/${id}`)

  return { id, count: () => page.evaluate(() => (window as unknown as { __runReads: number }).__runReads) }
}

/** The runs' list with its first row a queued run past its minutes, its second one closed as expired, its third one still waiting. */
async function listedWithExpired(page: Page): Promise<void> {
  await page.route(/\/plexus\/api\/runs(\?[^/]*)?$/, (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      const base = { duration_ms: null, cost_usd: null, answered: null, ended_at: null, called_model: false }
      Object.assign(body.runs[0]!, base, { status: 'queued', failure: null, expired: true })
      Object.assign(body.runs[1]!, base, { status: 'failed', failure: 'expired', expired: true })
      Object.assign(body.runs[2]!, base, { status: 'queued', failure: null, expired: false })
    }),
  )
}

async function flowsListed(page: Page): Promise<void> {
  await page.route('**/plexus/api/flows', (route) =>
    changed<{ flows: { slug: string; runs: Row }[] }>(route, (body) => {
      const decide = body.flows.find((flow) => flow.slug === 'decide')!
      decide.runs = { total: 2, failed: 0, by_trigger: { manual: 1, schedule: 1 } }
    }),
  )
}

/** The flows' answer with the counts given (every other flow none) and the window's first day 2 Dec 2026. */
async function flowsUnwell(page: Page, counts: Record<string, number>): Promise<void> {
  await page.route('**/plexus/api/flows', (route) =>
    changed<{ flows: { slug: string; unattended_unwell: number }[]; unattended_since: string }>(route, (body) => {
      body.unattended_since = '2026-12-02'
      for (const flow of body.flows) {
        flow.unattended_unwell = counts[flow.slug] ?? 0
      }
    }),
  )
}

const one = 'Since 2 Dec 2026, 1 run asked for by a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent did not end well.'
const three = 'Since 2 Dec 2026, 3 runs asked for by a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent did not end well.'

const answered = (page: Page) => page.getByRole('heading', { name: /^Answered/ })
const refusal = { status: 'refused', failure: 'budget', output: { text: 'Closed for today.' }, answered: 'Closed for today.' }

test('a stored refusal with no words says that none were given', async ({ page }) => {
  await opened(page, { ...refusal, output: null, answered: null })

  await expect(page.getByRole('heading', { name: 'Refused: its budget was spent (budget)' })).toBeVisible()
  await expect(page.getByText('No words were given for this refusal.')).toBeVisible()
  await expect(answered(page)).toHaveCount(0)
})

test('the runs list says Refused and overlap of a run a schedule asked for, and schedule as who triggered it', async ({ page }) => {
  await listedWithOverlap(page)
  await page.goto('/plexus/runs')

  const row = page.getByRole('region', { name: 'The runs' }).getByRole('row').nth(3)
  await expect(row.getByText('Refused', { exact: true })).toBeVisible()
  await expect(row.getByText('the run before it had not ended', { exact: true })).toBeVisible()
  await expect(row.getByRole('cell', { name: 'schedule', exact: true })).toBeVisible()
})

test('the runs filter offers draft after manual and schedule, webhook, record, event, flow, subflow, mail and mcp after evaluation, and asking for any of them is answered', async ({ page }) => {
  await page.goto('/plexus/runs')

  const select = page.getByLabel('Triggered by')
  await expect(select.locator('option')).toHaveText(['Any', 'manual', 'draft', 'chat', 'evaluation', 'schedule', 'webhook', 'record', 'event', 'flow', 'subflow', 'mail', 'mcp', 'schedule, webhook, record, event, flow, subflow, mail or mcp'])
  // How many of each the demo holds, of which the page lists the newest fifty; a webhook, a call and a mail asked for none, and the editor one.
  for (const [kind, found] of [['draft', 1], ['schedule', 1], ['webhook', 0], ['record', 27], ['event', 3], ['flow', 50], ['subflow', 0], ['mail', 0], ['mcp', 14], ['unattended', 50]] as const) {
    await select.selectOption(kind)
    const asked = page.waitForResponse((response) => response.url().includes('/plexus/api/runs?') && response.url().includes(`triggered_by=${kind}`))
    await page.getByRole('button', { name: 'Show' }).click()

    expect((await asked).status()).toBe(200)
    await expect(page).toHaveURL(new RegExp(`triggered_by=${kind}`))
    await expect(page.getByRole('region', { name: 'The runs' }).getByRole('row').filter({ has: page.getByRole('cell') })).toHaveCount(found)
    await expect(page.getByText('No runs match.')).toHaveCount(found === 0 ? 1 : 0)
    await expect(page.getByText(/must be manual/)).toHaveCount(0)
  }
})

// Fails without: the bound on the select, which its longest choice would widen until the buttons fall to a row of their own.
test('the buttons of the runs filter stand on the row of its dates at 1280 px', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 })
  await page.goto('/plexus/runs')

  const date = await box(page.getByLabel('To (UTC)'))
  expect((await box(page.getByRole('button', { name: 'Show', exact: true }))).y).toBe(date.y)
  expect((await box(page.getByRole('link', { name: 'Clear', exact: true }))).y).toBe(date.y)
})

test('the runs list says Queued of a run a webhook asked for, and webhook as who triggered it', async ({ page }) => {
  await listedWithHook(page)
  await page.goto('/plexus/runs')

  const row = page.getByRole('region', { name: 'The runs' }).getByRole('row').nth(3)
  await expect(row.getByText('Queued', { exact: true })).toBeVisible()
  await expect(row.getByRole('cell', { name: 'webhook', exact: true })).toBeVisible()
})

test("the seeded draft's run is found by draft, which its column says", async ({ page }) => {
  // Fails without: the demo's draft's run (DemoSeeder::draftRun()).
  await page.goto('/plexus/runs?triggered_by=draft')

  const rows = page.getByRole('region', { name: 'The runs' }).getByRole('row').filter({ has: page.getByRole('cell') })
  await expect(rows).toHaveCount(1)
  await expect(rows.getByRole('cell', { name: 'draft', exact: true })).toBeVisible()
})

test("a draft's run that waits on the queue says that it came from the editor", async ({ page }) => {
  // Fails without: the words of the caller `editor:` in askedBy() of runs.ts.
  await opened(page, { triggered_by: 'draft', caller: 'editor:ada@example.com', queued_at: '2026-12-07T08:00:00+00:00', expires_at: '2026-12-07T08:15:00+00:00' })

  await expect(page.getByText('Asked for on 7 Dec 2026, 08:00 UTC from the editor by ada@example.com.', { exact: false })).toBeVisible()
})

const hooked = { status: 'done', triggered_by: 'webhook', caller: 'hook:github', input: { event: 'order.paid', order: { id: 1042 } }, asked: null }

const overlap = { status: 'refused', failure: 'overlap', triggered_by: 'schedule', output: { text: '' }, answered: '' }

const lapsed = {
  status: 'queued', expired: true, queued_at: '2026-11-30T08:00:00+00:00', expires_at: '2026-11-30T08:15:00+00:00',
  expired_error: 'The run waited on the queue for more than 15 minutes and was not played.', triggered_by: 'schedule', caller: 'schedule:monday-morning',
}
const waits = { status: 'queued', expired: false, queued_at: '2026-12-07T08:00:00+00:00', expires_at: '2026-12-07T08:15:00+00:00', expired_error: null, triggered_by: 'schedule', caller: 'schedule:monday-morning' }
/** What a waiting run says of itself: every second in the first minute of its page, every 10 seconds after it. */
const waitingWords = (every = 'second') =>
  `Asked for on 7 Dec 2026, 08:00 UTC by the schedule monday-morning. If no worker takes it by 7 Dec 2026, 08:15 UTC, it is not played. This page reads itself again every ${every}.`
const startedAt = new Date('2026-12-07T08:05:00Z')

test('the status filter offers every status, and asking for each new one is answered', async ({ page }) => {
  await page.goto('/plexus/runs')

  const select = page.getByLabel('Status')
  await expect(select.locator('option')).toHaveText(['Any status', 'Done', 'Done, a step failed', 'Failed', 'Running', 'Queued', 'Waiting', 'Refused', 'Expired', 'Did not end well'])
  for (const status of ['done_failed_step', 'queued', 'refused', 'expired', 'unwell']) {
    await select.selectOption(status)
    const asked = page.waitForResponse((response) => response.url().includes('/plexus/api/runs?') && response.url().includes(`status=${status}`))
    await page.getByRole('button', { name: 'Show' }).click()

    expect((await asked).status()).toBe(200)
    await expect(page).toHaveURL(new RegExp(`status=${status}`))
    await expect(page.getByText(/status must be/)).toHaveCount(0)
  }
})

test('a run past its minutes says it was not played, when it was asked for and by whom, and is not read again', async ({ page }) => {
  await page.clock.install({ time: startedAt })
  const reads = await readAgain(page, [lapsed])

  await expect(page.getByRole('heading', { name: 'Expired', exact: true })).toBeVisible()
  await expect(page.getByText('Expired', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('The run waited on the queue for more than 15 minutes and was not played.')).toBeVisible()
  await expect(page.getByText('Asked for on 30 Nov 2026, 08:00 UTC by the schedule monday-morning. No worker took it in time, so no model was called.')).toBeVisible()
  await expect(page.getByText('This run waits on the queue.')).toHaveCount(0)
  await expect(page.getByText('Queued', { exact: true })).toHaveCount(0)

  await page.clock.runFor(12_000)
  expect(await reads.count()).toBe(1)
  // A read the clock's last tick made may still be on its way to the route: it is let go of, so that no test ends with one in flight.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a waiting run says since when it waits, reads itself again until it ends and once more, and says that it ended', async ({ page }) => {
  // Fails without: the first minute of useWatchedRun() (the page would say and read every 10 seconds from the start).
  await page.clock.install({ time: startedAt })
  const answers: Row[] = [waits]
  const reads = await readAgain(page, answers)

  await expect(page.getByText(waitingWords())).toBeVisible()
  await expect(page.getByRole('status', { name: "The run's status" })).toHaveText('')

  await pastTheMinute(page, reads.id)
  await expect(page.getByText(waitingWords('10 seconds'))).toBeVisible()

  answers[0] = { status: 'done', expired: false, output: { text: 'The answer.' }, answered: 'The answer.', ended_at: 'done' }
  await page.clock.runFor(10_000)
  await expect(page.getByText('Done', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('The answer.')).toBeVisible()
  await expect(page.getByText(waitingWords('10 seconds'))).toHaveCount(0)
  await expect(page.getByRole('status', { name: "The run's status" })).toHaveText(`Run ${reads.id} is now Done.`)

  // Once more after its end, for the runs that its end may have started, and, once that is answered, no more.
  const found = await reads.count()
  const last = page.waitForResponse((answer) => new URL(answer.url()).pathname === `/plexus/api/runs/${reads.id}`)
  await page.clock.runFor(10_000)
  await expect.poll(reads.count).toBe(found + 1)
  await (await last).finished()
  await applied(page)
  await page.clock.runFor(30_000)
  expect(await reads.count()).toBe(found + 1)
  // A read the clock's last tick made may still be on its way to the route: it is let go of, so that no test ends with one in flight.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a run that waits is not read again once its page is left', async ({ page }) => {
  await page.clock.install({ time: startedAt })
  const reads = await readAgain(page, [waits])
  await expect(page.getByText(waitingWords())).toBeVisible()

  await page.getByRole('link', { name: 'Runs', exact: true }).first().click()
  await expect(page.getByRole('heading', { name: 'Runs', exact: true })).toBeVisible()
  const before = await reads.count()
  await page.clock.runFor(30_000)
  expect(await reads.count()).toBe(before)
  // A read the clock's last tick made may still be on its way to the route: it is let go of, so that no test ends with one in flight.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a step chosen on the page of a run that runs is still the one chosen when the run is read again', async ({ page }) => {
  const running = { status: 'running', expired: false, steps: [step(1, 'first-node', 'agent', null, 10, false), step(2, 'second-node', 'agent', null, 10, false)] }
  await page.clock.install({ time: startedAt })
  const reads = await readAgain(page, [running])

  await page.getByRole('button', { name: 'second-node' }).click()
  await expect(page.getByRole('button', { name: 'second-node' })).toHaveAttribute('aria-pressed', 'true')
  // A run being played is read every second for the first minute.
  await page.clock.runFor(1_000)
  await expect.poll(() => reads.count()).toBeGreaterThanOrEqual(2)
  await page.clock.runFor(1_000)
  await expect(page.getByRole('button', { name: 'second-node' })).toHaveAttribute('aria-pressed', 'true')
  await expect(page.getByRole('heading', { name: /^Step 2,/ })).toBeVisible()
  // A read the clock's last tick made may still be on its way to the route: it is let go of, so that no test ends with one in flight.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a run a schedule asked for that was refused says when it was asked for, under the refusal', async ({ page }) => {
  await opened(page, { ...refusal, triggered_by: 'schedule', caller: 'schedule:month-end', queued_at: '2026-12-01T07:00:00+00:00' })

  await expect(page.getByRole('heading', { name: 'Refused: its budget was spent (budget)' })).toBeVisible()
  await expect(page.getByText('Asked for on 1 Dec 2026, 07:00 UTC by the schedule month-end. No model was called and nothing was paid.')).toBeVisible()
})

/** A run that failed in its provider, with one step that failed the same way. */
const failedRun: Row = {
  status: 'failed', failure: 'provider', error: 'The provider did not answer.', expired: false,
  steps: [
    {
      sequence: 1, node_id: 'first-node', type: 'agent', port: null, duration_ms: 10, cost_usd: null, provider: null, model: null, input_tokens: 0, output_tokens: 0,
      cache_read_tokens: 0, cache_write_tokens: 0, input: null, output: null, error: 'The provider did not answer.', failure: 'provider', loaded_skills: [], turns: null, kept_skills: [],
    },
  ],
}

test('a run that failed says why in words: the heading with the code once, the list and the step row with the words only', async ({ page }) => {
  await page.route(/\/plexus\/api\/runs(\?[^/]*)?$/, (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      Object.assign(body.runs[0]!, { status: 'failed', failure: 'provider', expired: false, called_model: true })
    }),
  )
  await page.goto('/plexus/runs')

  const cell = page.getByRole('region', { name: 'The runs' }).getByRole('row').nth(1)
  await expect(cell.getByText('Failed', { exact: true })).toBeVisible()
  await expect(cell.getByText("the model's provider", { exact: true })).toBeVisible()
  await expect(cell.getByText('provider', { exact: true })).toHaveCount(0)

  await opened(page, failedRun)

  const heading = page.getByRole('heading', { name: "Failed: the model's provider (provider)" })
  await expect(heading).toBeVisible()
  await expect(heading.getByText('provider', { exact: true })).toHaveCount(1)
  await expect(heading.getByText('provider', { exact: true })).toHaveClass(/font-mono/)
  // The step's row (and its panel, when the step is chosen) say it in words, never as the stored code.
  await expect(page.getByText("Failed: the model's provider", { exact: true }).first()).toBeVisible()
  await expect(page.getByText('Failed: provider', { exact: true })).toHaveCount(0)
  await scan(page)
})

for (const width of [375, 2560]) {
  test(`a run that failed does not scroll sideways at ${width} px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await opened(page, failedRun)
    await expect(page.getByRole('heading', { name: "Failed: the model's provider (provider)" })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
}

/** A page, how it is opened, and the words of its own that it says, each under the title of the test that held them. */
type Said = { title: string; says: (page: Page) => Promise<void> }

const pages: [string, (page: Page) => Promise<void>, Said?][] = [
  [
    'the runs list',
    async (page) => {
      await listed(page)
      await page.goto('/plexus/runs')
      await expect(page.getByRole('region', { name: 'The runs' }).getByText('Refused', { exact: true }).filter({ visible: true }).first()).toBeVisible()
    },
    {
      title: 'the runs list says Queued, Refused and why, and who triggered the run',
      says: async (page) => {
        const rows = page.getByRole('region', { name: 'The runs' }).getByRole('row')
        const queued = rows.nth(1)
        await expect(queued.getByText('Queued', { exact: true })).toBeVisible()
        await expect(queued.getByText('not known yet')).toBeAttached()
        const refused = rows.nth(2)
        await expect(refused.getByText('Refused', { exact: true })).toBeVisible()
        await expect(refused.getByText('its budget was spent', { exact: true })).toBeVisible()
        await expect(refused.getByRole('cell', { name: 'schedule', exact: true })).toBeVisible()
        await expect(rows.nth(3).getByText(/^(Queued|Refused)$/)).toHaveCount(0)
      },
    },
  ],
  [
    'the page of a waiting run',
    async (page) => {
      await opened(page, {})
      await expect(page.getByText('This run waits on the queue.')).toBeVisible()
    },
    {
      title: 'a run that waits on the queue says so, and was answered nothing',
      says: async (page) => {
        await expect(page.getByText('Queued', { exact: true }).first()).toBeVisible()
        await expect(page.getByText('This run waits on the queue.')).toBeVisible()
        await expect(page.getByText('No step was recorded.')).toBeVisible()
        await expect(answered(page)).toHaveCount(0)
        await expect(page.getByRole('region', { name: 'The route on the graph' }).locator('.vue-flow__node').first()).toBeVisible()
      },
    },
  ],
  [
    'the page of a refused run',
    async (page) => {
      await opened(page, refusal)
      await expect(page.getByRole('heading', { name: 'Refused: its budget was spent (budget)' })).toBeVisible()
    },
    {
      title: 'a stored refusal says why, and what was said to the one who asked',
      says: async (page) => {
        const heading = page.getByRole('heading', { name: 'Refused: its budget was spent (budget)' })
        await expect(heading).toBeVisible()
        await expect(page.getByText('Closed for today.').last()).toBeVisible()
        await expect(answered(page)).toHaveCount(0)
        // Nothing of the block is in the failing ink: a refusal is not a failure. The colours are the computed ones, which
        // no class name stands in for: the heading's and the words' are neither of the page's failing colours, and the words
        // are in the page's own ink.
        const words = page.getByText('Closed for today.').last()
        const colour = (locator: Locator) => locator.evaluate((element) => getComputedStyle(element).color)
        const failing = await page.evaluate(() =>
          ['--color-fail', '--color-fail-ink'].map((name) => {
            const probe = document.createElement('span')
            probe.style.color = `var(${name})`
            document.body.append(probe)
            const resolved = getComputedStyle(probe).color
            probe.remove()

            return resolved
          }),
        )
        const ink = await page.evaluate(() => getComputedStyle(document.body).color)
        expect(failing[0]).not.toBe(failing[1])
        for (const found of [await colour(heading), await colour(words)]) {
          expect(failing).not.toContain(found)
        }
        expect(await colour(words)).toBe(ink)
      },
    },
  ],
  [
    'the page of a run refused as an overlap',
    async (page) => {
      await opened(page, overlap)
      await expect(page.getByRole('heading', { name: 'Refused: the run before it had not ended (overlap)' })).toBeVisible()
    },
    {
      title: 'a run refused as an overlap says that the run before it of the schedule had not ended',
      says: async (page) => {
        const heading = page.getByRole('heading', { name: 'Refused: the run before it had not ended (overlap)' })
        await expect(heading).toBeVisible()
        // The heading says it in words with the code, so the sentence under it that said the same is not shown.
        await expect(page.getByText('The run before it of the same schedule had not ended.')).toHaveCount(0)
        const code = heading.getByText('overlap', { exact: true })
        await expect(code).toBeVisible()
        await expect(page.getByText('No words were given for this refusal.')).toHaveCount(0)
        await expect(answered(page)).toHaveCount(0)
        // Nothing of the block is in the failing ink: a refusal is not a failure.
        const colour = (locator: Locator) => locator.evaluate((element) => getComputedStyle(element).color)
        const failing = await page.evaluate(() =>
          ['--color-fail', '--color-fail-ink'].map((name) => {
            const probe = document.createElement('span')
            probe.style.color = `var(${name})`
            document.body.append(probe)
            const resolved = getComputedStyle(probe).color
            probe.remove()

            return resolved
          }),
        )
        const ink = await page.evaluate(() => getComputedStyle(document.body).color)
        const muted = await page.evaluate(() => {
          const probe = document.createElement('span')
          probe.style.color = 'var(--color-muted)'
          document.body.append(probe)
          const resolved = getComputedStyle(probe).color
          probe.remove()

          return resolved
        })
        expect(failing[0]).not.toBe(failing[1])
        for (const found of [await colour(heading), await colour(code)]) {
          expect(failing).not.toContain(found)
        }
        // The page sets the heading and the code of this refusal in its muted ink: the muted ink is not the body's, and
        // both are in it.
        expect(muted).not.toBe(ink)
        expect(await colour(heading)).toBe(muted)
        expect(await colour(code)).toBe(muted)
      },
    },
  ],
  [
    'the page of a run a webhook asked for',
    async (page) => {
      await opened(page, hooked)
      await expect(page.getByText('No text was asked.')).toBeVisible()
    },
    {
      title: 'a run a webhook asked for shows what was sent whole, and says nothing of a token',
      says: async (page) => {
        await expect(page.getByText('No text was asked.')).toBeVisible()
        const body = page.locator('body')
        await expect(body).toContainText('event')
        await expect(body).toContainText('order.paid')
        await expect(body).toContainText('order')
        await expect(body).toContainText('1042')
        await expect(body).not.toContainText(/Bearer|token|Authorization/i)
      },
    },
  ],
  [
    'the page of a run past its minutes',
    async (page) => {
      await opened(page, lapsed)
      await expect(page.getByRole('heading', { name: 'Expired', exact: true })).toBeVisible()
    },
  ],
  [
    'the page of a waiting run with its asked line',
    async (page) => {
      await opened(page, waits)
      await expect(page.getByText(waitingWords())).toBeVisible()
    },
  ],
  [
    'the runs list with an expired run',
    async (page) => {
      await listedWithExpired(page)
      await page.goto('/plexus/runs')
      await expect(page.getByRole('region', { name: 'The runs' }).getByText('Expired', { exact: true }).filter({ visible: true }).first()).toBeVisible()
    },
    {
      title: 'the runs list says Expired of a run past its minutes and of one closed as expired, and Queued of one that waits',
      says: async (page) => {
        const rows = page.getByRole('region', { name: 'The runs' }).getByRole('row')
        for (const row of [rows.nth(1), rows.nth(2)]) {
          await expect(row.getByText('Expired', { exact: true })).toBeVisible()
          await expect(row.getByText('expired', { exact: true })).toHaveCount(0)
          await expect(row.getByText('none', { exact: true })).toBeVisible()
        }
        await expect(rows.nth(3).getByText('Queued', { exact: true })).toBeVisible()
        await expect(rows.nth(3).getByText('Expired', { exact: true })).toHaveCount(0)
      },
    },
  ],
  [
    "a flow's card",
    async (page) => {
      await flowsListed(page)
      await page.goto(flowsWith('Decide, then act'))
      await expect(articleNamed(page, 'Decide, then act').getByText('2 runs, none failed')).toBeVisible()
    },
    {
      title: "a flow's card counts a waiting run and a refusal among its runs, none of them failed",
      says: async (page) => {
        await expect(articleNamed(page, 'Decide, then act').getByText('2 runs, none failed')).toBeVisible()
      },
    },
  ],
]

// One test a page: opened at 375 px first, so that no check runs on a page resized down from a wide load; then at the wide
// size, what the page says, and the scan.
for (const [name, open, said] of pages) {
  test(`${name} does not scroll sideways at 375 px, ${said ? 'says its words ' : ''}and passes the accessibility scan`, async ({ page }) => {
    const wide = page.viewportSize()!

    await test.step(`${name} does not scroll sideways at 375 px`, async () => {
      await page.setViewportSize({ width: 375, height: 812 })
      await open(page)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
    })

    await page.setViewportSize(wide)

    if (said) {
      await test.step(said.title, async () => {
        await said.says(page)
      })
    }

    await test.step(`${name} passes the accessibility scan`, async () => {
      await scan(page)
    })
  })
}

test("a flow's card says how many runs a schedule, a webhook, a record, an event, a flow's end, a call from a flow, a mail or an outside agent asked for did not end well, one and several", async ({ page }) => {
  // Fails without: the sign's paragraph in Flows.vue (:191-197).
  await flowsUnwell(page, { decide: 3, cased: 1 })
  await page.goto(EVERY_FLOW)

  await expect(articleNamed(page, 'Decide, then act').getByText(three, { exact: true })).toBeVisible()
  await expect(articleNamed(page, 'Cased').getByText(one, { exact: true })).toBeVisible()
  await expect(articleNamed(page, 'Decide, then act').getByRole('link', { name: 'Show these runs of Decide, then act', exact: true })).toHaveText('Show these runs')
  await expect(page.getByText(/did not end well\.$/)).toHaveCount(2)
})

test("a flow's card with none says nothing of them", async ({ page }) => {
  // Fails without: the `flow.unattended_unwell > 0` condition of the sign in Flows.vue (:191).
  await flowsUnwell(page, {})
  await page.goto(EVERY_FLOW)

  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  await expect(page.getByText(/did not end well/)).toHaveCount(0)
  await expect(page.getByRole('link', { name: /^Show these runs/ })).toHaveCount(0)
})

test('"Show these runs" opens the runs list narrowed to them, and the form shows what the address carries', async ({ page }) => {
  // Fails without: the two new options of Runs.vue (:166, :178; the selects cannot show a value they do not offer).
  await flowsUnwell(page, { decide: 3 })
  await page.goto(flowsWith('Decide, then act'))
  const asked = page.waitForResponse((response) => response.url().includes('/plexus/api/runs?') && response.url().includes('status=unwell'))
  await page.getByRole('link', { name: 'Show these runs of Decide, then act' }).click()

  await expect(page).toHaveURL(/\/plexus\/runs\?flow=decide&triggered_by=unattended&status=unwell&from=2026-12-02$/)
  expect((await asked).status()).toBe(200)
  await expect(page.getByRole('combobox', { name: 'Flow', exact: true })).toHaveValue('decide')
  await expect(page.getByLabel('Status')).toHaveValue('unwell')
  await expect(page.getByLabel('Triggered by')).toHaveValue('unattended')
  await expect(page.getByLabel('From (UTC)')).toHaveValue('2026-12-02')
  await expect(page.getByText(/must be/)).toHaveCount(0)
  // The runs list reads the flows too, through the changed route: it is let go of, so that no test ends with a read in flight.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

// 768 and 1024 px are not run: Flows has only `max-sm` rules (the sign's link, 640 px) and the runs page lists no run here, whose rows or table would differ, so 768 and 1024 px are 1280 px: the cards are one to a row below 1460 px of frame and their three terms stand in a row from about 730 px.
for (const width of [375, 1280, 1920, 2560]) {
  test(`the sign stays inside its card, passes the accessibility scan and does not scroll sideways at ${width} px`, async ({ page }) => {
    // Fails without: the sign's paragraph in Flows.vue (:192-197); below sm, `max-sm:min-h-11` on its link (:199; the link is 20 px tall without it).
    // A pin for wrapping: the sign's words break at spaces at every width tried, so `[overflow-wrap:anywhere]` and `min-w-0` are not what holds it.
    await page.setViewportSize({ width, height: 900 })
    await flowsUnwell(page, { decide: 1000 })
    await page.goto(flowsWith('Decide, then act'))
    const card = articleNamed(page, 'Decide, then act')
    const sign = card.getByText('Since 2 Dec 2026, 1,000 runs asked for by a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent did not end well.', { exact: true })
    await expect(sign).toBeVisible()

    const outer = (await card.boundingBox())!
    const inner = (await sign.boundingBox())!
    expect(inner.x).toBeGreaterThanOrEqual(outer.x)
    expect(inner.x + inner.width).toBeLessThanOrEqual(outer.x + outer.width)
    const link = (await card.getByRole('link', { name: 'Show these runs of Decide, then act' }).boundingBox())!
    if (width < 640) {
      expect(link.height).toBeGreaterThanOrEqual(44)
    } else {
      expect(link.height).toBeLessThan(44)
    }
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test(`the runs list as "Show these runs" opens it passes the accessibility scan and does not scroll sideways at ${width} px`, async ({ page }) => {
    // A pin: the runs page with the two new options chosen holds as the runs page does. The scan waits for the flows list, whose arrival renames the chosen option.
    await page.setViewportSize({ width, height: 900 })
    await page.goto('/plexus/runs?flow=decide&triggered_by=unattended&status=unwell&from=2026-12-02')
    await expect(page.getByLabel('Status')).toHaveValue('unwell')
    await expect(page.getByRole('combobox', { name: 'Flow', exact: true }).locator('option:checked')).toHaveText('Decide, then act')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
}
