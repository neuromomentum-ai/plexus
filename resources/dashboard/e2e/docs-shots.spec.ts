import { expect, test, type Page } from '@playwright/test'

// The pictures of the documentation (docs/images/), taken from the seeded demo (workbench/database/seeders/DemoSeeder.php).
// The viewport is 1440 x 900; run.png is the whole page, taller than that, and schedules.png is the clip of one box.
// It is not part of `make ui-e2e`: the project `docs-shots` of playwright.config.ts exists only when DOCS_SHOTS is set,
// which `make docs-shots` does. It writes no row of the demo: the pages are only read, but the canvas sends a layout save
// of its own when it is opened ("Layout saved."), which is the one write a picture can make. Two pictures, flows.png and
// evaluation.png, print the time the demo was seeded, so they differ from one demo to the next: take all seven in one run,
// so that their times agree. Animations are disabled, and every picture waits for a heading of its page, then for the
// network to be idle, before it is taken. The pictures are re-taken by hand when the dashboard changes.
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

// The front page's picture, a version of the flow `decide` (a trigger, an agent, a condition and more) on its canvas,
// and Getting started's, the page of a run with its steps.
test.describe('the canvas, at two pixels to one', () => {
  // At fit view the canvas is drawn at about 63%, so at one pixel to a CSS pixel its labels are about 8 px high and its
  // type labels faint. Two pixels to one keep the same layout and make them sharp; the picture stays under 300 KB.
  test.use({ deviceScaleFactor: 2 })

  test('canvas.png', async ({ page }) => {
    // The drawing alone is taken, so that GitHub shows it at its own width and not scaled down with the page around it;
    // the whole graph is in it (at 100% its ends are cut), with the node `decide` selected: the trigger's inspector would
    // show an empty box and a button that deletes.
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(page.locator('.vue-flow__node').first()).toBeVisible()
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    await page.locator('.vue-flow__node[data-id="decide"]').click()
    await page.waitForLoadState('networkidle')
    await page.getByLabel('The drawing', { exact: true }).screenshot({ path: `${DIR}/canvas.png`, animations: 'disabled', caret: 'hide' })
  })
})

// A run of the flow `assistant` that no evaluation played: a chat that was answered normally, in three steps, the trigger's first. The whole page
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

// The demo has no flow whose active version is started by a schedule, so the answer about `decide` is made one with an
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

test('settings.png', async ({ page }) => {
  await shoot(page, '/plexus/settings', 'Settings', 'settings.png')
})
