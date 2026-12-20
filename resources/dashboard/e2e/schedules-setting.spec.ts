import { expect, test, type APIRequestContext, type Page } from '@playwright/test'

// What one who may set times does on the Schedules page: a time of any flow is added, edited, switched and deleted for
// real, through the save of the flow's own page. It writes the times of the flows `stock-check` and `daily-news`, and
// puts them back after each test, also when one fails. It shares the demo of triggers-writing.spec.ts, which reads the
// flow `decide` alone. How the page looks and what it says is schedules-page.spec.ts's.

type Time = { name: string; cron: string; timezone: string; input: Record<string, unknown>; on: boolean }
type Flow = { slug: string; stamp: string; schedules: Time[] }

const WRITTEN = ['stock-check', 'daily-news']
const STALE = 'The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.'
const STALE_FORM = 'The times of this flow have been changed since the page read them. They have been read again: save again to put this time among them as they are now.'

async function flowsOf(api: APIRequestContext): Promise<Flow[]> {
  const answer = (await (await api.get('/plexus/api/schedules')).json()) as { flows: Flow[] }

  return answer.flows
    .filter((flow) => WRITTEN.includes(flow.slug))
    .map(({ slug, stamp, schedules }) => ({ slug, stamp, schedules: schedules.map(({ name, cron, timezone, input, on }) => ({ name, cron, timezone, input, on })) }))
}

let seeded: Flow[] = []

test.beforeAll(async ({ request }) => {
  seeded = await flowsOf(request)
  expect(seeded.map((flow) => flow.slug).sort()).toEqual([...WRITTEN].sort())
})

test.afterEach(async ({ page, request }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  for (const { slug, stamp } of await flowsOf(request)) {
    const before = seeded.find((flow) => flow.slug === slug)!
    const token = (await request.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')?.value ?? ''
    const answer = await request.put(`/plexus/api/flows/${slug}/schedules`, {
      data: { schedules: before.schedules, stamp },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) },
    })
    expect(answer.status(), await answer.text()).toBe(200)
  }
})

test.use({ viewport: { width: 1440, height: 1040 } })

const times = (page: Page) => page.getByRole('region', { name: 'The times' })
const rowOf = (page: Page, name: string) => times(page).getByRole('row').filter({ has: page.getByText(name, { exact: true }) })
const button = (page: Page, name: string) => times(page).getByRole('button', { name, exact: true })
const addOf = (page: Page) => page.getByRole('main').getByRole('button', { name: 'Add a time', exact: true })
const said = (page: Page, sentence: string) => page.getByRole('status').filter({ hasText: sentence })
/** The names of the times, in the order of the page. */
const names = (page: Page) => times(page).getByRole('row').locator('td:nth-child(2) > span > span:first-child')

/** The two times that are on, in either order: a missed one comes first, and the hour decides if `morning` is one. */
const running = [/^(poll|morning)$/, /^(poll|morning)$/]

