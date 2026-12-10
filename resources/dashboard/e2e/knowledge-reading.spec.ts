import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'

// Reading the library of knowledge and one base, against the demo's seed (workbench/database/seeders/DemoSeeder.php):
// six bases. `harbour-office` (three documents of 1, 9 and 2 KiB, saved by ada@example.com on 3 Dec 2026 at 11:05 UTC)
// is held by the three versions of the flow `harbour`, version 3 as the library has it now, version 2 (a draft) and
// version 1 (the active one) as it had it before; `returns` holds no document; a base with a name of 64 characters, a
// description of 255, an author that is a long address and a document whose name is 255 bytes has no holder;
// and `house-rules`, `opening-hours` and `prices` are slice 1's, `house-rules` and `prices` held by the flow `informed`.
//
// It only reads, so it runs with the other files that read (the project `dashboard`): knowledge.spec.ts, which saves a
// version of `informed` and so changes what is counted of `prices` and `house-rules` here, runs after every one of them.

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const LONG = 'harbour-regulations-for-visiting-yachts-and-fishing-boats-2026-7'
const LEAD =
  'Documents an agent is given whole, with its instructions, on every call. A version keeps its own copy of each base it uses, so nothing here goes live until a new version is drafted and evaluated.'
const NOTE = "Documents can also come from the application's own code, as a source it registers. Those are listed on Components and are not edited here."
const NO_DOCUMENT = 'This base has no document yet. No node is offered it until it has one.'
const UNKNOWN = 'There is no knowledge base of that name in the library.'
const ASKED = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'
const OPENING_HOURS = [
  '# Opening hours',
  '',
  'The Harbour Office is open Monday to Friday, 9:00 to 17:00.',
  'It is closed on Saturdays, Sundays and public holidays.',
  'On the last working day of each month it closes at 15:00.',
].join('\n')

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

/** The cards of the library, by the heading each has. */
const cardOf = (page: Page, name: string): Locator =>
  page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name, level: 2, exact: true }) })

/** What a card says under a term of its list. */
const termOf = (card: Locator, term: string): Locator => card.locator('dt', { hasText: term }).locator('xpath=following-sibling::dd[1]')

/** A base as `GET api/knowledge` lists it, for an answer routed in place of the demo's. */
function listed(over: Record<string, unknown>): Record<string, unknown> {
  return {
    name: 'a-base',
    description: 'Says a thing.',
    documents: 1,
    bytes: 2048,
    author: null,
    saved_at: null,
    openable: true,
    held: { versions: 0, flows: 0, flow: null, behind: 0 },
    ...over,
  }
}

/** A base whose stored name breaks the rule: it has no page, and one who may edit can rename it or delete it by its row's id. */
const BROKEN = listed({
  id: 990001,
  name: 'Pricing & FAQ',
  description: null,
  documents: 2,
  bytes: 3072,
  openable: false,
  stamp: 1764324720,
  latest: 1764324730,
  held: { versions: 1, flows: 1, flow: 'Weekly summary', behind: 0 },
})
const BROKEN_LINE = 'This name breaks the rule, so the base has no page.'
const RENAME_LEAD =
  'This name breaks the rule, so the base has no page. Give it one that keeps the rule. Versions that hold it keep their copies under the old name, and say it is no longer in the library.'
const RENAME_HELP =
  'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. The new name is fixed once it is given: versions made after it hold their copies under it.'
const WARN_INK = 'rgb(146, 64, 14)'

/** The library as a route answers it: the broken base first among the sound, as one who may edit or only view. */
const brokenLibrary = (edit: boolean) => ({ bases: [BROKEN, listed({ name: 'sound' })], can: { edit }, actor: null })

async function library(page: Page): Promise<void> {
  await page.goto('/plexus/knowledge')
  await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
}

