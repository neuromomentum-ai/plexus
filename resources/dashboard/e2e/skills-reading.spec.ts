import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// Reading the library of skills and one skill, and a version's skills where a version is shown, against the demo's seed (workbench/database/seeders/DemoSeeder.php): the
// file `draft-message`, which brings `send_message`; a `draft-message` written here that the file hides; `office-hours`,
// written here by ada@example.com on 2 Dec 2026 at 14:20 UTC, which brings `send_message`; the file `price-list`, which
// has no description and cannot be used; and the flow `held-skills`, whose version 1 (active) holds another copy of
// `draft-message` and whose version 2 (a draft) holds its text and `old-pricing`, a copy the library does not have.
//
// It only reads, so it runs with the other files that read (the project `dashboard`): skills.spec.ts, which saves a
// version holding `draft-message` and so changes what is counted here, runs after every one of them.

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const MARKUP = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'
const LEAD =
  'Instructions an agent loads when a task calls for them. A version keeps its own copy of each skill it uses, so nothing here goes live until a new version is saved and evaluated.'
const NOTE_START = "A skill also arrives as a file in the application's code: a directory with a SKILL.md in it, under "
const UNKNOWN = 'There is no skill of that name in the library.'

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

/** The rows of the library, by the heading each has; of one name, the first is the file's. */
const rowsOf = (page: Page, name: string): Locator =>
  page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name, level: 2, exact: true }) })

/** What a row says under a term of its list. */
const termOf = (row: Locator, term: string): Locator => row.locator('dt', { hasText: term }).locator('xpath=following-sibling::dd[1]')

/** A skill as `GET api/skills` lists it, for an answer routed in place of the demo's: usable, from files, held by none. */
function listed(over: Record<string, unknown>): Record<string, unknown> {
  return {
    name: 'a-skill',
    description: 'Says a thing.',
    origin: 'files',
    tools: [],
    problem: null,
    hidden: false,
    openable: true,
    author: null,
    saved_at: null,
    path: 'resources/skills/a-skill/SKILL.md',
    held: { versions: 0, flows: 0, flow: null, older: 0 },
    ...over,
  }
}

async function library(page: Page): Promise<void> {
  await page.goto('/plexus/skills')
  await expect(page.getByRole('heading', { name: 'price-list', level: 2 })).toBeVisible()
}

/** The tops of the elements, read in one evaluate: no layout change can come between two of the readings. */
async function tops(page: Page, locators: Locator[]): Promise<number[]> {
  const handles = await Promise.all(locators.map((locator) => locator.elementHandle()))

  return page.evaluate((elements) => elements.map((element) => (element as Element).getBoundingClientRect().top), handles)
}

