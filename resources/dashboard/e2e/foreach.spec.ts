import { expect, test, type APIRequestContext, type Page } from '@playwright/test'
import { added, checkAnswered, chooseByRowOrFitted, drawnAndKnown, leadsTo, openConnections, saveButton } from './canvas'
import { ALL_WIDTHS, atEveryWidth, panelOf, regionOf, routeMapOf, scan, sidewaysOfPanel } from './page'

// The step For each over the demo's seeded flow `morning-stories` (workbench/database/seeders/DemoSeeder.php, `looped`),
// on the `values` project's own demo: the second test saves version 3 of the flow. Of its three runs, item 7 of 12
// failed in each. No model is called and no run is started.
test.use({ viewport: { width: 1920, height: 1080 } })

const FLOW = '/plexus/flows/morning-stories/versions'

async function opened(page: Page, version: number, id: string): Promise<void> {
  await page.goto(`${FLOW}/${version}`)
  await drawnAndKnown(page)
  await chooseByRowOrFitted(page, id)
}

/** The choice of a value under this label. */
const choiceOf = (page: Page, label: string) => panelOf(page).getByRole('button', { name: new RegExp(`^${label}`) })

/** The values of one step in the open list. */
const valuesOf = (page: Page, heading: string) => page.getByRole('listbox', { name: heading, exact: true })

/** The runs of the flow: one that skipped item 7, one that failed in it, one that failed in it and went on. */
async function runs(api: APIRequestContext): Promise<{ skipped: number; failed: number; went: number }> {
  const { runs } = (await (await api.get('/plexus/api/runs?flow=morning-stories')).json()) as { runs: { id: number }[] }
  const [skipped, failed, went] = runs.map((run) => run.id)

  return { skipped: skipped!, failed: failed!, went: went! }
}

const stepsOf = (page: Page) => regionOf(page, 'Steps of this run')
const headOf = (page: Page, item: number) => stepsOf(page).getByRole('button', { name: new RegExp(`^Item ${item} of 12\\b`) })
const rowOfStep = (page: Page, sequence: number) => stepsOf(page).getByRole('cell', { name: String(sequence), exact: true })

// Fails without: a field of the step's form wider than the panel at some width.
test("the step's form, at every width", async ({ page }) => {
  // A load of the page and a scan of its canvas at each width.
  test.slow()

  for (const width of ALL_WIDTHS) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await opened(page, 2, 'each_item')
      await expect(panelOf(page).getByLabel('When an item fails', { exact: true }).locator('option:checked')).toHaveText('Skip the item and go on')
      expect(await sidewaysOfPanel(page), `the panel at ${width} px`).toEqual({ panel: 0, page: 0 })
      await scan(page)
    })
  }
})

// Fails without: a loop made by hand that is refused, or whose list, value or way back the saved version loses.
test('a step added, given its list and what each item gives, and led back to, is saved', async ({ page }) => {
  await opened(page, 1, 'reshape')
  await added(page, 'For each', 'foreach')
  await openConnections(page)
  await leadsTo(page, 'each').selectOption({ label: 'publish' })
  await chooseByRowOrFitted(page, 'reshape')
  await openConnections(page)
  await leadsTo(page, 'out').selectOption({ label: 'foreach' })
  await chooseByRowOrFitted(page, 'publish')
  await openConnections(page)
  await leadsTo(page, 'out').selectOption({ label: 'foreach' })

  await chooseByRowOrFitted(page, 'foreach')
  await choiceOf(page, 'The list').click()
  await valuesOf(page, 'reshape, a transform').getByRole('option', { name: /translations/ }).click()
  await choiceOf(page, 'Each item gives').click()
  await valuesOf(page, 'publish, a tool').getByRole('option', { name: /result/ }).click()
  await checkAnswered(page)

  await saveButton(page, 3).click()
  await expect(page).toHaveURL(new RegExp(`${FLOW}/3$`))
  await opened(page, 3, 'foreach')
  await expect(choiceOf(page, 'The list')).toContainText('reshape › translations')
  await expect(choiceOf(page, 'Each item gives')).toContainText('publish › result')
  await expect(leadsTo(page, 'each').locator('option:checked')).toHaveText('publish')
  await chooseByRowOrFitted(page, 'publish')
  await expect(leadsTo(page, 'out').locator('option:checked')).toHaveText('foreach')
})

// Fails without: a run's rows grouped by item, item 7 open, or what its head and the map say of it, at any width.
for (const { of, does, head, map } of [
  { of: 'skipped', does: 'skipped', head: 'skipped: the step summarize failed (the model\'s provider)', map: '12 of 12, 1 skipped' },
  { of: 'failed', does: 'failed in', head: 'the step summarize failed (the model\'s provider)', map: 'item 7 of 12' },
  { of: 'went', does: 'went on in', head: '4 steps', map: '12 of 12' },
] as const) {
  test(`the page of the run that ${does} item 7 folds and unfolds its items, at every width`, async ({ page }) => {
    await page.goto(`/plexus/runs/${(await runs(page.request))[of]}`)
    await expect(headOf(page, 7)).toContainText(head)
    await expect(routeMapOf(page).getByText(map, { exact: true })).toBeVisible()

    // Item 1 is closed when the page opens: it did not fail.
    await expect(headOf(page, 1)).toHaveAttribute('aria-expanded', 'false')
    await headOf(page, 1).click()
    await expect(rowOfStep(page, 4)).toBeVisible()

    await atEveryWidth(page, 'an item open', { widths: ALL_WIDTHS, also: async () => expect(headOf(page, 1)).toHaveAttribute('aria-expanded', 'true') })

    await headOf(page, 1).click()
    await expect(rowOfStep(page, 4)).toHaveCount(0)
  })
}
