import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page, type Route } from '@playwright/test'
import { fits as holds } from './tables'

// The Schedules page as it is read: the scheduler's sign, the times of every flow, the buttons and the form of one who
// may set them. What the buttons write is schedules-setting.spec.ts's, on another demo. The demo's seed
// (DemoSeeder.php, timed()) holds the flows and a tick of the scheduler twelve minutes older than itself, so the sign
// as read is the late one. What the demo has no row for (a tick of now, the last run of a time) is the real answer
// changed. It writes nothing.

const SLEEPS = 'Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.'

/** Sent as one who may not set times. */
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

/** From a phone to a very wide screen. */
const WIDTHS = [375, 640, 768, 1000, 1158, 1280, 1920, 2560]

/** The narrowest window whose list is 640 px wide, where two cards stand beside each other. */
const TWO_FROM = 674

/** The narrowest window whose list is 900 px wide, where the table fits with one button for what a row can do. */
const TABLE_FROM = 948

/** The narrowest window whose list is 1100 px wide, where the table fits with every button. */
const BUTTONS_FROM = 1158

type Time = { name: string; next: string | null; missed: string | null; last: unknown }
type Read = { scheduler: { known: boolean; ran_at: string | null; now: string }; queue: string | null; can: { trigger: boolean }; flows: { slug: string; schedules: Time[] }[] }

/** Answers the page's read with the real answer, changed. */
async function changed(page: Page, change: (read: Read) => void): Promise<void> {
  await page.route('**/plexus/api/schedules', async (route: Route) => {
    const real = await route.fetch()
    const read = (await real.json()) as Read
    change(read)
    await route.fulfill({ response: real, json: read })
  })
}

/** A tick of forty seconds before the read. */
const ran = (read: Read): void => {
  read.scheduler.ran_at = new Date(Date.parse(read.scheduler.now) - 40_000).toISOString()
}

/** A queue that would play a run inside the scheduler: the server gives no next time and no missed one, and says so. */
const queueRefused = (read: Read): void => {
  ran(read)
  read.queue = 'The times cannot run on this host: its queue would play a run inside the scheduler.'
  read.flows.forEach((flow) => flow.schedules.forEach((time) => { time.next = null; time.missed = null }))
}

