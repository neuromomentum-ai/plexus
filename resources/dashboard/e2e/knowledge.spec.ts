import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'

// A node's Knowledge field and the press that drafts a version again with the library's documents, against the demo's
// seeded flow `informed` (workbench/database/seeders/DemoSeeder.php): one draft, a chat trigger, the agent `answer` and
// an output. The demo's library holds `opening-hours` (one document), `prices` (two) and `house-rules` (one), and the three bases that the reading of the library is looked at with, of which `harbour-office` (three documents) and one with a name of 64 characters (one document) are offered to the agent, and `returns`, which holds no document, is not. The
// agent names four bases, which version 1 holds: `notes`, its own (two documents); `prices`, a copy of the library's
// from before the library moved on; `house-rules`, a copy as the library holds it now; and `closed-days`, a copy of a
// base the library does not have. Every text there is under 1 KiB, so every size is said as 1 KiB.
//
// The tests of this file share one database and run in the order written, because two of them make versions: the file
// runs only whole, on a freshly seeded database (make ui-e2e starts the demo afresh each time). It runs in a project of
// its own, on a demo and a database of its own, `demo-knowledge` (playwright.config.ts): saving adds a version to a
// flow, which the lists of flows and versions show beside every other.
test.describe.configure({ mode: 'serial' })

const CANVAS = '/plexus/flows/informed/versions'
// The demo's base with the longest name there may be: it is offered to this flow's agent beside the others.
const LONG = 'harbour-regulations-for-visiting-yachts-and-fishing-boats-2026-7'
const HELP =
  "Knowledge bases whose documents go after the instructions, whole, on every call, in the order they were ticked. Listed here: the bases this version holds, then the library's others. A base of the library is copied into the version when it is saved, and left out again when no node names it."
const BEHIND_WARNING =
  'Its documents have changed in the library since this copy was taken. "Draft with the current documents" makes a draft with them.'
const LEFT_OUT = 'A save that leaves it unticked leaves it out of the version.'
const LEFT_OUT_GONE = 'A save that leaves it unticked leaves it out of the version, and the library has none to take again.'
const BUTTON = 'Draft with the current documents'
const DRAFTED = 'Version 3 is version 1 with the documents as the library holds them now.'
const BEHIND = 'The documents of "prices" have changed in the library since this version was made.'
const GONE = '"closed-days" is no longer in the library: this version keeps the documents it was made with.'

const panelOf = (page: Page) => page.getByRole('complementary')
const knowledgeOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Knowledge', exact: true })
const sentenceOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })
/** What the canvas says of where the version stands, its documents among it. */
const standingOf = (page: Page) => page.getByText(/^(This is the active version|No version is active yet|Version \d+ is active)\./)
const buttonOf = (page: Page) => page.getByRole('button', { name: BUTTON, exact: true })
const isSave = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/informed\/versions$/.test(request.url())

