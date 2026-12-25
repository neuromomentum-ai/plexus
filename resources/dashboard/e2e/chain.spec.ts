import { expect, test, type Page } from '@playwright/test'
import { newestRun } from './api'
import { ALL_WIDTHS, applied, changed, regionOf, routeMapOf, scan, type Row } from './page'
import { fits } from './tables'

// What a run's page says of its chain of runs, and the list of a chain's runs, over the demo's four chains
// (workbench/database/seeders/DemoSeeder.php, `chained`): one of seven runs, one of five whose budget is spent, one of 312
// and one of nine in a line. Nothing here is stored.

const CHAIN = 'Its chain'
const rowsOf = (page: Page) => regionOf(page, CHAIN).getByRole('listitem')

/** Opens the newest run a filter finds, once its chain is drawn. */
async function openChain(page: Page, filter: string): Promise<number> {
  const id = await newestRun(page.request, filter)
  await page.goto(`/plexus/runs/${id}`)
  await expect(rowsOf(page).first()).toBeVisible()

  return id
}

/** What a screen reader hears of each row of the chain, one text a row. */
async function heard(page: Page): Promise<string[]> {
  const told = await regionOf(page, CHAIN).getByRole('list').ariaSnapshot()

  return told
    .split(/^ *- listitem:?/m)
    .slice(1)
    .map((row) => row.replace(/^ *- \/url: .*$/gm, '').replace(/- text: |- link "([^"]+)":?/g, '$1').replace(/\s+/g, ' ').trim())
}

/** Makes the window as wide as the chain's box needs to be `width` px wide inside its border. */
async function boxOf(page: Page, width: number): Promise<void> {
  const box = regionOf(page, CHAIN)
  await expect
    .poll(async () => {
      const off = width - (await box.evaluate((one) => one.clientWidth))

      if (off !== 0) {
        await page.setViewportSize({ width: page.viewportSize()!.width + off, height: 900 })
      }

      return off
    })
    .toBe(0)
}

