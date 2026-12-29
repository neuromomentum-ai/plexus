import { expect, test, type APIRequestContext, type Page } from '@playwright/test'
import { newestRun } from './api'
import { NAME } from './demo'
import { ALL_WIDTHS, atEveryWidth, button, changed, dialogNamed, hold, personBox, PLAYED } from './page'

// Runs that go on, over the demo's seeded flows `weekly-report`, `supplier-digest` and `newsletter`
// (workbench/database/seeders/DemoSeeder.php, `wentOn`), none active. The reading tests stand first: the two after them
// send runs on and stop one, on the demo's queue, so they need a demo that is fresh: `make ui-e2e` starts one.
test.use({ extraHTTPHeaders: NAME })

interface Listed {
  id: number
  status: string
  go_on: { can: boolean } | null
}

const listed = async (api: APIRequestContext, flow: string): Promise<Listed[]> => ((await (await api.get(`/plexus/api/runs?flow=${flow}`)).json()) as { runs: Listed[] }).runs

/** The runs of `weekly-report`: one that can go on, one that went on and ended well, one with no kept state. */
async function reports(api: APIRequestContext): Promise<{ can: Listed; went: Listed; before: Listed }> {
  const [can, went, before] = await listed(api, 'weekly-report')

  return { can: can!, went: went!, before: before! }
}

const dates = (page: Page) => page.getByText(/^Failed .+\. Went on .+\. Done .+\.$/)

// Fails without: the button and the line that says what a press does, kept inside a window of any width.
test('a run that can go on, at every width', async ({ page }) => {
  await page.goto(`/plexus/runs/${(await reports(page.request)).can.id}`)
  const line = page.getByText('Go on plays this run on from the step write_report, with version 1.', { exact: true })
  await expect(line).toBeVisible()

  await atEveryWidth(page, 'a run that can go on', {
    widths: ALL_WIDTHS,
    also: async () => {
      await expect(button(page, 'Go on')).toBeEnabled()
      await expect(line).toBeVisible()
    },
  })
})

// Fails without: the button that is off and the reason beside it, kept inside a window of any width.
test('a run that cannot go on, at every width', async ({ page }) => {
  await page.goto(`/plexus/runs/${(await reports(page.request)).before.id}`)
  const reason = page.getByText('This run failed before Plexus kept the state of a failed run, so it cannot go on. Run the flow again.', { exact: true })
  await expect(reason).toBeVisible()

  await atEveryWidth(page, 'a run that cannot go on', {
    widths: ALL_WIDTHS,
    also: async () => {
      await expect(button(page, 'Go on')).toBeDisabled()
      await expect(reason).toBeVisible()
    },
  })
})

// Fails without: the dates of a run that went on, and the divider of its steps, kept inside a window of any width.
test('a run that went on, at every width', async ({ page }) => {
  await page.goto(`/plexus/runs/${(await reports(page.request)).went.id}`)
  await expect(dates(page)).toBeVisible()

  await atEveryWidth(page, 'a run that went on', {
    widths: ALL_WIDTHS,
    also: async () => {
      await expect(dates(page)).toBeVisible()
      await expect(page.getByText(/^Went on \d+ \w+ \d\d:\d\d$/).filter({ visible: true })).toHaveCount(1)
      await expect(button(page, 'Go on')).toHaveCount(0)
    },
  })
})

// Fails without: the boxes, the bar and the question of several runs, in the table and in the list of rows.
test('the list with three runs chosen and with the question open, at every width', async ({ page }) => {
  const ids = [
    (await reports(page.request)).can.id,
    await newestRun(page.request, 'flow=supplier-digest'),
    await newestRun(page.request, 'flow=newsletter'),
  ]
  await page.goto('/plexus/runs')

  for (const id of ids) {
    await page.getByRole('checkbox', { name: `Choose run ${id}`, exact: true }).check()
  }

  const barShown = async () => {
    await expect(page.getByText('3 chosen', { exact: true })).toBeVisible()
    await expect(button(page, 'Go on')).toBeVisible()
  }
  await barShown()
  await atEveryWidth(page, 'three runs chosen', { widths: ALL_WIDTHS, also: barShown })

  await button(page, 'Go on').click()
  const question = dialogNamed(page, 'Go on with 3 runs?')
  await expect(question).toBeVisible()
  await atEveryWidth(page, 'the question', { widths: ALL_WIDTHS, also: async () => expect(question).toBeVisible() })
  await question.getByRole('button', { name: 'Cancel', exact: true }).click()
})

// Fails without: the press handed to the queue, the run played on by the worker, and its page reading it to its end.
test('a failed run goes on: Queued, then Done under the divider', async ({ page }) => {
  const { id } = (await reports(page.request)).can
  await page.goto(`/plexus/runs/${id}`)
  await expect(button(page, 'Go on')).toBeVisible()

  // The worker may take the run before the press is answered. So that Queued is seen whichever way that goes, the real
  // answer is said to be queued and the reads of the run are held until it has been.
  const letGo = await hold(page, new RegExp(`/plexus/api/runs/${id}$`))
  await page.route(`**/plexus/api/runs/${id}/go-on`, (route) =>
    changed<{ run: { status: string } }>(route, (body) => {
      body.run.status = 'queued'
    }),
  )
  const pressed = page.waitForResponse(`**/plexus/api/runs/${id}/go-on`)
  await button(page, 'Go on').click()
  expect((await pressed).ok()).toBe(true)
  await expect(page.getByText('Queued', { exact: true }).first()).toBeVisible()
  letGo()

  await expect(page.getByText('Done', { exact: true }).first()).toBeVisible(PLAYED)
  await expect(page.getByText(/^Went on \d+ \w+ \d\d:\d\d$/).filter({ visible: true })).toHaveCount(1)
  await expect(dates(page)).toBeVisible()
})

// Fails without: a stopped run put back to wait by the press, also one stopped from its own page a moment before.
test('a stopped run goes back to wait, is stopped, and goes back again', async ({ page }) => {
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=newsletter')}`)
  const waits = async () => expect(personBox(page).getByRole('heading', { name: 'Send this newsletter?' })).toBeVisible()

  await button(page, 'Go on').click()
  await waits()

  await button(page, 'Stop this run').click()
  await button(page, 'Stop the run').click()
  await expect(page.getByRole('heading', { name: 'Failed: stopped', exact: true })).toBeVisible()

  await button(page, 'Go on').click()
  await waits()
  await expect(page.getByText('Waiting', { exact: true }).first()).toBeVisible()

  // Stopped again: the demo is shared, and a run that waits shows in every page's head.
  await button(page, 'Stop this run').click()
  await button(page, 'Stop the run').click()
  await expect(page.getByRole('heading', { name: 'Failed: stopped', exact: true })).toBeVisible()
})