test('a time is added to a flow, seen on its own page, edited, switched off and deleted, and the focus stays with it', async ({ page }) => {
  await page.goto('/plexus/schedules')
  await expect(names(page)).toHaveText([...running, 'month-end', 'monday-morning', 'nightly', 'morning'])

  await test.step('added to the flow that is chosen', async () => {
    await addOf(page).click()
    const form = page.getByRole('dialog', { name: 'Add a time', exact: true })
    await form.getByRole('combobox', { name: 'Flow', exact: true }).selectOption({ label: 'Stock check' })
    await form.getByRole('textbox', { name: 'Name', exact: true }).fill('evening')
    await form.getByLabel('At', { exact: true }).fill('18:00')
    await form.getByRole('button', { name: 'Save the time' }).click()

    await expect(form).toBeHidden()
    await expect(said(page, 'evening of Stock check is saved.')).toBeVisible()
    await expect(rowOf(page, 'evening').getByRole('cell').nth(0)).toHaveText('Stock check')
    await expect(rowOf(page, 'evening').getByRole('cell').nth(2)).toContainText('Every day at 18:00')
    await expect(button(page, 'Edit the time evening of Stock check')).toBeFocused()
  })

  await test.step("seen on the flow's own page", async () => {
    await rowOf(page, 'evening').getByRole('link', { name: 'Stock check', exact: true }).click()
    const box = page.getByRole('region', { name: 'How this flow is started: by a schedule' })
    await expect(box.getByRole('heading', { name: 'evening', exact: true })).toBeVisible()
    await expect(box.getByText('Every day at 18:00', { exact: true })).toBeVisible()
    await page.goBack()
    await expect(rowOf(page, 'evening')).toBeVisible()
  })

  await test.step('edited', async () => {
    await button(page, 'Edit the time evening of Stock check').click()
    const form = page.getByRole('dialog', { name: 'A time of stock-check', exact: true })
    await expect(form.getByRole('combobox', { name: 'Flow', exact: true })).toHaveCount(0)
    await expect(form.getByLabel('At', { exact: true })).toHaveValue('18:00')
    await form.getByLabel('At', { exact: true }).fill('19:30')
    await form.getByRole('button', { name: 'Save the time' }).click()

    await expect(rowOf(page, 'evening').getByRole('cell').nth(2)).toContainText('Every day at 19:30')
    await expect(button(page, 'Edit the time evening of Stock check')).toBeFocused()
  })

  await test.step('switched off, its row moves to those that are off', async () => {
    await button(page, 'Switch off the time evening of Stock check').click()

    await expect(said(page, 'evening of Stock check is off.')).toBeVisible()
    await expect(names(page)).toHaveText([...running, 'month-end', 'evening', 'monday-morning', 'nightly', 'morning'])
    await expect(rowOf(page, 'evening').getByText('Off', { exact: true })).toBeVisible()
    await expect(button(page, 'Edit the time evening of Stock check')).toBeFocused()
  })

  await test.step('deleted after the question', async () => {
    await button(page, 'Delete the time evening of Stock check').click()
    const question = page.getByRole('dialog', { name: 'Delete the time evening of Stock check?', exact: true })
    await expect(question.getByRole('button', { name: 'Keep it' })).toBeFocused()
    await question.getByRole('button', { name: 'Delete the time', exact: true }).click()

    await expect(said(page, 'evening of Stock check is deleted.')).toBeVisible()
    await expect(names(page)).toHaveText([...running, 'month-end', 'monday-morning', 'nightly', 'morning'])
    await expect(addOf(page)).toBeFocused()
  })
})

test("what another tab changed is not written over: a switch and a save made from the old list are refused and say so", async ({ page, context }) => {
  await page.goto('/plexus/schedules')
  await expect(button(page, 'Switch off the time morning of Daily news')).toBeVisible()
  const tab = await context.newPage()
  await tab.goto('/plexus/flows/daily-news/versions')
  const flip = async (from: string, word: string): Promise<void> => {
    await tab.getByRole('button', { name: `${from} the time month-end`, exact: true }).click()
    await expect(tab.getByText(`month-end is ${word}.`, { exact: true })).toBeVisible()
  }

  await flip('Switch on', 'on')
  await button(page, 'Switch off the time morning of Daily news').click()
  const alert = page.getByRole('main').getByRole('alert')
  await expect(alert).toHaveText(`Daily news: ${STALE}`)
  await expect(alert).toBeFocused()
  // Read again: the other tab's change is there, and the time that was not changed is as it was.
  await expect(rowOf(page, 'month-end').getByText('On', { exact: true })).toBeVisible()
  await expect(rowOf(page, 'morning').getByText('On', { exact: true })).toBeVisible()

  await button(page, 'Edit the time morning of Daily news').click()
  const form = page.getByRole('dialog', { name: 'A time of daily-news', exact: true })
  await form.getByLabel('At', { exact: true }).fill('06:15')
  await flip('Switch off', 'off')
  await form.getByRole('button', { name: 'Save the time' }).click()
  await expect(form.getByRole('alert')).toHaveText(STALE_FORM)
  await expect(form.getByLabel('At', { exact: true })).toHaveValue('06:15')

  // Saved again it stands among the times as they are now: the other tab's switch is kept.
  await form.getByRole('button', { name: 'Save the time' }).click()
  await expect(said(page, 'morning of Daily news is saved.')).toBeVisible()
  await expect(rowOf(page, 'morning').getByRole('cell').nth(2)).toContainText('Every day at 06:15')
  await expect(rowOf(page, 'month-end').getByText('Off', { exact: true })).toBeVisible()
})