// A read of a chain that goes on is on its way when a test ends: it is let go of, so that it throws into no other test.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.describe('a run inside a chain of seven', () => {
  // Fails without: <ChainPlace> and <RunChain> in Run.vue, and lines() in chain/tree.ts for the order.
  test('its page says who started it and shows the chain as a tree with what it has spent', async ({ page }) => {
    const id = await openChain(page, 'flow=paid-order-thanks')
    const first = id - 2

    const place = page.getByRole('navigation', { name: CHAIN })
    await expect(place).toContainText(`Started by Run ${first}, which began its chain.`)
    await expect(place.getByRole('link', { name: `Run ${first}`, exact: true })).toHaveAttribute('href', `/plexus/runs/${first}`)

    const box = regionOf(page, CHAIN)
    await expect(box.getByText(`7 runs, the deepest at depth 2. Run ${first} began it on 13 Dec 2026, 10:42 UTC.`, { exact: true })).toBeVisible()
    expect(await heard(page)).toEqual([
      `Order follow-up Run ${first} depth 0 by an event of the record orders Done 2.10 s 0.00310 USD`,
      `Stock check Run ${first + 1} depth 1 by the end of a run of the flow order-follow-up Done 1.20 s 0.00120 USD`,
      `Supplier mail Run ${first + 4} depth 2 by an event of the record products Done 3.02 s 0.00400 USD`,
      `Paid order, thanks Run ${id} depth 1 this run by the end of a run of the flow order-follow-up Done 1.84 s 0.00270 USD`,
      `Customer note Run ${first + 5} depth 2 by the application's code or the console Done 1.10 s 0.00180 USD`,
      `Daily digest Run ${first + 6} depth 2 by the end of a run of the flow paid-order-thanks Done 3.54 s no model was called`,
      `Audit trail Run ${first + 3} depth 1 by the end of a run of the flow order-follow-up Done 900 ms 0.00140 USD`,
    ])
    await expect(rowsOf(page).getByRole('link')).toHaveCount(6)
    await expect(rowsOf(page).getByRole('link', { name: `Run ${id}`, exact: true })).toHaveCount(0)

    await expect(box.getByRole('img', { name: 'Spent by the chain: 0.01420 of 0.50 USD', exact: true })).toBeVisible()
    await expect(
      box.getByText('The 0.50 USD is the chain budget of Order follow-up, the flow of the run that began the chain. A start that would join the chain once it is spent is refused.', { exact: true }),
    ).toBeVisible()
    await scan(page)

    // Each run is one press away, and so is the way back.
    await rowsOf(page).getByRole('link', { name: `Run ${first}`, exact: true }).click()
    await expect(page.getByRole('navigation', { name: CHAIN })).toContainText('It began a chain of 7 runs.')
    await expect(rowsOf(page).filter({ hasText: 'this run' })).toContainText(`Run ${first}`)
  })

  // Fails without: runsOfChain() in chain/words.ts, or `chain` among NAMES and the lines of what narrows the list in Runs.vue.
  test('its runs are listed by themselves, whatever else the list is asked for, until the filter is cleared', async ({ page }) => {
    const id = await openChain(page, 'flow=paid-order-thanks')
    await page.getByRole('navigation', { name: CHAIN }).getByRole('link', { name: 'The runs of this chain', exact: true }).click()

    await expect(page).toHaveURL(new RegExp(`/runs\\?chain=${id - 2}$`))
    const line = page.getByText(`Runs of the chain that run ${id - 2} began.`, { exact: true })
    const list = regionOf(page, 'The runs')
    const pages = page.getByRole('navigation', { name: 'Pages' })
    await expect(line).toBeVisible()
    await expect(list.getByRole('row')).toHaveCount(8)
    await expect(pages).toContainText('7 runs')

    await page.getByLabel('Triggered by').selectOption('record')
    await page.getByRole('button', { name: 'Show', exact: true }).click()
    await expect(pages).toContainText('2 runs')
    await expect(line).toBeVisible()

    await page.getByRole('link', { name: "Clear the chain's filter", exact: true }).click()
    await expect(page).toHaveURL(/\/runs\?triggered_by=record$/)
    await expect(line).toHaveCount(0)
    await expect(pages).toContainText(/\d runs/)
    await expect(pages).not.toContainText(/(?<!\d)2 runs/)
  })

  // Fails without: the container's 1040 px in RunChain.vue and ChainTrack.vue, or words said in one drawing alone.
  test('from 1040 px of its box a header and a bar a row are drawn, and under it neither, with the same words', async ({ page }) => {
    await openChain(page, 'flow=paid-order-thanks')
    const box = regionOf(page, CHAIN)
    const [columns, tracks] = [box.locator('[data-part="columns"]'), box.locator('[data-part="track"]').filter({ visible: true })]

    await boxOf(page, 1040)
    await expect(columns).toBeVisible()
    await expect(tracks).toHaveCount(7)
    const wide = await heard(page)

    await boxOf(page, 1039)
    await expect(columns).toBeHidden()
    await expect(tracks).toHaveCount(0)
    expect(await heard(page)).toEqual(wide)
  })

  // Fails without: the words of an unended chain in chain/words.ts, the open bar of ChainTrack.vue, or goesOn() in Run.vue asking the chain.
  test('while a run of the chain is played the sums are so far, its bar is open, and the page reads itself again without taking the focus', async ({ page }) => {
    await page.clock.install()
    const id = await newestRun(page.request, 'flow=paid-order-thanks')
    let played = true
    let reads = 0
    await page.route(`**/plexus/api/runs/${id}`, async (route) => {
      await changed<{ chain: Row & { rows: Row[] } }>(route, ({ chain }) => {
        if (played) {
          const row = chain.rows.find((one) => one.id === id + 4)!
          Object.assign(row, { status: 'running', finished_at: null, duration_ms: null, cost_usd: null })
          Object.assign(chain, { unended: 'running', read_at: new Date(Date.parse(String(row.started_at)) + 4_000).toISOString() })
        }
      })
      reads += 1
    })
    await page.goto(`/plexus/runs/${id}`)

    const soFar = regionOf(page, CHAIN).getByText(/^So far: a run of the chain is still played\. The 0\.50 USD is the chain budget of /)
    const digest = rowsOf(page).filter({ hasText: 'Daily digest' })
    await expect(soFar).toBeVisible()
    await expect(digest).toContainText('Running')
    await expect(digest.locator('[data-part="track"]')).toHaveText('running')
    await expect(digest.locator('[data-part="track"] [style*="width"]')).toHaveCSS('background-image', /repeating-linear-gradient/)

    const link = digest.getByRole('link')
    await link.focus()
    await applied(page)
    played = false
    const before = reads
    await page.clock.runFor(10_000)
    await expect.poll(() => reads).toBeGreaterThan(before)
    await expect(soFar).toHaveCount(0)
    await expect(digest).toContainText('Done')
    await expect(link).toBeFocused()
  })
})

// Fails without: the refusal's sentence on a run's page, chain_budget among the reasons, or the words of a budget that is reached.
test('a run refused by a spent budget says both sums, and the chain it would join says that it is spent', async ({ page }) => {
  const id = await openChain(page, 'flow=supplier-follow-up')
  const place = page.getByRole('navigation', { name: CHAIN })
  await expect(place).toContainText(`Started by Run ${id - 1}, in the chain that Run ${id - 4} began.`)

  await expect(page.getByRole('heading', { name: "Refused: the chain's budget was spent (chain_budget)", exact: true })).toBeVisible()
  await expect(page.getByText('The chain this run would join may spend 0.50 USD and has spent 0.5021 USD. The bound is the chain budget of the flow order-follow-up.', { exact: true })).toBeVisible()

  const refused = rowsOf(page).filter({ hasText: 'Refused' })
  await expect(refused).toHaveCount(2)
  await expect(refused.getByText("the chain's budget was spent", { exact: true })).toHaveCount(2)

  const box = regionOf(page, CHAIN)
  const bar = box.getByRole('img', { name: 'Spent by the chain: 0.50210 of 0.50 USD', exact: true })
  expect(await bar.evaluate((whole) => {
    const spent = whole.firstElementChild!

    return [spent.getBoundingClientRect().width / whole.getBoundingClientRect().width, spent.classList.contains('bg-fail')]
  })).toEqual([1, true])
  await expect(
    box.getByText(
      'The budget is asked before a run joins the chain and again when a worker takes it from the queue. A run that is being played is not cut, so the chain can end a little over it. A refusal is kept once for a flow, a reason and a minute.',
      { exact: true },
    ),
  ).toBeVisible()
  await scan(page)
})

