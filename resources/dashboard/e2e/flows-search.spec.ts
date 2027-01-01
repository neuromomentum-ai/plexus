import { expect, test, type Page } from '@playwright/test'
import { articleNamed, box, flowsWith, scan, sideways } from './page'

// Searching Flows, against the demo's seeded database (workbench/database/seeders/DemoSeeder.php). Other files of this
// demo make flows meanwhile, all of them drafts, so no count here is a number of the seed's.

const fieldOf = (page: Page) => page.getByRole('searchbox', { name: 'Search by name or slug', exact: true })
const chosenOf = (page: Page) => page.getByRole('group', { name: 'Which flows are listed', exact: true })
const filterOf = (page: Page, words: RegExp) => chosenOf(page).getByRole('button', { name: words })
const listedOf = (page: Page) => page.getByRole('status').filter({ hasText: /^\d+ of [\d,]+ flows?$/ })
const cardsOf = (page: Page) => page.getByRole('article')
const namesOf = (page: Page) => cardsOf(page).getByRole('heading', { level: 2 })
const nextOf = (page: Page) => page.getByRole('button', { name: /^Show the next \d+$/ })
const addressOf = (page: Page, key: string) => new URL(page.url()).searchParams.get(key)

async function opened(page: Page, path = '/plexus/flows'): Promise<void> {
  await page.goto(path)
  await expect(fieldOf(page)).toBeVisible()
}

// Fails without: a search that looks past the twenty shown, and the address that keeps its text.
test('a text typed finds a flow past the twentieth, and the address keeps it', async ({ page }) => {
  await opened(page)
  await expect(cardsOf(page)).toHaveCount(20)
  await expect(articleNamed(page, 'Weekly report')).toHaveCount(0)

  await fieldOf(page).pressSequentially('weekly report')

  await expect(articleNamed(page, 'Weekly report')).toBeVisible()
  await expect(cardsOf(page)).toHaveCount(1)
  await expect(listedOf(page)).toHaveText(/^1 of [\d,]+ flows$/)
  await expect.poll(() => addressOf(page, 'q')).toBe('weekly report')
})

// Fails without: the field's own text, and Flows held in place while only its address changes.
test('keys typed fast are all in the field, and neither the focus nor the page moves', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 500 })
  await opened(page)
  await expect(cardsOf(page)).toHaveCount(20)
  await page.evaluate(() => window.scrollTo(0, 60))
  await fieldOf(page).focus()
  const scrolled = await page.evaluate(() => window.scrollY)
  expect(scrolled).toBeGreaterThan(0)

  // "e" is in enough names that the page stays longer than the window.
  await page.keyboard.type('e')
  await expect.poll(() => addressOf(page, 'q')).toBe('e')
  await expect(fieldOf(page)).toBeFocused()
  expect(await page.evaluate(() => window.scrollY)).toBe(scrolled)

  await fieldOf(page).clear()
  await page.keyboard.type('morning stories')

  await expect.poll(() => addressOf(page, 'q')).toBe('morning stories')
  await expect(fieldOf(page)).toHaveValue('morning stories')
  await expect(fieldOf(page)).toBeFocused()
  await expect(cardsOf(page)).toHaveCount(1)
})

// Fails without: the row's four buttons, each with its count, the chosen one alone pressed.
test('the four buttons say what they hold, and one is pressed at a time', async ({ page }) => {
  await opened(page)

  const buttons = chosenOf(page).getByRole('button')
  await expect(buttons).toHaveText([/^All [\d,]+$/, /^Active \d+$/, /^No active version \d+$/, /^With failed runs \d+$/])
  const [all, active, inactive] = (await buttons.allTextContents()).map((words) => Number(words.match(/[\d,]+/)![0].replace(',', '')))
  expect(active! + inactive!).toBe(all)
  await expect(listedOf(page)).toHaveText(`${all} of ${all} flows`)

  await filterOf(page, /^Active /).click()

  await expect(filterOf(page, /^Active /)).toHaveAttribute('aria-pressed', 'true')
  await expect(chosenOf(page).locator('[aria-pressed="true"]')).toHaveCount(1)
  await expect(listedOf(page)).toHaveText(new RegExp(`^${active} of ${all} flows$`))
  expect(addressOf(page, 'of')).toBe('active')
})

// Fails without: twenty more on a press, kept in the address, with the focus on the first of them.
test('"Show the next 20" adds twenty, keeps the count in the address and goes to the first of them', async ({ page }) => {
  await opened(page)
  await expect(cardsOf(page)).toHaveCount(20)

  await page.getByRole('button', { name: 'Show the next 20', exact: true }).click()

  await expect(cardsOf(page)).toHaveCount(40)
  expect(addressOf(page, 'rows')).toBe('40')
  await expect(namesOf(page).nth(20).getByRole('link')).toBeFocused()
})

// Fails without: the text, the button and the number of rows read back from the address.
test('Back from a flow shows the same text, the same button and the same rows', async ({ page }) => {
  // More than twenty active flows hold an "e", and fewer than forty.
  await opened(page, `${flowsWith('e')}&of=active`)
  await nextOf(page).click()
  await expect.poll(() => cardsOf(page).count()).toBeGreaterThan(20)
  const names = await namesOf(page).allTextContents()

  await cardsOf(page).last().getByRole('link', { name: 'Versions', exact: true }).click()
  await expect(page).toHaveURL(/\/versions$/)
  await page.goBack()

  await expect(fieldOf(page)).toHaveValue('e')
  await expect(filterOf(page, /^Active /)).toHaveAttribute('aria-pressed', 'true')
  await expect(namesOf(page)).toHaveText(names)
  expect(addressOf(page, 'rows')).toBe('40')
})

// Fails without: the sentence where nothing is found, and the button that empties the field.
test('a text nothing holds says so, and its button clears it', async ({ page }) => {
  await opened(page, `${flowsWith('no flow has this')}&of=active`)

  await expect(page.getByRole('status').filter({ hasText: 'None of these flows is named so.' })).toBeVisible()
  await expect(cardsOf(page)).toHaveCount(0)
  await scan(page)

  await page.getByRole('button', { name: 'Clear the search', exact: true }).click()

  await expect(fieldOf(page)).toHaveValue('')
  await expect(fieldOf(page)).toBeFocused()
  await expect(cardsOf(page)).toHaveCount(20)
  await expect(filterOf(page, /^Active /)).toHaveAttribute('aria-pressed', 'true')
})

// Fails without: the row that wraps, its first button beside the field and its count at the end.
test('at 375 px the row wraps with the first button beside the field, and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await opened(page, flowsWith('news'))
  await expect(articleNamed(page, 'Morning news')).toBeVisible()

  const field = await box(fieldOf(page))
  const all = await box(filterOf(page, /^All /))
  const failed = await box(filterOf(page, /^With failed runs /))
  const listed = await box(listedOf(page))
  expect(Math.abs(all.y + all.height / 2 - (field.y + field.height / 2))).toBeLessThanOrEqual(1)
  expect(field.width).toBeGreaterThan(200)
  expect((await box(filterOf(page, /^Active /))).y).toBeGreaterThanOrEqual(field.y + field.height)
  // The count stands at the right of the last line.
  expect(Math.abs(listed.y + listed.height / 2 - (failed.y + failed.height / 2))).toBeLessThanOrEqual(1)
  expect(listed.x).toBeGreaterThan(failed.x + failed.width)
  expect(await sideways(page)).toBeLessThanOrEqual(0)
  await scan(page)
})