/** `morning` with a last run, and not missed: its hour may have come since the seed, and the demo starts no time. */
const withRun = (read: Read, id = 2061): void => {
  const morning = read.flows.find((flow) => flow.slug === 'daily-news')!.schedules.find((time) => time.name === 'morning')!
  Object.assign(morning, { missed: null, last: { id, status: 'done', failure: null, expired: false, at: '2026-12-12T07:00:00+02:00', cost_usd: '0.06', called_model: true } })
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** How far the document scrolls sideways: zero or less when it does not. */
const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

const table = (page: Page) => page.getByRole('region', { name: 'The times' }).getByRole('table', { name: 'Times of every flow, the soonest first' })
const addOf = (page: Page) => page.getByRole('main').getByRole('button', { name: 'Add a time', exact: true })
const cards = (page: Page) => page.getByRole('list', { name: 'Times of every flow, the soonest first' }).getByRole('listitem')

test.use({ viewport: { width: 1440, height: 1040 } })

// The page reads again each minute: a read on its way when a test ends is let go of.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('the head leads to the page, after Runs', async ({ page }) => {
  await page.goto('/plexus/runs')
  const sections = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')
  await expect(sections).toHaveText(['Flows', 'Runs', 'Schedules', 'Triggers', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings'])
  await sections.filter({ hasText: 'Schedules' }).click()

  await expect(page).toHaveURL(/\/plexus\/schedules$/)
  await expect(page).toHaveTitle('Schedules · Plexus')
  await expect(page.getByRole('heading', { name: 'Schedules', level: 1 })).toBeFocused()
  await expect(sections.filter({ hasText: 'Schedules' })).toHaveAttribute('aria-current', 'page')
})

test('the sign warns of an old tick, as the demo holds one, and says ran of a new one, whose age moves', async ({ page }) => {
  await page.goto('/plexus/schedules')
  const late = page.getByRole('status').filter({ hasText: 'The scheduler last ran' })
  await expect(late).toHaveText(/The scheduler last ran \d+ (minutes?|hours?|days?) ago, on \d+ \w+ \d{4} at \d\d:\d\d UTC\./)
  await expect(page.getByText("Check that the application's scheduler is running and that it holds plexus:schedule.")).toBeVisible()

  await page.clock.install()
  await changed(page, ran)
  await page.reload()
  await expect(page.getByText('The scheduler ran 40 seconds ago.', { exact: true })).toBeVisible()
  await expect(page.getByText('It runs every minute: it starts the times below and wakes the runs that wait.', { exact: true })).toBeVisible()
  // What was done, the page's reading and the sign each have a status, empty beside a healthy scheduler: a change is
  // read out.
  await expect(page.getByRole('main').getByRole('status')).toHaveText(['', '', ''])
  await page.clock.runFor(5_000)
  await expect(page.getByText(/^The scheduler ran 4[5-9] seconds ago\.$/)).toBeVisible()
})

test('the list holds the times of every flow in order, and no button for one who may not set them', async ({ page }) => {
  await page.setExtraHTTPHeaders(VIEWER)
  await changed(page, withRun)
  await page.goto('/plexus/schedules')

  const rows = table(page).locator('tbody').getByRole('row')
  await expect(rows).toHaveCount(6)
  for (const [at, [flow, time, when, next, last]] of (
    [
      ['Request sorter', /^poll\s*On$/, /^Every 15 minutes\s*UTC · \*\/15 \* \* \* \*\s*A time came and started no run: \d+ \w+ \d{4}, \d\d:(00|15|30|45)\.$/, /^\d+ \w+ \d{4}, \d\d:(00|15|30|45)$/, 'No run yet'],
      ['Daily news', /^morning\s*On$/, /^Every day at 07:00\s*Europe\/Vilnius · 0 7 \* \* \*$/, /^\d+ \w+ \d{4}, 07:00$/, /^Run 2061\s*Done\s*12 Dec, 07:00 · 0\.06 USD$/],
      ['Daily news', /^month-end\s*Off$/, /^On day 1 of every month at 07:00\s*Europe\/Vilnius · 0 7 1 \* \*$/, 'None while it is off', 'No run yet'],
      ['Fenced', /^monday-morning\s*Asleep$/, new RegExp(`^Every Monday at 08:00\\s*Europe/Vilnius · 0 8 \\* \\* 1\\s*${SLEEPS}$`), 'None while it is asleep', 'No run yet'],
      ['Old report', /^nightly\s*Asleep$/, new RegExp(`^Every day at 02:00\\s*UTC · 0 2 \\* \\* \\*\\s*${SLEEPS}$`), 'None while it is asleep', 'No run yet'],
      ['Order note', /^morning\s*Asleep$/, new RegExp(`^Every day at 08:00\\s*UTC · 0 8 \\* \\* \\*\\s*${SLEEPS}$`), 'None while it is asleep', 'No run yet'],
    ] as const
  ).entries()) {
    const cells = rows.nth(at).getByRole('cell')
    await expect(cells.nth(0)).toHaveText(flow)
    await expect(cells.nth(1)).toHaveText(time)
    await expect(cells.nth(2)).toHaveText(when)
    await expect(cells.nth(3)).toHaveText(next)
    await expect(cells.nth(4)).toHaveText(last)
  }
  // Fails without: the room at both sides of a dot; a space of this font alone leaves it against the words.
  const dots = rows.nth(1).getByText('·', { exact: true })
  await expect(dots).toHaveCount(2)
  for (const dot of await dots.all()) {
    await expect(dot).toHaveCSS('margin-left', '4px')
    await expect(dot).toHaveCSS('margin-right', '4px')
  }
  await expect(page.getByText('6 times in 5 flows: 2 on, 1 off, 3 asleep.', { exact: true })).toBeVisible()
  await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
})

test('an asleep time leads to its flow', async ({ page }) => {
  await page.goto('/plexus/schedules')
  await table(page).getByRole('link', { name: 'Open the flow Old report', exact: true }).click()

  await expect(page).toHaveURL(/\/plexus\/flows\/old-report\/versions$/)
  await expect(page.getByText(SLEEPS, { exact: true })).toBeVisible()
})

for (const [words, title, change] of [
  ['never', 'The scheduler has not run on this host yet.', (read: Read) => { read.scheduler.ran_at = null }],
  ['unknown', 'This page cannot say when the scheduler last ran.', (read: Read) => { read.scheduler.known = false; read.scheduler.ran_at = null }],
  ['queue', 'The times cannot run on this host: its queue would play a run inside the scheduler.', queueRefused],
  ['no-time', 'No flow has a time yet.', (read: Read) => { ran(read); read.flows = read.flows.filter((flow) => flow.slug === 'stock-check') }],
  ['no-flow', 'No flow can be given a time yet.', (read: Read) => { ran(read); read.flows = [] }],
] as const) {
  test(`the page as it stands: ${title}`, async ({ page }) => {
    await changed(page, change)
    await page.goto('/plexus/schedules')

    await expect(page.getByText(title, { exact: true })).toBeVisible()
    await scan(page)
    await page.screenshot({ path: `test-results/schedules/state-${words}.png`, animations: 'disabled' })
  })
}

/** The list is drawn as the table or as the cards, and nothing in it ends beyond its edge or scrolls sideways. */
async function fits(page: Page, asTable: boolean): Promise<void> {
  await expect(table(page)).toHaveCount(asTable ? 1 : 0)
  await expect(cards(page)).toHaveCount(asTable ? 0 : 6)
  await holds(page, page.getByRole('region', { name: 'The times' }))
  // A card beside another one can spill into it inside the list's own edge.
  expect(await page.getByRole('region', { name: 'The times' }).locator('li:visible, td:visible').evaluateAll((all) => all.filter((one) => one.scrollWidth > one.clientWidth + 1).map((one) => one.textContent.trim().slice(0, 40)))).toEqual([])
}

/** The pill of `monday-morning` stands at the right of its name, on the same line. */
async function pillBesideName(page: Page): Promise<void> {
  const row = table(page).getByRole('row').filter({ hasText: 'monday-morning' })
  const name = (await row.getByText('monday-morning', { exact: true }).boundingBox())!
  const pill = (await row.getByText('Asleep', { exact: true }).boundingBox())!
  expect(pill.x).toBeGreaterThanOrEqual(name.x + name.width)
  expect(Math.abs(pill.y + pill.height / 2 - name.y - name.height / 2)).toBeLessThanOrEqual(2)
}

// Fails without: the width of the column Time, and the notes in When held to a measure; a long note would take the room.
for (const width of [1280, 1440, 1920, 2560]) {
  test(`at ${width} px the state of a time stands beside its name, with the buttons of a row and without them`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await changed(page, withRun)
    await page.goto('/plexus/schedules')
    await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()

    await expect(table(page).getByRole('button', { name: /^Switch off / })).toHaveCount(2)
    await pillBesideName(page)
    await fits(page, true)

    await page.setExtraHTTPHeaders(VIEWER)
    await page.reload()
    await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()
    await expect(table(page).getByRole('button')).toHaveCount(0)
    await pillBesideName(page)
    await fits(page, true)
  })
}