// Fails without: the focus on "⋯" as an act of its menu begins, and "⋯" among the buttons a row gives the focus to: it would go to "Add a time".
test('in a narrower table a time is switched, edited and deleted from the menu of its row, and the focus stays on its button', async ({ page }) => {
  await page.setViewportSize({ width: 1000, height: 1040 })
  await page.goto('/plexus/schedules')
  const dots = button(page, 'Actions for the time month-end of Daily news')

  /** Opens the menu by the keyboard and chooses the item that begins with the letter. */
  const choose = async (letter: string): Promise<void> => {
    await dots.focus()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('menu', { name: 'Actions for the time month-end of Daily news', exact: true })).toBeVisible()
    await page.keyboard.press(letter)
    await page.keyboard.press('Enter')
  }

  for (const [was, word] of [['Off', 'on'], ['On', 'off']] as const) {
    await expect(rowOf(page, 'month-end').getByText(was, { exact: true })).toBeVisible()
    await choose('s')
    await expect(said(page, `month-end of Daily news is ${word}.`)).toBeVisible()
    await expect(dots).toBeFocused()
  }

  const form = page.getByRole('dialog', { name: 'A time of daily-news', exact: true })
  await dots.click()
  await page.getByRole('menuitem', { name: 'Edit', exact: true }).click()
  await form.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dots).toBeFocused()
  await dots.click()
  await page.getByRole('menuitem', { name: 'Edit', exact: true }).click()
  await form.getByLabel('At', { exact: true }).fill('05:30')
  await form.getByRole('button', { name: 'Save the time' }).click()
  await expect(said(page, 'month-end of Daily news is saved.')).toBeVisible()
  await expect(rowOf(page, 'month-end').getByRole('cell').nth(2)).toContainText('On day 1 of every month at 05:30')
  await expect(dots).toBeFocused()

  const question = page.getByRole('dialog', { name: 'Delete the time month-end of Daily news?', exact: true })
  await choose('d')
  await question.getByRole('button', { name: 'Keep it' }).click()
  await expect(dots).toBeFocused()
  await choose('d')
  await question.getByRole('button', { name: 'Delete the time', exact: true }).click()
  await expect(said(page, 'month-end of Daily news is deleted.')).toBeVisible()
  await expect(dots).toHaveCount(0)
  await expect(addOf(page)).toBeFocused()
})

// Fails without: the list's own box counted as a focus that fell; the keyboard would be left on the list, away from the time.
test('a window that crosses a width while a time is being switched gives the focus to the row once it is written', async ({ page }) => {
  let letGo = (): void => {}
  const held = new Promise<void>((resolve) => (letGo = resolve))
  await page.route('**/plexus/api/flows/daily-news/schedules', async (route) => {
    await held
    await route.continue()
  })
  await page.goto('/plexus/schedules')
  await button(page, 'Switch on the time month-end of Daily news').click()
  await expect(addOf(page)).toHaveAttribute('aria-disabled', 'true')
  await page.setViewportSize({ width: 1000, height: 1040 })
  await expect(times(page)).toBeFocused()

  letGo()
  await expect(said(page, 'month-end of Daily news is on.')).toBeVisible()
  await expect(button(page, 'Actions for the time month-end of Daily news')).toBeFocused()
})
