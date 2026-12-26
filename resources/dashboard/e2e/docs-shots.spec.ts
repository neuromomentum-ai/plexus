import { expect, test, type Page } from '@playwright/test'
import { newestRun } from './api'
import { regionOf } from './page'

// The pictures of the documentation (docs/images/), taken from the seeded demo (workbench/database/seeders/DemoSeeder.php),
// but for run-called.png, whose run only `demo-subflow` has: playwright.config.ts gives it a project of its own.
// The viewport is 1440 x 900; run.png is the whole page, taller than that, waiting.png ends under the box it shows, and
// schedules.png and run-chain.png are each the clip of one box. run-called.png is a part of a page 1280 px wide.
// This file is not part of `make ui-e2e`: its projects in playwright.config.ts exist only when DOCS_SHOTS
// is set, which `make docs-shots` does. It writes no row of the demo: the pages are only read. The front page's
// banner.png is drawn by hand and not taken here. Two pictures, flows.png and evaluation.png, print the time the demo
// was seeded, so they differ from one demo to the next: take them all in one run, so that their times agree.
// Animations are disabled, and every picture waits for a heading or a line of its page, then for the network to be
// idle, before it is taken. The pictures are re-taken by hand when the dashboard changes.
// Relative on purpose: tsconfig has no node types, so no node:path here. Playwright resolves a relative `path` against the
// process's working directory, which is resources/dashboard (/package/resources/dashboard in the browser service, and in CI).
const DIR = '../../docs/images'

test.use({ viewport: { width: 1440, height: 900 } })

async function shoot(page: Page, url: string, heading: string | RegExp, file: string, level = 1) {
  await page.goto(url)
  await expect(page.getByRole('heading', { name: heading, level }).first()).toBeVisible()
  await page.waitForLoadState('networkidle')
  await page.screenshot({ path: `${DIR}/${file}`, animations: 'disabled', caret: 'hide' })
}

// The front page's and Getting started's: a run of the flow `assistant` that no evaluation played: a chat that was answered normally, in three steps, the trigger's first. The whole page
// is taken, so that the steps' table is in the picture.
test('run.png', async ({ page }) => {
  await page.goto('/plexus/runs')
  const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: /^Can you show me an example\?/ }) }).first()
  await row.getByRole('link', { name: /^Run \d+$/ }).click()
  await expect(page).toHaveURL(/\/plexus\/runs\/\d+$/)
  await expect(page.getByRole('heading', { name: 'Step 2, reply' })).toBeVisible()
  await page.waitForLoadState('networkidle')
  await page.screenshot({ path: `${DIR}/run.png`, animations: 'disabled', caret: 'hide', fullPage: true })
})

// The guides' pictures.
test('flows.png', async ({ page }) => {
  await shoot(page, '/plexus/flows', 'Flows', 'flows.png')
})

test('evaluation.png', async ({ page }) => {
  await shoot(page, '/plexus/evaluations/1', 'Evaluation 1', 'evaluation.png')
})

test('fences.png', async ({ page }) => {
  await shoot(page, '/plexus/flows/fenced/fences', /fences/i, 'fences.png')
})