test.describe('the head', () => {
  test('at 1280 px the seven sections share one row with the brand, and Skills is marked on its pages', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 })
    await library(page)

    const sections = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')
    await expect(sections).toHaveText(['Flows', 'Runs', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings'])
    await expect(sections.filter({ hasText: 'Skills' })).toHaveAttribute('aria-current', 'page')
    const brand = (await page.getByRole('banner').getByRole('link', { name: 'Plexus' }).boundingBox())!
    for (const link of await sections.all()) {
      const at = (await link.boundingBox())!
      expect(at.y).toBeLessThanOrEqual(brand.y + brand.height)
      expect(at.y + at.height).toBeGreaterThanOrEqual(brand.y)
    }

    await rowsOf(page, 'draft-message').first().getByRole('link', { name: 'Open draft-message' }).click()
    await expect(page.getByRole('heading', { name: 'draft-message', level: 1 })).toBeVisible()
    await expect(sections.filter({ hasText: 'Skills' })).toHaveAttribute('aria-current', 'true')
    await expect(page).toHaveTitle('draft-message · Plexus')
  })

  test('at 375 px the seven sections wrap in two rows under the brand, as J4 draws them, each at least 44 px high, and the current one is marked', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Back': 'Admin panel|/admin' })
    await library(page)

    const head = page.getByRole('banner')
    const brand = (await head.getByRole('link', { name: 'Plexus' }).boundingBox())!
    const back = (await head.getByRole('link', { name: 'Admin panel' }).boundingBox())!
    const boxes = await Promise.all(
      ['Flows', 'Runs', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings'].map(async (name) => (await head.getByRole('link', { name, exact: true }).boundingBox())!),
    )
    // The brand's row holds the way back; the sections stand beneath it.
    expect(Math.abs(back.y + back.height / 2 - (brand.y + brand.height / 2))).toBeLessThanOrEqual(4)
    for (const box of boxes) {
      expect(box.y).toBeGreaterThanOrEqual(Math.max(brand.y + brand.height, back.y + back.height) - 1)
      expect(box.height).toBeGreaterThanOrEqual(44)
      expect(box.x + box.width).toBeLessThanOrEqual(375)
    }
    // As J4 draws them: Flows to Knowledge on the first row, left to right, and Components and Settings on the second,
    // from Flows' left, each one beside the one before it.
    const [first, second] = [boxes.slice(0, 5), boxes.slice(5)]
    for (const row of [first, second]) {
      for (let at = 1; at < row.length; at += 1) {
        expect(row[at]!.y).toBe(row[0]!.y)
        expect(row[at]!.x).toBeGreaterThanOrEqual(row[at - 1]!.x + row[at - 1]!.width - 1)
      }
    }
    expect(second[0]!.y).toBeGreaterThanOrEqual(first[0]!.y + first[0]!.height - 1)
    expect(second[0]!.x).toBe(first[0]!.x)
    await expect(head.getByRole('link', { name: 'Skills', exact: true })).toHaveAttribute('aria-current', 'page')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
})

test.describe('the library', () => {
  test('says what skills are, and lists each kind with what it brings, who holds it and where it is from', async ({ page }) => {
    await library(page)

    await expect(page).toHaveTitle('Skills · Plexus')
    await expect(page.getByText(LEAD, { exact: true })).toBeVisible()
    await expect(page.getByRole('main').getByRole('heading', { level: 2 })).toHaveText(['draft-message', 'draft-message', 'office-hours', 'price-list'])

    // The file's skill: its link and its button, what it brings, the versions that hold it, its file.
    const file = rowsOf(page, 'draft-message').first()
    await expect(file.getByText('From files', { exact: true })).toBeVisible()
    await expect(file.getByText('Drafts a short message to the reader and sends it when they ask for one.', { exact: true })).toBeVisible()
    await expect(file.getByRole('heading').getByRole('link', { name: 'draft-message', exact: true })).toHaveAttribute('href', '/plexus/skills/draft-message')
    await expect(file.getByRole('link', { name: 'Open draft-message' })).toHaveClass(/primary-action/)
    await expect(termOf(file, 'Tools it brings')).toHaveText('send_message')
    await expect(termOf(file, 'Held by')).toHaveText('2 versions of Held skills, one with another copy')
    await expect(termOf(file, 'Read from')).toHaveText(/resources\/skills\/draft-message\/SKILL\.md$/)
    await expect(file.locator('dt')).toHaveText(['Tools it brings', 'Held by', 'Read from'])

    // The one written here that the file hides: no page of its own, and no "Held by", which counts the file's.
    const hidden = rowsOf(page, 'draft-message').nth(1)
    await expect(hidden.getByText('Written here', { exact: true })).toBeVisible()
    await expect(hidden.getByText('A file of this name is read in its place, so this one is not used.', { exact: true })).toBeVisible()
    await expect(hidden.getByRole('link')).toHaveCount(0)
    await expect(hidden.locator('dt')).toHaveText(['Tools it brings', 'Saved'])
    await expect(termOf(hidden, 'Tools it brings')).toHaveText('None')
    await expect(termOf(hidden, 'Saved')).toHaveText('2 Dec 2026, 14:20 UTC, by ada@example.com')
    // It reads as quieter than a usable one: its line in the muted ink, under the sentence that says why.
    const sentence = hidden.getByText('A file of this name is read in its place, so this one is not used.', { exact: true })
    const line = hidden.getByText('Drafts a message, as it was written here before a file took its name.', { exact: true })
    expect((await line.boundingBox())!.y).toBeGreaterThan((await sentence.boundingBox())!.y)
    expect(await line.evaluate((element) => getComputedStyle(element).color)).toBe('rgb(82, 82, 91)')
    expect(await file.getByText('Drafts a short message', { exact: false }).evaluate((element) => getComputedStyle(element).color)).toBe('rgb(24, 24, 27)')

    // Written here, and held by none.
    const written = rowsOf(page, 'office-hours')
    await expect(written.getByText('Written here', { exact: true })).toBeVisible()
    await expect(written.getByRole('link', { name: 'Open office-hours' })).toBeVisible()
    await expect(termOf(written, 'Tools it brings')).toHaveText('send_message')
    await expect(termOf(written, 'Held by')).toHaveText('No version yet')
    await expect(termOf(written, 'Saved')).toHaveText('2 Dec 2026, 14:20 UTC, by ada@example.com')

    // A file that cannot be used: its problem, and its file.
    const broken = rowsOf(page, 'price-list')
    await expect(
      broken.getByText('This skill cannot be used: description must be a non-empty string. No agent is offered it until it is mended.', { exact: true }),
    ).toBeVisible()
    await expect(broken.locator('dt')).toHaveText(['Read from'])
    await expect(broken.getByRole('link', { name: 'Open price-list' })).toBeVisible()

    const note = page.getByText(NOTE_START)
    await expect(note).toHaveText(new RegExp(`^${NOTE_START.replace(/[.()]/g, '\\$&')}\\S*resources/skills\\. Those are read here and edited in the code\\.$`))
  })

  test('says so when it is empty', async ({ page }) => {
    await page.route('**/plexus/api/skills', (route) => route.fulfill({ json: { skills: [], paths: ['resources/skills', 'resources/more-skills'] } }))
    await page.goto('/plexus/skills')
    await expect(page.getByText('There are no skills yet.', { exact: true })).toBeVisible()
    await expect(page.getByText(NOTE_START)).toHaveText(`${NOTE_START}resources/skills and resources/more-skills. Those are read here and edited in the code.`)
  })

  test('links a skill and draws its Open exactly when the library says its page opens it', async ({ page }) => {
    const BROKEN_NAME = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'
    await page.route('**/plexus/api/skills', (route) =>
      route.fulfill({
        json: {
          skills: [
            listed({ name: 'My_Skill', problem: BROKEN_NAME, openable: true }),
            listed({ name: 'twice', openable: true }),
            listed({ name: 'twice', problem: 'name "twice" is taken by the SKILL.md in resources/skills/one, which is read first', openable: false }),
            listed({ name: 'a/b', problem: BROKEN_NAME, openable: false }),
          ],
          paths: ['resources/skills'],
        },
      }),
    )
    await page.goto('/plexus/skills')

    const broken = rowsOf(page, 'My_Skill')
    await expect(broken.getByText(/^This skill cannot be used: name must be lower-case/)).toBeVisible()
    await expect(broken.getByRole('heading').getByRole('link', { name: 'My_Skill', exact: true })).toHaveAttribute('href', '/plexus/skills/My_Skill')
    await expect(broken.getByRole('link', { name: 'Open My_Skill' })).toBeVisible()
    await expect(rowsOf(page, 'twice').first().getByRole('link')).toHaveCount(2)
    await expect(rowsOf(page, 'twice').nth(1).getByRole('link')).toHaveCount(0)
    await expect(rowsOf(page, 'a/b').getByRole('link')).toHaveCount(0)
  })

  test('a name that needs encoding is linked encoded, and its page asks the library by it', async ({ page }) => {
    const name = 'a b%#'
    const asked: string[] = []
    await page.route('**/plexus/api/skills', (route) => route.fulfill({ json: { skills: [listed({ name, openable: true })], paths: ['resources/skills'] } }))
    await page.route(/\/plexus\/api\/skills\/.+/, (route) => {
      asked.push(new URL(route.request().url()).pathname)
      return route.fulfill({ json: { skill: { ...listed({ name, openable: true }), tools: [], instructions: 'Say it.', versions: [] } } })
    })
    await page.goto('/plexus/skills')

    const open = rowsOf(page, name).getByRole('link', { name: `Open ${name}` })
    await expect(open).toHaveAttribute('href', '/plexus/skills/a%20b%25%23')
    await expect(rowsOf(page, name).getByRole('heading').getByRole('link')).toHaveAttribute('href', '/plexus/skills/a%20b%25%23')
    await open.click()
    await expect(page).toHaveURL(/\/plexus\/skills\/a%20b%25%23$/)
    await expect(page.getByRole('heading', { name, level: 1, exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Instructions' }).getByText('Say it.', { exact: true })).toBeVisible()
    expect(asked).toEqual(['/plexus/api/skills/a%20b%25%23'])
    await expect(page).toHaveTitle(`${name} · Plexus`)
  })
})

test.describe('one skill', () => {
  test('its lists say they are lists; a tool keeps the line breaks of its description, and a rule stands between two tools', async ({ page }) => {
    await page.route('**/plexus/api/skills/draft-message', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      body.skill.tools = [
        { name: 'send_message', description: 'Sends a message.\nOnly once the reader agrees.', registered: true },
        { name: 'lookup', description: 'Looks a word up.', registered: true },
      ]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/skills/draft-message')

    const tools = page.getByRole('region', { name: 'Tools it brings' }).locator('ul')
    await expect(tools).toHaveAttribute('role', 'list')
    await expect(page.getByRole('region', { name: 'Versions that hold it' }).locator('ul')).toHaveAttribute('role', 'list')
    await expect(tools.getByText(/^Sends a message\./)).toHaveCSS('white-space', 'pre-wrap')
    await expect(tools.locator('li').first()).toHaveCSS('border-bottom-width', '1px')
    await expect(tools.locator('li').last()).toHaveCSS('border-bottom-width', '0px')

    await page.goto('/plexus/skills')
    await expect(page.getByRole('main').locator('ul').first()).toHaveAttribute('role', 'list')
  })

  test("of files: its line, its file, its instructions, its tool and the versions that hold it, each a way to its canvas", async ({ page }) => {
    await page.goto('/plexus/skills/draft-message')

    await expect(page.getByRole('heading', { name: 'draft-message', level: 1 })).toBeVisible()
    await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Skills' })).toHaveAttribute('href', '/plexus/skills')
    await expect(page.getByText('From files', { exact: true })).toBeVisible()
    await expect(page.getByText('Drafts a short message to the reader and sends it when they ask for one.', { exact: true })).toBeVisible()
    await expect(page.getByRole('main').locator('p').filter({ hasText: /^Read from / })).toHaveText(/^Read from \S*resources\/skills\/draft-message\/SKILL\.md\.$/)

    const text = page.getByRole('region', { name: 'Instructions' })
    await expect(text.getByText('What the model reads once it has loaded the skill, or from its first turn on an agent given it at once. Until then it sees the name and the line above.', { exact: true })).toBeVisible()
    await expect(text.getByText(/^When the reader asks for a message to be written for them, draft it in three sentences at most/)).toBeVisible()

    const tools = page.getByRole('region', { name: 'Tools it brings' })
    await expect(tools.getByText('An agent given this skill has these tools without anyone ticking them.', { exact: true })).toBeVisible()
    await expect(tools.getByRole('listitem')).toHaveText([/^send_message\s*Sends a message the reader has agreed to\.$/])
    await expect(
      tools.getByText('A skill that brings a tool needs three model turns on its agent, one to load it, one to call the tool and one to answer, unless the agent is given it at once.', { exact: true }),
    ).toBeVisible()

    const held = page.getByRole('region', { name: 'Versions that hold it' })
    await expect(held.getByText('Each keeps the text it was saved with. Changing the skill changes none of them.', { exact: true })).toBeVisible()
    const second = held.getByRole('listitem').filter({ has: page.getByRole('link', { name: 'Held skills, version 2' }) })
    await expect(second.getByText('Draft', { exact: true })).toBeVisible()
    await expect(second.getByText('Holds it as the library has it.', { exact: true })).toBeVisible()
    const first = held.getByRole('listitem').filter({ has: page.getByRole('link', { name: 'Held skills, version 1' }) })
    await expect(first.getByText('Active', { exact: true })).toBeVisible()
    await expect(first.getByText("Holds another copy than the library's, and answers with it. A new version takes the library's when it is saved.", { exact: true })).toBeVisible()

    await first.getByRole('link', { name: 'Held skills, version 1' }).click()
    await expect(page).toHaveURL(/\/plexus\/flows\/held-skills\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Held skills, version 1', level: 1 })).toBeVisible()
  })

  test('written here: when and by whom it was saved, and that no version holds it', async ({ page }) => {
    await page.goto('/plexus/skills/office-hours')

    await expect(page.getByRole('heading', { name: 'office-hours', level: 1 })).toBeVisible()
    await expect(page.getByText('Written here', { exact: true })).toBeVisible()
    await expect(page.getByText('Saved on 2 Dec 2026, 14:20 UTC, by ada@example.com.', { exact: true })).toBeVisible()
    await expect(page.getByText(/^Read from/)).toHaveCount(0)
    await expect(page.getByRole('region', { name: 'Tools it brings' }).getByText('send_message', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Versions that hold it' }).getByText('No version holds it yet.', { exact: true })).toBeVisible()
  })

  test('that cannot be used: its problem, and what of it could be read', async ({ page }) => {
    await page.goto('/plexus/skills/price-list')

    await expect(page.getByRole('heading', { name: 'price-list', level: 1 })).toBeVisible()
    await expect(
      page.getByText('This skill cannot be used: description must be a non-empty string. No agent is offered it until it is mended.', { exact: true }),
    ).toBeVisible()
    await expect(page.getByRole('region', { name: 'Instructions' }).getByText(/^Quote the price of a service from the list below/)).toBeVisible()
    await expect(page.getByRole('region', { name: 'Tools it brings' }).getByText('It brings no tool.', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Tools it brings' }).getByText(/three model turns/)).toHaveCount(0)
    await expect(page.getByRole('region', { name: 'Versions that hold it' }).getByText('No version holds it yet.', { exact: true })).toBeVisible()
  })

  test('that cannot be used: its problem stands under its name, above its line and where it is read from, as the library has it', async ({ page }) => {
    await page.route('**/plexus/api/skills/price-list', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      body.skill.description = 'Quotes the prices.'
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/skills/price-list')

    const top = async (locator: Locator) => (await locator.boundingBox())!.y
    const name = await top(page.getByRole('heading', { name: 'price-list', level: 1 }))
    const problem = await top(page.getByText(/^This skill cannot be used: /))
    const line = await top(page.getByText('Quotes the prices.', { exact: true }))
    const file = await top(page.getByRole('main').locator('p').filter({ hasText: /^Read from / }))
    expect(problem).toBeGreaterThan(name)
    expect(line).toBeGreaterThan(problem)
    expect(file).toBeGreaterThan(line)

    // And so does the library's row.
    await page.route('**/plexus/api/skills', (route) =>
      route.fulfill({ json: { skills: [listed({ name: 'price-list', description: 'Quotes the prices.', problem: 'SKILL.md cannot be read' })], paths: [] } }),
    )
    await page.goto('/plexus/skills')
    const row = rowsOf(page, 'price-list')
    expect(await top(row.getByText(/^This skill cannot be used: /))).toBeLessThan(await top(row.getByText('Quotes the prices.', { exact: true })))
  })

  test("another copy than the library's is said in the warning ink only of the active version, which answers with it", async ({ page }) => {
    await page.route('**/plexus/api/skills/draft-message', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      const flow = { slug: 'held-skills', name: 'Held skills' }
      body.skill.versions = [
        { id: 905, number: 5, state: 'draft', flow, same: false },
        { id: 904, number: 4, state: 'passed', flow, same: false },
        { id: 903, number: 3, state: 'retired', flow, same: false },
        { id: 902, number: 2, state: 'draft', flow, same: true },
        { id: 901, number: 1, state: 'active', flow, same: false },
      ]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/skills/draft-message')

    const held = page.getByRole('region', { name: 'Versions that hold it' })
    const inkOf = (number: number) =>
      held
        .getByRole('listitem')
        .filter({ has: page.getByRole('link', { name: `Held skills, version ${number}`, exact: true }) })
        .getByText(/^Holds /)
        .evaluate((element) => getComputedStyle(element).color)
    const MUTED = 'rgb(82, 82, 91)'
    const WARN = 'rgb(146, 64, 14)'
    expect(await inkOf(5)).toBe(MUTED)
    expect(await inkOf(4)).toBe(MUTED)
    expect(await inkOf(3)).toBe(MUTED)
    expect(await inkOf(2)).toBe(MUTED)
    expect(await inkOf(1)).toBe(WARN)
  })

  test('a tool named twice is listed twice, and stays so as another skill of the same page is read', async ({ page }) => {
    const twice = [
      { name: 'send_message', description: 'Sends a message the reader has agreed to.', registered: true },
      { name: 'send_message', description: 'Sends a message the reader has agreed to.', registered: true },
    ]
    await page.route('**/plexus/api/skills/office-hours', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      body.skill.tools = twice
      await route.fulfill({ response: real, json: body })
    })
    await page.route('**/plexus/api/skills/draft-message', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      body.skill.tools = [{ name: 'lookup', description: 'Looks a word up.', registered: true }, ...twice]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/skills/office-hours')
    const tools = page.getByRole('region', { name: 'Tools it brings' }).getByRole('listitem')
    await expect(tools).toHaveText([/^send_message/, /^send_message/])

    // The same page, another skill: Vue patches the list in place.
    await page.evaluate(() => {
      history.pushState({}, '', '/plexus/skills/draft-message')
      dispatchEvent(new PopStateEvent('popstate'))
    })
    await expect(page.getByRole('heading', { name: 'draft-message', level: 1 })).toBeVisible()
    await expect(tools).toHaveText([/^lookup\s*Looks a word up\.$/, /^send_message/, /^send_message/])
  })

  test('a tool not registered here and one whose description cannot be read are said so', async ({ page }) => {
    await page.route('**/plexus/api/skills/office-hours', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      body.skill.tools = [
        { name: 'send_message', description: 'Sends a message the reader has agreed to.', registered: true },
        { name: 'broken', description: null, registered: true },
        { name: 'gone', description: null, registered: false },
      ]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/skills/office-hours')

    await expect(page.getByRole('region', { name: 'Tools it brings' }).getByRole('listitem')).toHaveText([
      /^send_message\s*Sends a message the reader has agreed to\.$/,
      /^broken\s*Its description cannot be read here\.$/,
      /^gone\s*not registered here$/,
    ])
  })

  test('shows instructions that hold markup and a very long word as text, its lines kept, inside the window', async ({ page }) => {
    const long = 'x'.repeat(400)
    await page.route('**/plexus/api/skills/office-hours', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skill: Record<string, unknown> }
      body.skill.instructions = `${MARKUP}\nA second line.\n${long}`
      body.skill.description = `${MARKUP} ${long}`
      await route.fulfill({ response: real, json: body })
    })
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto('/plexus/skills/office-hours')

    const text = page.getByRole('region', { name: 'Instructions' })
    await expect(text.getByText(MARKUP)).toBeVisible()
    await expect(page.locator('main img')).toHaveCount(0)
    expect(await page.title()).toBe('office-hours · Plexus')
    const lines = await text.locator('div.whitespace-pre-wrap').evaluate((element) => (element as HTMLElement).innerText.split('\n'))
    expect(lines.slice(0, 2)).toEqual([MARKUP, 'A second line.'])
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })

  test('a name the library does not list, of any shape, is said so on the page', async ({ page }) => {
    for (const name of ['no-such-skill', 'No_Such_Skill']) {
      await page.goto(`/plexus/skills/${name}`)
      await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible()
      await expect(page.getByRole('main').getByRole('status')).toHaveText(UNKNOWN)
      await expect(page).toHaveTitle(`${name} · Plexus`)
      await expect(page.getByRole('region')).toHaveCount(0)
    }
  })
})

test.describe('for one who may only view, and for one who may change', () => {
  /** The words of the controls that write the library, slice 3's, drawn in the page's main part as a link or a button. */
  const writingControls = (page: Page): Promise<string[]> =>
    page
      .getByRole('main')
      .locator('a, button')
      .evaluateAll((all) => all.map((one) => (one.textContent ?? '').trim()).filter((words) => ['New skill', 'Edit', 'Delete'].includes(words)))

  test('a viewer reads the same and is offered no button, and no control that writes', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await library(page)
    await expect(page.getByRole('main').getByRole('link', { name: /^Open / })).toHaveCount(3)
    await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
    expect(await writingControls(page)).toEqual([])

    for (const name of ['draft-message', 'office-hours']) {
      await page.goto(`/plexus/skills/${name}`)
      await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible()
      await expect(page.getByRole('region', { name: 'Versions that hold it' })).toBeVisible()
      await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
      expect(await writingControls(page)).toEqual([])
    }
  })

  test('one who may change is offered exactly: "New skill" on the library, "Delete" on the row a file hides, "Edit" and "Delete" on a skill written here, none on a file\'s', async ({ page }) => {
    await library(page)
    await expect(page.getByRole('main').getByRole('link', { name: /^Open / })).toHaveCount(3)
    expect(await writingControls(page)).toEqual(['New skill', 'Delete'])
    await expect(page.getByRole('link', { name: 'New skill', exact: true })).toBeVisible()
    const hidden = rowsOf(page, 'draft-message').nth(1)
    await expect(hidden.getByRole('button', { name: 'Delete draft-message, the one written here', exact: true })).toBeVisible()

    await page.goto('/plexus/skills/office-hours')
    await expect(page.getByRole('heading', { name: 'office-hours', level: 1 })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Edit', exact: true })).toBeVisible()
    expect(await writingControls(page)).toEqual(['Edit', 'Delete'])

    await page.goto('/plexus/skills/draft-message')
    await expect(page.getByRole('link', { name: 'Held skills, version 1' })).toBeVisible()
    await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
    expect(await writingControls(page)).toEqual([])
  })
})

test.describe('at 375 px, with a name of 64 characters and an address as its author', () => {
  const name = `a-skill-whose-name-is-as-long-as-a-name-may-be-${'x'.repeat(17)}`
  const author = 'the-harbour-office-administrator-of-the-north-quay@a-very-long-domain-name.example.com'

  test.use({ viewport: { width: 375, height: 812 } })

  test('the library and the page scroll nothing sideways, and axe finds nothing', async ({ page }) => {
    expect(name).toHaveLength(64)
    const skill = {
      name,
      description: 'Says a long thing.',
      origin: 'database',
      tools: ['send_message', 'a_tool_whose_name_is_long_enough_to_need_a_break_somewhere_in_it'],
      problem: null,
      hidden: false,
      openable: true,
      author,
      saved_at: '2026-12-02T14:20:00+00:00',
      path: null,
      held: { versions: 12, flows: 3, flow: null, older: 2 },
    }
    await page.route('**/plexus/api/skills', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skills: unknown[] }
      body.skills.push(skill)
      await route.fulfill({ response: real, json: body })
    })
    await page.route(`**/plexus/api/skills/${name}`, (route) =>
      route.fulfill({
        json: {
          skill: {
            ...skill,
            instructions: 'Say it.',
            tools: skill.tools.map((tool) => ({ name: tool, description: null, registered: tool === 'send_message' })),
            versions: [{ id: 1, number: 12, state: 'retired', flow: { slug: 'held-skills', name: `A flow whose name runs on ${'y'.repeat(60)}` }, same: false }],
          },
        },
      }),
    )

    await library(page)
    await expect(rowsOf(page, name)).toBeVisible()
    await expect(termOf(rowsOf(page, name), 'Saved')).toHaveText(`2 Dec 2026, 14:20 UTC, by ${author}`)
    await expect(termOf(rowsOf(page, name), 'Held by')).toHaveText('12 versions of 3 flows, 2 with another copy')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await rowsOf(page, name).getByRole('link', { name: `Open ${name}` }).click()
    await expect(page.getByText(`Saved on 2 Dec 2026, 14:20 UTC, by ${author}.`, { exact: true })).toBeVisible()
    await expect(page.getByText('Retired', { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

// What the demo cannot show, on answers routed in place of its own.
test.describe('what the demo does not hold', () => {
  /** The detail of a skill as `GET api/skills/{name}` answers it, from a listed entry and what the page adds. */
  const detail = (over: Record<string, unknown>) => ({
    skill: { ...listed({}), tools: [], instructions: 'Say it.', versions: [], ...over },
  })

  test('instructions of 200 KiB: the page is drawn, scrolls nothing sideways at 375 px, and its tools and holders are reached', async ({ page }) => {
    const line = `${'A sentence of the instructions that goes on for a while, '.repeat(3)}and ends.\n`
    const instructions = line.repeat(Math.ceil((200 * 1024) / line.length))
    expect(instructions.length).toBeGreaterThanOrEqual(200 * 1024)
    await page.route('**/plexus/api/skills/long-text', (route) =>
      route.fulfill({
        json: detail({
          name: 'long-text',
          instructions,
          tools: [{ name: 'send_message', description: 'Sends a message the reader has agreed to.', registered: true }],
          versions: [{ id: 1, number: 1, state: 'draft', flow: { slug: 'held-skills', name: 'Held skills' }, same: true }],
        }),
      }),
    )
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto('/plexus/skills/long-text')

    await expect(page.getByRole('region', { name: 'Instructions' })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    const tool = page.getByRole('region', { name: 'Tools it brings' }).getByText('send_message', { exact: true })
    await tool.scrollIntoViewIfNeeded()
    await expect(tool).toBeInViewport()
    const holder = page.getByRole('link', { name: 'Held skills, version 1' })
    await holder.scrollIntoViewIfNeeded()
    await expect(holder).toBeInViewport()
    await holder.click()
    await expect(page).toHaveURL(/\/plexus\/flows\/held-skills\/versions\/1$/)
  })

  test('a skill written here with a problem: in the library and on its page', async ({ page }) => {
    const problem = 'tools must be a list of tool names'
    const row = listed({ name: 'odd-tools', origin: 'database', problem, path: null, author: 'ada@example.com', saved_at: '2026-12-02T14:20:00+00:00' })
    await page.route('**/plexus/api/skills', (route) => route.fulfill({ json: { skills: [row], paths: ['resources/skills'] } }))
    await page.route('**/plexus/api/skills/odd-tools', (route) => route.fulfill({ json: detail({ ...row, instructions: 'Use the tools.' }) }))
    await page.goto('/plexus/skills')

    const card = rowsOf(page, 'odd-tools')
    await expect(card.getByText('Written here', { exact: true })).toBeVisible()
    await expect(card.getByText(`This skill cannot be used: ${problem}. No agent is offered it until it is mended.`, { exact: true })).toBeVisible()
    await expect(card.locator('dt')).toHaveText(['Saved'])
    await card.getByRole('link', { name: 'Open odd-tools' }).click()

    await expect(page.getByRole('heading', { name: 'odd-tools', level: 1 })).toBeVisible()
    await expect(page.getByText(`This skill cannot be used: ${problem}. No agent is offered it until it is mended.`, { exact: true })).toBeVisible()
    await expect(page.getByText('Saved on 2 Dec 2026, 14:20 UTC, by ada@example.com.', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Instructions' }).getByText('Use the tools.', { exact: true })).toBeVisible()
    await scan(page)
  })

  for (const [what, address, api] of [
    ['the library', '/plexus/skills', '**/plexus/api/skills'],
    ['a skill', '/plexus/skills/draft-message', '**/plexus/api/skills/draft-message'],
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

  test('thirty versions of three flows hold one skill: the library counts them and its page lists each', async ({ page }) => {
    const flows = [
      { slug: 'first', name: 'First' },
      { slug: 'second', name: 'Second' },
      { slug: 'third', name: 'Third' },
    ]
    const versions = flows.flatMap((flow, f) =>
      Array.from({ length: 10 }, (_, i) => ({ id: f * 10 + i + 1, number: 10 - i, state: i === 0 ? 'active' : 'draft', flow, same: i % 3 !== 0 })),
    )
    const held = { versions: 30, flows: 3, flow: null, older: versions.filter((one) => !one.same).length }
    await page.route('**/plexus/api/skills', (route) => route.fulfill({ json: { skills: [listed({ name: 'many', held })], paths: ['resources/skills'] } }))
    await page.route('**/plexus/api/skills/many', (route) => route.fulfill({ json: detail({ name: 'many', held, versions }) }))
    await page.goto('/plexus/skills')

    await expect(termOf(rowsOf(page, 'many'), 'Held by')).toHaveText('30 versions of 3 flows, 12 with another copy')
    await rowsOf(page, 'many').getByRole('link', { name: 'Open many' }).click()
    const list = page.getByRole('region', { name: 'Versions that hold it' }).getByRole('listitem')
    await expect(list).toHaveCount(30)
    await expect(list.first().getByRole('link')).toHaveText('First, version 10')
    await expect(list.last().getByRole('link')).toHaveText('Third, version 1')
    await expect(page.getByRole('region', { name: 'Versions that hold it' }).getByText(/, and answers with it\./)).toHaveCount(3)
  })

  test('a skill with no instructions has no Instructions section', async ({ page }) => {
    await page.route('**/plexus/api/skills/empty-text', (route) =>
      route.fulfill({ json: detail({ name: 'empty-text', problem: 'instructions must be a non-empty string', instructions: '' }) }),
    )
    await page.goto('/plexus/skills/empty-text')

    await expect(page.getByRole('heading', { name: 'empty-text', level: 1 })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Tools it brings' })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Instructions' })).toHaveCount(0)
  })

  test('an answer with no directories has no note under the list', async ({ page }) => {
    await page.route('**/plexus/api/skills', (route) => route.fulfill({ json: { skills: [listed({ name: 'only-here', origin: 'database', path: null })], paths: [] } }))
    await page.goto('/plexus/skills')

    await expect(page.getByRole('heading', { name: 'only-here', level: 2 })).toBeVisible()
    await expect(page.getByText(NOTE_START)).toHaveCount(0)
  })
})

// The agent `answer` of `held-skills`: version 1 holds another copy of `draft-message` than the library's, version 2
// holds it as the library has it and `old-pricing`, which the library lacks. The library offers `office-hours` too.
test.describe("the agent's form of a version that holds skills", () => {
  const CHANGED = 'It has changed in the library since version 1 took it. Saving takes it as it is now.'
  const OFFICE = 'Says when the Harbour Office opens, and offers to leave a message when it is closed.'
  const KEPT = 'Brings no tool. Version 2 holds its copy, and a save keeps it.'
  const DROPPED = 'Brings no tool. Version 2 holds its copy; a save that leaves it unticked drops it.'

  const panelOf = (page: Page) => page.getByRole('complementary')
  const skillsOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Skills', exact: true })
  /** An option of the Skills group: its box, and the lines under it. */
  const optionOf = (page: Page, name: string): Locator =>
    skillsOf(page).locator('> div').filter({ has: page.getByRole('checkbox', { name: new RegExp(`^${name}( \\(not in the library\\))?$`) }) })

  /** Opens a version of `held-skills` and chooses the agent, from the list a narrow window opens or from the drawing. */
  async function opened(page: Page, number: number): Promise<void> {
    await page.goto(`/plexus/flows/held-skills/versions/${number}`)
    const list = page.getByRole('button', { name: 'answer Agent' })
    const card = page.locator('.vue-flow__node[data-id="answer"]')
    await expect(list.or(card)).toBeVisible()
    await ((await list.isVisible()) ? list : card).click()
    await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  }

  test('a held copy that has changed in the library: what it brings, the version that took it, and the way to read the skill; unticked, its line', async ({ page }) => {
    await opened(page, 1)

    const draft = skillsOf(page).getByRole('checkbox', { name: 'draft-message', exact: true })
    await expect(draft).toBeChecked()
    // The lines describe the box; the link beside them is reached on its own, and its words are not the box's.
    await expect(draft).toHaveAccessibleDescription(`Brings send_message. ${CHANGED}`)
    const option = optionOf(page, 'draft-message')
    await expect(option.getByText('Brings send_message.', { exact: true })).toBeVisible()
    await expect(option.getByText('send_message', { exact: true })).toHaveCSS('font-family', /JetBrains Mono/)
    const warning = option.locator('p').filter({ hasText: CHANGED })
    await expect(warning).toHaveText(`${CHANGED} Read the skill`)
    const muted = await option.getByText('Brings send_message.', { exact: true }).evaluate((element) => getComputedStyle(element).color)
    expect(await warning.evaluate((element) => getComputedStyle(element).color)).not.toBe(muted)

    // Unticked, a skill of the library says its line.
    const office = skillsOf(page).getByRole('checkbox', { name: 'office-hours', exact: true })
    await expect(office).not.toBeChecked()
    await expect(office).toHaveAccessibleDescription(OFFICE)
    await expect(optionOf(page, 'office-hours').getByText(OFFICE, { exact: true })).toBeVisible()
    await expect(skillsOf(page).getByRole('checkbox')).toHaveCount(2)

    await option.getByRole('link', { name: 'Read the skill' }).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/draft-message$/)
    await expect(page.getByRole('heading', { name: 'draft-message', level: 1 })).toBeVisible()
  })

  test('a held copy the library lacks: named so, what its copy brings, and that a save keeps it while ticked and drops it unticked', async ({ page }) => {
    await opened(page, 2)

    const draft = skillsOf(page).getByRole('checkbox', { name: 'draft-message', exact: true })
    await expect(draft).toBeChecked()
    await expect(draft).toHaveAccessibleDescription('Brings send_message.')
    await expect(optionOf(page, 'draft-message').getByText(/has changed in the library/)).toHaveCount(0)
    await expect(optionOf(page, 'draft-message').getByRole('link')).toHaveCount(0)

    const old = skillsOf(page).getByRole('checkbox', { name: 'old-pricing (not in the library)', exact: true })
    await expect(old).toBeChecked()
    await expect(old).toHaveAccessibleDescription(KEPT)
    await expect(optionOf(page, 'old-pricing').getByText(KEPT, { exact: true })).toBeVisible()

    await old.uncheck()
    await expect(old).not.toBeChecked()
    await expect(old).toHaveAccessibleDescription(DROPPED)
    await expect(optionOf(page, 'old-pricing').getByText(DROPPED, { exact: true })).toBeVisible()
  })

  test('a held copy the library lacks, unticked while another agent of the graph names it, is said to be held, not dropped: a save keeps it', async ({ page }) => {
    // Version 2 as answered, with a second agent that names old-pricing too.
    await page.route('**/plexus/api/versions/*', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { version: { number: number; flow: { slug: string }; graph: { nodes: { id: string; config: Record<string, unknown> }[] } } }
      if (body.version.flow.slug === 'held-skills' && body.version.number === 2) {
        const answer = body.version.graph.nodes.find((node) => node.id === 'answer')!
        body.version.graph.nodes.push({ ...answer, id: 'second', config: { ...answer.config, skills: ['old-pricing'] } })
      }
      await route.fulfill({ response: real, json: body })
    })
    await opened(page, 2)

    const old = skillsOf(page).getByRole('checkbox', { name: 'old-pricing (not in the library)', exact: true })
    await expect(old).toHaveAccessibleDescription(KEPT)
    await old.uncheck()
    await expect(old).toHaveAccessibleDescription('Brings no tool. Version 2 holds its copy.')
    await expect(optionOf(page, 'old-pricing').getByText('Brings no tool. Version 2 holds its copy.', { exact: true })).toBeVisible()
    await expect(optionOf(page, 'old-pricing').getByText(/drops it/)).toHaveCount(0)
  })

  test('a skill ticked now, which the version does not hold yet, says what it brings and nothing of the version', async ({ page }) => {
    await opened(page, 2)
    const office = skillsOf(page).getByRole('checkbox', { name: 'office-hours', exact: true })
    await office.check()
    await expect(office).toHaveAccessibleDescription('Brings send_message.')
  })

  test('at 375 px, an unticked skill\'s description of 1024 characters keeps its line breaks and is cut after three lines, the rest on its page', async ({ page }) => {
    const description = `First line of the description.\n${'A long sentence that goes on '.repeat(34)}and ends.\nLast line.`.slice(0, 1024)
    expect(description).toHaveLength(1024)
    await page.route('**/plexus/api/registry', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skills: { name: string; description: string }[] }
      body.skills = body.skills.map((skill) => (skill.name === 'office-hours' ? { ...skill, description } : skill))
      await route.fulfill({ response: real, json: body })
    })
    await page.setViewportSize({ width: 375, height: 812 })
    await opened(page, 2)

    const office = skillsOf(page).getByRole('checkbox', { name: 'office-hours', exact: true })
    await expect(office).toHaveAccessibleDescription(description.replace(/\s+/g, ' '))
    const text = optionOf(page, 'office-hours').getByText('First line of the description.', { exact: false })
    await expect(text).toHaveCSS('white-space', 'pre-line')
    const box = (await text.boundingBox())!
    expect(box.height).toBeLessThanOrEqual(3 * 18 + 1)
    await expect(optionOf(page, 'office-hours').getByRole('link', { name: 'Read the skill' })).toHaveAttribute('href', '/plexus/skills/office-hours')
    // The name stays the label's own text: no link stands inside the label.
    await expect(optionOf(page, 'office-hours').locator('label a')).toHaveCount(0)

    await skillsOf(page).scrollIntoViewIfNeeded()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('whether a description is cut is measured again once the web fonts have loaded', async ({ page }) => {
    // A description that takes exactly three lines in one of the two faces and more in the other: the web font, and the
    // face drawn while it loads. Found by measuring both on the open form.
    await opened(page, 2)
    const shown = optionOf(page, 'office-hours').getByText(OFFICE, { exact: true })
    const words = await shown.evaluate((element) => {
      const style = getComputedStyle(element)
      // A copy beside it, in its own place and styles, not cut, so that its whole height is read.
      const clone = element.cloneNode() as HTMLElement
      clone.removeAttribute('id')
      Object.assign(clone.style, { display: 'block', webkitLineClamp: 'none', overflow: 'visible', visibility: 'hidden' })
      element.after(clone)
      const line = parseFloat(style.lineHeight)
      /** How many lines the words take in the face. */
      const lines = (count: number, family: string): number => {
        clone.style.fontFamily = family
        clone.textContent = 'word '.repeat(count).trim()

        return Math.round(clone.scrollHeight / line)
      }
      const fallback = style.fontFamily.split(',').slice(1).join(',')
      // Three lines in one face and more in the other: the cut box is three lines high in both, so its size does not
      // change when the fonts arrive, and only measuring again tells.
      for (let count = 1; count < 400; count++) {
        const [web, drawn] = [lines(count, style.fontFamily), lines(count, fallback)]
        if ((web === 3 && drawn > 3) || (drawn === 3 && web > 3)) {
          clone.remove()

          return { count, cutInWebFont: web > 3 }
        }
      }
      clone.remove()

      return null
    })
    expect(words, 'a length fits in one face and not the other').not.toBeNull()

    const description = 'word '.repeat(words!.count).trim()
    await page.route('**/plexus/api/registry', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { skills: { name: string; description: string }[] }
      body.skills = body.skills.map((skill) => (skill.name === 'office-hours' ? { ...skill, description } : skill))
      await route.fulfill({ response: real, json: body })
    })
    // The web fonts are held back until the test lets them go, so the form is first drawn, and measured, in the face
    // drawn while they load: no fixed wait, however slow the page is to come.
    let letGo: () => void = () => {}
    const held = new Promise<void>((resolve) => {
      letGo = resolve
    })
    await page.route('**/*.woff2', async (route) => {
      await held
      await route.continue()
    })
    // Not waiting for the page's load, which waits for the fonts.
    await page.goto('/plexus/flows/held-skills/versions/2', { waitUntil: 'domcontentloaded' })
    const list = page.getByRole('button', { name: 'answer Agent' })
    const card = page.locator('.vue-flow__node[data-id="answer"]')
    await expect(list.or(card)).toBeVisible()
    await ((await list.isVisible()) ? list : card).click()
    const text = optionOf(page, 'office-hours').getByText(description, { exact: true })
    await expect(text).toBeVisible()
    expect(await page.evaluate(() => document.fonts.check('13px "Instrument Sans Variable"'))).toBe(false)

    // The first measure, in the face drawn while the fonts load: cut exactly when the web font would not cut it.
    const link = optionOf(page, 'office-hours').getByRole('link', { name: 'Read the skill' })
    await expect(link).toHaveCount(words!.cutInWebFont ? 0 : 1)
    const before = (await text.boundingBox())!

    letGo()
    await page.evaluate(() => document.fonts.ready)
    await expect.poll(() => page.evaluate(() => document.fonts.check('13px "Instrument Sans Variable"'))).toBe(true)

    // The box keeps its width (no scrollbar came or went), so only the face changed: measured again, it says so.
    expect((await text.boundingBox())!.width).toBe(before.width)
    await expect(link).toHaveCount(words!.cutInWebFont ? 1 : 0)
  })

  test('a short description is not cut, and offers no way to read the rest', async ({ page }) => {
    await opened(page, 2)
    await expect(optionOf(page, 'office-hours').getByText('Says when the Harbour Office opens, and offers to leave a message when it is closed.', { exact: true })).toBeVisible()
    await expect(optionOf(page, 'office-hours').getByRole('link')).toHaveCount(0)
  })

  test('axe finds nothing on the form, and at 375 px it scrolls nothing sideways', async ({ page }) => {
    await opened(page, 1)
    await scan(page)
    await page.setViewportSize({ width: 375, height: 812 })
    await opened(page, 2)
    await skillsOf(page).scrollIntoViewIfNeeded()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  /** What the read-only panel says under the agent's stored `skills`: one item a skill the version holds. */
  const storedOf = (page: Page) => panelOf(page).getByRole('list', { name: 'The skills this version holds', exact: true })
  const itemOf = (page: Page, name: string) => storedOf(page).getByRole('listitem').filter({ has: page.getByText(name, { exact: true }) })

  test("one who may only view reads, under the agent's skills as stored, what each held copy brings and how it stands to the library", async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await opened(page, 1)
    await expect(panelOf(page).getByRole('checkbox')).toHaveCount(0)
    const draft = itemOf(page, 'draft-message')
    await expect(draft.getByText('Brings send_message.', { exact: true })).toBeVisible()
    const changed = draft.locator('p').filter({ hasText: 'It has changed in the library since version 1 took it.' })
    await expect(changed).toHaveText('It has changed in the library since version 1 took it. Read the skill')
    await expect(changed.getByRole('link', { name: 'Read the skill' })).toHaveAttribute('href', '/plexus/skills/draft-message')

    await opened(page, 2)
    await expect(storedOf(page).getByRole('listitem')).toHaveCount(2)
    await expect(itemOf(page, 'draft-message').locator('p')).toHaveText(['Brings send_message.'])
    const old = storedOf(page).getByRole('listitem').filter({ hasText: 'old-pricing' })
    await expect(old.getByText('(not in the library)', { exact: true })).toBeVisible()
    await expect(old.locator('p')).toHaveText(['Brings no tool. Version 2 holds its copy.'])
    await expect(old.getByRole('link')).toHaveCount(0)
    await scan(page)

    await page.setViewportSize({ width: 375, height: 812 })
    await opened(page, 1)
    await storedOf(page).scrollIntoViewIfNeeded()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('the same is said on a version this application cannot run, whose panel is read-only to anyone; a name the version does not hold says nothing', async ({ page }) => {
    await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { version: { readable: boolean; problems: string[]; graph: { nodes: { id: string; config: Record<string, unknown> }[] } } }
      body.version.readable = false
      body.version.problems = ['This application does not register the node type "agent".']
      const agent = body.version.graph.nodes.find((node) => node.id === 'answer')!
      agent.config.skills = ['draft-message', 'never-held', 'old-pricing']
      await route.fulfill({ response: real, json: body })
    })
    await opened(page, 2)

    await expect(panelOf(page).getByRole('checkbox')).toHaveCount(0)
    await expect(storedOf(page).getByRole('listitem')).toHaveCount(2)
    await expect(itemOf(page, 'draft-message').locator('p')).toHaveText(['Brings send_message.'])
    await expect(storedOf(page).getByText('never-held')).toHaveCount(0)
    await expect(storedOf(page).getByRole('listitem').filter({ hasText: 'old-pricing' }).locator('p')).toHaveText(['Brings no tool. Version 2 holds its copy.'])
  })
})

/** A card of the Versions page, by its version's number. */
const cardOf = (page: Page, number: number) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${number}`, level: 2, exact: true }) })

test.describe("a version's card", () => {
  test('says the skills it holds, then how a copy stands to the library, in the warning ink', async ({ page }) => {
    await page.goto('/plexus/flows/held-skills/versions')
    const holds = cardOf(page, 1).getByText('Holds 1 skill: draft-message.', { exact: true })
    await expect(holds).toBeVisible()
    const changed = cardOf(page, 1).getByText('draft-message has changed in the library since.', { exact: true })
    await expect(changed).toBeVisible()
    await expect(cardOf(page, 1).getByText(/no longer in the library/)).toHaveCount(0)

    await expect(cardOf(page, 2).getByText('Holds 2 skills: draft-message and old-pricing.', { exact: true })).toBeVisible()
    const missing = cardOf(page, 2).getByText('old-pricing is no longer in the library.', { exact: true })
    await expect(missing).toBeVisible()
    await expect(cardOf(page, 2).getByText(/has changed in the library since/)).toHaveCount(0)

    const ink = await changed.evaluate((element) => getComputedStyle(element).color)
    expect(await missing.evaluate((element) => getComputedStyle(element).color)).toBe(ink)
    expect(await holds.evaluate((element) => getComputedStyle(element).color)).not.toBe(ink)

    // A version that holds none says nothing of skills.
    await page.goto('/plexus/flows/decide/versions')
    await expect(cardOf(page, 1)).toBeVisible()
    await expect(page.getByText(/^Holds \d/)).toHaveCount(0)
  })

  test('its canvas says the same on its status line, after everything said there before', async ({ page }) => {
    const lineOf = async (number: number): Promise<Locator> => {
      await page.goto(`/plexus/flows/held-skills/versions/${number}`)
      const line = page.getByText(/^(This is the active version\.|Version \d+ is active\.|No version is active yet\.)/)
      await expect(line).toBeVisible()

      return line
    }

    await expect(await lineOf(1)).toHaveText('This is the active version. Holds 1 skill: draft-message. draft-message has changed in the library since.')
    await expect(await lineOf(2)).toHaveText('Version 1 is active. Holds 2 skills: draft-message and old-pricing. old-pricing is no longer in the library.')

    // A version that holds none says nothing of skills.
    await page.goto('/plexus/flows/skilled/versions/1')
    await expect(page.getByText('No version is active yet.', { exact: true })).toBeVisible()
  })

  test('a held copy whose skill the library lists with a problem cannot be used from it: said on the card, the status line, the form and the panel', async ({ page }) => {
    // old-pricing answered unusable, as for a skill the library lists and cannot give: the demo's library has none such held.
    const unusable = (held: { name: string; library: string }[]) => held.forEach((skill) => skill.name === 'old-pricing' && (skill.library = 'unusable'))
    await page.route(/\/plexus\/api\/(flows\/held-skills\/versions|versions\/\d+)$/, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { versions?: { held_skills: { name: string; library: string }[] }[]; version?: { held_skills: { name: string; library: string }[] } }
      body.versions?.forEach((version) => unusable(version.held_skills))
      if (body.version !== undefined) {
        unusable(body.version.held_skills)
      }
      await route.fulfill({ response: real, json: body })
    })
    const SAID = 'old-pricing cannot be used from the library now.'

    await page.goto('/plexus/flows/held-skills/versions')
    await expect(cardOf(page, 2).getByText(SAID, { exact: true })).toBeVisible()
    await expect(cardOf(page, 2).getByText(/no longer in the library/)).toHaveCount(0)

    await page.goto('/plexus/flows/held-skills/versions/2')
    await expect(page.getByText(/^Version 1 is active\./)).toHaveText(`Version 1 is active. Holds 2 skills: draft-message and old-pricing. ${SAID}`)

    const panel = page.getByRole('complementary')
    const choose = async (): Promise<void> => {
      const list = page.getByRole('button', { name: 'answer Agent' })
      const card = page.locator('.vue-flow__node[data-id="answer"]')
      await expect(list.or(card)).toBeVisible()
      await ((await list.isVisible()) ? list : card).click()
    }
    await choose()
    const old = panel.getByRole('group', { name: 'Skills', exact: true }).getByRole('checkbox', { name: 'old-pricing (cannot be used from the library)', exact: true })
    await expect(old).toBeChecked()
    await expect(old).toHaveAccessibleDescription('Brings no tool. Version 2 holds its copy, and a save keeps it.')
    await old.uncheck()
    await expect(old).toHaveAccessibleDescription('Brings no tool. Version 2 holds its copy; a save that leaves it unticked drops it.')

    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto('/plexus/flows/held-skills/versions/2')
    await choose()
    const item = panel.getByRole('list', { name: 'The skills this version holds', exact: true }).getByRole('listitem').filter({ hasText: 'old-pricing' })
    await expect(item.getByText('(cannot be used from the library)', { exact: true })).toBeVisible()
    await expect(item.locator('p')).toHaveText(['Brings no tool. Version 2 holds its copy.'])
  })

  test('"What changed" names each skill whose copy differs, after the documents\' part, and shows a changed text as a changed prompt is', async ({ page }) => {
    const panelOf = () => page.getByRole('region', { name: 'What changed' })
    const said = (text: string) => panelOf().getByText(text, { exact: true }).and(page.locator(':not([role="status"])'))

    // Version 1 holds another copy of draft-message than the library's; version 2 the library's, and old-pricing, which 1 lacks.
    await page.goto('/plexus/flows/held-skills/versions?from=1&to=2')
    await expect(said('One node changed and 2 skills changed.')).toBeVisible()
    await expect(panelOf().getByRole('heading', { name: 'Skills', level: 3, exact: true })).toBeVisible()
    const lines = panelOf().getByRole('list', { name: 'Skills' }).getByRole('listitem').locator('> p')
    await expect(lines).toHaveText(['draft-message: its text changed', 'old-pricing: added'])

    const table = panelOf().getByRole('table', { name: 'Instructions of draft-message' })
    const held = (await (await page.request.get('/plexus/api/flows/held-skills/versions')).json()) as { versions: { number: number; hash: string }[] }
    const short = (number: number) => held.versions.find((version) => version.number === number)!.hash.slice(0, 8)
    await expect(table.getByRole('columnheader')).toHaveText([`Version 1 hash ${short(1)}`, `Version 2 hash ${short(2)}`])
    await expect(table.getByText('When the reader asks for a message, draft it and send it with the tool send_message.', { exact: true })).toBeVisible()
    await table.getByRole('button', { name: /^Show all \d+ characters$/ }).click()
    await expect(table.getByText(/Read the draft back to the reader/)).toBeVisible()

    const headings = (await panelOf().getByRole('heading', { level: 3 }).allTextContents()).map((text) => text.trim())
    expect(headings.indexOf('Skills')).toBeGreaterThan(headings.indexOf('Nodes changed'))

    await page.goto('/plexus/flows/held-skills/versions?from=2&to=1')
    await expect(lines).toHaveText(['draft-message: its text changed', 'old-pricing: removed'])
  })

  test('"What changed" with documents, skills and components changed: Documents stands before Skills, Skills before Components', async ({ page }) => {
    await page.route(/\/plexus\/api\/versions\/\d+\/compare\/\d+$/, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { comparison: Record<string, unknown> & { knowledge: Record<string, unknown> } }
      body.comparison.knowledge = { ...body.comparison.knowledge, changed: [{ base: 'site', document: 'Prices.md' }] }
      body.comparison.components = [{ name: 'node:agent', was: '1', now: '2' }]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/flows/held-skills/versions?from=1&to=2')
    const panel = page.getByRole('region', { name: 'What changed' })
    await expect(panel.getByText('One node changed, 1 document changed and 2 skills changed.', { exact: true }).and(page.locator(':not([role="status"])'))).toBeVisible()

    const headings = (await panel.getByRole('heading', { level: 3 }).allTextContents()).map((text) => text.trim())
    const at = (name: string) => headings.indexOf(name)
    expect(at('Documents')).toBeGreaterThan(-1)
    expect(at('Skills')).toBeGreaterThan(at('Documents'))
    expect(at('Components of this application')).toBeGreaterThan(at('Skills'))
  })

  test('"What changed" of skills alone, one whose tools and description changed: counted as the plan says, and no text shown', async ({ page }) => {
    await page.route(/\/plexus\/api\/versions\/\d+\/compare\/\d+$/, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { comparison: Record<string, unknown> & { nodes: { changed: unknown[]; unchanged: number } } }
      body.comparison.nodes = { ...body.comparison.nodes, changed: [], unchanged: 3 }
      body.comparison.skills = [{ name: 'draft-message', change: 'changed', parts: ['tools', 'description'], before: null, after: null }]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/flows/held-skills/versions?from=1&to=2')
    const panel = page.getByRole('region', { name: 'What changed' })
    await expect(panel.getByText('One skill changed.', { exact: true }).and(page.locator(':not([role="status"])'))).toBeVisible()
    await expect(panel.getByRole('list', { name: 'Skills' }).getByRole('listitem')).toHaveText(['draft-message: its tools changed, its description changed'])
    await expect(panel.getByRole('table')).toHaveCount(0)
  })

  test('axe finds nothing on Versions, and at 375 px it scrolls nothing sideways', async ({ page }) => {
    await page.goto('/plexus/flows/held-skills/versions')
    await expect(cardOf(page, 2).getByText('Holds 2 skills: draft-message and old-pricing.', { exact: true })).toBeVisible()
    await scan(page)
    await page.setViewportSize({ width: 375, height: 812 })
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

// What a run's step says of a load, of the turns and of a skill kept from an earlier one is shown on runs the demo's model
// `demo-agent` played (skills-journey.spec.ts, J-6 and J-7): a load, the turns taken of those allowed, and a kept skill.
// A run is played there, last, so that no run is added to what this file's others list. Every other model of the demo
// plays one turn and loads nothing, so what the demo cannot play stays routed below, each with its reason.
test.describe("a run's step", () => {
  // A seeded manual run, never a run played last: a rerun on a used demo finds journey plays first in the list.
  const firstRun = async (page: Page): Promise<number> => ((await (await page.request.get('/plexus/api/runs?triggered_by=manual')).json()) as { runs: { id: number }[] }).runs[0]!.id

  // Routed, for the demo cannot play it: a step of a played run that loaded a skill has no failure and no error, since
  // the demo's caller answers every turn and never throws, and a step that failed with a load would need the model to
  // call the skill and then fail. The ordering of the load against the error is a layout the demo has no row for.
  test('a failed step that loaded a skill says its load under the error, before what it was given', async ({ page }) => {
    const id = await firstRun(page)
    await page.route(`**/plexus/api/runs/${id}`, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { run: { steps: { model: string | null; loaded_skills: string[]; error: string | null; failure: string | null }[] } }
      const shown = body.run.steps.find((step) => step.model !== null) ?? body.run.steps[0]!
      shown.loaded_skills = ['draft-message']
      shown.failure = 'The model gave no answer.'
      shown.error = 'Timed out after 30 seconds.'
      await route.fulfill({ response: real, json: body })
    })
    await page.goto(`/plexus/runs/${id}`)

    const step = page.getByRole('region', { name: /^Step \d+/ })
    const error = step.getByText('Timed out after 30 seconds.', { exact: true })
    const loaded = step.getByText('Loaded the skill draft-message.', { exact: true })
    await expect(loaded).toBeVisible()
    await expect(page.getByText('Reading the graph…', { exact: true })).toHaveCount(0)
    const [loadedY = 0, errorY = 0, givenY = 0] = await tops(page, [loaded, error, step.getByRole('heading', { name: 'What the node was given' })])
    expect(loadedY).toBeGreaterThan(errorY)
    expect(loadedY).toBeLessThan(givenY)
  })

  test('a step that loaded none says nothing of skills', async ({ page }) => {
    await page.goto(`/plexus/runs/${await firstRun(page)}`)
    await expect(page.getByRole('region', { name: /^Step \d+/ }).getByRole('heading', { name: 'What the node was given' })).toBeVisible()
    await expect(page.getByText(/^Loaded the skill/)).toHaveCount(0)
  })

  // The demo's caller counts no turns either: the run's answer is routed with them added.
  const withTurns = async (page: Page, turns: { taken: number; allowed: number | null; at_limit: boolean }): Promise<number> => {
    const id = await firstRun(page)
    await page.route(`**/plexus/api/runs/${id}`, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { run: { steps: { model: string | null; loaded_skills: string[]; turns: unknown }[] } }
      const shown = body.run.steps.find((step) => step.model !== null) ?? body.run.steps[0]!
      shown.turns = turns
      await route.fulfill({ response: real, json: body })
    })
    await page.goto(`/plexus/runs/${id}`)

    return id
  }

  // The same, for what the step's input kept of earlier turns.
  const withKept = async (page: Page, kept: string[], loaded: string[] = []): Promise<void> => {
    const id = await firstRun(page)
    await page.route(`**/plexus/api/runs/${id}`, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { run: { steps: { model: string | null; loaded_skills: string[]; turns: unknown; kept_skills: string[] }[] } }
      const shown = body.run.steps.find((step) => step.model !== null) ?? body.run.steps[0]!
      shown.turns = { taken: 2, allowed: 3, at_limit: false }
      shown.kept_skills = kept
      shown.loaded_skills = loaded
      await route.fulfill({ response: real, json: body })
    })
    await page.goto(`/plexus/runs/${id}`)
  }

  // Routed, for a played step cannot show both: a skill kept from an earlier turn is never loaded again in the turn that
  // keeps it. J-7 (skills-journey.spec.ts) holds the played kept line; this holds only the order and class of the two lines.
  test('the skills it had from earlier turns are said after the model turns and before the skills it loaded, in the same class', async ({ page }) => {
    await withKept(page, ['draft-message'], ['old-pricing'])

    const step = page.getByRole('region', { name: /^Step \d+/ })
    const kept = step.getByText('Had the skill draft-message from an earlier turn.', { exact: true })
    const loaded = step.getByText('Loaded the skill old-pricing.', { exact: true })
    await expect(kept).toBeVisible()
    await expect(kept).toHaveClass((await loaded.getAttribute('class')) ?? '')
    const y = async (locator: Locator) => (await locator.boundingBox())!.y
    expect(await y(step.getByText('Took 2 of the 3 model turns it is allowed.', { exact: true }))).toBeLessThan(await y(kept))
    expect(await y(kept)).toBeLessThan(await y(loaded))
    expect(await y(loaded)).toBeLessThan(await y(step.getByRole('heading', { name: 'What the node was given' })))
  })

  test('a step that had none says nothing that begins Had the skill', async ({ page }) => {
    await withKept(page, [])

    await expect(page.getByRole('region', { name: /^Step \d+/ }).getByRole('heading', { name: 'What the node was given' })).toBeVisible()
    await expect(page.getByText(/^Had the skill/)).toHaveCount(0)
  })

  // Routed, for the demo cannot play it: `demo-agent` keeps to the spec's maxSteps, loading and calling only as many as leave
  // a turn to answer in, so its last turn is always the answer and its step never ends at the limit with a tool called (the run's `finish` is `stop`).
  test('a step whose last allowed turn called a tool says so in the warning ink, and at 375 px it scrolls nothing sideways', async ({ page }) => {
    await withTurns(page, { taken: 3, allowed: 3, at_limit: true })

    const step = page.getByRole('region', { name: /^Step \d+/ })
    const took = step.getByText('Took all 3 model turns it is allowed, and the last called a tool that no turn was left to run.', { exact: true })
    await expect(took).toBeVisible()
    await expect(took).toHaveClass(/text-warn-ink/)
    await scan(page)
    await page.setViewportSize({ width: 375, height: 812 })
    await expect(took).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  // Routed, for the demo cannot play it: a step that says nothing of turns is one of an agent allowed one turn that
  // counted its turns, or one that recorded none. `demo-agent` can play one turn (maxSteps 1, or no skills and no tools), but no
  // seeded flow gives it one: the seeded runs are played by `demo-model`, which counts none, and `demo-agent` is given only
  // the version the journey saves, with three turns; a one-turn play of it would need a flow and a version of its own that
  // no file seeds.
  test('a step of an agent allowed one turn, and one that recorded none, say nothing of turns', async ({ page }) => {
    await withTurns(page, { taken: 1, allowed: 1, at_limit: false })
    await expect(page.getByRole('region', { name: /^Step \d+/ }).getByRole('heading', { name: 'What the node was given' })).toBeVisible()
    await expect(page.getByText(/^Took /)).toHaveCount(0)

    await page.unrouteAll({ behavior: 'wait' })
    await page.goto(`/plexus/runs/${await firstRun(page)}`)
    await expect(page.getByRole('region', { name: /^Step \d+/ }).getByRole('heading', { name: 'What the node was given' })).toBeVisible()
    await expect(page.getByText(/^Took /)).toHaveCount(0)
  })
})

test.describe('Components', () => {
  const toolOf = (page: Page, name: string) =>
    page.getByRole('region', { name: 'Tools', exact: true }).getByRole('listitem').filter({ has: page.getByText(name, { exact: true }) })

  test('says of each tool its description as the model is given it, and the skills that bring it; its other parts are as they were', async ({ page }) => {
    await page.goto('/plexus/components')
    const tool = toolOf(page, 'send_message')
    await expect(tool.getByText('Sends a message the reader has agreed to.', { exact: true })).toBeVisible()
    await expect(tool.getByText('Brought by draft-message and office-hours.', { exact: true })).toBeVisible()
    await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Node types', 'Tools', 'Guards', 'History builders', 'Sources', 'Priced models'])
  })

  test('a tool that cannot be made says so, and one no skill brings says nothing of skills', async ({ page }) => {
    await page.route('**/plexus/api/registry', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { tools: string[]; tool_details: unknown[] }
      body.tools = ['broken', ...body.tools]
      body.tool_details = [{ name: 'broken', description: null, brought_by: [] }, ...body.tool_details]
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/components')
    const tool = toolOf(page, 'broken')
    await expect(tool.getByText('Its description cannot be read here.', { exact: true })).toBeVisible()
    await expect(tool.getByText(/^Brought by/)).toHaveCount(0)
  })

  test('an answer without the tools\' details lists each tool by its name alone, and the page holds', async ({ page }) => {
    await page.route('**/plexus/api/registry', async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { tools: string[]; tool_details?: unknown }
      body.tools = ['lookup', ...body.tools]
      delete body.tool_details
      await route.fulfill({ response: real, json: body })
    })
    await page.goto('/plexus/components')
    const tools = page.getByRole('region', { name: 'Tools', exact: true }).getByRole('listitem')
    await expect(tools).toHaveText(['lookup', 'send_message'])
    await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Node types', 'Tools', 'Guards', 'History builders', 'Sources', 'Priced models'])
  })
})