/** Opens a version of `informed` and chooses the agent, from the list a narrow window opens or from the drawing. */
async function opened(page: Page, number = 1): Promise<void> {
  await page.goto(`${CANVAS}/${number}`)
  const list = page.getByRole('button', { name: 'answer Agent' })
  const card = page.locator('.vue-flow__node[data-id="answer"]')
  await expect(list.or(card)).toBeVisible()
  await ((await list.isVisible()) ? list : card).click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(knowledgeOf(page)).toBeVisible()
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

/** The names of the boxes of the group, in the order they stand. */
async function boxes(group: Locator): Promise<string[]> {
  const all = group.getByRole('checkbox')
  const names: string[] = []

  for (let i = 0; i < (await all.count()); i++) {
    names.push((await all.nth(i).evaluate((box) => (box as HTMLInputElement).labels?.[0]?.textContent ?? '')).replace(/\s+/g, ' ').trim())
  }

  return names
}

/** The paragraph of the group that says exactly these words. */
const lineOf = (group: Locator, words: string): Locator => group.locator('p').filter({ hasText: words })

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test("the agent's Knowledge group says its help, and each base with what stands under its box", async ({ page }) => {
  await opened(page)
  const group = knowledgeOf(page)

  await expect(panelOf(page).getByText(HELP, { exact: true })).toBeVisible()
  await expect(group).toHaveAccessibleDescription(HELP)
  // The version's own, sorted, then the library's it does not hold.
  expect(await boxes(group)).toEqual([
    'closed-days (no longer in the library)',
    'house-rules (from the library)',
    'notes',
    'prices (from the library)',
    'harbour-office (from the library)',
    `${LONG} (from the library)`,
    'opening-hours (from the library)',
  ])
  const ticked = await group.getByRole('checkbox').evaluateAll((all) => all.map((box) => (box as HTMLInputElement).checked))
  expect(ticked).toEqual([true, true, true, true, false, false, false])

  const named = (name: string) => group.getByRole('checkbox', { name, exact: true })
  await expect(named('closed-days (no longer in the library)')).toHaveAccessibleDescription('Version 1 holds it: 1 document, 1 KiB.')
  await expect(named('house-rules (from the library)')).toHaveAccessibleDescription('1 document, 1 KiB.')
  await expect(named('notes')).toHaveAccessibleDescription('Version 1 holds it: 2 documents, 1 KiB.')
  await expect(named('prices (from the library)')).toHaveAccessibleDescription(`1 document, 1 KiB. ${BEHIND_WARNING}`)
  await expect(named('opening-hours (from the library)')).toHaveAccessibleDescription('1 document, 1 KiB. Ticked, a save takes a copy of it.')

  // The names stand in the monospaced face, what is said after them in the muted ink; the warning, in its own ink, in words.
  await expect(group.getByText('prices', { exact: true })).toHaveCSS('font-family', /JetBrains Mono/)
  await expect(group.getByText('(from the library)', { exact: true }).first()).toHaveClass(/text-muted/)
  await expect(lineOf(group, BEHIND_WARNING)).toHaveClass(/text-warn-ink/)
  // Two bases of the library are offered and not held, each of one document of 1 KiB: both say it, in the muted ink.
  const offered = lineOf(group, '1 document, 1 KiB. Ticked, a save takes a copy of it.')
  await expect(offered).toHaveCount(2)
  for (const line of await offered.all()) {
    await expect(line).toHaveClass(/text-muted/)
  }
  // The warning under `prices` alone leads to the base, in its own ink and outside the box's description.
  const reads = group.getByRole('link')
  await expect(reads).toHaveCount(1)
  await expect(reads).toHaveText('Read the base')
  await expect(reads).toHaveAttribute('href', '/plexus/knowledge/prices')
  await expect(reads).toHaveClass(/text-warn-ink/)
  // It stands under `prices`: no box lies between that one and the link. Reached by the keyboard as any link is.
  const linkAt = (await reads.boundingBox())!
  const pricesAt = (await named('prices (from the library)').boundingBox())!
  expect(linkAt.y).toBeGreaterThan(pricesAt.y)
  for (const box of await group.getByRole('checkbox').all()) {
    const at = (await box.boundingBox())!
    expect(at.y < linkAt.y ? at.y <= pricesAt.y : true).toBe(true)
  }
  await reads.focus()
  await expect(reads).toBeFocused()

  await scan(page)
})

test("a copy of the library that a save would leave out says so once it is unticked, and a base that is the version's own does not", async ({ page }) => {
  const saves: Request[] = []
  page.on('request', (request) => isSave(request) && saves.push(request))
  await opened(page)
  const group = knowledgeOf(page)
  const named = (name: string) => group.getByRole('checkbox', { name, exact: true })

  // Ticked, none of the four says it.
  await expect(group.getByText(/leaves it out/)).toHaveCount(0)

  await named('house-rules (from the library)').uncheck()
  await expect(named('house-rules (from the library)')).toHaveAccessibleDescription(`1 document, 1 KiB. ${LEFT_OUT}`)
  await expect(lineOf(group, LEFT_OUT).first()).toHaveClass(/text-muted/)

  await named('closed-days (no longer in the library)').uncheck()
  await expect(named('closed-days (no longer in the library)')).toHaveAccessibleDescription(`Version 1 holds it: 1 document, 1 KiB. ${LEFT_OUT_GONE}`)

  // The behind copy keeps its warning and adds the line after it.
  await named('prices (from the library)').uncheck()
  await expect(named('prices (from the library)')).toHaveAccessibleDescription(`1 document, 1 KiB. ${BEHIND_WARNING} ${LEFT_OUT}`)

  // A base of the version's own is kept whatever is ticked: it says nothing of the kind.
  await named('notes').uncheck()
  await expect(named('notes')).toHaveAccessibleDescription('Version 1 holds it: 2 documents, 1 KiB.')

  // Ticked again, the line is gone.
  await named('house-rules (from the library)').check()
  await expect(named('house-rules (from the library)')).toHaveAccessibleDescription('1 document, 1 KiB.')
  expect(saves).toHaveLength(0)
})

test('a copy that another node of the graph names is not said to be left out, whether it is listed or mapped, and a base that is not named is', async ({ page }) => {
  // The answer of the version, but for two more nodes that name bases: `house-rules` in a list, `prices` in a map.
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as Record<string, any>
    body.version.graph.nodes.push(
      { id: 'other', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: { instructions: 'x', knowledge: ['house-rules'] } },
      { id: 'mapped', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: { instructions: 'x', knowledge: { first: 'prices' } } },
    )
    await route.fulfill({ response, json: body })
  })
  await opened(page)
  const group = knowledgeOf(page)
  const named = (name: string) => group.getByRole('checkbox', { name, exact: true })

  await named('house-rules (from the library)').uncheck()
  await named('prices (from the library)').uncheck()
  await named('closed-days (no longer in the library)').uncheck()

  await expect(named('house-rules (from the library)')).toHaveAccessibleDescription('1 document, 1 KiB.')
  await expect(named('prices (from the library)')).toHaveAccessibleDescription(`1 document, 1 KiB. ${BEHIND_WARNING}`)
  await expect(named('closed-days (no longer in the library)')).toHaveAccessibleDescription(`Version 1 holds it: 1 document, 1 KiB. ${LEFT_OUT_GONE}`)
  await expect(group.getByText(LEFT_OUT, { exact: true })).toHaveCount(0)
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the open form does not scroll sideways, and axe finds nothing', async ({ page }) => {
    await opened(page)
    await expect(lineOf(knowledgeOf(page), BEHIND_WARNING)).toBeVisible()
    await knowledgeOf(page).scrollIntoViewIfNeeded()

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test('the canvas of version 1 offers the press while the library is ahead of it, and not when the answer says it is not', async ({ page }) => {
  await page.goto(`${CANVAS}/1`)
  await expect(page.getByRole('heading', { name: 'Informed, version 1', level: 1 })).toBeVisible()
  await expect(standingOf(page)).toContainText(`${BEHIND} ${GONE}`)
  await expect(buttonOf(page)).toBeVisible()
  await expect(buttonOf(page)).not.toHaveAttribute('aria-disabled', 'true')

  // The same answers, but for a library that has not moved on from the copy of `prices`.
  await page.route(/\/plexus\/api\/(versions\/\d+|flows\/informed\/versions)$/, async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as Record<string, any>
    const rewrite = (version: any) => {
      if (version?.documents?.library) {
        version.documents.library.behind = []
      }
    }
    rewrite(body.version)
    ;(body.versions ?? []).forEach(rewrite)
    await route.fulfill({ response, json: body })
  })
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Informed, version 1', level: 1 })).toBeVisible()
  await expect(standingOf(page)).toContainText(GONE)
  await expect(standingOf(page)).not.toContainText('changed in the library')
  await expect(buttonOf(page)).toHaveCount(0)
})

