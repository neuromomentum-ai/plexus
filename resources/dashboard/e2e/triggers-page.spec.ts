import { expect, test, type Locator, type Page } from '@playwright/test'
import { VIEWER } from './demo'
import { changed as changedBody, scan } from './page'
import { fits as holds, LIST_BUTTONS_FROM, LIST_TABLE_FROM, LIST_TWO_FROM, LIST_WIDTHS } from './tables'
import type { FlowListener, ScheduleLast, TriggersFlow as Flow, TriggersRead as Read } from '../src/types'

// The Triggers page as it is read: every flow that starts at a record, an event, the end of a flow's run or a mail, what
// its trigger listens to, its mode with the buttons, its last run and its day. The demo's seed (DemoSeeder.php, listened(),
// chained(), taking() and mailed()) holds eleven such flows. The runs of listened() are asked for as it is seeded, so "the
// last 24 hours" hold them whatever the hour. What the demo has no row for (a trigger that cannot be set, one that gathers
// and watches, long names, forty rows, a host without its tables) is the real answer changed. It writes nothing: what the
// buttons write is listener-setting.spec.ts's, on another demo.

const CAPTION = "Triggers of every flow, by the flow's name"
const QUEUE = "Only a mail trigger can start a run on this host: its queue would play any other trigger's run inside the process that asked for it."

/** What a row is given of its trigger, over what the demo's flow has. */
type Listener = Partial<FlowListener>

/** Answers the page's read with the real answer, changed. */
async function triggersChanged(page: Page, change: (read: Read) => void): Promise<void> {
  await page.route('**/plexus/api/triggers', (route) => changedBody<Read>(route, change))
}

const run = (id: number, at: string, over: Partial<ScheduleLast> = {}): ScheduleLast => ({ id, status: 'done', failure: null, expired: false, at, cost_usd: null, called_model: false, ...over })

/** A flow as the server answers one, made from the demo's flow `of` with another name and what is given of its trigger. */
function flowOf(read: Read, of: string, name: string, listener: Listener = {}, over: Partial<Flow> = {}): Flow {
  const real = read.flows.find((flow) => flow.slug === of)!
  const slug = name.toLowerCase().replace(/[^a-z0-9]+/g, '-')

  return { slug, name, last: null, day: { started: 0, refused: 0 }, ...over, listener: { ...real.listener, stamp: slug, ...listener } }
}

/** What the server answers of a trigger whose source the application changed or no longer registers. */
const fixed = (words: string, names: string[]): Listener => ({ fixed: true, note: { words, names }, watched: null, watched_since: null })

const FIELDS = 'The application now gives other fields of invoices than this version was made with: email was added. The trigger watches until a new version is made, evaluated and turned on.'
const GONE = 'The application no longer registers refunds, so nothing starts this flow.'
const MORE = 'Version 4 listens to more than version 3 did: deleted was added. The trigger watches again until you turn it on.'

/** The five rows of the approved drawing of the page, with the numbers it has. */
const drawing = (read: Read): void => {
  const paid = read.flows.find((flow) => flow.slug === 'paid-order-thanks')!.listener.when
  read.flows = [
    flowOf(read, 'order-follow-up', 'Invoice reminder', { source: 'invoices', events: ['created'], ...fixed(FIELDS, ['invoices', 'email']) }, { last: run(4871, '2026-12-09T08:30:00+00:00', { cost_usd: '0.002' }) }),
    flowOf(read, 'order-follow-up', 'Order follow-up'),
    flowOf(read, 'paid-order-thanks', 'Paid order, thanks', {}, { last: run(5131, '2026-12-13T10:42:00+00:00', { cost_usd: '0.003' }), day: { started: 38, refused: 2 } }),
    flowOf(read, 'paid-thanks', 'Paid, thanks', {}, { last: run(5120, '2026-12-13T09:15:00+00:00', { cost_usd: '0.001' }), day: { started: 12, refused: 0 } }),
    flowOf(read, 'order-archive', 'Stock alert', { source: 'products', events: ['updated'], when: paid.slice(1) }, { last: run(4980, '2026-12-13T08:03:00+00:00', { status: 'refused', failure: 'budget' }), day: { started: 6, refused: 1 } }),
  ]
}