// Fails without: a long name broken inside its cell; the table would be wider than its list.
for (const width of [375, TWO_FROM, TABLE_FROM - 1, TABLE_FROM, BUTTONS_FROM - 1, BUTTONS_FROM]) {
  test(`at ${width} px names of 64 letters, the longest timezone, a time of many days, a fault and a refused run wrap where they stand`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await changed(page, (read) => {
      withRun(read)
      for (const flow of read.flows) {
        Object.assign(flow, { name: flow.slug === 'fenced' ? 'Administration of the harbour office and its workshop' : 'b'.repeat(64) })
        flow.schedules.forEach((time) => Object.assign(time, {
          name: 'a'.repeat(64), cron: '0 7,9,11,13,15 * * 1,2,4,6', timezone: 'America/Argentina/ComodRivadavia',
          words: 'Every Monday, Tuesday, Thursday and Saturday at 07:00, 09:00, 11:00, 13:00 and 15:00',
          fault: time.name === 'poll' ? 'This time cannot be read on this host, so it starts nothing: its timezone, America/Argentina/ComodRivadavia, is not one PHP lists here. Edit it or switch it off.' : null,
          last: { id: 123456789, status: 'refused', failure: 'overlap', expired: false, at: '2026-12-12T07:00:00+02:00', cost_usd: null, called_model: false },
        }))
      }
    })
    await page.goto('/plexus/schedules')
    await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()

    const menus = width >= TABLE_FROM && width < BUTTONS_FROM
    await expect(page.getByRole('main').getByRole('button', { name: /^Switch off / })).toHaveCount(menus ? 0 : 2)
    await expect(page.getByRole('main').getByRole('button', { name: /^Actions for the time / })).toHaveCount(menus ? 3 : 0)
    await fits(page, width >= TABLE_FROM)
  })
}

