import { expect, test, type Page } from '@playwright/test'
import { MARKUP, VIEWER } from './demo'
import { ALL_WIDTHS, scan, sideways } from './page'

/** The page Tools, on a demo of its own: it sets limits, which every reader of the page sees. */
const TOOLS_PAGE = '/plexus/tools'
const HISTORY = '/plexus/settings/changes'
/** A name of its own, since other files save settings meanwhile. */
const E2E_NAME = { 'X-Plexus-Demo-Name': 'tools@example.com' }
const windowOf = (page: Page) => page.getByRole('dialog', { name: /^The limits of / })
const editOf = (page: Page, name: string) => page.getByRole('button', { name: `Edit ${name}`, exact: true })
const rowOf = (page: Page, name: string) => page.getByRole('listitem').filter({ has: page.getByRole('heading', { name, exact: true, level: 3 }) })

// Fails without: the registered tools with what each takes and the skills that bring it.
test('lists the tools the application registered, what each takes and the skills that bring it', async ({ page }) => {
  await page.goto(TOOLS_PAGE)
  await expect(page.getByRole('heading', { level: 2 })).toHaveText(["This application's tools"])
  const row = rowOf(page, 'send_message')
  await expect(row.getByText('Sends a message the reader has agreed to.', { exact: true })).toBeVisible()
  await expect(row.getByText('Brought by draft-message and office-hours.', { exact: true })).toBeVisible()
  await expect(rowOf(page, 'find_orders').getByText(/^Takes customer, .* Gives a text\.$/)).toBeVisible()
  await scan(page)
})

// Fails without: markup of a description shown as text, and a tool that cannot be made told apart.
test('a tool that cannot be made says so, and a description with markup is shown as it is', async ({ page }) => {
  await page.route('**/plexus/api/tools', async (route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { tools: Record<string, unknown>[] }
    const more = { brought_by: [], limits: null, stamp: 'a' }
    body.tools = [{ name: 'broken', description: null, arguments: null, ...more }, { name: 'marked', description: MARKUP, arguments: [], ...more }]
    await route.fulfill({ response: real, json: body })
  })
  await page.goto(TOOLS_PAGE)
  await expect(rowOf(page, 'broken').getByText('Its description cannot be read here.', { exact: true })).toBeVisible()
  await expect(rowOf(page, 'broken').getByText(/^Brought by/)).toHaveCount(0)
  await expect(rowOf(page, 'marked').getByText(MARKUP, { exact: true })).toBeVisible()
  await expect(rowOf(page, 'marked').getByText('Takes nothing. Gives a text.', { exact: true })).toBeVisible()
})

// Fails without: the rows wrapped on a phone, and two of them beside each other on a wide window alone.
test('the page has no sideways scroll at any width, and two tools stand beside each other on a wide one', async ({ page }) => {
  await page.goto(TOOLS_PAGE)
  for (const width of ALL_WIDTHS) {
    await page.setViewportSize({ width, height: 900 })
    await expect(rowOf(page, 'send_message')).toBeVisible()
    expect(await sideways(page), `${width} px`).toBe(0)
    const [first, second] = await page.getByRole('listitem').filter({ has: page.getByRole('heading', { level: 3 }) }).evaluateAll((rows) => rows.slice(0, 2).map((row) => row.getBoundingClientRect().top))
    expect(first === second, `${width} px`).toBe(width >= 1600)
  }
})

/** Takes away every limit of a tool, whatever a failed test left. */
async function unlimited(page: Page, name: string): Promise<void> {
  await page.goto(TOOLS_PAGE)
  await editOf(page, name).click()
  await windowOf(page).getByLabel('The most calls in one run').fill('')
  await windowOf(page).getByLabel('A call counts as, USD').fill('')
  await windowOf(page).getByLabel('Call it in evaluations').check()
  await windowOf(page).getByRole('button', { name: 'Save the limits' }).click()
  await expect(rowOf(page, name).getByText('No limit of its own.', { exact: true })).toBeVisible()
}

// Fails without: the limits set in the window, read back in the row, and each save listed among the changes of the settings.
test('limits are set, a fault is said at its field, and each change is listed', async ({ page }) => {
  await page.setExtraHTTPHeaders(E2E_NAME)
  await unlimited(page, 'look_up')

  try {
    await editOf(page, 'look_up').click()
    const calls = windowOf(page).getByLabel('The most calls in one run')
    await expect(calls).toBeFocused()
    await scan(page)
    await calls.fill('0')
    await windowOf(page).getByLabel('A call counts as, USD').fill('0.002')
    await windowOf(page).getByLabel('Call it in evaluations').uncheck()
    await windowOf(page).getByRole('button', { name: 'Save the limits' }).click()
    await expect(calls).toBeFocused()
    await expect(calls).toHaveAccessibleDescription('Type a whole number from 1, or leave it empty.')
    await expect(windowOf(page).getByLabel('The text its step is given instead')).toHaveAccessibleDescription('Type the text its step is given while the tool is not called.')
    await scan(page)

    await calls.fill('1')
    await windowOf(page).getByLabel('The text its step is given instead').fill('The notes were read.')
    await windowOf(page).getByRole('button', { name: 'Save the limits' }).click()
    await expect(windowOf(page)).toHaveCount(0)
    await expect(page.getByText('The limits of look_up are saved.', { exact: true })).toBeVisible()
    await expect(editOf(page, 'look_up')).toBeFocused()

    await page.reload()
    await expect(rowOf(page, 'look_up').getByText('At most 1 call a run · counted as 0.002 USD a call · not called in evaluations', { exact: true })).toBeVisible()
    await expect(rowOf(page, 'look_up').getByText(/^Set here · /)).toBeVisible()
    await scan(page)

    await page.getByRole('link', { name: 'Changes', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`${HISTORY}$`))
    await expect(page.getByRole('main').getByRole('listitem').filter({ hasText: 'by tools@example.com' }).first().getByRole('row').nth(1).getByRole('cell')).toHaveText([
      'Tool look_up',
      'No limit of its own.',
      'At most 1 call a run · counted as 0.002 USD a call · not called in evaluations, given: The notes were read.',
    ])
  } finally {
    await unlimited(page, 'look_up')
  }
})

// Fails without: the window inside a phone's, with no sideways scroll, and the rows' buttons beside their words.
test('the window of the limits fits a phone', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 700 })
  await page.goto(TOOLS_PAGE)
  await editOf(page, 'send_message').click()
  await windowOf(page).getByLabel('Call it in evaluations').uncheck()
  const box = (await windowOf(page).boundingBox())!
  expect(box.x).toBeGreaterThanOrEqual(0)
  expect(box.x + box.width).toBeLessThanOrEqual(375)
  expect(await windowOf(page).evaluate((dialog) => dialog.scrollWidth - dialog.clientWidth)).toBe(0)
  await page.keyboard.press('Escape')
  await expect(editOf(page, 'send_message')).toBeFocused()
})

// Fails without: the page of one who may only read, with no button and the sentence that says why.
test('a reader sees the limits and no button', async ({ page }) => {
  await page.setExtraHTTPHeaders(VIEWER)
  await page.goto(TOOLS_PAGE)
  await expect(page.getByText('You may read the tools; changing them is for one the configurePlexus gate allows.', { exact: true })).toBeVisible()
  await expect(rowOf(page, 'look_up')).toBeVisible()
  await expect(page.getByRole('button', { name: /^Edit / })).toHaveCount(0)
})