async function base(page: Page, name = 'harbour-office'): Promise<void> {
  await page.goto(`/plexus/knowledge/${name}`)
  await expect(page.getByRole('region', { name: 'Documents', exact: true })).toBeVisible()
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.describe('the head', () => {
  test('at 1280 px the seven sections share one row with the brand, Knowledge is marked on its pages, and the library leads to a base with focus on its heading', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 })
    await library(page)

    await test.step('at 1280 px the seven sections share one row with the brand, and Knowledge is marked on its pages', async () => {
      const sections = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')
      await expect(sections).toHaveText(['Flows', 'Runs', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings'])
      await expect(sections.filter({ hasText: 'Knowledge' })).toHaveAttribute('aria-current', 'page')
      await expect(sections.and(page.locator('[aria-current]'))).toHaveCount(1)
      const brand = (await page.getByRole('banner').getByRole('link', { name: 'Plexus' }).boundingBox())!
      for (const link of await sections.all()) {
        const at = (await link.boundingBox())!
        expect(at.y).toBeLessThanOrEqual(brand.y + brand.height)
        expect(at.y + at.height).toBeGreaterThanOrEqual(brand.y)
      }

      await cardOf(page, 'harbour-office').getByRole('link', { name: 'Open harbour-office' }).click()
      await expect(page.getByRole('heading', { name: 'harbour-office', level: 1 })).toBeVisible()
      await expect(sections.filter({ hasText: 'Knowledge' })).toHaveAttribute('aria-current', 'true')
      await expect(sections.and(page.locator('[aria-current]'))).toHaveCount(1)
      await expect(page).toHaveTitle('harbour-office · Plexus')
    })

    await test.step('leads to a base with focus on its heading', async () => {
      // Back to the library, which the page has just left by a click: the history, not a new load.
      await page.goBack()
      await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
      await cardOf(page, 'prices').getByRole('link', { name: 'Open prices' }).click()

      await expect(page).toHaveURL(/\/plexus\/knowledge\/prices$/)
      await expect(page.getByRole('heading', { name: 'prices', level: 1 })).toBeFocused()
    })
  })

  test('at 375 px the seven sections wrap in two rows under the brand, as J4 draws them, each at least 44 px high', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Back': 'Admin panel|/admin' })
    await library(page)

    const head = page.getByRole('banner')
    const brand = (await head.getByRole('link', { name: 'Plexus' }).boundingBox())!
    const names = ['Flows', 'Runs', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings']
    const boxes = await Promise.all(names.map(async (name) => (await head.getByRole('link', { name, exact: true }).boundingBox())!))
    for (const box of boxes) {
      expect(box.y).toBeGreaterThanOrEqual(brand.y + brand.height - 1)
      expect(box.height).toBeGreaterThanOrEqual(44)
      expect(box.x + box.width).toBeLessThanOrEqual(375)
    }
    // Flows to Knowledge on the first row, left to right; Components and Settings on the second, from Flows' left.
    const [first, second] = [boxes.slice(0, 5), boxes.slice(5)]
    for (const box of first) {
      expect(box.y).toBe(first[0]!.y)
    }
    for (const box of second) {
      expect(box.y).toBe(second[0]!.y)
    }
    expect(second[0]!.y).toBeGreaterThanOrEqual(first[0]!.y + first[0]!.height - 1)
    for (const row of [first, second]) {
      for (let at = 1; at < row.length; at += 1) {
        expect(row[at]!.x).toBeGreaterThan(row[at - 1]!.x)
      }
    }
    expect(second[0]!.x).toBe(first[0]!.x)
    await expect(head.getByRole('link', { name: 'Knowledge', exact: true })).toHaveAttribute('aria-current', 'page')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
})

test.describe('the library', () => {
  test('says what the library is, and lists each base with what it holds, who holds it and when it was saved', async ({ page }) => {
    await library(page)

    await expect(page).toHaveTitle('Knowledge · Plexus')
    await expect(page.getByRole('heading', { name: 'Knowledge', level: 1 })).toBeVisible()
    await expect(page.getByText(LEAD, { exact: true })).toBeVisible()
    await expect(page.getByRole('main').getByRole('heading', { level: 2 })).toHaveText(['harbour-office', LONG, 'house-rules', 'opening-hours', 'prices', 'returns'])
    await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(6)

    const office = cardOf(page, 'harbour-office')
    await expect(office.getByText('What the Harbour Office does, when it is open and how to reach it.', { exact: true })).toBeVisible()
    await expect(office.getByRole('heading').getByRole('link', { name: 'harbour-office', exact: true })).toHaveAttribute('href', '/plexus/knowledge/harbour-office')
    await expect(office.getByRole('link', { name: 'Open harbour-office' })).toHaveClass(/primary-action/)
    await expect(office.locator('dt')).toHaveText(['Documents', 'Held by', 'Saved'])
    await expect(termOf(office, 'Documents')).toHaveText('3 documents, 12 KiB')
    await expect(termOf(office, 'Held by')).toHaveText('3 versions of Harbour assistant, 2 behind the library')
    await expect(termOf(office, 'Saved')).toHaveText('3 Dec 2026, 11:05 UTC, by ada@example.com')
    await expect(page.getByRole('heading', { name: 'harbour-office', level: 2 })).toHaveCSS('font-family', /JetBrains Mono/)

    const long = cardOf(page, LONG)
    await expect(long.getByRole('link', { name: `Open ${LONG}` })).toBeVisible()
    await expect(termOf(long, 'Documents')).toHaveText('1 document, 1 KiB')
    await expect(termOf(long, 'Held by')).toHaveText('No version yet')
    await expect(termOf(long, 'Held by')).toHaveClass(/text-muted/)
    await expect(termOf(long, 'Saved')).toHaveText(/^3 Dec 2026, 11:35 UTC, by harbour-regulations\.editorial-board\.of-the-harbour-office@visitors\.harbour-authority\.example$/)

    // Slice 1's, as it left them: a base held as the library has it, one behind it, one held by none.
    const rules = cardOf(page, 'house-rules')
    await expect(rules.getByText('No description.', { exact: true })).toHaveClass(/text-muted/)
    await expect(termOf(rules, 'Documents')).toHaveText('1 document, 1 KiB')
    await expect(termOf(rules, 'Held by')).toHaveText('1 version of Informed')
    // The time of seeding: its shape, not its minute.
    await expect(termOf(rules, 'Saved')).toHaveText(/^\d{1,2} \w{3} \d{4}, \d{2}:\d{2} UTC, by ada@example\.com$/)
    await expect(termOf(cardOf(page, 'prices'), 'Documents')).toHaveText('2 documents, 1 KiB')
    await expect(termOf(cardOf(page, 'prices'), 'Held by')).toHaveText('1 version of Informed, one behind the library')
    await expect(termOf(cardOf(page, 'opening-hours'), 'Held by')).toHaveText('No version yet')
    await expect(cardOf(page, 'opening-hours').getByText('When the Quay Desk is open.', { exact: true })).toBeVisible()

    // A base with no document says so first, has "None", no "Held by", and no "No description.".
    const empty = cardOf(page, 'returns')
    await expect(empty.getByText(NO_DOCUMENT, { exact: true })).toBeVisible()
    await expect(empty.getByText(NO_DOCUMENT, { exact: true }).locator('xpath=..')).toHaveClass(/text-warn-ink/)
    await expect(empty.locator('dt')).toHaveText(['Documents', 'Saved'])
    await expect(termOf(empty, 'Documents')).toHaveText('None')
    await expect(termOf(empty, 'Documents')).toHaveClass(/text-muted/)
    await expect(termOf(empty, 'Saved')).toHaveText('3 Dec 2026, 11:20 UTC, by ada@example.com')
    await expect(empty.getByText('No description.')).toHaveCount(0)
    await expect(empty.getByRole('link', { name: 'Open returns' })).toBeVisible()

    await expect(page.getByText(NOTE, { exact: true })).toBeVisible()
    await expect(page.getByRole('main').getByRole('list')).toHaveAttribute('role', 'list')
  })

  test('says so when it is empty, and still says where the other documents come from', async ({ page }) => {
    await page.route('**/plexus/api/knowledge', (route) => route.fulfill({ json: { bases: [] } }))
    await page.goto('/plexus/knowledge')

    await expect(page.getByText('There are no knowledge bases yet.', { exact: true })).toBeVisible()
    await expect(page.getByText(NOTE, { exact: true })).toBeVisible()
    await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(0)
  })

  test('a base emptied of its documents that versions still hold says the warning and who holds it', async ({ page }) => {
    await page.route('**/plexus/api/knowledge', (route) =>
      route.fulfill({
        json: { bases: [listed({ name: 'emptied', description: null, documents: 0, bytes: 0, held: { versions: 2, flows: 1, flow: 'Harbour assistant', behind: 2 } })] },
      }),
    )
    await page.goto('/plexus/knowledge')

    const card = cardOf(page, 'emptied')
    await expect(card.getByText(NO_DOCUMENT, { exact: true })).toBeVisible()
    await expect(card.locator('dt')).toHaveText(['Documents', 'Held by'])
    await expect(termOf(card, 'Documents')).toHaveText('None')
    await expect(termOf(card, 'Held by')).toHaveText('2 versions of Harbour assistant, 2 behind the library')
    await expect(termOf(card, 'Held by')).not.toHaveClass(/text-muted/)
  })

  test('links a base and draws its Open exactly when the library says its page opens it', async ({ page }) => {
    await page.route('**/plexus/api/knowledge', (route) =>
      route.fulfill({ json: { bases: [listed({ name: 'Not_A_Name', openable: false }), listed({ name: 'sound', openable: true })] } }),
    )
    await page.goto('/plexus/knowledge')

    await expect(cardOf(page, 'Not_A_Name')).toBeVisible()
    await expect(cardOf(page, 'Not_A_Name').getByRole('link')).toHaveCount(0)
    await expect(cardOf(page, 'sound').getByRole('link')).toHaveCount(2)
  })

  test('a base whose name breaks the rule says so on its card, and offers Rename and Delete to one who may edit and none to one who may only view', async ({ page }) => {
    // Fails without: the card's line and buttons in `Knowledge.vue`.
    let edit = true
    await page.route('**/plexus/api/knowledge', (route) => route.fulfill({ json: brokenLibrary(edit) }))
    await page.goto('/plexus/knowledge')

    const card = cardOf(page, 'Pricing & FAQ')
    const line = card.getByText(BROKEN_LINE, { exact: true })
    await expect(line).toBeVisible()
    expect(await line.evaluate((element) => getComputedStyle(element).color)).toBe(WARN_INK)
    await expect(card.getByRole('button', { name: 'Rename Pricing & FAQ', exact: true })).toBeVisible()
    await expect(card.getByRole('button', { name: 'Delete Pricing & FAQ', exact: true })).toBeVisible()
    await expect(card.getByRole('link')).toHaveCount(0)

    edit = false
    await page.reload()
    await expect(cardOf(page, 'Pricing & FAQ').getByText(BROKEN_LINE, { exact: true })).toBeVisible()
    await expect(cardOf(page, 'Pricing & FAQ').getByRole('button')).toHaveCount(0)
    await expect(cardOf(page, 'Pricing & FAQ').getByRole('link')).toHaveCount(0)
  })

  test("Rename opens M6's dialog with the focus in Name; a rename sends the name and the stamp to the row's id, and the library is read again and says it", async ({ page }) => {
    // Fails without: `emit('renamed', …)` in `submit()` of RenameKnowledge.vue (tried by taking it out: red at "Pricing & FAQ is renamed pricing-faq."). The PUT, the body and the opening of the dialog are held by the same test but were not tried alone.
    let renamed = false
    const bodies: unknown[] = []
    await page.route('**/plexus/api/knowledge', (route) =>
      route.fulfill({ json: renamed ? { bases: [listed({ id: 990001, name: 'pricing-faq', openable: true, stamp: 1764324800, latest: 1764324800 }), listed({ name: 'sound' })], can: { edit: true }, actor: null } : brokenLibrary(true) }),
    )
    await page.route('**/plexus/api/knowledge-rows/990001/name', (route) => {
      bodies.push(route.request().postDataJSON())
      renamed = true

      return route.fulfill({ json: { written: { id: 990001, name: 'pricing-faq', stamp: 1764324800, latest: 1764324800 } } })
    })
    await page.goto('/plexus/knowledge')

    await cardOf(page, 'Pricing & FAQ').getByRole('button', { name: 'Rename Pricing & FAQ', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Rename Pricing & FAQ', exact: true })
    await expect(dialog).toBeVisible()
    await expect(dialog).toHaveAccessibleDescription(RENAME_LEAD)
    const name = dialog.getByRole('textbox', { name: 'Name', exact: true })
    await expect(name).toBeFocused()
    await expect(name).toHaveValue('')
    await expect(name).toHaveAccessibleDescription(RENAME_HELP)

    await name.fill('pricing-faq')
    await dialog.getByRole('button', { name: 'Rename the knowledge base', exact: true }).click()
    await expect(dialog).toBeHidden()
    expect(bodies).toEqual([{ name: 'pricing-faq', stamp: 1764324720 }])
    await expect(page.getByRole('status').filter({ hasText: 'is renamed' })).toHaveText('Pricing & FAQ is renamed pricing-faq.')
    await expect(page.getByRole('heading', { name: 'Knowledge', level: 1 })).toBeFocused()
    await expect(cardOf(page, 'pricing-faq').getByRole('link', { name: 'Open pricing-faq' })).toBeVisible()
    await expect(cardOf(page, 'Pricing & FAQ')).toHaveCount(0)
  })

  test("a rename refused is said in the dialog: a name's problem under Name, a name held above the buttons, a fixed name with Read it again; Cancel sends nothing", async ({ page }) => {
    // Fails without: `renameOutcome()` used in `RenameKnowledge.vue`.
    const answers: { status: number; json: unknown }[] = [
      { status: 422, json: { message: 'The knowledge has problems.', problems: { name: ['name must be at most 64 characters'] } } },
      { status: 409, json: { message: 'A knowledge base of that name is in the library already.' } },
      { status: 409, json: { message: 'A name that keeps the rule is fixed once the base is made: versions hold their copies under it.' } },
    ]
    let gone = false
    let reads = 0
    await page.route('**/plexus/api/knowledge', (route) => {
      reads++

      return route.fulfill({ json: gone ? { bases: [listed({ name: 'sound' })], can: { edit: true }, actor: null } : brokenLibrary(true) })
    })
    const puts: unknown[] = []
    await page.route('**/plexus/api/knowledge-rows/990001/name', (route) => {
      puts.push(route.request().postDataJSON())

      return route.fulfill(answers[puts.length - 1]!)
    })
    await page.goto('/plexus/knowledge')

    const open = cardOf(page, 'Pricing & FAQ').getByRole('button', { name: 'Rename Pricing & FAQ', exact: true })
    const dialog = page.getByRole('dialog', { name: 'Rename Pricing & FAQ', exact: true })
    const name = dialog.getByRole('textbox', { name: 'Name', exact: true })
    const press = dialog.getByRole('button', { name: 'Rename the knowledge base', exact: true })

    // Cancel sends nothing, and gives the focus back to the button that opened the dialog.
    await open.click()
    await name.fill('pricing-faq')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(open).toBeFocused()
    expect(puts).toEqual([])

    // The name `new`, and a name that holds half of a character, are refused by the page, under Name, and nothing is sent.
    await open.click()
    await name.fill('new')
    await press.click()
    await expect(name).toHaveAccessibleDescription(/"new" is the address of the form for a new knowledge base: choose another name\./)
    await expect(name).toBeFocused()
    await name.evaluate((element) => {
      ;(element as HTMLInputElement).value = `half${String.fromCharCode(0xd800)}`
      element.dispatchEvent(new Event('input', { bubbles: true }))
    })
    await press.click()
    await expect(name).toHaveAccessibleDescription(/name must be valid UTF-8/)
    await expect(name).toBeFocused()
    expect(puts).toEqual([])

    // A problem of the name is said under Name, with the focus on it.
    await name.fill('x'.repeat(65))
    await press.click()
    await expect(name).toHaveAccessibleDescription(/name must be at most 64 characters/)
    await expect(name).toHaveAttribute('aria-invalid', 'true')
    await expect(name).toBeFocused()
    await expect(dialog.getByRole('alert')).toHaveCount(0)

    // A name held is said above the buttons, and the button stays.
    await name.fill('pricing')
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('A knowledge base of that name is in the library already.')
    await expect(dialog.getByRole('button', { name: 'Read it again', exact: true })).toHaveCount(0)
    await expect(press).toBeVisible()

    // A name that keeps the rule is fixed: "Read it again" takes the place of the button, and reads the library again.
    await name.fill('pricing-2')
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('A name that keeps the rule is fixed once the base is made: versions hold their copies under it.')
    await expect(press).toHaveCount(0)
    expect(puts).toHaveLength(3)
    gone = true
    const before = reads
    await dialog.getByRole('button', { name: 'Read it again', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect.poll(() => reads).toBeGreaterThan(before)
    await expect(cardOf(page, 'Pricing & FAQ')).toHaveCount(0)
    await expect(cardOf(page, 'sound')).toBeVisible()
    // The card that held the opening button is gone: the page's heading has the focus.
    await expect(page.getByRole('heading', { name: 'Knowledge', level: 1 })).toBeFocused()
  })

  test("Delete asks as a base's delete does and deletes by the row's id with its latest stamp", async ({ page }) => {
    // Fails without: `deletePath()` in `DeleteKnowledge.vue`.
    let deleted = false
    const bodies: unknown[] = []
    await page.route('**/plexus/api/knowledge', (route) =>
      route.fulfill({ json: deleted ? { bases: [listed({ name: 'sound' })], can: { edit: true }, actor: null } : brokenLibrary(true) }),
    )
    await page.route('**/plexus/api/knowledge-rows/990001', (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }
      bodies.push(route.request().postDataJSON())
      deleted = true

      return route.fulfill({ json: { deleted: true } })
    })
    await page.goto('/plexus/knowledge')

    await cardOf(page, 'Pricing & FAQ').getByRole('button', { name: 'Delete Pricing & FAQ', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete Pricing & FAQ?', exact: true })
    await expect(dialog).toBeVisible()
    await expect(dialog).toHaveAccessibleDescription('Its 2 documents are deleted with it. 1 version holds it and keeps its copy. This cannot be undone.')
    await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
    await dialog.getByRole('button', { name: 'Delete the knowledge base', exact: true }).click()

    await expect(dialog).toBeHidden()
    expect(bodies).toEqual([{ stamp: 1764324730 }])
    await expect(page.getByRole('status').filter({ hasText: 'is deleted' })).toHaveText('Pricing & FAQ is deleted.')
    await expect(cardOf(page, 'Pricing & FAQ')).toHaveCount(0)
  })

  test("a delete refused because another renamed the base meanwhile says the base has changed and offers \"Read it again\" in place of the delete", async ({ page }) => {
    // Fails without: the RENAME.fixed branch of `deleteOutcome()` in write.ts.
    await page.route('**/plexus/api/knowledge', (route) => route.fulfill({ json: brokenLibrary(true) }))
    await page.route('**/plexus/api/knowledge-rows/990001', (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }

      return route.fulfill({ status: 409, json: { message: 'A name that keeps the rule is fixed once the base is made: versions hold their copies under it.' } })
    })
    await page.goto('/plexus/knowledge')

    await cardOf(page, 'Pricing & FAQ').getByRole('button', { name: 'Delete Pricing & FAQ', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete Pricing & FAQ?', exact: true })
    await dialog.getByRole('button', { name: 'Delete the knowledge base', exact: true }).click()

    await expect(dialog.getByRole('alert')).toHaveText('This knowledge base has been changed since you opened it: read it again before you delete it.')
    await expect(dialog.getByRole('button', { name: 'Read it again', exact: true })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Delete the knowledge base', exact: true })).toHaveCount(0)
  })

  test('the card, the rename dialog and the delete\'s question scroll nothing sideways at 375 px, and axe finds nothing', async ({ page }) => {
    // A pin: no line of the card or the dialogs is the one that keeps the page from scrolling sideways. Tried by hand: the card's line in a light ink in place of `text-warn-ink` (Knowledge.vue) is seen red by axe (color-contrast); the rename dialog's width taken out, or 600 px wide, leaves it green (a dialog is fixed, so it adds nothing to what the document scrolls).
    await page.setViewportSize({ width: 375, height: 812 })
    await page.route('**/plexus/api/knowledge', (route) => route.fulfill({ json: brokenLibrary(true) }))
    await page.goto('/plexus/knowledge')
    const card = cardOf(page, 'Pricing & FAQ')
    await expect(card.getByText(BROKEN_LINE, { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await card.getByRole('button', { name: 'Rename Pricing & FAQ', exact: true }).click()
    const rename = page.getByRole('dialog', { name: 'Rename Pricing & FAQ', exact: true })
    await rename.getByRole('textbox', { name: 'Name', exact: true }).fill('pricing-faq')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await rename.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(rename).toBeHidden()

    await card.getByRole('button', { name: 'Delete Pricing & FAQ', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Delete Pricing & FAQ?', exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('a name that needs encoding is linked encoded, and its page asks the library by it', async ({ page }) => {
    const name = 'a b%#'
    const asked: string[] = []
    await page.route('**/plexus/api/knowledge', (route) => route.fulfill({ json: { bases: [listed({ name })] } }))
    await page.route(/\/plexus\/api\/knowledge\/.+/, (route) => {
      asked.push(new URL(route.request().url()).pathname)
      return route.fulfill({ json: { base: { ...listed({ name }), contents: [], versions: [] } } })
    })
    await page.goto('/plexus/knowledge')

    await expect(cardOf(page, name).getByRole('link', { name: `Open ${name}` })).toHaveAttribute('href', '/plexus/knowledge/a%20b%25%23')
    await cardOf(page, name).getByRole('link', { name: `Open ${name}` }).click()
    await expect(page.getByRole('heading', { name, level: 1, exact: true })).toBeVisible()
    await expect(page.getByText(NO_DOCUMENT, { exact: true })).toBeVisible()
    expect(asked).toEqual(['/plexus/api/knowledge/a%20b%25%23'])
  })
})

test.describe('one base', () => {
  test('harbour-office: its crumb, its line, what a node is sent, and its three documents in order, each closed', async ({ page }) => {
    // Read as one who may only view: what one who may edit is drawn besides is the controls' own test, below.
    await page.setExtraHTTPHeaders(VIEWER)
    await base(page)

    await expect(page.getByRole('heading', { name: 'harbour-office', level: 1 })).toBeVisible()
    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumb.getByRole('link', { name: 'Knowledge' })).toHaveAttribute('href', '/plexus/knowledge')
    await expect(crumb).toHaveText(/^Knowledge\s*\/\s*harbour-office$/)
    await expect(crumb.locator('[aria-current="page"]')).toHaveText('harbour-office')
    await expect(crumb.locator('[aria-current="page"]')).toHaveCSS('font-weight', '600')
    await expect(page.getByText('What the Harbour Office does, when it is open and how to reach it.', { exact: true })).toBeVisible()
    await expect(page.getByText('Saved on 3 Dec 2026, 11:05 UTC, by ada@example.com.', { exact: true })).toBeVisible()

    const documents = page.getByRole('region', { name: 'Documents', exact: true })
    await expect(documents.getByText('A node given this base is sent all of it, in this order, with every call: 3 documents, 12 KiB.', { exact: true })).toBeVisible()
    await expect(documents.locator('ol')).toHaveAttribute('role', 'list')
    const items = documents.getByRole('listitem')
    await expect(items).toHaveCount(3)
    await expect(items.getByRole('heading', { level: 3 })).toHaveText(['Opening hours.md', 'Services.md', 'Contact.txt'])
    // A file's name is monospaced, as every file's name in the dashboard.
    await expect(items.getByRole('heading', { level: 3 }).first()).toHaveCSS('font-family', /JetBrains Mono/)
    await expect(items.locator('span.w-5')).toHaveText(['1', '2', '3'])
    await expect(items.filter({ hasText: 'Opening hours.md' }).getByText('1 KiB', { exact: true })).toBeVisible()
    await expect(items.filter({ hasText: 'Services.md' }).getByText('9 KiB', { exact: true })).toBeVisible()
    await expect(items.filter({ hasText: 'Contact.txt' }).getByText('2 KiB', { exact: true })).toBeVisible()
    await expect(documents.locator('details')).toHaveCount(3)
    expect(await documents.locator('details').evaluateAll((all) => all.map((one) => (one as HTMLDetailsElement).open))).toEqual([false, false, false])

    // Each summary is told apart by a screen reader.
    await expect(documents.locator('summary')).toHaveText(['Its text of Opening hours.md', 'Its text of Services.md', 'Its text of Contact.txt'])
    await expect(documents.locator('summary').first()).toHaveAccessibleName('Its text of Opening hours.md')
    await expect(documents.locator('summary').first().locator('.sr-only')).toHaveText(' of Opening hours.md')

    // No button, no link and no form of writing the library.
    await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
    await expect(page.getByRole('main').locator('form')).toHaveCount(0)
  })

  test('its first text, opened with the keyboard, stands with its line breaks', async ({ page }) => {
    await base(page)
    const first = page.locator('summary').first()
    await first.focus()
    await page.keyboard.press('Enter')

    const text = page.locator('details').first().locator('pre')
    await expect(text).toBeVisible()
    expect(await text.evaluate((pre) => pre.textContent)).toBe(OPENING_HOURS)
    await expect(text).toHaveCSS('white-space', 'pre-wrap')
    expect(await text.evaluate((pre) => pre.getBoundingClientRect().height)).toBeGreaterThan(4 * 18)
    await page.keyboard.press('Enter')
    await expect(text).toBeHidden()
  })

  test('a text with markup is shown as text, and a word of 300 characters stays inside the window', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await base(page)
    await page.locator('summary', { hasText: 'Services.md' }).click()

    const text = page.locator('details').nth(1).locator('pre')
    await expect(text).toBeVisible()
    expect(await text.evaluate((pre) => pre.textContent!.split('\n')[0])).toBe(ASKED)
    await expect(page.getByRole('main').locator('img')).toHaveCount(0)
    expect(await page.title()).toBe('harbour-office · Plexus')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    const at = (await text.boundingBox())!
    expect(at.x + at.width).toBeLessThanOrEqual(375)
  })

  test('the three versions that hold it, in order, each with its sentence and its ink, each a way to its canvas', async ({ page }) => {
    await base(page)

    const held = page.getByRole('region', { name: 'Versions that hold it', exact: true })
    await expect(
      held.getByText('Each keeps the documents it was made with. Changing them here changes none of them: "Draft with the current documents", on a version, makes a draft with these.', { exact: true }),
    ).toBeVisible()
    await expect(held.locator('ul')).toHaveAttribute('role', 'list')
    const rows = held.getByRole('listitem')
    await expect(rows).toHaveCount(3)

    const third = rows.nth(0)
    await expect(third.getByRole('link')).toHaveText('Harbour assistant, version 3')
    await expect(third.getByText('Draft', { exact: true })).toBeVisible()
    await expect(third.getByText('Holds the documents as the library has them.', { exact: true })).toHaveClass(/text-muted/)

    const second = rows.nth(1)
    await expect(second.getByRole('link')).toHaveText('Harbour assistant, version 2')
    await expect(second.getByText('Draft', { exact: true })).toBeVisible()
    await expect(second.getByText("Its documents are not the library's any more.", { exact: true })).toHaveClass(/text-muted/)

    const first = rows.nth(2)
    await expect(first.getByRole('link')).toHaveText('Harbour assistant, version 1')
    await expect(first.getByText('Active', { exact: true })).toBeVisible()
    await expect(first.getByText("Its documents are not the library's any more, and it answers with them.", { exact: true })).toHaveClass(/text-warn-ink/)

    await expect(first.getByRole('link')).toHaveAttribute('href', '/plexus/flows/harbour/versions/1')
    await first.getByRole('link').click()
    await expect(page).toHaveURL(/\/plexus\/flows\/harbour\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Harbour assistant, version 1', level: 1 })).toBeVisible()
  })

  test('opening-hours: no version holds it yet; house-rules: no description', async ({ page }) => {
    await base(page, 'opening-hours')
    await expect(page.getByRole('region', { name: 'Versions that hold it' }).getByText('No version holds it yet.', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Documents', exact: true }).getByRole('listitem')).toHaveCount(1)

    await base(page, 'house-rules')
    await expect(page.getByText('No description.', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Versions that hold it' }).getByRole('link', { name: /^Informed, version 1$/ })).toBeVisible()
  })

  test('returns: its warning in place of the line of what a node is sent, and no document', async ({ page }) => {
    await base(page, 'returns')

    const documents = page.getByRole('region', { name: 'Documents', exact: true })
    await expect(documents.getByText(NO_DOCUMENT, { exact: true }).locator('xpath=..')).toHaveClass(/text-warn-ink/)
    await expect(documents.getByText(/A node given this base is sent all of it/)).toHaveCount(0)
    await expect(documents.getByRole('listitem')).toHaveCount(0)
    await expect(documents.locator('details')).toHaveCount(0)
    await expect(page.getByText('Saved on 3 Dec 2026, 11:20 UTC, by ada@example.com.', { exact: true })).toBeVisible()
  })

  test('says what a holder of a base that has no document now keeps, in the ink of its state', async ({ page }) => {
    await page.route('**/plexus/api/knowledge/returns', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { base: Record<string, unknown> }
      body.base.versions = [
        { id: 1, number: 2, state: 'draft', flow: { slug: 'harbour', name: 'Harbour assistant' }, library: 'gone' },
        { id: 2, number: 1, state: 'active', flow: { slug: 'harbour', name: 'Harbour assistant' }, library: 'gone' },
      ]
      await route.fulfill({ response: real, json: body })
    })
    await base(page, 'returns')

    const rows = page.getByRole('region', { name: 'Versions that hold it' }).getByRole('listitem')
    await expect(rows.nth(0).getByText('Keeps the documents it was made with; the library has none now.', { exact: true })).toHaveClass(/text-muted/)
    await expect(rows.nth(1).getByText('Keeps the documents it was made with, and answers with them; the library has none now.', { exact: true })).toHaveClass(/text-warn-ink/)
  })

  test('going from one base to another, the former base\'s description and date are not shown under the new name while it is read', async ({ page }) => {
    let release: () => void = () => {}
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    await page.route('**/plexus/api/knowledge/prices', async (route) => {
      await held
      await route.continue()
    })
    await base(page)
    const former = 'What the Harbour Office does, when it is open and how to reach it.'
    await expect(page.getByText(former, { exact: true })).toBeVisible()

    // The same component, its address changed as the history does it: no reload, the router follows the popstate.
    await page.evaluate(() => {
      history.pushState({}, '', '/plexus/knowledge/prices')
      dispatchEvent(new PopStateEvent('popstate'))
    })

    await expect(page.getByRole('heading', { name: 'prices', level: 1 })).toBeVisible()
    await expect(page.getByRole('main').getByRole('status')).toHaveText('Reading…')
    await expect(page.getByText(former, { exact: true })).toHaveCount(0)
    await expect(page.getByText(/^Saved on 3 Dec 2026, 11:05 UTC/)).toHaveCount(0)
    release()
    await expect(page.getByText('What a berth costs.', { exact: true })).toBeVisible()
    await expect(page.getByText(former, { exact: true })).toHaveCount(0)
  })

  test('a name the library has none of: the page says so under its heading', async ({ page }) => {
    for (const name of ['no-such-base', 'Not_A_Name', 'a--b', '12']) {
      await test.step(`${name}: the library has none of that name, and the page says so under its heading`, async () => {
        await page.goto(`/plexus/knowledge/${name}`)

        await expect(page.getByRole('heading', { name, level: 1, exact: true })).toBeVisible()
        await expect(page.getByRole('main').getByRole('status')).toHaveText(UNKNOWN)
        await expect(page.getByRole('region')).toHaveCount(0)
      })
    }
  })

  for (const [what, address, api] of [
    ['the library', '/plexus/knowledge', '**/plexus/api/knowledge'],
    ['a base', '/plexus/knowledge/harbour-office', '**/plexus/api/knowledge/harbour-office'],
  ] as const) {
    test(`${what}: says it is reading while it reads, and that it could not read when the read fails`, async ({ page }) => {
      let release: () => void = () => {}
      const held = new Promise<void>((resolve) => {
        release = resolve
      })
      await page.route(api, async (route) => {
        await held
        await route.fulfill({ status: 500, json: { message: 'Server Error' } })
      })
      await page.goto(address)

      const status = page.getByRole('main').getByRole('status')
      await expect(status).toHaveText('Reading…')
      release()
      await expect(status).toHaveText('The dashboard could not read this. Reload the page.')
      await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(0)
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
    })
  }
})

// What the pages hold of writing the library, said by what each page holds and not by a list of names it must not hold.
// One who may only view: no button at all (a `summary` is no button), and the links that are the page's own, by their
// names, in order. One who may edit: those, with exactly the controls of slice 3 so far, by their names, in order (the list
// grows as the slice draws its other controls).
const LIBRARY_LINKS = ['harbour-office', 'Open harbour-office', LONG, `Open ${LONG}`, 'house-rules', 'Open house-rules', 'opening-hours', 'Open opening-hours', 'prices', 'Open prices', 'returns', 'Open returns']
const HOLDER_LINKS = ['Harbour assistant, version 3', 'Harbour assistant, version 2', 'Harbour assistant, version 1']

test.describe('no way of writing the library', () => {
  test("one who may only view sees no button and only the page's own links on either page", async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)

    for (const [address, links] of [
      ['/plexus/knowledge', LIBRARY_LINKS],
      ['/plexus/knowledge/harbour-office', ['Knowledge', ...HOLDER_LINKS]],
      ['/plexus/knowledge/returns', ['Knowledge']],
    ] as const) {
      await page.goto(address)
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
      await expect(page.getByRole('main').getByRole('status')).toHaveText('')
      await expect(page.getByRole('main').getByRole('button'), address).toHaveCount(0)
      const found = page.getByRole('main').getByRole('link')
      await expect(found, address).toHaveCount(links.length)
      for (const [at, name] of links.entries()) {
        await expect(found.nth(at), `${address}, link ${at + 1}`).toHaveAccessibleName(name)
      }
      await expect(page.getByRole('main').locator('form, input, textarea, select'), address).toHaveCount(0)
    }
  })

  test('one who may edit sees exactly the controls of writing, by their names, in order, on each of the three pages', async ({ page }) => {
    for (const [address, links, buttons] of [
      ['/plexus/knowledge', ['New knowledge base', ...LIBRARY_LINKS], []],
      ['/plexus/knowledge/harbour-office', ['Knowledge', 'Edit the description', 'Add a document', 'Edit Opening hours.md', 'Edit Services.md', 'Edit Contact.txt', ...HOLDER_LINKS], ['Delete', 'Upload files', 'Move up Opening hours.md', 'Move down Opening hours.md', 'Delete Opening hours.md', 'Move up Services.md', 'Move down Services.md', 'Delete Services.md', 'Move up Contact.txt', 'Move down Contact.txt', 'Delete Contact.txt']],
      ['/plexus/knowledge/returns', ['Knowledge', 'Edit the description', 'Add a document'], ['Delete', 'Upload files']],
    ] as const) {
      await page.goto(address)
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
      await expect(page.getByRole('main').getByRole('status')).toHaveText('')
      const found = page.getByRole('main').getByRole('link')
      await expect(found, address).toHaveCount(links.length)
      for (const [at, name] of links.entries()) {
        await expect(found.nth(at), `${address}, link ${at + 1}`).toHaveAccessibleName(name)
      }
      const pressed = page.getByRole('main').getByRole('button')
      await expect(pressed, address).toHaveCount(buttons.length)
      for (const [at, name] of buttons.entries()) {
        await expect(pressed.nth(at), `${address}, button ${at + 1}`).toHaveAccessibleName(name)
      }
      // The only form a page may hold is the question before a delete, and it is not there until it is asked.
      await expect(page.getByRole('main').locator('form, input, textarea, select'), address).toHaveCount(0)
    }
  })
})

test.describe('at the width of a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the library, with the base of the longest name, scrolls nothing sideways and holds under axe', async ({ page }) => {
    await library(page)
    await expect(cardOf(page, LONG)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('the base of the longest name: its name twice, its long description, its long author and its long document name', async ({ page }) => {
    await base(page, LONG)
    await expect(page.getByRole('heading', { name: LONG, level: 1 })).toBeVisible()
    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumb.getByRole('link', { name: 'Knowledge' })).toBeVisible()
    await expect(crumb).toHaveText(new RegExp(`^Knowledge\\s*/\\s*${LONG}$`))
    await expect(crumb.locator('[aria-current="page"]')).toHaveText(LONG)
    await expect(crumb.locator('[aria-current="page"]')).toBeInViewport({ ratio: 1 })
    await expect(page.getByText(/^Saved on 3 Dec 2026, 11:35 UTC, by harbour-regulations\.editorial-board/)).toBeVisible()
    await expect(page.getByRole('heading', { level: 3 })).toHaveText([/^Regulations-for-visiting-yachts-and-fishing-boats-x+\.md$/])
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('a name of 64 letters with no hyphen to break at stands inside the window, in the crumb and in the heading', async ({ page }) => {
    const name = 'm'.repeat(64)
    await page.route(`**/plexus/api/knowledge/${name}`, (route) =>
      route.fulfill({ json: { base: { ...listed({ name, documents: 0, bytes: 0 }), contents: [], versions: [] } } }),
    )
    await page.goto(`/plexus/knowledge/${name}`)

    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' }).locator('[aria-current="page"]')
    await expect(crumb).toHaveText(name)
    await expect(crumb).toBeInViewport({ ratio: 1 })
    await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('a text of 256 KiB: the page is drawn and its holders are reached', async ({ page }) => {
    const line = `${'A sentence of the document that goes on for a while, '.repeat(3)}and ends.\n`
    const text = line.repeat(Math.ceil((256 * 1024) / line.length))
    expect(text.length).toBeGreaterThanOrEqual(256 * 1024)
    await page.route('**/plexus/api/knowledge/long-text', (route) =>
      route.fulfill({
        json: {
          base: {
            ...listed({ name: 'long-text', documents: 1, bytes: text.length }),
            contents: [{ id: 1, name: 'Long.md', bytes: text.length, text }],
            versions: [{ id: 1, number: 1, state: 'draft', flow: { slug: 'harbour', name: 'Harbour assistant' }, library: 'same' }],
          },
        },
      }),
    )
    await page.goto('/plexus/knowledge/long-text')

    await expect(page.getByRole('region', { name: 'Documents', exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    const holder = page.getByRole('link', { name: 'Harbour assistant, version 1' })
    await holder.scrollIntoViewIfNeeded()
    await expect(holder).toBeInViewport()
    await page.locator('summary').click()
    await expect(page.locator('pre')).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
})

// The pages that exist say it too: the flows page, the dialog before activating, the form and the read-only panel.

const HARBOUR_ACTIVE = 'Version 1 answers with the documents it was made with; those of "harbour-office" have changed in the library since.'
const HARBOUR_DIALOG =
  'The documents of "harbour-office" have changed in the library since this version was made. Version 2 would answer with the documents it was made with.'

/**
 * The requests that would write: a save, a draft, an activation, a write of the library. Anything that is not a read is
 * one, except the check of a graph, which an edited canvas posts by itself 400 ms after the edit (graph/check.ts) and
 * which stores nothing. This file reads only.
 */
const isWrite = (request: Request): boolean => {
  if (['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
    return false
  }

  return !(request.method() === 'POST' && /\/plexus\/api\/graphs\/check$/.test(new URL(request.url()).pathname))
}

const writes = (page: Page): string[] => {
  const sent: string[] = []
  page.on('request', (request) => {
    if (isWrite(request)) {
      sent.push(`${request.method()} ${request.url()}`)
    }
  })

  return sent
}

const flowCardOf = (page: Page, name: string): Locator => page.getByRole('article').filter({ has: page.getByRole('heading', { name, level: 2, exact: true }) })

type Listed = { flows: { slug: string; active_version: { documents: Record<string, unknown> } | null }[] }

/** The flows page's answer with the documents of a flow's active version said otherwise. */
async function routeFlowsDocuments(page: Page, slug: string, documents: Record<string, unknown>): Promise<void> {
  await page.route('**/plexus/api/flows', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as Listed
    body.flows.find((flow) => flow.slug === slug)!.active_version!.documents = documents
    await route.fulfill({ response, json: body })
  })
}

test.describe('the flows page and the dialog before activating', () => {
  test('the card of Harbour assistant says its active version is behind the library, in the warning ink, and leads to its canvas', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    const sent = writes(page)
    await page.goto('/plexus/flows')

    const card = flowCardOf(page, 'Harbour assistant')
    await expect(card.getByText(HARBOUR_ACTIVE, { exact: true })).toHaveClass(/text-warn-ink/)
    await card.getByRole('link', { name: 'Open version 1', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/flows\/harbour\/versions\/1$/)
    expect(sent).toEqual([])
  })

  test('behind a source and the library at once it says one sentence, and the link stands once', async ({ page }) => {
    await routeFlowsDocuments(page, 'harbour', { behind: ['site'], unreadable: [], library: { behind: ['harbour-office'], gone: [] } })
    await page.goto('/plexus/flows')

    const card = flowCardOf(page, 'Harbour assistant')
    await expect(
      card.getByText('Version 1 answers with the documents it was made with; those of "site" have changed at their source and those of "harbour-office" in the library since.', {
        exact: true,
      }),
    ).toBeVisible()
    await expect(card.getByRole('link', { name: 'Open version 1', exact: true })).toHaveCount(1)
  })

  test('a base no longer in the library is not said there', async ({ page }) => {
    await routeFlowsDocuments(page, 'harbour', { behind: [], unreadable: [], library: { behind: [], gone: ['harbour-office'] } })
    await page.goto('/plexus/flows')

    const card = flowCardOf(page, 'Harbour assistant')
    await expect(card.getByText('Version 1', { exact: true })).toBeVisible()
    await expect(card.getByText(/documents it was made with/)).toHaveCount(0)
    await expect(card.getByRole('link', { name: /^Open version/ })).toHaveCount(0)
  })

  test('Activate on version 2 says the library has moved on, in the warning ink; Cancel writes nothing; axe finds nothing', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    const sent = writes(page)
    await page.goto('/plexus/flows/harbour/versions')
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()

    const dialog = page.getByRole('dialog', { name: 'Activate version 2?', exact: true })
    await expect(dialog.getByText(HARBOUR_DIALOG, { exact: true })).toHaveClass(/text-warn-ink/)
    await scan(page)
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    expect(sent).toEqual([])
  })

  test('the dialog names its warning as its description, and only when it has one', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    await page.goto('/plexus/flows/harbour/versions')
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Activate version 2?', exact: true })
    await expect(dialog).toHaveAccessibleDescription(HARBOUR_DIALOG)
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)

    // The same version with nothing to say of its documents: no paragraph, so no description.
    await page.route('**/plexus/api/flows/harbour/versions', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { versions: { number: number; documents?: Record<string, unknown> }[] }
      body.versions.find((version) => version.number === 2)!.documents = { behind: [], unreadable: [], library: { behind: [], gone: [] } }
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/flows/harbour/versions')
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Activate version 2?', exact: true })).toBeVisible()
    await expect(page.getByRole('dialog').getByText(HARBOUR_DIALOG)).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveAccessibleDescription('')
    await expect(page.getByRole('dialog')).not.toHaveAttribute('aria-describedby')
  })

  test('at 375 px the dialog and the flows page scroll nothing sideways', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto('/plexus/flows')
    await expect(flowCardOf(page, 'Harbour assistant').getByText(HARBOUR_ACTIVE, { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await page.goto('/plexus/flows/harbour/versions')
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
    await expect(page.getByRole('dialog').getByText(HARBOUR_DIALOG, { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

const CANVAS = '/plexus/flows/informed/versions'
const panelOf = (page: Page): Locator => page.getByRole('complementary')

/** Opens a version of `informed` and chooses the agent, from the list a narrow window opens or from the drawing. */
async function agentOf(page: Page, number = 1): Promise<void> {
  await page.goto(`${CANVAS}/${number}`)
  const list = page.getByRole('button', { name: 'answer Agent' })
  const card = page.locator('.vue-flow__node[data-id="answer"]')
  await expect(list.or(card)).toBeVisible()
  await ((await list.isVisible()) ? list : card).click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
}

test.describe('the read-only panel of a node', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  const held = (page: Page): Locator => panelOf(page).getByRole('list', { name: 'The knowledge this version holds', exact: true })

  test('under the stored knowledge, each copy of the library the version holds with what it holds; a base that is not the library\'s says nothing', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    const sent = writes(page)
    await agentOf(page)

    await expect(panelOf(page).getByRole('group', { name: 'Knowledge', exact: true })).toHaveCount(0)
    const list = held(page)
    await expect(list).toBeVisible()
    const rows = list.getByRole('listitem')
    await expect(rows).toHaveCount(3)

    const prices = rows.filter({ hasText: 'prices' })
    await expect(prices.getByText('1 document, 1 KiB.', { exact: true })).toBeVisible()
    const changed = prices.locator('p').filter({ hasText: 'Its documents have changed in the library since this copy was taken.' })
    await expect(changed).toHaveClass(/text-warn-ink/)
    await expect(changed).toHaveText('Its documents have changed in the library since this copy was taken. Read the base')
    await expect(prices.getByRole('link', { name: 'Read the base', exact: true })).toHaveAttribute('href', '/plexus/knowledge/prices')
    await expect(prices.getByRole('link', { name: 'Read the base', exact: true })).toHaveClass(/text-warn-ink/)
    await expect(panelOf(page).getByText(/Draft with the current documents/)).toHaveCount(0)

    const rules = rows.filter({ hasText: 'house-rules' })
    await expect(rules.locator('p')).toHaveText(['1 document, 1 KiB.'])
    await expect(rules.getByRole('link')).toHaveCount(0)

    const closed = rows.filter({ hasText: 'closed-days' })
    await expect(closed.getByText('(no longer in the library)', { exact: true })).toBeVisible()
    await expect(closed.getByText('Version 1 holds it: 1 document, 1 KiB.', { exact: true })).toBeVisible()

    await expect(list.getByText('notes')).toHaveCount(0)
    await scan(page)
    expect(sent).toEqual([])
  })

  test('at 375 px it scrolls nothing sideways and holds under axe', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await agentOf(page)
    await expect(held(page)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

/** The detail of a version of `informed` with the base `prices` held under a name the library cannot be asked for. */
async function routeBrokenName(page: Page): Promise<void> {
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const real = await route.fetch()
    await route.fulfill({ response: real, body: (await real.text()).replaceAll('"prices"', '"Not_A_Name"') })
  })
}

test.describe('a held copy under a name the library cannot be asked for', () => {
  test('the read-only panel says how it stands and leads nowhere', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await routeBrokenName(page)
    await agentOf(page)

    const row = panelOf(page).getByRole('list', { name: 'The knowledge this version holds', exact: true }).getByRole('listitem').filter({ hasText: 'Not_A_Name' })
    await expect(row.getByText('Its documents have changed in the library since this copy was taken.')).toBeVisible()
    await expect(row.getByRole('link')).toHaveCount(0)
  })

  test('the form says how it stands and leads nowhere', async ({ page }) => {
    await routeBrokenName(page)
    await agentOf(page)

    const group = panelOf(page).getByRole('group', { name: 'Knowledge', exact: true })
    await expect(group.getByText('Its documents have changed in the library since this copy was taken.')).toBeVisible()
    await expect(group.getByRole('link', { name: 'Read the base' })).toHaveCount(0)
  })
})

test.describe('"Read the base" on the form', () => {
  test('followed, it arrives at the page of the base with focus on its heading', async ({ page }) => {
    await agentOf(page)
    await panelOf(page).getByRole('group', { name: 'Knowledge', exact: true }).getByRole('link', { name: 'Read the base', exact: true }).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/prices$/)
    await expect(page.getByRole('heading', { name: 'prices', level: 1 })).toBeFocused()
  })

  test('with edits not saved the leaving question is asked, and answered no it stays', async ({ page }) => {
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })
    const sent = writes(page)
    await agentOf(page)
    // The check of the edited graph goes out by itself 400 ms after the edit, and stores nothing: waited for, set up before
    // the edit so that a slow container cannot let it go by, and so that the test says what it means.
    const checked = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/plexus/api/graphs/check'))
    await panelOf(page).getByLabel('Instructions', { exact: true }).fill('Edited.')
    await expect(page.getByText('Edited, not saved.')).toBeVisible()
    await checked
    await panelOf(page).getByRole('group', { name: 'Knowledge', exact: true }).getByRole('link', { name: 'Read the base', exact: true }).click()

    await expect.poll(() => asked).toEqual(['Leave without saving? Your edits to version 1 are not stored.'])
    await expect(page).toHaveURL(new RegExp(`${CANVAS}/1$`))
    expect(sent).toEqual([])
  })
})