/** A row of each other state, in the order of the names. */
const others = (read: Read): void => {
  const gathers = (seconds: number): Listener => ({ coalesce: { seconds, subject: true }, scheduler: { known: true, ran_at: '2026-12-13T14:19:20+00:00', now: '2026-12-13T14:20:00+00:00' } })
  read.flows = [
    flowOf(read, 'order-follow-up', 'Customer notice', { events: ['created', 'updated', 'deleted'], note: { words: MORE, names: ['deleted'] }, watched: 12, watched_since: '2026-12-13T09:00:00+00:00' }, { last: run(5102, '2026-12-13T08:51:00+00:00', { cost_usd: '0.003' }), day: { started: 41, refused: 0 } }),
    flowOf(read, 'order-follow-up', 'Gathered orders', gathers(30)),
    flowOf(read, 'order-follow-up', 'New product', { source: 'products', events: ['created'], watched: 0 }),
    { ...flowOf(read, 'paid-thanks', 'Order news', gathers(1), { last: run(5099, '2026-12-13T08:40:00+00:00', { status: 'failed', failure: 'provider', cost_usd: '0.02', called_model: true }), day: { started: 1204, refused: 16 } }), slug: 'order-news' },
    { ...flowOf(read, 'order-archive', 'Order news', {}, { last: run(5098, '2026-12-13T08:39:00+00:00', { status: 'refused', failure: 'rate' }), day: { started: 0, refused: 2 } }), slug: 'order-news-weekly' },
    flowOf(read, 'order-follow-up', 'Refund notice', { source: 'refunds', events: ['created'], ...fixed(GONE, ['refunds']) }, { last: run(4410, '2026-12-02T11:20:00+00:00', { cost_usd: '0.002' }) }),
  ]
}

const list = (page: Page) => page.getByRole('region', { name: 'The triggers', exact: true })
const table = (page: Page) => list(page).getByRole('table', { name: CAPTION })
const rows = (page: Page) => table(page).locator('tbody').getByRole('row')
const listedRowOf = (page: Page, name: string) => rows(page).filter({ has: page.getByRole('link', { name, exact: true }) })
const cards = (page: Page) => list(page).getByRole('list', { name: CAPTION }).getByRole('listitem')
const counts = (page: Page) => page.getByText(/^\d+ triggers?: /)
const button = (page: Page, name: string) => list(page).getByRole('button', { name, exact: true })
const questionOf = (page: Page, name: string) => page.getByRole('dialog', { name: `Turn the trigger of ${name} on?`, exact: true })

async function open(page: Page, width: number): Promise<void> {
  await page.setViewportSize({ width, height: 1040 })
  await page.goto('/plexus/triggers')
  await expect(counts(page)).toBeVisible()
  await page.evaluate(() => document.fonts.ready)
  // The windows of this file are measured in a browser that draws no scrollbar beside the page, however long it is.
  expect(await page.evaluate(() => innerWidth - document.documentElement.clientWidth), 'the width of a scrollbar').toBe(0)
}

/** The list is drawn as the table or as the cards, with that many rows, and nothing in it is cut, ends beyond its edge or scrolls sideways. */
async function fits(page: Page, width: number, many: number): Promise<void> {
  await expect(rows(page)).toHaveCount(width < LIST_TABLE_FROM ? 0 : many)
  await expect(cards(page)).toHaveCount(width < LIST_TABLE_FROM ? many : 0)
  await holds(page, list(page))
  // A card beside another one can spill into it inside the list's own edge.
  expect(await list(page).locator('li:visible, td:visible, a:visible, code:visible, button:visible').evaluateAll((all) => all.filter((one) => one.clientWidth > 0 && (one.scrollWidth > one.clientWidth + 1 || one.scrollHeight > one.clientHeight + 1)).map((one) => one.textContent!.trim().slice(0, 40)))).toEqual([])
}

/** The top of the line that holds these words. */
const topOf = async (of: Locator): Promise<number> => of.evaluate((one) => {
  const words = document.createRange()
  words.selectNodeContents(one)

  return words.getClientRects()[0]!.top
})

/** The height of these words, as many lines as they take. */
const heightOf = async (of: Locator): Promise<number> => of.evaluate((one) => {
  const words = document.createRange()
  words.selectNodeContents(one)

  return words.getBoundingClientRect().height
})