for (const width of WIDTHS) {
  test(`at ${width} px nothing scrolls sideways, and the times are ${width < TABLE_FROM ? 'cards' : 'a table'}`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await changed(page, (read) => {
      ran(read)
      withRun(read)
    })
    await page.goto('/plexus/schedules')
    await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()

    await fits(page, width >= TABLE_FROM)
    // The head's brand keeps its height where the nine sections stand under it.
    expect((await page.getByRole('banner').getByRole('link', { name: 'Plexus', exact: true }).boundingBox())!.height).toBeGreaterThanOrEqual(44)
    // The button stands beside the heading, and under it at the width of a phone, where it is as wide as the page.
    const heading = (await page.getByRole('heading', { name: 'Schedules', level: 1 }).boundingBox())!
    const add = (await addOf(page).boundingBox())!
    expect(add.height).toBe(width < 640 ? 44 : 40)
    expect(add.y >= heading.y + heading.height).toBe(width < 640)
    if (width < 640) {
      expect(add.width).toBe((await cards(page).first().boundingBox())!.width)
    }
    if (width < TABLE_FROM) {
      expect((await cards(page).getByRole('link', { name: 'Open the flow Old report', exact: true }).boundingBox())!.height).toBeGreaterThanOrEqual(44)
      // Fails without: the link's target let into the room at the bottom of an asleep time's card; it would have 12 px more.
      const rooms = await cards(page).evaluateAll((all) => all.map((card) => {
        const words = document.createRange()
        words.selectNodeContents(card.lastElementChild!)
        return card.getBoundingClientRect().bottom - words.getBoundingClientRect().bottom
      }))
      expect(Math.max(...rooms) - Math.min(...rooms), rooms.join(', ')).toBeLessThanOrEqual(4)
    }
    await scan(page)
    await page.screenshot({ path: `test-results/schedules/page-${width}.png`, animations: 'disabled', fullPage: true })
  })
}

// Fails without: the two columns of cards from 640 px of the list, the cards of a row as high as each other with their buttons at the bottom, and the buttons of a single column as wide as the card and 44 px high.
for (const width of [375, TWO_FROM - 1, TWO_FROM, 768]) {
  const two = width >= TWO_FROM
  test(`at ${width} px the cards stand ${two ? 'two beside each other, as high as each other, with the buttons of the table' : 'one under another, with buttons across the card'}`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await changed(page, withRun)
    await page.goto('/plexus/schedules')
    await expect(cards(page)).toHaveCount(6)

    const drawn = await cards(page).evaluateAll((all) => all.map((card) => {
      const { x, y, width, height, right, bottom } = card.getBoundingClientRect()
      const buttons = [...card.querySelectorAll('button')].map((one) => one.getBoundingClientRect())

      return { x, y, width, height, buttons: buttons.map((one) => one.height), sides: buttons.length === 0 ? [] : [buttons[0]!.left - x, right - buttons.at(-1)!.right], room: buttons.length === 0 ? null : bottom - buttons[0]!.bottom }
    }))
    const [first, second, third] = drawn as [typeof drawn[0], typeof drawn[0], typeof drawn[0]]

    expect(drawn.map((card) => card.buttons)).toEqual([...Array(3).fill(Array(3).fill(two ? 32 : 44)), [], [], []])
    expect(new Set([first.room, second.room, third.room]).size).toBe(1)
    if (two) {
      expect([second.y, second.height, third.x]).toEqual([first.y, first.height, first.x])
      expect(second.x).toBeCloseTo(first.x + first.width + 14, 1)
    } else {
      expect(new Set(drawn.map((card) => card.x)).size).toBe(1)
      expect(first.sides).toEqual([17, 17])
    }
  })
}