test('ticking opening-hours and unticking house-rules makes version 2, which holds the one and offers the other', async ({ page }) => {
  const saves: Request[] = []
  page.on('request', (request) => isSave(request) && saves.push(request))
  await opened(page)
  const group = knowledgeOf(page)

  await group.getByRole('checkbox', { name: 'opening-hours (from the library)', exact: true }).check()
  await group.getByRole('checkbox', { name: 'house-rules (from the library)', exact: true }).uncheck()
  await expect(sentenceOf(page)).toContainText('The graph is valid')
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: 'Save as version 2', exact: true }).click()
  expect((await made).status()).toBe(201)
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/2$`))
  expect(saves).toHaveLength(1)

  await opened(page, 2)
  const saved = knowledgeOf(page)
  expect(await boxes(saved)).toEqual([
    'closed-days (no longer in the library)',
    'notes',
    'opening-hours (from the library)',
    'prices (from the library)',
    'harbour-office (from the library)',
    `${LONG} (from the library)`,
    'house-rules (from the library)',
  ])
  const named = (name: string) => saved.getByRole('checkbox', { name, exact: true })
  await expect(named('opening-hours (from the library)')).toBeChecked()
  await expect(named('opening-hours (from the library)')).toHaveAccessibleDescription('1 document, 1 KiB.')
  await expect(named('house-rules (from the library)')).not.toBeChecked()
  await expect(named('house-rules (from the library)')).toHaveAccessibleDescription('1 document, 1 KiB. Ticked, a save takes a copy of it.')
  await scan(page)
})

test('the press on version 1 arrives at version 3, which holds the library as it is now', async ({ page }) => {
  await page.goto(`${CANVAS}/1`)
  await expect(buttonOf(page)).toBeVisible()
  const made = page.waitForResponse((response) => response.request().method() === 'POST' && /\/plexus\/api\/versions\/\d+\/documents$/.test(response.url()))
  await buttonOf(page).click()
  expect((await made).status()).toBe(201)

  await expect(page).toHaveURL(new RegExp(`${CANVAS}/3$`))
  await expect(page.getByRole('status').filter({ hasText: DRAFTED })).toHaveText(DRAFTED)

  await opened(page, 3)
  const group = knowledgeOf(page)
  await expect(group.getByRole('checkbox', { name: 'prices (from the library)', exact: true })).toHaveAccessibleDescription('2 documents, 1 KiB.')
  await expect(group.getByText(BEHIND_WARNING)).toHaveCount(0)
  await expect(group.getByText('Its documents have changed in the library')).toHaveCount(0)
  await expect(group.getByRole('link', { name: 'Read the base' })).toHaveCount(0)
  await expect(group.getByRole('checkbox', { name: 'closed-days (no longer in the library)', exact: true })).toBeVisible()
  await expect(buttonOf(page)).toHaveCount(0)
})

test("version 1's card on the versions page says it is behind and that a base is gone, and offers the press", async ({ page }) => {
  await page.goto(CANVAS)
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2, exact: true }) })

  await expect(card.getByText(BEHIND, { exact: true })).toBeVisible()
  await expect(card.getByText(GONE, { exact: true })).toBeVisible()
  await expect(card.getByText(BEHIND, { exact: true })).toHaveClass(/text-warn-ink/)
  await expect(card.getByText(GONE, { exact: true })).toHaveClass(/text-muted/)
  await expect(card.getByRole('button', { name: `${BUTTON}, version 1`, exact: true })).toBeVisible()

  // Version 3 holds the library as it is now: it says no more than that a base is gone.
  const third = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 3', level: 2, exact: true }) })
  await expect(third.getByText(GONE, { exact: true })).toBeVisible()
  await expect(third.getByText(/changed in the library/)).toHaveCount(0)
  await expect(third.getByRole('button', { name: /^Draft with the current documents/ })).toHaveCount(0)
})