test.use({ viewport: { width: 1440, height: 1040 } })

// The page reads again each minute: a read on its way when a test ends is let go of.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('the head leads to the page, after Schedules', async ({ page }) => {
  await page.goto('/plexus/schedules')
  const sections = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')
  await expect(sections).toHaveText(['Flows', 'Runs', 'Schedules', 'Triggers', 'Evaluations', 'Skills', 'Knowledge', 'Tools', 'Components', 'Settings'])
  await sections.filter({ hasText: 'Triggers' }).click()

  await expect(page).toHaveURL(/\/plexus\/triggers$/)
  await expect(page).toHaveTitle('Triggers · Plexus')
  await expect(page.getByRole('heading', { name: 'Triggers', level: 1 })).toBeFocused()
  await expect(sections.filter({ hasText: 'Triggers' })).toHaveAttribute('aria-current', 'page')
})

const AT = '\\d{1,2} [A-Z][a-z]{2}, \\d\\d:\\d\\d\\u00a0UTC'

// Fails without: the demo's eleven triggers, each row with the words of its own trigger, its last run and its day.
test('the list holds the trigger of every flow in the order of their names, with what each can do', async ({ page }) => {
  await page.goto('/plexus/triggers')

  await expect(table(page).getByRole('columnheader')).toHaveText(['Flow', 'Listens to', 'Mode', 'Last run', 'In the last 24 hours', 'Actions'])
  await expect(rows(page)).toHaveCount(11)
  for (const [at, [flow, listens, mode, last, day, buttons]] of (
    [
      ['Order archive', 'Record orders: deleted', 'Off', 'No run yet', 'None', ['Watch only', 'Turn on']],
      ['Order follow-up', 'Record orders: created, updated', /^Watching only\s*4,012 runs would have started\s*since 9 Dec 2026, 14:20 UTC$/, /^Run \d+\s*Done\s*13 Dec, 10:43\u00a0UTC\s*0\.21 USD$/, 'None', ['Turn on', 'Turn off']],
      ['Paid order, thanks', /^Record orders: created, updated\s*2 conditions · one run for the events of one record within 30 seconds$/, /^On\s*2 runs wait for their time\.$/, new RegExp(`^Run \\d+\\s*Done\\s*${AT}\\s*0\\.00300 USD$`), '4 started, 1 refused', ['Watch only', 'Turn off']],
      ['Paid thanks digest', /^Flow paid-order-thanks: done, failed\s*1 condition$/, /^Watching only\s*4 runs would have started\s*since 13 Dec 2026, 12:00 UTC$/, 'No run yet', 'None', ['Turn on', 'Turn off']],
      ['Paid, thanks', 'Event order-paid', 'On', new RegExp(`^Run \\d+\\s*Refused\\s*${AT}\\u00a0· the chain of runs reached its depth$`), '2 started, 1 refused', ['Watch only', 'Turn off']],
      ['Product sync', 'Record products: created', 'On', /^Run \d+\s*Done\s*13 Dec, 03:10\u00a0UTC\s*0\.00110 USD$/, 'None', ['Watch only', 'Turn off']],
      ['Refund note', /^Flow refund-desk: done\s*No flow is named refund-desk here any more, so nothing starts this flow\.\s*Open the flow$/, 'Watching only', 'No run yet', 'None', []],
      ['Restock', 'Record products: updated', 'On', /^Run \d+\s*Done\s*13 Dec, 02:00\u00a0UTC\s*0\.00220 USD$/, 'None', ['Watch only', 'Turn off']],
      ['Supplier follow-up', 'Flow supplier-mail: done', 'On', /^Run \d+\s*Refused\s*13 Dec, 10:44\u00a0UTC\u00a0· the chain's budget was spent$/, 'None', ['Watch only', 'Turn off']],
      ['Support mail', /^Mail support\s*1 condition$/, /^Watching only\s*1 run would have started\s*since 12 Dec 2026, 09:10 UTC$/, 'No run yet', 'None', ['Turn on', 'Turn off']],
      ['Thanks note', 'Event order-paid', 'Off', 'No run yet', 'None', ['Watch only', 'Turn on']],
    ] as const
  ).entries()) {
    const cells = rows(page).nth(at).getByRole('cell')
    await expect(cells.nth(0)).toHaveText(flow)
    await expect(cells.nth(1)).toHaveText(listens)
    await expect(cells.nth(2)).toHaveText(mode)
    await expect(cells.nth(3)).toHaveText(last)
    await expect(cells.nth(4)).toHaveText(day)
    await expect(rows(page).nth(at).getByRole('button')).toHaveText([...buttons])
  }
  await expect(page.getByText('11 triggers: 5 on, 4 watching only, 2 off.', { exact: true })).toBeVisible()
  await expect(page.getByText(/^What a trigger listens to is part of a flow's version /)).toBeVisible()

  const refused = listedRowOf(page, 'Paid, thanks').getByRole('link', { name: /^Run \d+$/ })
  const id = (await refused.textContent())!.replace('Run ', '')
  await refused.click()
  await expect(page).toHaveURL(new RegExp(`/plexus/runs/${id}$`))
})

// Fails without: the widths of the list at which its drawing changes, as the windows of this file have them.
test('the list is 640, 900 and 1100 px wide in the windows where its drawing changes, and narrower one pixel under', async ({ page }) => {
  for (const [width, of] of [[LIST_TWO_FROM, 640], [LIST_TABLE_FROM, 900], [LIST_BUTTONS_FROM, 1100]] as const) {
    await open(page, width)
    expect((await list(page).boundingBox())!.width).toBeGreaterThanOrEqual(of)
    await open(page, width - 1)
    expect((await list(page).boundingBox())!.width).toBeLessThan(of)
  }
})

// Fails without: the question that stands before a trigger is turned on, with the flow's name, and the focus given back.
test('"Turn on" asks first, and Cancel sends nothing and gives the focus back', async ({ page }) => {
  // The question counts the days from the browser's clock.
  await page.clock.setFixedTime(new Date('2026-12-13T14:20:00Z'))
  const sent: string[] = []
  page.on('request', (request) => {
    if (request.method() !== 'GET') {
      sent.push(request.url())
    }
  })

  for (const width of [1280, 375]) {
    await open(page, width)
    const turnOn = button(page, 'Turn on the trigger of Order follow-up')
    await turnOn.click()
    const question = questionOf(page, 'Order follow-up')
    await expect(question).toContainText('From now on each event of orders that is created or updated starts a run of this flow, and a run may spend. While it watched, it would have started 4,012 runs in 4 days.')
    await expect(question.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
    await scan(page)
    await page.screenshot({ path: `test-results/triggers/question-${width}.png`, animations: 'disabled' })
    await question.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(question).toBeHidden()
    await expect(turnOn).toBeFocused()
  }
  expect(sent).toEqual([])
})

const DOTS = 'Actions for the trigger of Paid order, thanks'

// Fails without: the menu placed under its button with their right edges in one line and inside the window, and the focus given back to the button.
for (const width of [LIST_TABLE_FROM, 1000]) {
  test(`at ${width} px the menu of a row stands under its button, is walked by the keyboard, and gives the focus back`, async ({ page }) => {
    await open(page, width)
    const dots = button(page, DOTS)
    const menu = page.getByRole('menu')
    await expect(dots).toHaveAttribute('aria-expanded', 'false')
    await dots.focus()
    await page.keyboard.press('Enter')

    await expect(menu).toHaveAccessibleName(DOTS)
    await expect(menu.getByRole('menuitem')).toHaveText(['Watch only', 'Turn off'])
    await expect(menu.getByRole('menuitem', { name: 'Watch only', exact: true })).toBeFocused()
    await expect(dots).toHaveAttribute('aria-expanded', 'true')
    const from = (await dots.boundingBox())!
    const to = (await menu.locator('..').boundingBox())!
    expect(to.x + to.width).toBeCloseTo(from.x + from.width, 0)
    expect(to.y).toBeCloseTo(from.y + from.height + 4, 0)
    expect(to.x).toBeGreaterThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/triggers/menu-${width}.png`, animations: 'disabled' })

    await page.keyboard.press('ArrowDown')
    await expect(menu.getByRole('menuitem', { name: 'Turn off', exact: true })).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(menu).toHaveCount(0)
    await expect(dots).toBeFocused()
  })
}

// Fails without: the menu closed with its width, and the focus given to the list where its button is hidden.
for (const width of [LIST_TABLE_FROM - 1, LIST_BUTTONS_FROM]) {
  test(`a window that becomes ${width} px wide closes the menu of a row and leaves the focus in the list`, async ({ page }) => {
    await open(page, 1000)
    await button(page, DOTS).click()
    await expect(page.getByRole('menuitem').first()).toBeFocused()

    await page.setViewportSize({ width, height: 1040 })
    await expect(page.getByRole('menu')).toHaveCount(0)
    await expect(list(page)).toBeFocused()
  })
}

// Fails without: the list that takes the focus of a button, a "⋯" or a link whose drawing the width hides.
for (const [from, to, name] of [
  [1280, 1000, 'Turn off the trigger of Paid order, thanks'],
  [1280, 375, 'Turn off the trigger of Paid order, thanks'],
  [1000, 768, DOTS],
  [768, 1280, 'Turn off the trigger of Paid order, thanks'],
] as const) {
  test(`a window of ${from} px that becomes ${to} px wide while "${name}" has the focus leaves it in the list`, async ({ page }) => {
    await open(page, from)
    await button(page, name).focus()
    await expect(button(page, name)).toBeFocused()

    await page.setViewportSize({ width: to, height: 1040 })
    await expect(list(page)).toBeFocused()
    // The keyboard goes on from the list, into its first row.
    await page.keyboard.press('Tab')
    await expect(list(page).getByRole('link', { name: 'Order archive', exact: true })).toBeFocused()
  })
}

for (const width of LIST_WIDTHS) {
  test(`at ${width} px nothing scrolls sideways or is cut, and the triggers are ${width < LIST_TABLE_FROM ? 'cards' : 'a table'}`, async ({ page }) => {
    await open(page, width)
    await fits(page, width, 11)
    await page.screenshot({ path: `test-results/triggers/page-${width}.png`, animations: 'disabled', fullPage: true })

    await triggersChanged(page, drawing)
    await open(page, width)
    await fits(page, width, 5)
    await page.screenshot({ path: `test-results/triggers/drawing-${width}.png`, animations: 'disabled', fullPage: true })
  })
}

// Fails without: the two columns of cards from 640 px of the list, the cards of a row as high as each other with their buttons at the bottom, and the buttons of a single column 44 px high and as wide as the card.
for (const width of [375, LIST_TWO_FROM - 1, LIST_TWO_FROM, 768]) {
  const two = width >= LIST_TWO_FROM
  test(`at ${width} px the cards stand ${two ? 'two beside each other, as high as each other, with the buttons of the table' : 'one under another, with buttons across the card'}`, async ({ page }) => {
    await open(page, width)
    await expect(cards(page)).toHaveCount(11)

    // The one whose flow is gone has a link in place of buttons.
    const drawn = await cards(page).filter({ has: page.getByRole('button') }).evaluateAll((all) => all.map((card) => {
      const { x, y, width, height, right, bottom } = card.getBoundingClientRect()
      const buttons = [...card.querySelectorAll('button')].map((one) => one.getBoundingClientRect())

      return { x, y, width, height, buttons: buttons.map((one) => one.height), sides: [buttons[0]!.left - x, right - buttons.at(-1)!.right], room: bottom - buttons[0]!.bottom }
    }))
    const [first, second, third] = drawn as [typeof drawn[0], typeof drawn[0], typeof drawn[0]]

    expect(drawn.map((card) => card.buttons)).toEqual(Array(10).fill(Array(2).fill(two ? 32 : 44)))
    expect(new Set(drawn.map((card) => card.room.toFixed(1))).size).toBe(1)
    if (two) {
      expect([second.y, second.height, third.x]).toEqual([first.y, first.height, first.x])
      expect(second.x).toBeCloseTo(first.x + first.width + 14, 1)
    } else {
      expect(new Set(drawn.map((card) => card.x)).size).toBe(1)
      expect(first.sides).toEqual([17, 17])
    }
  })
}

// Fails without: a line of its own for what stands beside the status of a last run, however wide its column is.
test('in the table the time of a last run stands under its status at every width', async ({ page }) => {
  await triggersChanged(page, drawing)
  for (const width of [LIST_TABLE_FROM, 1000, 1100, LIST_BUTTONS_FROM - 1, LIST_BUTTONS_FROM, 1280, 1920, 2560]) {
    await open(page, width)
    for (const [name, status, at] of [['Invoice reminder', 'Done', '9 Dec, 08:30'], ['Paid order, thanks', 'Done', '13 Dec, 10:42'], ['Stock alert', 'Refused', '13 Dec, 08:03']] as const) {
      const last = listedRowOf(page, name).getByRole('cell').nth(3)
      const link = await topOf(last.getByRole('link'))
      expect(Math.abs((await topOf(last.getByText(status, { exact: true }))) - link), `${status} of ${name} at ${width} px`).toBeLessThan(3)
      expect(await topOf(last.getByText(at)), `${at} of ${name} at ${width} px`).toBeGreaterThan(link + 15)
    }
  }
})

// Fails without: the cost on a line of its own under the hour, in a row and in a card, at every width.
test('the cost of a last run stands on a line of its own under its hour, each in one line, and a reason\'s dot stays with the hour, at every width', async ({ page }) => {
  await triggersChanged(page, drawing)
  const lastOf = (width: number, name: string) => (width < LIST_TABLE_FROM ? cards(page).filter({ has: page.getByRole('link', { name, exact: true }) }) : listedRowOf(page, name).getByRole('cell').nth(3))
  for (const width of [375, LIST_TWO_FROM, 768, LIST_TABLE_FROM - 1, LIST_TABLE_FROM, 1000, 1100, LIST_BUTTONS_FROM - 1, LIST_BUTTONS_FROM, 1280, 1920, 2560]) {
    await open(page, width)
    const refused = lastOf(width, 'Stock alert').getByText(/^13 Dec, 08:03\u00a0UTC\u00a0· its budget was spent$/)
    expect(Math.abs((await topOf(refused.getByText('·', { exact: true }))) - (await topOf(refused))), `the dot of Stock alert at ${width} px`).toBeLessThan(3)
    for (const [name, at, cost] of [['Invoice reminder', '9 Dec, 08:30\u00a0UTC', '0.00200 USD'], ['Paid order, thanks', '13 Dec, 10:42\u00a0UTC', '0.00300 USD']] as const) {
      const last = lastOf(width, name)
      const hour = last.getByText(at, { exact: true })
      const priced = last.getByText(cost, { exact: true }).first()
      expect(await heightOf(hour), `${at} of ${name} at ${width} px`).toBeLessThan(24)
      expect(await heightOf(priced), `${cost} of ${name} at ${width} px`).toBeLessThan(24)
      expect(await topOf(priced), `${cost} under ${at} of ${name} at ${width} px`).toBeGreaterThan((await topOf(hour)) + 15)
    }
  }
})

// Fails without: the hour of a last run and its cost each a line of its own at 1280 px; the drawing's lines whole.
for (const [width, wide] of [[LIST_TABLE_FROM, false], [1280, true]] as const) {
  test(`at ${width} px what the approved drawing has in one line stands in one line`, async ({ page }) => {
    await triggersChanged(page, drawing)
    await open(page, width)
    const inOne: [string, number, string | RegExp][] = [
      ['Paid order, thanks', 0, 'Paid order, thanks'],
      ['Order follow-up', 2, 'Watching only'],
      ['Paid order, thanks', 2, '2 runs wait for their time.'],
      ['Stock alert', 4, /^6 started, 1 refused$/],
    ]
    if (wide) {
      inOne.push(
        ['Order follow-up', 2, /^4,012 runs would have started$/],
        ['Order follow-up', 2, /^since 9 Dec 2026, 14:20 UTC$/],
        ['Invoice reminder', 3, /^9 Dec, 08:30\u00a0UTC$/],
        ['Invoice reminder', 3, /^0\.00200 USD$/],
        ['Paid order, thanks', 3, /^13 Dec, 10:42\u00a0UTC$/],
        ['Paid order, thanks', 3, /^0\.00300 USD$/],
      )
    }
    for (const [name, cell, words] of inOne) {
      const height = await listedRowOf(page, name).getByRole('cell').nth(cell).getByText(words, { exact: true }).first().evaluate((one) => {
        const said = document.createRange()
        said.selectNodeContents(one)

        return said.getBoundingClientRect().height
      })
      expect(height, `${words} of ${name}`).toBeLessThan(24)
    }
    const status = listedRowOf(page, 'Stock alert').getByRole('cell').nth(3)
    expect(Math.abs((await topOf(status.getByText('Refused', { exact: true }))) - (await topOf(status.getByRole('link'))))).toBeLessThan(3)
  })
}

// Fails without: a line of its own for "Last run:" before a run, however short the run's words are.
test('in a card "Last run:" has a line of its own before a run, and shares it with "No run yet"', async ({ page }) => {
  for (const width of [375, 600, LIST_TWO_FROM, 768, LIST_TABLE_FROM - 1]) {
    await open(page, width)
    for (const name of ['Paid order, thanks', 'Paid, thanks', 'Order archive']) {
      const card = cards(page).filter({ has: page.getByRole('link', { name, exact: true }) })
      const label = await topOf(card.getByText('Last run:', { exact: true }))
      if (name === 'Order archive') {
        expect(Math.abs((await topOf(card.getByText('No run yet', { exact: true }))) - label), `${name} at ${width} px`).toBeLessThan(3)
      } else {
        expect(await topOf(card.getByRole('link', { name: /^Run \d+$/ })), `${name} at ${width} px`).toBeGreaterThan(label + 15)
      }
    }
  }
})

// Fails without: the room at both sides of a dot, the same in each line; a space of this font alone leaves it against the words.
test('every dot between two facts has the same room at both sides', async ({ page }) => {
  await triggersChanged(page, drawing)
  for (const width of [375, 1280]) {
    await open(page, width)
    const dots = list(page).getByText('·', { exact: true }).filter({ visible: true })
    await expect(dots).toHaveCount(2)
    for (const dot of await dots.all()) {
      await expect(dot).toHaveCSS('margin-left', '2px')
      await expect(dot).toHaveCSS('margin-right', '2px')
    }
  }
})

for (const width of [375, 1280]) {
  test(`at ${width} px a trigger says why it cannot be set, why it watches again, that a count is an upper bound and that it met nothing yet`, async ({ page }) => {
    await triggersChanged(page, others)
    await open(page, width)
    await fits(page, width, 6)
    const of = (name: string) => (width < LIST_TABLE_FROM ? cards(page) : rows(page)).filter({ has: page.getByRole('link', { name, exact: true }) })

    await expect(of('Customer notice')).toContainText(MORE)
    await expect(of('Customer notice').getByRole('button')).toHaveText(['Turn on', 'Turn off'])
    await expect(of('Gathered orders')).toContainText('At most 4,012 runs would have started')
    await expect(of('New product')).toContainText('Nothing yet that it would have started')
    // Two flows of one name have their slugs beside it, in the row and in the names of its buttons.
    await expect(of('Order news (order-news)')).toContainText('1,204 started, 16 refused')
    await expect(of('Order news (order-news-weekly)')).toContainText('None started, 2 refused')
    await expect(button(page, 'Turn off the trigger of Order news (order-news)')).toBeVisible()
    await expect(of('Refund notice')).toContainText(GONE)
    await expect(of('Refund notice').getByRole('button')).toHaveCount(0)
    await expect(of('Refund notice').getByRole('link', { name: 'Open the flow Refund notice', exact: true })).toBeVisible()
    await expect(page.getByText('6 triggers: 1 on, 4 watching only, 1 off.', { exact: true })).toBeVisible()
    await page.screenshot({ path: `test-results/triggers/others-${width}.png`, animations: 'disabled', fullPage: true })
    await scan(page)
  })

  test(`at ${width} px one who may not set a trigger has no button, and is told who may`, async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await open(page, width)

    await fits(page, width, 11)
    await expect(list(page).getByRole('button')).toHaveCount(0)
    await expect(page.getByText("A trigger is turned on by someone who may set a flow's times, or with php artisan plexus:settings {flow} --trigger=on.", { exact: true })).toBeVisible()
    await page.screenshot({ path: `test-results/triggers/reader-${width}.png`, animations: 'disabled', fullPage: true })
    await scan(page)
  })

  for (const [words, change, sentences] of [
    ['queue', (read: Read) => { read.queue = QUEUE }, [QUEUE, 'A trigger that watches still records. Set a queue connection that a worker plays.', '11 triggers: 5 on, 4 watching only, 2 off.']],
    ['no-tables', (read: Read) => { Object.assign(read, { migrated: false, flows: [], agents: null }) }, ['Triggers need tables that are not in this database yet.', "Run php artisan migrate. Until then no record, no event, no flow's end and no mail starts a flow."]],
    ['no-agent-tables', (read: Read) => { read.agents = null }, ['11 triggers: 5 on, 4 watching only, 2 off.', 'Outside agents need tables that are not in this database yet. Run php artisan migrate.']],
    ['nothing', (read: Read) => { Object.assign(read, { flows: [], registered: { records: ['orders', 'products', 'invoices'], events: ['order-paid'], mailboxes: [] } }) }, ["No flow starts at a record, an event, the end of a flow's run or a mail yet.", 'Give a flow a version that starts at a record trigger, an event trigger, a flow trigger or a mail trigger on its canvas, and activate it. It appears here and only watches until someone turns it on.', 'Your application registers the records orders, products and invoices and the event order-paid.']],
    ['nothing-registered', (read: Read) => { Object.assign(read, { flows: [], registered: { records: [], events: [], mailboxes: [] } }) }, ["No flow starts at a record, an event, the end of a flow's run or a mail yet.", 'Your application registers no record, no event and no mailbox. It names them in its code with Plexus::record(), Plexus::event() and Plexus::mailbox(); then a flow can start at one. A flow trigger needs none of them.']],
  ] as const) {
    test(`at ${width} px the page as it stands: ${sentences[0]}${words === 'nothing-registered' ? ' Nothing is registered.' : ''}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 1040 })
      await triggersChanged(page, change)
      await page.goto('/plexus/triggers')

      for (const sentence of sentences) {
        await expect(page.getByText(sentence, { exact: true })).toBeVisible()
      }
      await expect(list(page)).toHaveCount(words === 'queue' || words === 'no-agent-tables' ? 1 : 0)
      await holds(page, page.getByRole('main'))
      await page.screenshot({ path: `test-results/triggers/state-${words}-${width}.png`, animations: 'disabled' })
      await scan(page)
    })
  }
}

// Fails without: a long name broken inside its cell or its card; the list would be wider than its page.
for (const width of [375, LIST_TWO_FROM, LIST_TABLE_FROM - 1, LIST_TABLE_FROM, LIST_BUTTONS_FROM - 1, LIST_BUTTONS_FROM]) {
  test(`at ${width} px a flow's name of 80 letters, a source of 64 and a run of nine figures wrap where they stand`, async ({ page }) => {
    await triggersChanged(page, (read) => {
      read.flows.forEach((flow, at) => {
        flow.name = 'nameofaflow'.repeat(8).slice(0, 79) + at
        Object.assign(flow.listener, { source: 'sourceof'.repeat(8), watched: 123456789 })
        flow.last = run(123456789, '2026-12-13T10:42:00+00:00', at % 2 === 0 ? { cost_usd: '1234.5' } : { status: 'failed', failure: 'f'.repeat(64) })
        flow.day = { started: 1234567, refused: 1234567 }
      })
    })
    await open(page, width)
    await fits(page, width, 11)
    await page.screenshot({ path: `test-results/triggers/long-${width}.png`, animations: 'disabled', fullPage: true })
  })
}

for (const width of [375, 2560]) {
  test(`at ${width} px forty rows scroll down alone`, async ({ page }) => {
    await triggersChanged(page, (read) => {
      const seeded = read.flows
      read.flows = Array.from({ length: 40 }, (_, at) => ({ ...seeded[at % seeded.length]!, slug: `flow-${at}`, name: `Flow ${String(at + 1).padStart(2, '0')}` }))
    })
    await open(page, width)

    await fits(page, width, 40)
    expect(await page.evaluate(() => document.documentElement.scrollHeight > document.documentElement.clientHeight)).toBe(true)
    await page.screenshot({ path: `test-results/triggers/forty-${width}.png`, animations: 'disabled', fullPage: true })
  })
}