// Fails without: the dot held to the timezone, and the expression moved to the next line whole; and room between an expression with no words and its timezone.
test('where the line breaks the dot stays with the timezone and the expression goes on whole in the next, and one with no words stands apart from its timezone', async ({ page }) => {
  await changed(page, (read) => {
    withRun(read)
    read.flows.forEach((flow) => flow.schedules.filter((time) => time.name === 'poll').forEach((time) => Object.assign(time, { words: null })))
  })
  await page.goto('/plexus/schedules')
  await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()

  let broken = 0
  for (const width of [375, 420, TWO_FROM, 700, 730, 768, 800, 850, TABLE_FROM, 1000]) {
    await page.setViewportSize({ width, height: 1040 })
    const lines = await page.getByRole('region', { name: 'The times' }).getByText('Europe/Vilnius').filter({ visible: true }).evaluateAll((all) => all.map((one) => {
      const zone = document.createRange()
      zone.setStart(one.firstChild!, 0)
      zone.setEnd(one.firstChild!, 'Europe/Vilnius'.length)
      const [dot, cron] = [...one.children].map((inner) => inner.getBoundingClientRect()) as [DOMRect, DOMRect]

      return { dot: dot.top - [...zone.getClientRects()].at(-1)!.top, under: cron.top > dot.top + 10, high: cron.height }
    }))
    expect(lines).toHaveLength(3)
    for (const line of lines) {
      expect(Math.abs(line.dot), `the dot at ${width} px`).toBeLessThan(5)
      expect(line.high, `the expression at ${width} px`).toBeLessThan(25)
    }
    broken += lines.filter((line) => line.under).length
  }
  expect(broken).toBeGreaterThan(0)

  await page.setViewportSize({ width: 375, height: 1040 })
  const poll = cards(page).filter({ hasText: 'poll' })
  const expression = (await poll.getByText('*/15 * * * *', { exact: true }).boundingBox())!
  expect((await poll.getByText('UTC', { exact: true }).boundingBox())!.x - expression.x - expression.width).toBeGreaterThan(5)
})

test('one who may set times has the buttons of each time that is awake, named by the time and its flow, and Add a time', async ({ page }) => {
  await changed(page, withRun)
  await page.goto('/plexus/schedules')

  await expect(addOf(page)).toBeVisible()
  const names = ['poll of Request sorter', 'morning of Daily news'].flatMap((time) => [`Edit the time ${time}`, `Switch off the time ${time}`, `Delete the time ${time}`])
  const off = ['Edit', 'Switch on', 'Delete'].map((word) => `${word} the time month-end of Daily news`)
  const buttons = table(page).getByRole('button')
  await expect(buttons).toHaveCount(9)
  expect(await buttons.evaluateAll((all) => all.map((button) => button.getAttribute('aria-label')))).toEqual([...names, ...off])
})

test('the page with no time holds one Add a time, in its box, and the page of no flow that can be given one does not', async ({ page }) => {
  let flows: (read: Read) => Read['flows'] = (read) => read.flows.filter((flow) => flow.slug === 'stock-check')
  await changed(page, (read) => { read.flows = flows(read) })
  await page.goto('/plexus/schedules')
  await expect(page.getByText('No flow has a time yet.', { exact: true })).toBeVisible()
  await expect(addOf(page)).toHaveCount(1)

  flows = () => []
  await page.reload()
  await expect(page.getByText('No flow can be given a time yet.', { exact: true })).toBeVisible()
  await expect(addOf(page)).toHaveCount(0)
})