// Fails without: the row of the runs not shown, or the line of what is shown, in RunChain.vue.
test('of a chain of 312 runs the way to this one and the first 20 that it started are shown, and the rest are one press away', async ({ page }) => {
  const id = await openChain(page, 'flow=restock')
  const box = regionOf(page, CHAIN)

  await expect(box.getByText(/^312 runs, the deepest at depth 4\. /)).toBeVisible()
  await expect(rowsOf(page)).toHaveCount(24)
  await expect(rowsOf(page).nth(2)).toContainText(`Run ${id}`)
  await expect(rowsOf(page).last()).toHaveText('and 41 more runs that this run itself started: the runs of this chain')
  await expect(box.getByText('Shown: the runs from the first to this one, and the first 20 that this one itself started. A chain of up to 50 runs is shown whole.', { exact: true })).toBeVisible()

  await rowsOf(page).last().getByRole('link', { name: 'the runs of this chain', exact: true }).click()
  await expect(page.getByRole('navigation', { name: 'Pages' })).toContainText('312 runs')
  await page.getByRole('link', { name: 'Next', exact: true }).click()
  await expect(page).toHaveURL(/[?&]page=2/)
  await expect(page.getByText(/^Runs of the chain that run \d+ began\.$/)).toBeVisible()
})

// Fails without: LEVELS in chain/tree.ts, or the depth said beside a run that is deeper.
test('a run deeper than the sixth level stands at that level and says its depth', async ({ page }) => {
  await openChain(page, 'flow=product-sync&triggered_by=record')
  const names = rowsOf(page).getByText('Product sync', { exact: true })
  await expect(names).toHaveCount(9)

  const lefts = await names.evaluateAll((all) => all.map((name) => Math.round(name.getBoundingClientRect().left)))
  expect(new Set(lefts.slice(0, 7)).size).toBe(7)
  expect(new Set(lefts.slice(6)).size).toBe(1)

  // The depth of the others is for a screen reader alone.
  const shown = await rowsOf(page).evaluateAll((rows) =>
    rows.flatMap((row) => [...row.querySelectorAll('span')].filter((one) => /^depth \d$/.test(one.textContent) && one.getBoundingClientRect().width > 1).map((one) => one.textContent)),
  )
  expect(shown).toEqual(['depth 7', 'depth 8'])
  await expect(regionOf(page, CHAIN).getByText('The chain has spent 0.00990 USD. No chain budget bounds it: its depth alone does.', { exact: true })).toBeVisible()
})

// Fails without: v-if="chain" on both in Run.vue.
test('the page of a run that is in no chain says nothing of one', async ({ page }) => {
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'triggered_by=chat')}`)
  await expect(routeMapOf(page)).toBeVisible()
  await expect(regionOf(page, CHAIN)).toHaveCount(0)
  await expect(page.getByRole('navigation', { name: CHAIN })).toHaveCount(0)
})

for (const [chain, filter] of [['seven', 'flow=paid-order-thanks'], ['312', 'flow=restock']] as const) {
  // Fails without: the wraps and the widths of RunChain.vue, or its narrow drawing.
  test(`the chain of ${chain} fits its box at every width`, async ({ page }) => {
    await openChain(page, filter)

    for (const width of ALL_WIDTHS) {
      await page.setViewportSize({ width, height: 900 })
      await fits(page, regionOf(page, CHAIN))
    }
  })
}

// Fails without: text-right of the status in RunChain.vue.
test("in a narrow box a run's status ends where its cost does, at the row's right edge", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 900 })
  await openChain(page, 'flow=supplier-follow-up')

  const ends = await rowsOf(page).evaluateAll((rows) =>
    rows.map((row) =>
      [/^(Done|Refused)$/, /^(no cost|\d+\.\d+ USD)$/].map((words) => {
        const said = [...row.querySelectorAll('span')].find((one) => one.checkVisibility() && words.test(one.textContent.trim()))!
        const drawn = document.createRange()
        drawn.selectNodeContents(said)

        return Math.round(drawn.getBoundingClientRect().right)
      }),
    ),
  )
  expect(ends).toHaveLength(5)
  expect([...new Set(ends.flat())]).toHaveLength(1)
})
