import { expect, test, type Page } from '@playwright/test'
import { newestRun } from './api'
import { ALL_WIDTHS, atEveryWidth, button, field, groupOf, said, saveCase, sideways } from './page'

// A run saved as a case, over the done runs of the demo's flows `cased`, which has a case set, and `fenced`, which has
// none (workbench/database/seeders/DemoSeeder.php). The last test stores a case of `cased`, so it needs a demo that is
// fresh: `make ui-e2e` starts one.

const CASES = '/plexus/flows/cased/cases'

const press = (page: Page) => page.getByRole('link', { name: 'Save as a case', exact: true })
const textOf = (page: Page, example: string) => groupOf(page, example).getByRole('textbox', { name: 'Its text', exact: true })

/** Opens the newest run of `flow` and presses the button there; the run's id. */
async function pressed(page: Page, flow: string): Promise<number> {
  const id = await newestRun(page.request, `flow=${flow}`)
  await page.goto(`/plexus/runs/${id}`)
  await press(page).click()

  return id
}

// Fails without: the button on a run's page, at every width.
test('the button of a done run, at every width', async ({ page }) => {
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=cased')}`)
  const shown = async () => expect(press(page)).toBeInViewport({ ratio: 1 })
  await shown()

  await atEveryWidth(page, "a done run's page", { widths: ALL_WIDTHS, also: shown })
})

// Fails without: the set's form for a flow with no case set.
test("a run of a flow with no case set opens the set's form, its first case filled", async ({ page }) => {
  const id = await pressed(page, 'fenced')

  await expect(page).toHaveURL(new RegExp(`/plexus/flows/fenced/case-set\\?run=${id}$`))
  await expect(page.getByRole('note')).toContainText(new RegExp(`Its first case is filled from run ${id} of .+, version \\d+\\. Nothing is saved until you save runs, groups and judge\\.`))
  await expect(field(page, 'Turn 1')).toHaveValue('Hello?')
})

// Fails without: the form at a phone's width.
test('the form filled from a run has no sideways scroll on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await pressed(page, 'cased')
  await expect(field(page, 'Turn 1')).toHaveValue('What do you build?')

  await expect.poll(() => sideways(page)).toBeLessThanOrEqual(0)
})

// Fails without: the form filled from the run.
test('a run is saved as a case, its answer marked a bad example', async ({ page }) => {
  const id = await pressed(page, 'cased')

  await expect(page).toHaveURL(new RegExp(`${CASES}/new\\?run=${id}$`))
  await expect(page.getByRole('note')).toContainText(new RegExp(`Filled from run ${id} of .+, version 1\\. Nothing is saved until you save the case\\.`))
  await expect(field(page, 'Turn 1')).toHaveValue('What do you build?')
  const box = groupOf(page, `The answer of run ${id}`)
  await expect(box).toContainText('Hello.')

  await saveCase(page).click()
  await expect(page.getByRole('radiogroup', { name: `What the answer of run ${id} is`, exact: true })).toHaveAccessibleDescription(
    `Say whether the answer of run ${id} is a good or a bad example.`,
  )

  await page.getByRole('radio', { name: 'A bad example', exact: true }).click()
  await expect(textOf(page, 'Bad example 1')).toHaveValue('Hello.')
  await expect(box).toHaveCount(0)

  await field(page, 'Its id').fill('e2e-from-run')
  await button(page, 'Add a check').click()
  await groupOf(page, 'Check 1').getByRole('combobox', { name: 'Check', exact: true }).selectOption('contains_any')
  const phrases = groupOf(page, 'Check 1').getByRole('group', { name: 'Phrases', exact: true })
  await phrases.getByRole('button', { name: 'Add a phrase', exact: true }).click()
  await phrases.getByRole('textbox', { name: 'Phrases, value 1', exact: true }).fill('agent flows')
  await textOf(page, 'Good example 1').fill('We build agent flows for Laravel.')
  await saveCase(page).click()

  await expect(page).toHaveURL(new RegExp(`${CASES}$`))
  await expect(said(page, 'The case e2e-from-run is saved.')).toBeVisible()
  await expect(page.getByRole('table', { name: '5 cases' }).getByRole('link', { name: 'e2e-from-run', exact: true })).toBeVisible()
})