// Fails without: the focus given back over a read; Chromium takes it from a row that is moved, and from one that goes.
test("the minute's read leaves the keyboard where it was when the row moves, and in the list when the row goes", async ({ page }) => {
  await page.clock.install()
  let change: (read: Read) => void = () => {}
  await changed(page, (read) => {
    withRun(read)
    change(read)
  })
  await page.goto('/plexus/schedules')
  const edit = table(page).getByRole('button', { name: 'Edit the time poll of Request sorter', exact: true })
  const first = table(page).locator('tbody').getByRole('row').first()
  await expect(first).toContainText('poll')
  await edit.focus()

  change = (read) => read.flows.forEach((flow) => flow.schedules.forEach((time) => {
    if (time.name === 'poll') {
      Object.assign(time, { missed: null, on: false, next: null })
    }
  }))
  await page.clock.runFor(61_000)
  await expect(first).toContainText('morning')
  await expect(edit).toBeFocused()

  change = (read) => { read.flows = read.flows.filter((flow) => flow.slug !== 'request-sorter') }
  await page.clock.runFor(61_000)
  await expect(edit).toHaveCount(0)
  await expect(page.getByRole('region', { name: 'The times' })).toBeFocused()
})

const MORNING = 'Actions for the time morning of Daily news'
const dots = (page: Page, name: string) => table(page).getByRole('button', { name, exact: true })

// Fails without: the menu placed under its button with their right edges in one line, one menu at a time, and the focus given back to the button.
test('the menu of a row stands under its button, is walked by the keyboard, and gives the focus back', async ({ page }) => {
  await page.setViewportSize({ width: 1000, height: 1040 })
  await changed(page, withRun)
  await page.goto('/plexus/schedules')
  const button = dots(page, MORNING)
  const menu = page.getByRole('menu')
  await expect(button).toHaveAttribute('aria-expanded', 'false')

  await button.click()
  await expect(menu).toHaveAccessibleName(MORNING)
  await expect(menu.getByRole('menuitem')).toHaveText(['Edit', 'Switch off', 'Delete'])
  await expect(button).toHaveAttribute('aria-expanded', 'true')
  const from = (await button.boundingBox())!
  const to = (await menu.locator('..').boundingBox())!
  expect(to.x + to.width).toBeCloseTo(from.x + from.width, 0)
  expect(to.y).toBeCloseTo(from.y + from.height + 4, 0)
  await scan(page)

  await button.click()
  await expect(menu).toHaveCount(0)
  await expect(button).toBeFocused()

  for (const key of ['Escape', 'Tab']) {
    await page.keyboard.press('Enter')
    await expect(menu.getByRole('menuitem', { name: 'Edit', exact: true })).toBeFocused()
    await page.keyboard.press('ArrowUp')
    await expect(menu.getByRole('menuitem', { name: 'Delete', exact: true })).toBeFocused()
    await page.keyboard.press(key)
    await expect(menu).toHaveCount(0)
    await expect(button).toBeFocused()
  }

  await button.click()
  await dots(page, 'Actions for the time poll of Request sorter').click()
  await expect(menu).toHaveCount(1)
  await expect(menu).toHaveAccessibleName('Actions for the time poll of Request sorter')
})

// Fails without: the menu closed with its width, and the focus given to the list where its button is hidden.
for (const width of [TABLE_FROM - 1, BUTTONS_FROM]) {
  test(`a window that becomes ${width} px wide closes the menu of a row and leaves the focus in the list`, async ({ page }) => {
    await page.setViewportSize({ width: 1000, height: 1040 })
    await page.goto('/plexus/schedules')
    await dots(page, MORNING).click()
    await expect(page.getByRole('menuitem').first()).toBeFocused()

    await page.setViewportSize({ width, height: 1040 })
    await expect(page.getByRole('menu')).toHaveCount(0)
    await expect(page.getByRole('region', { name: 'The times' })).toBeFocused()
  })
}

