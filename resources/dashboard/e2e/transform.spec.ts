import { expect, test, type Page } from '@playwright/test'
import { chooseByRowOrFitted, drawnAndKnown, rowOf, saveButton } from './canvas'
import { ALL_WIDTHS, panelGroupOf, panelOf, PLAYED, scan, sidewaysOfPanel } from './page'

// The step Transform over the demo's seeded flow `news-digest` (workbench/database/seeders/DemoSeeder.php,
// `transformed`), on the `values` project's own demo: the second test saves version 2 of the flow and the third plays a
// run of its active version 1, which lists of versions and runs would show beside every other. No model is called.
test.use({ viewport: { width: 1920, height: 1080 } })

const FLOW = '/plexus/flows/news-digest/versions'
const rowNamed = (page: Page, name: string) => panelGroupOf(page, name)
const namesOf = (page: Page) => panelGroupOf(page, 'Values').getByLabel('Name', { exact: true })
const written = (page: Page) =>
  namesOf(page).evaluateAll((boxes) => boxes.map((box) => (box as HTMLInputElement).value))

async function opened(page: Page, version: number): Promise<void> {
  await page.goto(`${FLOW}/${version}`)
  await drawnAndKnown(page)
  await chooseByRowOrFitted(page, 'reshape')
  await expect(panelGroupOf(page, 'Values')).toBeVisible()
}

// Fails without: a row of the step's form, or its chain of actions, wider than the panel at some width.
test("the step's values, at every width", async ({ page }) => {
  // A load of the page and a scan of its canvas at each width.
  test.slow()

  for (const width of ALL_WIDTHS) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await opened(page, 1)
      if (width === 375) {
        await expect(rowOf(page, 'reshape')).toBeVisible()
      }
      await expect(rowNamed(page, 'titles').getByText('Gives a list of texts.', { exact: true })).toBeVisible()
      expect(await sidewaysOfPanel(page), `the panel at ${width} px`).toEqual({ panel: 0, page: 0 })
      await scan(page)
    })
  }
})

// Fails without: a value added in the form that the saved version loses, or rows that come back in another order.
test('a value added with two actions is saved, and the rows come back in their order', async ({ page }) => {
  await opened(page, 1)
  await panelOf(page).getByRole('button', { name: 'Add a value', exact: true }).click()
  await expect(namesOf(page)).toHaveCount(5)
  await namesOf(page).last().fill('links')

  const row = rowNamed(page, 'links')
  await row.getByRole('button', { name: /Choose a value/ }).click()
  const given = page.getByRole('listbox', { name: 'What this run is given', exact: true })
  await given.getByRole('option', { name: /stories/ }).click()
  await row.getByRole('button', { name: 'Add an action', exact: true }).click()
  await row.getByRole('button', { name: 'Add an action', exact: true }).click()

  const actions = row.getByRole('combobox', { name: 'Action', exact: true })
  await expect(actions).toHaveCount(2)
  await expect(actions.first()).toHaveValue('take')
  await expect(actions.last()).toHaveValue('first')
  await expect(row.getByRole('combobox', { name: 'Field', exact: true })).toHaveValue('title')
  await expect(row.getByText('Gives a list of texts.', { exact: true })).toBeVisible()

  await saveButton(page, 2).click()
  await expect(page).toHaveURL(new RegExp(`${FLOW}/2$`))
  await opened(page, 2)
  await expect.poll(() => written(page)).toEqual(['titles', 'count', 'headline', 'language', 'links'])
  const kept = rowNamed(page, 'links')
  await expect(kept.getByRole('combobox', { name: 'Action', exact: true }).locator('option:checked'))
    .toHaveText(['Take one field of each item', 'Keep the first'])
  await expect(kept.getByText('Gives a list of texts.', { exact: true })).toBeVisible()
})

// Fails without: a run started by hand that fails in the step, or a run's page that does not show what the step gave.
test('a run started by hand ends done, and its step shows the shaped values', async ({ page }) => {
  // The form is filled and the run then waits for the queue's worker.
  test.slow()
  await page.goto(FLOW)
  await page.getByRole('button', { name: 'Run now', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Run news-digest now' })
  await dialog.getByRole('button', { name: 'Add an item to stories', exact: true }).click()
  const story = dialog.getByRole('group', { name: 'Item 1', exact: true })
  await story.getByRole('textbox', { name: /^title/ }).fill('Night market returns')
  await story.getByRole('textbox', { name: /^url/ }).fill('https://news.example/market')
  const tags = dialog.getByRole('group', { name: 'tags', exact: true })
  await tags.getByRole('button', { name: 'Add a value', exact: true }).click()
  await tags.getByRole('textbox').fill('city')
  await dialog.getByRole('textbox', { name: /^day/ }).fill('30 December')
  await dialog.getByRole('button', { name: 'Run now', exact: true }).click()

  await expect(page).toHaveURL(/\/plexus\/runs\/\d+$/)
  const facts = page.getByText('News digest, version 1', { exact: true }).locator('..')
  await expect(facts.getByText('Done', { exact: true })).toBeVisible(PLAYED)
  const steps = page.getByRole('region', { name: 'Steps of this run' })
  await steps.getByRole('row').filter({ hasText: 'reshape' }).getByRole('button').click()
  const step = page.getByRole('region', { name: /^Step 2, reshape/ })
  await step.getByRole('radio', { name: 'JSON' }).first().click()
  // What the step read holds the stories as groups, so only what it gave can read so.
  await expect(step).toContainText('"titles": [ "Night market returns" ]')
  await expect(step).toContainText('"headline": "Top news of 30 December"')
  await expect(step).toContainText('"count": 1')
  await expect(step).toContainText('"language": "lt"')
})