// The version of `decide` is started by a chat and none is active, so the answer about it is made one with an
// active version started by a schedule and two times, as schedules-writing.spec.ts makes it; nothing is written.
test('schedules.png', async ({ page }) => {
  const time = (name: string, cron: string, words: string, input: object, on: boolean, next: string | null) => ({
    name, cron, timezone: 'Europe/Vilnius', input, on, words, last: null, next, fault: null,
  })
  await page.route(/\/plexus\/api\/flows\/decide$/, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { flow: { active_version: unknown }; trigger: unknown; run_now: unknown }
    body.trigger = {
      kind: 'trigger.schedule',
      schedules: [
        time('monday-morning', '0 8 * * 1', 'Every Monday at 08:00', { text: "Summarise last week's conversations." }, true, '2026-12-14T08:00:00+02:00'),
        time('month-end', '0 7 1 * *', 'On day 1 of every month at 07:00', {}, false, null),
      ],
      hooks: { address: null, off: 'No address answers on this host.', tokens: [] },
      asleep: [],
      queue: null,
      stamp: 'a'.repeat(64),
    }
    body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 1 }
    body.run_now = null
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto('/plexus/flows/decide/versions')
  const box = page.getByRole('region', { name: 'How this flow is started: by a schedule' })
  await expect(box.getByText('monday-morning')).toBeVisible()
  await page.waitForLoadState('networkidle')
  await box.screenshot({ path: `${DIR}/schedules.png`, animations: 'disabled', caret: 'hide' })
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

// The demo's scheduler last ran twelve minutes before the seed and started no time, so the answer about the times is
// made one of a scheduler that ran forty seconds ago, with fixed times and two last runs, each by its flow and its
// time's name; nothing is written.
test('schedules-page.png', async ({ page }) => {
  const last = (id: number, at: string, cost: string) => ({ id, status: 'done', failure: null, expired: false, at, cost_usd: cost, called_model: true })
  const shown: Record<string, { next: string | null; last: object | null }> = {
    'request-sorter/poll': { next: '2026-12-12T18:00:00+00:00', last: last(2064, '2026-12-12T17:45:00+00:00', '0.01') },
    'daily-news/morning': { next: '2026-12-13T07:00:00+02:00', last: last(2061, '2026-12-12T07:00:00+02:00', '0.06') },
  }

  // The age on the page is counted on by the browser's clock: one that stands still keeps it at forty seconds.
  await page.clock.setFixedTime(new Date('2026-12-12T17:48:40Z'))
  await page.route('**/plexus/api/schedules', async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { scheduler: object; flows: { slug: string; schedules: { name: string }[] }[] }
    body.scheduler = { known: true, ran_at: '2026-12-12T17:48:00+00:00', now: '2026-12-12T17:48:40+00:00' }
    body.flows.forEach((flow) => flow.schedules.forEach((time) => Object.assign(time, { missed: null, next: null, last: null }, shown[`${flow.slug}/${time.name}`])))
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto('/plexus/schedules')
  await expect(page.getByText('The scheduler ran 40 seconds ago.', { exact: true })).toBeVisible()
  await expect(page.getByText('6 times in 5 flows: 2 on, 1 off, 3 asleep.', { exact: true })).toBeVisible()
  await page.waitForLoadState('networkidle')
  await page.screenshot({ path: `${DIR}/schedules-page.png`, animations: 'disabled', caret: 'hide' })
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

// The runs the demo's triggers asked for are as old as its seed, so the answer is given fixed ones and a fuller day; nothing
// is written.
test('triggers-page.png', async ({ page }) => {
  const last = (id: number, at: string, cost: string) => ({ id, status: 'done', failure: null, expired: false, at, cost_usd: cost, called_model: true })
  const shown: Record<string, { last: object; day: object }> = {
    'paid-order-thanks': { last: last(5131, '2026-12-13T10:42:00+00:00', '0.003'), day: { started: 38, refused: 2 } },
    'paid-thanks': { last: last(5120, '2026-12-13T09:15:00+00:00', '0.001'), day: { started: 12, refused: 0 } },
  }

  await page.route('**/plexus/api/triggers', async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { flows: { slug: string }[] }
    body.flows.forEach((flow) => Object.assign(flow, shown[flow.slug]))
    await route.fulfill({ response: answer, json: body })
  })
  await page.goto('/plexus/triggers')
  await expect(page.getByText('10 triggers: 5 on, 3 watching only, 2 off.', { exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Run 5131', exact: true })).toBeVisible()
  await page.waitForLoadState('networkidle')
  await page.screenshot({ path: `${DIR}/triggers-page.png`, animations: 'disabled', caret: 'hide', fullPage: true })
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

// The box of a run in the demo's chain of seven, wide enough for its bars in time.
test('run-chain.png', async ({ page }) => {
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=daily-digest')}`)
  const box = regionOf(page, 'Its chain')
  await expect(box.getByRole('listitem')).toHaveCount(7)
  await page.waitForLoadState('networkidle')
  await box.screenshot({ path: `${DIR}/run-chain.png`, animations: 'disabled', caret: 'hide' })
})

// The steps of a run that called a flow and the panel of the step that called it, whole: the run that began the chain of
// the newest called run that ended done.
test('run-called.png', async ({ page }) => {
  // Tall enough that the panel, which is no taller than the window, is whole.
  await page.setViewportSize({ width: 1280, height: 1300 })
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=customer-note&triggered_by=subflow&status=done')}`)
  await page.getByText(/^Started by Run \d+, which began its chain\.$/).getByRole('link').click()
  const steps = regionOf(page, 'Steps of this run')
  await steps.getByRole('button', { name: 'note', exact: true }).click()
  const step = regionOf(page, 'Step 2, note')
  await expect(step).toContainText('which ended done')
  await page.waitForLoadState('networkidle')

  const [left, right] = [(await steps.boundingBox())!, (await step.boundingBox())!]
  const { x, y } = await page.evaluate(() => ({ x: window.scrollX, y: window.scrollY }))
  const top = Math.min(left.y, right.y) + y - 16
  const bottom = Math.max(left.y + left.height, right.y + right.height) + y + 16
  await page.screenshot({ path: `${DIR}/run-called.png`, animations: 'disabled', caret: 'hide', fullPage: true, clip: { x: left.x + x - 16, y: top, width: right.x + right.width - left.x + 32, height: bottom - top } })
})

test('settings.png', async ({ page }) => {
  await shoot(page, '/plexus/settings', 'Settings', 'settings.png')
})

// The demo has no run that waits, so the first run listed is answered as one of `reviewed` whose first draft was sent back
// and whose second waits for a person, and the head as counting that one; nothing is written.
test('waiting.png', async ({ page }) => {
  const shown =
    'Runs can now wait for a person. Plexus 0.4.0 adds an approval node: a flow stops, shows what it drafted, and goes on when someone answers yes or no. A no sends the draft back with a note that says what should change.'
  const step = (sequence: number, node: string, type: string, port: string | null, duration: number | null, cost: string | null) => ({
    sequence, node_id: node, type, port, duration_ms: duration, cost_usd: cost, provider: null, model: null, input_tokens: 0, output_tokens: 0,
    cache_read_tokens: 0, cache_write_tokens: 0, input: null, output: null, error: null, failure: null, loaded_skills: [], turns: null, kept_skills: [], running_ms: null,
  })
  const asked = { node_id: 'review', kind: 'person', rounds: 3, question: 'Publish this?', shown }
  const open = {
    ...asked, id: 2, round: 2, step: 5, waiting_since: '2026-12-10T14:20:00Z', due_at: '2026-12-13T14:20:00Z',
    answer: null, note: null, answered_by: null, answered_at: null, resumed_at: null,
  }
  const sentBack = {
    ...asked, id: 1, round: 1, step: 3, waiting_since: '2026-12-10T07:00:41Z', due_at: '2026-12-13T07:00:41Z', answer: 'no',
    note: 'Shorter, and lead with what changed.', answered_by: 'editor@example.com', answered_at: '2026-12-10T14:19:41Z', resumed_at: '2026-12-10T14:19:42Z',
  }

  await page.clock.install({ time: new Date('2026-12-11T10:00:00Z') })
  const { id } = ((await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }).runs[0]!
  const { flow } = (await (await page.request.get('/plexus/api/flows/reviewed')).json()) as { flow: { active_version: { id: number; number: number; hash: string } } }
  const { id: version, number, hash } = flow.active_version
  const ofFlow = { slug: 'reviewed', name: 'Waiting news' }

  await page.route(`**/plexus/api/runs/${id}`, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { run: object; can: object }
    Object.assign(body.run, {
      status: 'waiting', failure: null, flow: ofFlow, version: { id: version, number, hash }, triggered_by: 'manual', caller: 'dashboard',
      input: { text: 'Write the news of the release.' }, asked: 'Write the news of the release.', output: null, answered: null, error: null, ended_at: null,
      finished_at: null, duration_ms: 41_200, cost_usd: '0.09', called_model: true, expired: false, expired_error: null, fixed: null, running_ms: null,
      abandoned: false, thread: null, thread_id: null, evaluation: null, late: null, waits: [sentBack, open],
      steps: [
        step(1, 'start', 'trigger.manual', 'out', 0, null),
        step(2, 'draft', 'tool', 'out', 19_720, '0.04'),
        step(3, 'review', 'approval', 'no', 2, null),
        step(4, 'draft', 'tool', 'out', 21_478, '0.05'),
        step(5, 'review', 'approval', null, null, null),
      ],
    })
    body.can = { approve: true }
    await route.fulfill({ response: answer, json: body })
  })
  const listed = { ...open, run_id: id, flow: ofFlow }
  await page.route('**/plexus/api/waits?kind=person', (route) =>
    route.fulfill({ json: { waits: [listed], newest: listed, page: 1, pages: 1, total: 1, can: { approve: true } } }),
  )

  await page.goto(`/plexus/runs/${id}`)
  const section = page.getByRole('region', { name: 'What was asked and what is waited for' })
  // The buttons rest for a second once they are drawn, and are grey until then.
  await expect(section.getByRole('button', { name: 'Yes', exact: true })).not.toHaveAttribute('aria-disabled', 'true')
  await expect(page.getByRole('link', { name: '1 run waits for a person' })).toBeVisible()
  await page.waitForLoadState('networkidle')
  const box = (await section.boundingBox())!
  await page.screenshot({ path: `${DIR}/waiting.png`, animations: 'disabled', caret: 'hide', clip: { x: 0, y: 0, width: 1440, height: Math.ceil(box.y + box.height) + 20 } })
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})