// Fails without: the menu closed by a read that moves its row, or takes it away; it would stand by another time's.
test("the minute's read closes the menu of a row that it moves, with the focus on the row's button, and of one that it takes away", async ({ page }) => {
  await page.setViewportSize({ width: 1000, height: 1040 })
  await page.clock.install()
  let run = 2061
  let change: (read: Read) => void = () => {}
  await changed(page, (read) => {
    withRun(read, run)
    change(read)
  })
  await page.goto('/plexus/schedules')
  const button = dots(page, 'Actions for the time poll of Request sorter')
  const menu = page.getByRole('menu')

  await button.click()
  await expect(menu).toHaveCount(1)
  // The read is seen on the page before the clock runs on: a clock run over a read in flight ends it at its limit, and
  // the line that says so moves every row.
  run = 2062
  await page.clock.runFor(61_000)
  await expect(table(page).getByRole('link', { name: 'Run 2062', exact: true })).toBeVisible()
  await expect(menu).toHaveCount(1)

  change = (read) => read.flows.forEach((flow) => flow.schedules.forEach((time) => {
    if (time.name === 'poll') {
      Object.assign(time, { missed: null, on: false, next: null })
    }
  }))
  await page.clock.runFor(61_000)
  await expect(menu).toHaveCount(0)
  await expect(button).toBeFocused()

  await button.click()
  await expect(menu).toHaveCount(1)
  change = (read) => { read.flows = read.flows.filter((flow) => flow.slug !== 'request-sorter') }
  await page.clock.runFor(61_000)
  await expect(menu).toHaveCount(0)
  await expect(page.getByRole('region', { name: 'The times' })).toBeFocused()
})

// Fails without: the menu closed when what stands above the list changes its size, with no read and no resize; it would stand by another time's row.
test('a sign that turns to a warning closes the menu of a row that it moves', async ({ page }) => {
  await page.setViewportSize({ width: 1000, height: 1040 })
  await page.clock.install()
  await changed(page, (read) => {
    withRun(read)
    read.scheduler.ran_at = new Date(Date.parse(read.scheduler.now) - 170_000).toISOString()
  })
  await page.goto('/plexus/schedules')
  await expect(page.getByText(/^The scheduler ran 2 minutes ago\.$/)).toBeVisible()
  const button = dots(page, MORNING)
  const before = (await button.boundingBox())!
  await button.click()
  await expect(page.getByRole('menu')).toHaveCount(1)

  await page.clock.runFor(15_000)
  await expect(page.getByText(/^The scheduler last ran 3 minutes ago/)).toBeVisible()
  expect((await button.boundingBox())!.y).toBeGreaterThan(before.y + 10)
  await expect(page.getByRole('menu')).toHaveCount(0)
  await expect(button).toBeFocused()
})

for (const width of [375, 1280]) {
  test(`at ${width} px the form of a new time asks for the flow first and stands whole in the window`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await page.goto('/plexus/schedules')
    await addOf(page).click()

    const dialog = page.getByRole('dialog', { name: 'Add a time', exact: true })
    const flow = dialog.getByRole('combobox', { name: 'Flow', exact: true })
    await expect(flow).toBeFocused()
    await expect(flow.getByRole('option')).toHaveText(['Request sorter', 'Daily news', 'Stock check'])
    await expect(flow).toHaveAccessibleDescription('The flows whose active version starts at a schedule trigger. 3 flows are not listed: Fenced, Old report and Order note.')
    await flow.selectOption({ label: 'Daily news' })
    await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill('evening')
    await dialog.getByLabel('At', { exact: true }).fill('18:00')
    await dialog.getByRole('combobox', { name: 'By the clock of' }).selectOption('Europe/Vilnius')
    await dialog.getByRole('textbox', { name: 'What the run is given' }).fill("Collect the evening's news.")
    await expect(dialog.getByRole('status')).toContainText('Every day at 18:00.')

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    expect(await dialog.evaluate((node) => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(0)
    for (const name of ['Save the time', 'Cancel']) {
      expect((await dialog.getByRole('button', { name, exact: true }).boundingBox())!.height).toBeGreaterThanOrEqual(38)
    }
    const box = (await dialog.boundingBox())!
    expect(box.x).toBeGreaterThanOrEqual(16)
    expect(box.x + box.width).toBeLessThanOrEqual(width - 16)
    await scan(page)
    await page.screenshot({ path: `test-results/schedules/form-${width}.png`, animations: 'disabled' })
  })
}
