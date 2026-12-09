import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type Locator, type Page, type Request } from '@playwright/test'

// Writing the library of knowledge, a base at a time: a base made, its description edited and a base deleted in the
// dashboard, against the demo's seed (workbench/database/seeders/DemoSeeder.php): `harbour-office` (three documents, held by
// the three versions of the flow `harbour`) and the five other bases that knowledge-reading.spec.ts reads.
//
// It writes the library, which other files read and count: it runs in a project of its own, after every other
// (playwright.config.ts). Every base it makes is named `e2e-…`, which no other file reads, and every one is deleted through
// the API after each test, also when the test fails, so the demo's library is left as it was seeded. The seeded bases are
// never written: the dialog of `harbour-office` is opened and cancelled.

const NAME = { 'X-Plexus-Demo-Name': 'ada@example.com' }
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const MARKUP = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'
const LEAVE = 'Leave without saving? Your edits to this knowledge base are not stored.'
const NAME_HELP =
  'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. A name is fixed once the base is made: versions hold their copies under it.'
const DESCRIPTION_HELP = 'One line for people who read the library. It is never sent to a model.'
const NEW_NOTE = 'A node is offered the base once it holds a document. No version holds it until a node is given it and a version is saved.'
const EDIT_NOTE = 'Saving changes no version: a description is for people, and no copy holds it.'
const NOT_ALLOWED = 'You may not write the library of knowledge.'
const NO_TABLES = "The library's tables are not there yet: run the migrations."
const STALE_BASE = 'This knowledge base has been changed since you opened it: read it again before you save.'
const STALE_BASE_DELETE = 'This knowledge base has been changed since you opened it: read it again before you delete it.'
const STALE_DOCUMENT_DELETE = 'This document has been saved since you opened it: read it again before you delete it.'
const FAIL_INK = 'rgb(153, 27, 27)'

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

/** The token the demo set in its cookie, as a write sends it back. */
async function token(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

const headers = async (api: APIRequestContext) => ({ Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...NAME })

/** Makes a base through the API, as one who may edit, named ada@example.com. */
async function made(api: APIRequestContext, name: string, description: string | null = `The base ${name}.`): Promise<{ stamp: number | null }> {
  await api.get('/plexus/api/knowledge')
  const answer = await api.post('/plexus/api/knowledge', { data: { name, description }, headers: await headers(api) })
  expect(answer.status(), await answer.text()).toBe(201)

  return ((await answer.json()) as { written: { stamp: number | null } }).written
}

/** Adds documents to a base through the API; this moves the base's stamp. */
async function added(api: APIRequestContext, name: string, documents: { name: string; text: string }[]): Promise<void> {
  const answer = await api.post(`/plexus/api/knowledge/${name}/documents`, { data: { documents }, headers: await headers(api) })
  expect(answer.status(), await answer.text()).toBe(201)
}

/** Deletes every base this file made (`e2e-…`), so a failed test leaves the library as seeded. */
async function removeMade(api: APIRequestContext): Promise<void> {
  const list = (await (await api.get('/plexus/api/knowledge')).json()) as { bases: { name: string }[] }

  for (const base of list.bases.filter((one) => one.name.startsWith('e2e-'))) {
    const answer = await api.delete(`/plexus/api/knowledge/${encodeURIComponent(base.name)}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api) } })
    expect([200, 404]).toContain(answer.status())
  }
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.afterEach(async ({ request }) => {
  await removeMade(request)
})

const writes = (requests: Request[]) => requests.filter((request) => request.method() !== 'GET').map((request) => `${request.method()} ${new URL(request.url()).pathname}`)

function watched(page: Page): Request[] {
  const requests: Request[] = []
  page.on('request', (request) => request.url().includes('/plexus/api/') && requests.push(request))

  return requests
}

const field = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true })
const save = (page: Page) => page.getByRole('button', { name: 'Save the knowledge base', exact: true })

async function newForm(page: Page): Promise<void> {
  await page.goto('/plexus/knowledge/new')
  await expect(page.getByRole('heading', { name: 'New knowledge base', level: 1 })).toBeVisible()
  await expect(field(page, 'Name')).toBeVisible()
}

async function editForm(page: Page, name: string): Promise<void> {
  await page.goto(`/plexus/knowledge/${name}/edit`)
  await expect(page.getByRole('heading', { name: 'Edit the description', level: 1 })).toBeVisible()
  await expect(field(page, 'Description')).toBeVisible()
}

test.describe('a new base', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"New knowledge base" on the library opens the form, whose fields, helps and note are the plan\'s', async ({ page }) => {
    await page.goto('/plexus/knowledge')
    const way = page.getByRole('link', { name: 'New knowledge base', exact: true })
    await expect(way).toBeVisible()
    await way.click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/new$/)
    await expect(page.getByRole('heading', { name: 'New knowledge base', level: 1 })).toBeFocused()
    await expect(page).toHaveTitle('New knowledge base · Plexus')

    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumb.getByRole('link', { name: 'Knowledge', exact: true })).toBeVisible()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(NAME_HELP)
    await expect(field(page, 'Description')).toHaveAccessibleDescription(`${DESCRIPTION_HELP} 0 of 255 characters.`)
    await expect(field(page, 'Name')).toHaveAttribute('aria-required', 'true')
    await expect(page.getByRole('note')).toHaveText(NEW_NOTE)
    await expect(page.getByText('It is saved under your name, ada@example.com.', { exact: true })).toBeVisible()
    await expect(save(page)).toBeVisible()
    await expect(page.getByRole('button', { name: 'Cancel', exact: true })).toBeVisible()
  })

  test('the count under the description follows the text and turns to the failing ink past 255', async ({ page }) => {
    await newForm(page)
    const line = field(page, 'Description')
    const count = page.getByText(/ of 255 characters\.$/)

    await line.fill('x'.repeat(118))
    await expect(count).toHaveText('118 of 255 characters.')
    await line.fill('x'.repeat(255))
    await expect(count).toHaveText('255 of 255 characters.')
    expect(await count.evaluate((element) => getComputedStyle(element).color)).not.toBe(FAIL_INK)
    await line.fill('x'.repeat(256))
    await expect(count).toHaveText('256 of 255 characters.')
    expect(await count.evaluate((element) => getComputedStyle(element).color)).toBe(FAIL_INK)
  })

  test("each field's problem is said under it, tied to it, and the focus goes to the first", async ({ page }) => {
    await newForm(page)
    await field(page, 'Description').fill('x'.repeat(256))
    await save(page).click()

    const name = field(page, 'Name')
    await expect(name).toBeFocused()
    await expect(name).toHaveAttribute('aria-invalid', 'true')
    await expect(name).toHaveAccessibleDescription(/name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters/)
    await expect(field(page, 'Description')).toHaveAttribute('aria-invalid', 'true')
    await expect(field(page, 'Description')).toHaveAccessibleDescription(/description must be one line of at most 255 characters/)

    // A field typed in again loses what was said of it, before any other save; the other keeps its own.
    await name.pressSequentially('e')
    await expect(name).not.toHaveAttribute('aria-invalid', 'true')
    await expect(name).not.toHaveAccessibleDescription(/name must be/)
    await expect(field(page, 'Description')).toHaveAttribute('aria-invalid', 'true')

    // A name the rule takes, the description still too long: the focus goes to the description.
    await name.fill('e2e-problems')
    await save(page).click()
    await expect(field(page, 'Description')).toBeFocused()
    await expect(name).not.toHaveAttribute('aria-invalid', 'true')

    await scan(page)
  })

  test('the name "new" is refused by the form, and nothing is sent', async ({ page }) => {
    await newForm(page)
    const requests = watched(page)
    await field(page, 'Name').fill('new')
    await field(page, 'Description').fill('A line.')
    await save(page).click()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(/"new" is the address of this form: choose another name\./)
    await expect(field(page, 'Name')).toBeFocused()
    expect(writes(requests)).toEqual([])
  })

  test('a name the library has is refused in an alert above the buttons, and the form keeps what was typed', async ({ page, request }) => {
    await made(request, 'e2e-taken')
    await newForm(page)
    await field(page, 'Name').fill('e2e-taken')
    await field(page, 'Description').fill('Kept as typed.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('A knowledge base of that name is in the library already.')
    await expect(field(page, 'Name')).toHaveValue('e2e-taken')
    await expect(field(page, 'Description')).toHaveValue('Kept as typed.')
  })

  test('is made: its page says so with the focus on its heading, a second press while it is saved sends nothing, and the library lists it as empty', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('e2e-made')
    await field(page, 'Description').fill(MARKUP)

    let answer: (() => void) | null = null
    let posts = 0
    await page.route('**/plexus/api/knowledge', async (route) => {
      if (route.request().method() !== 'POST') {
        return route.fallback()
      }
      posts++
      await new Promise<void>((resolve) => (answer = resolve))
      await route.fallback()
    })
    await save(page).click()
    // While the save is in flight the button says so and takes no press: a second press sends nothing.
    const saving = page.getByRole('button', { name: 'Saving…' })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await saving.click({ force: true })
    await expect.poll(() => answer !== null).toBe(true)
    ;(answer as unknown as () => void)()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-made$/)
    await expect(page.getByRole('heading', { name: 'e2e-made', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-made is saved.' })).toHaveText('e2e-made is saved.')
    // Markup is shown as text, never as markup.
    await expect(page.getByText(MARKUP, { exact: true })).toBeVisible()
    expect(await page.title()).not.toBe('broken')
    await expect(page.getByText('by ada@example.com', { exact: false })).toBeVisible()

    // Made once: a reload does not say it again.
    await page.reload()
    await expect(page.getByRole('heading', { name: 'e2e-made', level: 1 })).toBeVisible()
    await expect(page.getByText('e2e-made is saved.')).toHaveCount(0)

    await page.goto('/plexus/knowledge')
    const card = page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'e2e-made', level: 2 }) })
    await expect(card).toBeVisible()
    await expect(card.locator('dt', { hasText: 'Documents' }).locator('xpath=following-sibling::dd[1]')).toHaveText('None')
    await expect(card.getByText('This base has no document yet. No node is offered it until it has one.')).toBeVisible()
    expect(posts).toBe(1)
  })

  test('without a name to credit, the form says the base is saved without one', async ({ page }) => {
    await page.setExtraHTTPHeaders({})
    await newForm(page)
    await expect(page.getByText('Your name could not be read: it is saved without one.', { exact: true })).toBeVisible()
  })

  test('an ended session is said, and the form keeps what was typed', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('e2e-session')
    // The session ends: without its cookies the page sends no token, and the demo itself answers the write 419.
    await page.context().clearCookies()
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('Your session has ended: reload the page to save.')
    await expect(field(page, 'Name')).toHaveValue('e2e-session')
  })

  test('a right withdrawn after the form was opened is said, and the form keeps what was typed', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('e2e-withdrawn')
    await field(page, 'Description').fill('Kept.')
    // The reader may only view from now on: the demo itself answers the write 403.
    await page.setExtraHTTPHeaders(VIEWER)
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(NOT_ALLOWED)
    await expect(field(page, 'Name')).toHaveValue('e2e-withdrawn')
    await expect(field(page, 'Description')).toHaveValue('Kept.')
  })

  test('without the library\'s tables the form says so, in the server\'s sentence, and keeps what was typed', async ({ page }) => {
    await newForm(page)
    // Routed: the demo has its tables, so the answer of a library not yet migrated cannot be its own.
    await page.route('**/plexus/api/knowledge', (route) =>
      route.request().method() === 'POST' ? route.fulfill({ status: 409, json: { message: NO_TABLES } }) : route.fallback(),
    )
    await field(page, 'Name').fill('e2e-no-tables')
    await field(page, 'Description').fill('Kept.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(NO_TABLES)
    await expect(field(page, 'Name')).toHaveValue('e2e-no-tables')
    await expect(field(page, 'Description')).toHaveValue('Kept.')
  })

  test('an answer the page has no sentence for is never said in the server\'s words: a 500 and no answer', async ({ page }) => {
    await newForm(page)
    let fail: 'status' | 'abort' = 'status'
    // Routed: the demo has no fault to answer 500, and none that answers nothing.
    await page.route('**/plexus/api/knowledge', (route) => {
      if (route.request().method() !== 'POST') {
        return route.fallback()
      }

      return fail === 'status' ? route.fulfill({ status: 500, json: { message: 'SQLSTATE[HY000]: secret.' } }) : route.abort()
    })
    await field(page, 'Name').fill('e2e-fails')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('The knowledge base could not be saved.')
    fail = 'abort'
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('The knowledge base could not be saved.')
    await expect(page.getByText('SQLSTATE')).toHaveCount(0)
  })

  test('at 375 px it scrolls nothing sideways, and axe finds nothing', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 })
    await newForm(page)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('an edit', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"Edit the description" on a base opens the form with the name as text and its note; saved, the page shows the new description', async ({ page, request }) => {
    await made(request, 'e2e-edited')
    await page.goto('/plexus/knowledge/e2e-edited')
    await page.getByRole('link', { name: 'Edit the description', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-edited\/edit$/)
    await expect(page.getByRole('heading', { name: 'Edit the description', level: 1 })).toBeFocused()
    await expect(page).toHaveTitle('Edit e2e-edited · Plexus')

    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumb).toHaveText(/^Knowledge\s*\/\s*e2e-edited\s*\/$/)
    await expect(crumb.getByRole('link', { name: 'e2e-edited', exact: true })).toBeVisible()
    await expect(field(page, 'Name')).toHaveCount(0)
    await expect(page.getByText('A name is fixed once the base is made: versions hold their copies under it.', { exact: true })).toBeVisible()
    await expect(field(page, 'Description')).toHaveValue('The base e2e-edited.')
    await expect(field(page, 'Description')).toHaveAccessibleDescription(`${DESCRIPTION_HELP} 20 of 255 characters.`)
    await expect(page.getByRole('note')).toHaveText(EDIT_NOTE)

    await field(page, 'Description').fill('Edited by the browser test.')
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-edited$/)
    await expect(page.getByRole('heading', { name: 'e2e-edited', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-edited is saved.' })).toBeVisible()
    await expect(page.getByText('Edited by the browser test.', { exact: true })).toBeVisible()
    await expect(page.getByText('by ada@example.com', { exact: false })).toBeVisible()
  })

  test('a description left blank is none: the page says it has none', async ({ page, request }) => {
    await made(request, 'e2e-blank')
    await editForm(page, 'e2e-blank')
    await field(page, 'Description').fill('')
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-blank$/)
    await expect(page.getByText('No description.', { exact: true })).toBeVisible()
  })

  test('a description of 256 characters is refused under its field, with the focus on it', async ({ page, request }) => {
    await made(request, 'e2e-long')
    await editForm(page, 'e2e-long')
    await field(page, 'Description').fill('x'.repeat(256))
    await save(page).click()
    await expect(field(page, 'Description')).toBeFocused()
    await expect(field(page, 'Description')).toHaveAccessibleDescription(/description must be one line of at most 255 characters/)
  })

  test('a description typed in again loses what was said of it, at once', async ({ page, request }) => {
    await made(request, 'e2e-retyped')
    await editForm(page, 'e2e-retyped')
    await field(page, 'Description').fill('x'.repeat(256))
    await save(page).click()
    await expect(field(page, 'Description')).toHaveAttribute('aria-invalid', 'true')
    await expect(field(page, 'Description')).toHaveAccessibleDescription(/description must be one line of at most 255 characters/)

    await field(page, 'Description').pressSequentially('y')
    await expect(field(page, 'Description')).not.toHaveAttribute('aria-invalid', 'true')
    await expect(field(page, 'Description')).not.toHaveAccessibleDescription(/description must be/)
  })

  test('a description read with a line break is shown as one line, is not edited by being opened, and is saved as shown', async ({ page, request }) => {
    await made(request, 'e2e-flat', 'One line.')
    // Routed: the demo refuses a line break in a description, so a base that holds one (made by code) cannot be made through it.
    await page.route('**/plexus/api/knowledge/e2e-flat', async (route) => {
      if (route.request().method() !== 'GET') {
        return route.fallback()
      }
      const answer = await route.fetch()
      const body = (await answer.json()) as { base: Record<string, unknown> }
      await route.fulfill({ response: answer, json: { ...body, base: { ...body.base, description: 'Line one\nLine two' } } })
    })
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.accept()
    })
    const bodies: { description: string }[] = []
    page.on('request', (one) => one.method() === 'PUT' && bodies.push(one.postDataJSON()))

    await editForm(page, 'e2e-flat')
    await expect(field(page, 'Description')).toHaveValue('Line one Line two')
    await expect(field(page, 'Description')).toHaveAccessibleDescription(`${DESCRIPTION_HELP} 17 of 255 characters.`)
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-flat$/)
    expect(asked).toEqual([])

    await editForm(page, 'e2e-flat')
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-flat$/)
    expect(bodies).toHaveLength(1)
    expect(bodies[0]!.description).toBe('Line one Line two')
  })

  test('a save after another added a document is stale: its two ways are offered, and "Save my description over it" saves with the stamp read again', async ({ page, request }) => {
    await made(request, 'e2e-stale')
    await editForm(page, 'e2e-stale')
    const bodies: { stamp: number | null; description: string }[] = []
    page.on('request', (one) => one.method() === 'PUT' && bodies.push(one.postDataJSON()))

    await added(request, 'e2e-stale', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await field(page, 'Description').fill('My description.')
    await save(page).click()

    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    await expect(field(page, 'Description')).toHaveValue('My description.')
    const read = page.getByRole('link', { name: /^Read it as it is now/ })
    await expect(read).toHaveText('Read it as it is now (opens in a new tab)')
    await expect(read).toHaveAttribute('target', '_blank')
    await expect(read).toHaveAttribute('href', /\/plexus\/knowledge\/e2e-stale$/)
    const over = page.getByRole('button', { name: 'Save my description over it', exact: true })
    await expect(over).toBeVisible()

    const now = ((await (await request.get('/plexus/api/knowledge/e2e-stale')).json()) as { base: { stamp: number } }).base.stamp
    await over.click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-stale$/)
    await expect(page.getByText('My description.', { exact: true })).toBeVisible()
    expect(bodies).toHaveLength(2)
    expect(bodies[1]!.stamp).toBe(now)
    expect(bodies[1]!.stamp).not.toBe(bodies[0]!.stamp)
  })

  test('"Save my description over it" whose re-read fails, with a 500 or with an answer that holds no base, says the save failed, and both ways on are still offered', async ({ page, request }) => {
    await made(request, 'e2e-stale-reread')
    await editForm(page, 'e2e-stale-reread')
    await added(request, 'e2e-stale-reread', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await field(page, 'Description').fill('My description.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    const over = page.getByRole('button', { name: 'Save my description over it', exact: true })
    const read = page.getByRole('link', { name: /^Read it as it is now/ })
    await expect(over).toBeVisible()

    const writesSent: string[] = []
    page.on('request', (one) => one.method() === 'PUT' && writesSent.push(one.url()))
    // The answer without a base first: the alert then still holds the stale sentence, so a change to the failure is seen.
    for (const answer of [{ status: 200, json: {} }, { status: 500, json: { message: 'SQLSTATE secret' } }]) {
      await page.route('**/plexus/api/knowledge/e2e-stale-reread', (route) => (route.request().method() === 'GET' ? route.fulfill(answer) : route.fallback()))
      await over.click()
      await expect(page.getByRole('alert')).toHaveText('The knowledge base could not be saved.')
      await expect(over).toBeVisible()
      await expect(read).toBeVisible()
      await expect(field(page, 'Description')).toHaveValue('My description.')
      await page.unroute('**/plexus/api/knowledge/e2e-stale-reread')
    }
    // Nothing was written by either press: the save is not made with a stamp that was not read.
    expect(writesSent).toEqual([])
  })

  test('a second press of "Save my description over it" while its PUT is in flight sends one request', async ({ page, request }) => {
    await made(request, 'e2e-twice-over-base')
    await editForm(page, 'e2e-twice-over-base')
    await added(request, 'e2e-twice-over-base', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    let hold = false
    let release: (() => void) | null = null
    let puts = 0
    await page.route('**/plexus/api/knowledge/e2e-twice-over-base', async (route) => {
      if (route.request().method() !== 'PUT') {
        return route.fallback()
      }
      puts++
      if (hold) {
        await new Promise<void>((resolve) => (release = resolve))
      }
      await route.fallback()
    })
    await field(page, 'Description').fill('My description.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    expect(puts).toBe(1)

    hold = true
    await page.getByRole('button', { name: 'Save my description over it', exact: true }).click()
    const saving = page.getByRole('button', { name: 'Saving…', exact: true })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await saving.click({ force: true })
    await expect.poll(() => release !== null).toBe(true)
    ;(release as unknown as () => void)()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-twice-over-base$/)
    // The refused save and the one save over it, and no other.
    expect(puts).toBe(2)
    await expect(page.getByText('My description.', { exact: true })).toBeVisible()
  })

  test('a base deleted while "Save my description over it" is offered says it is gone when the base is read again, and both ways on are taken away', async ({ page, request }) => {
    await made(request, 'e2e-gone-over-base')
    await editForm(page, 'e2e-gone-over-base')
    await added(request, 'e2e-gone-over-base', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await field(page, 'Description').fill('Mine.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    await request.delete('/plexus/api/knowledge/e2e-gone-over-base', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await page.getByRole('button', { name: 'Save my description over it', exact: true }).click()
    await expect(page.getByRole('alert')).toHaveText('This knowledge base has been deleted since you opened it: your text is kept here; copy it.')
    await expect(field(page, 'Description')).toHaveValue('Mine.')
    await expect(page.getByRole('button', { name: 'Save my description over it', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toHaveCount(0)
  })

  test('a save answered after the stale refusal takes its two ways on away: the base is deleted, and the next save says so', async ({ page, request }) => {
    await made(request, 'e2e-stale-then-gone')
    await editForm(page, 'e2e-stale-then-gone')
    await added(request, 'e2e-stale-then-gone', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await field(page, 'Description').fill('Mine.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    await expect(page.getByRole('button', { name: 'Save my description over it', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toBeVisible()

    await request.delete('/plexus/api/knowledge/e2e-stale-then-gone', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('This knowledge base has been deleted since you opened it: your text is kept here; copy it.')
    await expect(page.getByRole('button', { name: 'Save my description over it', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toHaveCount(0)
  })

  test('the stale refusal with its two ways on, at 375 px, scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-stale-phone')
    await page.setViewportSize({ width: 375, height: 800 })
    await editForm(page, 'e2e-stale-phone')
    await added(request, 'e2e-stale-phone', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await field(page, 'Description').fill('Mine.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    await expect(page.getByRole('button', { name: 'Save my description over it', exact: true })).toBeVisible()
    // The two ways stand under the alert, one above the other: the link and the button do not share a row at this width, which
    // is `flex-wrap` of the row that holds them (the link shrinks, so a row without it would not scroll sideways).
    const readBox = (await page.getByRole('link', { name: /^Read it as it is now/ }).boundingBox())!
    const overBox = (await page.getByRole('button', { name: 'Save my description over it', exact: true }).boundingBox())!
    expect(overBox.y).toBeGreaterThanOrEqual(readBox.y + readBox.height - 1)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test("a save answered 404 says the base was deleted meanwhile, and keeps what was typed", async ({ page, request }) => {
    await made(request, 'e2e-gone')
    await editForm(page, 'e2e-gone')
    await request.delete('/plexus/api/knowledge/e2e-gone', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await field(page, 'Description').fill('Kept here.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('This knowledge base has been deleted since you opened it: your text is kept here; copy it.')
    await expect(field(page, 'Description')).toHaveValue('Kept here.')
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toHaveCount(0)
  })

  test('the edit address of a base the library does not have says so, with the way back', async ({ page }) => {
    await page.goto('/plexus/knowledge/e2e-nothing/edit')
    await expect(page.getByRole('main').getByRole('status')).toHaveText('There is no knowledge base of that name in the library.')
    await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true })).toBeVisible()
    await expect(field(page, 'Description')).toHaveCount(0)
  })

  test('the form with its note at 375 px scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-phone')
    await page.setViewportSize({ width: 375, height: 800 })
    await editForm(page, 'e2e-phone')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('leaving the form', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('without edits, by a link or by Cancel, asks nothing', async ({ page, request }) => {
    await made(request, 'e2e-calm')
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.accept()
    })
    await editForm(page, 'e2e-calm')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-calm$/)
    await newForm(page)
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge$/)
    await newForm(page)
    await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows' }).click()
    await expect(page).toHaveURL(/\/plexus\/flows$/)
    expect(asked).toEqual([])
  })

  test("with edits, by a link, by Cancel and by the browser's back, asks first; no keeps the text", async ({ page }) => {
    await page.goto('/plexus/knowledge')
    await page.getByRole('link', { name: 'New knowledge base', exact: true }).click()
    await expect(field(page, 'Name')).toBeVisible()
    await field(page, 'Description').fill('Not saved yet.')

    const answers: boolean[] = [false, false, false, true]
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void (answers.shift() ? dialog.accept() : dialog.dismiss())
    })

    await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows' }).click()
    await expect.poll(() => asked.length).toBe(1)
    await expect(page).toHaveURL(/\/plexus\/knowledge\/new$/)
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect.poll(() => asked.length).toBe(2)
    await page.goBack()
    await expect.poll(() => asked.length).toBe(3)
    await expect(page).toHaveURL(/\/plexus\/knowledge\/new$/)
    await expect(field(page, 'Description')).toHaveValue('Not saved yet.')

    await page.goBack()
    await expect(page).toHaveURL(/\/plexus\/knowledge$/)
    expect(asked).toEqual([LEAVE, LEAVE, LEAVE, LEAVE])
  })

  test('with edits, closing the tab asks; without, it does not', async ({ page, context }) => {
    await newForm(page)
    await field(page, 'Description').fill('Not saved yet.')
    const kinds: string[] = []
    page.on('dialog', (dialog) => {
      kinds.push(dialog.type())
      void dialog.dismiss()
    })
    await page.close({ runBeforeUnload: true })
    await expect.poll(() => kinds).toEqual(['beforeunload'])

    const other = await context.newPage()
    await newForm(other)
    const none: string[] = []
    other.on('dialog', (dialog) => {
      none.push(dialog.type())
      void dialog.accept()
    })
    await other.close({ runBeforeUnload: true })
    expect(none).toEqual([])
  })

  test('a save that was refused leaves the edits as they were: leaving still asks', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('new')
    await field(page, 'Description').fill('Not saved.')
    await save(page).click()
    await expect(field(page, 'Name')).toBeFocused()
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })
    await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows' }).click()
    await expect.poll(() => asked).toEqual([LEAVE])
    await expect(page).toHaveURL(/\/plexus\/knowledge\/new$/)
  })
})

test.describe('a delete', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test("harbour-office's question counts its documents and the versions that hold it; it is described by them, and Cancel sends nothing", async ({ page }) => {
    await page.goto('/plexus/knowledge/harbour-office')
    const requests = watched(page)
    const button = page.getByRole('button', { name: 'Delete', exact: true })
    await button.click()

    const dialog = page.getByRole('dialog', { name: 'Delete harbour-office?' })
    await expect(dialog).toBeVisible()
    const text = 'Its 3 documents are deleted with it. 3 versions hold it and keep their copies. This cannot be undone.'
    await expect(dialog).toContainText(text)
    await expect(dialog).toHaveAccessibleDescription(text)
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await expect(dialog.getByRole('button', { name: 'Delete the knowledge base' })).toBeVisible()
    await scan(page)

    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()

    await button.click()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()
    expect(writes(requests)).toEqual([])
  })

  test('a base of this file\'s own is deleted: the library says so, with the focus on its heading, and the card is gone', async ({ page, request }) => {
    await made(request, 'e2e-deleted')
    await added(request, 'e2e-deleted', [
      { name: 'One.md', text: 'One.' },
      { name: 'Two.md', text: 'Two.' },
    ])
    await page.goto('/plexus/knowledge/e2e-deleted')
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-deleted?' })
    await expect(dialog).toContainText('Its 2 documents are deleted with it. No version holds it. This cannot be undone.')
    await dialog.getByRole('button', { name: 'Delete the knowledge base' }).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge$/)
    await expect(page.getByRole('heading', { name: 'Knowledge', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-deleted is deleted.' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'e2e-deleted', level: 2 })).toHaveCount(0)

    // Said once: a reload does not say it again.
    await page.reload()
    await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
    await expect(page.getByText('e2e-deleted is deleted.')).toHaveCount(0)
  })

  test('a base that holds no document says so, and a base another deleted meanwhile counts as deleted', async ({ page, request }) => {
    await made(request, 'e2e-empty')
    await page.goto('/plexus/knowledge/e2e-empty')
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-empty?' })
    await expect(dialog).toContainText('It holds no document. No version holds it. This cannot be undone.')
    await request.delete('/plexus/api/knowledge/e2e-empty', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await dialog.getByRole('button', { name: 'Delete the knowledge base' }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge$/)
    await expect(page.getByRole('status').filter({ hasText: 'e2e-empty is deleted.' })).toBeVisible()
  })

  test('a delete sends the latest stamp the page read; after another saved a document it is refused as stale, "Read it again" reads the base and gives the focus back, and the next delete goes', async ({ page, request }) => {
    await made(request, 'e2e-base-stale')
    await added(request, 'e2e-base-stale', [{ name: 'One.md', text: 'One.' }])
    await page.goto('/plexus/knowledge/e2e-base-stale')
    await expect(page.getByRole('heading', { name: 'One.md', level: 3, exact: true })).toBeVisible()
    const read = ((await (await request.get('/plexus/api/knowledge/e2e-base-stale')).json()) as { base: { id: number; stamp: number | null; contents: Stored[] } }).base
    const latest = Math.max(...[read.stamp, ...read.contents.map((one) => one.stamp)].filter((stamp): stamp is number => typeof stamp === 'number'))
    await resaved(request, 'e2e-base-stale', read.contents[0]!, 'One.md', 'Saved meanwhile.')
    const sent: unknown[] = []
    page.on('request', (one) => one.method() === 'DELETE' && sent.push(one.postDataJSON()))

    const button = page.getByRole('button', { name: 'Delete', exact: true })
    await button.click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-base-stale?' })
    await dialog.getByRole('button', { name: 'Delete the knowledge base' }).click()
    await expect(dialog.getByRole('alert')).toHaveText(STALE_BASE_DELETE)
    await expect(dialog.getByRole('alert')).toBeFocused()
    await expect(dialog.getByRole('button', { name: 'Delete the knowledge base' })).toHaveCount(0)
    expect(sent).toEqual([{ stamp: latest, id: read.id }])

    const reread = page.waitForResponse((answer) => answer.request().method() === 'GET' && new URL(answer.url()).pathname === '/plexus/api/knowledge/e2e-base-stale')
    await dialog.getByRole('button', { name: 'Read it again' }).click()
    await reread
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-base-stale$/)

    await button.click()
    await dialog.getByRole('button', { name: 'Delete the knowledge base' }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge$/)
    await expect(page.getByRole('status').filter({ hasText: 'e2e-base-stale is deleted.' })).toBeVisible()
    expect(sent).toHaveLength(2)
  })

  test('a 409, a 500 and no answer are said inside in the page\'s words, the dialog staying', async ({ page, request }) => {
    await made(request, 'e2e-refused')
    await page.goto('/plexus/knowledge/e2e-refused')
    let answer: 'tables' | 'error' | 'abort' = 'tables'
    await page.route('**/plexus/api/knowledge/e2e-refused', (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }

      return answer === 'tables'
        ? route.fulfill({ status: 409, json: { message: NO_TABLES } })
        : answer === 'error'
          ? route.fulfill({ status: 500, json: { message: 'SQLSTATE[HY000]: secret.' } })
          : route.abort()
    })
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-refused?' })
    const press = dialog.getByRole('button', { name: 'Delete the knowledge base' })

    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText(NO_TABLES)
    await expect(dialog.getByRole('alert')).toBeFocused()
    answer = 'error'
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('It could not be deleted.')
    answer = 'abort'
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('It could not be deleted.')
    await expect(dialog).toBeVisible()
    await expect(page.getByText('SQLSTATE')).toHaveCount(0)
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-refused$/)
  })

  test('a right withdrawn and a session ended are said inside in the page\'s words, the dialog staying', async ({ page, request }) => {
    await made(request, 'e2e-delete-refused')
    await page.goto('/plexus/knowledge/e2e-delete-refused')
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-delete-refused?' })
    const press = dialog.getByRole('button', { name: 'Delete the knowledge base' })

    // The reader may only view from now on: the demo itself answers the write 403.
    await page.setExtraHTTPHeaders(VIEWER)
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText(NOT_ALLOWED)
    await expect(dialog.getByRole('alert')).toBeFocused()

    // The session ends: without its cookies the page sends no token, and the demo itself answers the write 419.
    await page.setExtraHTTPHeaders(NAME)
    await page.context().clearCookies()
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('Your session has ended: reload the page to delete.')
    await expect(dialog).toBeVisible()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-delete-refused$/)
  })

  test('while a delete is in flight, Escape, Cancel and a second press do nothing until the answer comes', async ({ page, request }) => {
    await made(request, 'e2e-in-flight')
    await page.goto('/plexus/knowledge/e2e-in-flight')
    let release: (() => void) | null = null
    let deletes = 0
    await page.route('**/plexus/api/knowledge/e2e-in-flight', async (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }
      deletes++
      await new Promise<void>((resolve) => (release = resolve))
      await route.fallback()
    })
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-in-flight?' })
    await dialog.getByRole('button', { name: 'Delete the knowledge base' }).click()
    await expect.poll(() => release !== null).toBe(true)

    const deleting = dialog.getByRole('button', { name: 'Deleting…' })
    await expect(deleting).toHaveAttribute('aria-disabled', 'true')
    // Each guard keeps the dialog from closing at all: no close event, which a closed dialog shown again would fire.
    await page.evaluate(() => {
      const shown = document.querySelector('dialog[open]') as HTMLDialogElement & { closes?: number }
      shown.closes = 0
      shown.addEventListener('close', () => (shown.closes = (shown.closes ?? 0) + 1))
    })
    const closes = () => page.evaluate(() => (document.querySelector('dialog[open]') as (HTMLDialogElement & { closes?: number }) | null)?.closes ?? -1)
    await expect(deleting).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    expect(await closes()).toBe(0)
    await dialog.getByRole('button', { name: 'Cancel' }).click({ force: true })
    await expect(dialog).toBeVisible()
    expect(await closes()).toBe(0)
    await deleting.click({ force: true })
    await expect(dialog).toBeVisible()
    expect(deletes).toBe(1)

    ;(release as unknown as () => void)()
    await expect(dialog).toBeHidden()
    await expect(page).toHaveURL(/\/plexus\/knowledge$/)
    await expect(page.getByRole('status').filter({ hasText: 'e2e-in-flight is deleted.' })).toBeVisible()
    expect(deletes).toBe(1)
  })

  test('the dialog at 375 px, over a base of the longest name, scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    const name = `e2e-${'m'.repeat(60)}`
    await made(request, name)
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto(`/plexus/knowledge/${name}`)
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await expect(page.getByRole('dialog', { name: `Delete ${name}?` })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('what is offered', () => {
  test('one who may only view is offered neither control on either page, and both addresses refuse with the way back, sending nothing', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    const requests = watched(page)

    await page.goto('/plexus/knowledge')
    await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
    await expect(page.getByRole('link', { name: 'New knowledge base' })).toHaveCount(0)

    await page.goto('/plexus/knowledge/harbour-office')
    await expect(page.getByRole('region', { name: 'Documents', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Edit the description' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0)

    for (const address of ['/plexus/knowledge/new', '/plexus/knowledge/harbour-office/edit']) {
      await page.goto(address)
      await expect(page.getByRole('main').getByRole('status')).toHaveText(NOT_ALLOWED)
      await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true })).toBeVisible()
      await expect(page.getByRole('textbox')).toHaveCount(0)
    }

    expect(writes(requests)).toEqual([])
  })

  test('a base named "new" is listed without a link, and its edit address says why it is not written here', async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
    await page.route('**/plexus/api/knowledge', async (route) => {
      if (route.request().method() !== 'GET') {
        return route.fallback()
      }
      const answer = await route.fetch()
      const body = (await answer.json()) as { bases: Record<string, unknown>[] }
      await route.fulfill({
        response: answer,
        json: {
          ...body,
          bases: [...body.bases, { name: 'new', description: 'Made by code.', documents: 1, bytes: 10, author: null, saved_at: null, openable: true, held: { versions: 0, flows: 0, flow: null, behind: 0 } }],
        },
      })
    })
    await page.goto('/plexus/knowledge')
    const card = page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'new', level: 2, exact: true }) })
    await expect(card).toBeVisible()
    await expect(card.getByRole('link')).toHaveCount(0)

    await page.goto('/plexus/knowledge/new/edit')
    await expect(page.getByRole('main').getByRole('status')).toHaveText(
      '"new" is the address of the form for a new knowledge base: a base of that name is not written here.',
    )
    await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true })).toBeVisible()
    await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'new' })).toHaveCount(0)
    await expect(field(page, 'Description')).toHaveCount(0)
  })

  test('the base of a name of 64 characters, with its description of 255 and both controls, scrolls nothing sideways at 375 px, and axe finds nothing', async ({ page, request }) => {
    const name = `e2e-${'m'.repeat(60)}`
    await made(request, name, 'word '.repeat(50).trim() + ' wordy')
    await page.setExtraHTTPHeaders(NAME)
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto(`/plexus/knowledge/${name}`)
    await expect(page.getByRole('link', { name: 'Edit the description', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Delete', exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

// A document's form: "Add a document" on a base's page and "Edit" on each row, on bases of this file's own.

const DOC_NAME_HELP = 'The model sees it above the text, as a heading. One line, and no other document of this base may bear it.'
const DOC_TEXT_HELP =
  'Sent to the model as it stands here: Markdown is kept as text. "Fill from a file" reads a .txt or .md file from your computer into this box, in place of what it holds; nothing is saved until you save.'
const DOC_LEAD = (base: string) =>
  `Saving changes the library and nothing else. A version that holds ${base} keeps the documents it was made with until a draft is made with these.`
const STALE_DOCUMENT = 'This document has been saved since you opened it: your text is kept here; read the document again before you save.'
const DOCUMENT_GONE = 'This document is no longer in the library: your text is kept here; copy it, and add it again as a new document.'
const BASE_GONE = 'This knowledge base has been deleted since you opened it, with its documents: your text is kept here; copy it.'
const LEAVE_DOCUMENT = 'Leave without saving? Your edits to this document are not stored.'
const NO_SUCH_DOCUMENT = 'There is no such document in this knowledge base.'
const NOT_WRITTEN_UNDER_NEW = '"new" is the address of the form for a new knowledge base: a base of that name is not written here.'

const text = (page: Page) => field(page, 'Text')
const saveDocument = (page: Page) => page.getByRole('button', { name: 'Save the document', exact: true })
/** The form's count under the text, not the one the wide view says under its own box (which is said in the same words). */
const textCount = (page: Page) => page.getByText(/^\d[\d,]* of 256 KiB$/).and(page.locator(':not(dialog *)'))

interface Stored {
  id: number
  name: string
  text: string
  bytes: number
  stamp: number | null
}

/** What a base holds, as the API answers it: each document with its id and the stamp a save must send. */
async function documentsOf(api: APIRequestContext, base: string): Promise<Stored[]> {
  const answer = await api.get(`/plexus/api/knowledge/${encodeURIComponent(base)}`)
  expect(answer.status()).toBe(200)

  return ((await answer.json()) as { base: { contents: Stored[] } }).base.contents
}

/** Saves a document through the API, as another editor would; this moves its stamp. */
async function resaved(api: APIRequestContext, base: string, document: Stored, name: string, body: string): Promise<void> {
  const answer = await api.put(`/plexus/api/knowledge/${base}/documents/${document.id}`, { data: { name, text: body, stamp: document.stamp }, headers: await headers(api) })
  expect(answer.status(), await answer.text()).toBe(200)
}

async function newDocument(page: Page, base: string): Promise<void> {
  await page.goto(`/plexus/knowledge/${base}/documents/new`)
  await expect(page.getByRole('heading', { name: 'New document', level: 1 })).toBeVisible()
  await expect(field(page, 'Name')).toBeVisible()
}

async function editDocument(page: Page, base: string, id: number): Promise<void> {
  await page.goto(`/plexus/knowledge/${base}/documents/${id}/edit`)
  await expect(page.getByRole('heading', { name: 'Edit a document', level: 1 })).toBeVisible()
  await expect(text(page)).toBeVisible()
}

/** A document's row on a base's page, found by its name as the heading it is drawn under. */
const rowOf = (page: Page, name: string) => page.getByRole('region', { name: 'Documents', exact: true }).getByRole('listitem').filter({ has: page.getByRole('heading', { name, level: 3, exact: true }) })

test.describe('a new document', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"Add a document" on a base leads to the form, whose fields, helps, lead and note are the plan\'s', async ({ page, request }) => {
    await made(request, 'e2e-docs')
    await page.goto('/plexus/knowledge/e2e-docs')
    const way = page.getByRole('link', { name: 'Add a document', exact: true })
    await expect(way).toBeVisible()
    await way.click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-docs\/documents\/new$/)
    await expect(page.getByRole('heading', { name: 'New document', level: 1 })).toBeFocused()
    await expect(page).toHaveTitle('New document · Plexus')

    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumb).toHaveText(/^Knowledge\s*\/\s*e2e-docs\s*\/$/)
    await expect(crumb.getByRole('link', { name: 'Knowledge', exact: true })).toBeVisible()
    await expect(crumb.getByRole('link', { name: 'e2e-docs', exact: true })).toBeVisible()
    await expect(page.getByText(DOC_LEAD('e2e-docs'), { exact: true })).toBeVisible()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(DOC_NAME_HELP)
    await expect(text(page)).toHaveAccessibleDescription(`${DOC_TEXT_HELP} 0 of 256 KiB`)
    await expect(field(page, 'Name')).toHaveAttribute('aria-required', 'true')
    await expect(text(page)).toHaveAttribute('aria-required', 'true')
    await expect(page.getByRole('button', { name: 'Fill from a file', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Open wide, Text', exact: true })).toBeVisible()
    await expect(save(page)).toHaveCount(0)
    await expect(saveDocument(page)).toBeVisible()
    await expect(page.getByRole('button', { name: 'Cancel', exact: true })).toBeVisible()
    await expect(page.getByText('It is saved under your name, ada@example.com.', { exact: true })).toBeVisible()

    // The note holds its heading and lead at once, and the lines of the name over the text once both are typed.
    const note = page.getByRole('note')
    await expect(note.getByRole('heading', { name: 'What a node is sent', level: 2 })).toBeVisible()
    await expect(note).toContainText('After its instructions, each document of the base in order, under a line of its name:')
    await expect(note.locator('pre')).toHaveCount(0)
  })

  test('the count follows the text by KiB, rounded up, and turns to the failing ink past 256 KiB', async ({ page, request }) => {
    await made(request, 'e2e-count')
    await newDocument(page, 'e2e-count')

    await expect(textCount(page)).toHaveText('0 of 256 KiB')
    await text(page).fill('a')
    await expect(textCount(page)).toHaveText('1 of 256 KiB')
    await text(page).fill('a'.repeat(1025))
    await expect(textCount(page)).toHaveText('2 of 256 KiB')
    await text(page).fill('a'.repeat(256 * 1024))
    await expect(textCount(page)).toHaveText('256 of 256 KiB')
    expect(await textCount(page).evaluate((element) => getComputedStyle(element).color)).not.toBe(FAIL_INK)
    await text(page).fill('a'.repeat(256 * 1024 + 1))
    await expect(textCount(page)).toHaveText('257 of 256 KiB')
    expect(await textCount(page).evaluate((element) => getComputedStyle(element).color)).toBe(FAIL_INK)
  })

  test('the note shows the line of the name over the first three lines of the text, with an ellipsis for more, once both are typed', async ({ page, request }) => {
    await made(request, 'e2e-note')
    await newDocument(page, 'e2e-note')
    const preview = page.getByRole('note').locator('pre')

    await field(page, 'Name').fill('Parking.md')
    await expect(preview).toHaveCount(0)
    await text(page).fill('One\nTwo')
    await expect(preview).toHaveText('=== Parking.md ===\nOne\nTwo')
    await text(page).fill('One\nTwo\nThree\nFour\nFive')
    await expect(preview).toHaveText('=== Parking.md ===\nOne\nTwo\nThree\n…')
    await field(page, 'Name').fill('')
    await expect(preview).toHaveCount(0)
  })

  test('is added: the base lists it last with its size and says so, and the library counts it', async ({ page, request }) => {
    await made(request, 'e2e-added')
    await added(request, 'e2e-added', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await newDocument(page, 'e2e-added')
    await field(page, 'Name').fill('Parking.md')
    await text(page).fill('# Parking\n\nNone.')
    await saveDocument(page).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-added$/)
    await expect(page.getByRole('heading', { name: 'e2e-added', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'Parking.md is saved.' })).toHaveText('Parking.md is saved.')
    const rows = page.getByRole('region', { name: 'Documents', exact: true }).getByRole('listitem')
    await expect(rows).toHaveCount(2)
    await expect(rows.nth(0).getByRole('heading', { level: 3 })).toHaveText('Contact.txt')
    await expect(rows.nth(1).getByRole('heading', { level: 3 })).toHaveText('Parking.md')
    await expect(rows.nth(1)).toContainText('1 KiB')

    await page.goto('/plexus/knowledge')
    const card = page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'e2e-added', level: 2 }) })
    await expect(card.locator('dt', { hasText: 'Documents' }).locator('xpath=following-sibling::dd[1]')).toHaveText('2 documents, 1 KiB')
  })

  test('a name and a text left blank, and a name the base has, are each said under their field, the focus on the first, and the form keeps what was typed', async ({ page, request }) => {
    await made(request, 'e2e-refused')
    await added(request, 'e2e-refused', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await newDocument(page, 'e2e-refused')
    const requests = watched(page)

    await saveDocument(page).click()
    await expect(field(page, 'Name')).toBeFocused()
    await expect(field(page, 'Name')).toHaveAttribute('aria-invalid', 'true')
    await expect(field(page, 'Name')).toHaveAccessibleDescription(new RegExp('name must be one line that is not blank'))
    await expect(text(page)).toHaveAttribute('aria-invalid', 'true')
    await expect(text(page)).toHaveAccessibleDescription(new RegExp('text must not be blank'))

    // Typed in again, a field loses what was said of it; the other keeps its own.
    await field(page, 'Name').fill('Contact.txt')
    await expect(field(page, 'Name')).not.toHaveAttribute('aria-invalid', 'true')
    await expect(text(page)).toHaveAttribute('aria-invalid', 'true')
    await text(page).fill('Kept as typed.')
    await saveDocument(page).click()
    await expect(field(page, 'Name')).toBeFocused()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(new RegExp('name is taken by another document of this knowledge base'))
    await expect(field(page, 'Name')).toHaveValue('Contact.txt')
    await expect(text(page)).toHaveValue('Kept as typed.')
    await expect(page.getByRole('alert')).toHaveCount(0)
    expect(writes(requests)).toEqual(['POST /plexus/api/knowledge/e2e-refused/documents', 'POST /plexus/api/knowledge/e2e-refused/documents'])
    await scan(page)
  })

  test('a text of 256 KiB and a byte more: the first is added, the second is said under the text', async ({ page, request }) => {
    await made(request, 'e2e-bound')
    await newDocument(page, 'e2e-bound')
    await field(page, 'Name').fill('Big.md')
    await text(page).fill('a'.repeat(256 * 1024 + 1))
    await saveDocument(page).click()
    await expect(text(page)).toBeFocused()
    await expect(text(page)).toHaveAccessibleDescription(new RegExp('text must be at most 256 KiB'))
    await text(page).fill('a'.repeat(256 * 1024))
    await saveDocument(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-bound$/)
    await expect(rowOf(page, 'Big.md')).toContainText('256 KiB')
  })

  test('a second press while the save is in flight sends nothing, and the answers the page has no sentence for are never said in the server\'s words', async ({ page, request }) => {
    await made(request, 'e2e-flight')
    await newDocument(page, 'e2e-flight')
    await field(page, 'Name').fill('Flight.md')
    await text(page).fill('Text.')
    let fail: 'status' | 'abort' | 'html' = 'status'
    let release: (() => void) | null = null
    let posts = 0
    await page.route('**/plexus/api/knowledge/e2e-flight/documents', async (route) => {
      if (route.request().method() !== 'POST') {
        return route.fallback()
      }
      posts++
      await new Promise<void>((resolve) => (release = resolve))
      if (fail === 'status') {
        return route.fulfill({ status: 500, json: { message: 'SQLSTATE[HY000]: secret.' } })
      }

      return fail === 'abort' ? route.abort() : route.fulfill({ status: 502, contentType: 'text/html', body: '<html><body>Bad gateway</body></html>' })
    })
    await saveDocument(page).click()
    const saving = page.getByRole('button', { name: 'Saving…', exact: true })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await saving.click({ force: true })
    await expect.poll(() => release !== null).toBe(true)
    expect(posts).toBe(1)
    ;(release as unknown as () => void)()
    await expect(page.getByRole('alert')).toHaveText('The document could not be saved.')
    // Counted again once the answer is in: the forced second press could only have sent its request by now.
    expect(posts).toBe(1)

    for (const next of ['abort', 'html'] as const) {
      fail = next
      release = null
      await saveDocument(page).click()
      await expect.poll(() => release !== null).toBe(true)
      ;(release as unknown as () => void)()
      await expect(page.getByRole('alert')).toHaveText('The document could not be saved.')
    }
    expect(posts).toBe(3)
    await expect(page.getByText('SQLSTATE')).toHaveCount(0)
    await expect(page.getByText('Bad gateway')).toHaveCount(0)
    await expect(field(page, 'Name')).toHaveValue('Flight.md')
    await expect(text(page)).toHaveValue('Text.')
  })

  test('without the library\'s tables the form says so, in the server\'s sentence, and keeps what was typed; an ended session is said too', async ({ page, request }) => {
    await made(request, 'e2e-tables')
    await newDocument(page, 'e2e-tables')
    await field(page, 'Name').fill('Kept.md')
    await text(page).fill('Kept.')
    // Routed: the demo has its tables, so the answer of a library not yet migrated cannot be its own.
    const answer = { status: 409, json: { message: NO_TABLES } }
    await page.route('**/plexus/api/knowledge/e2e-tables/documents', (route) => (route.request().method() === 'POST' ? route.fulfill(answer) : route.fallback()))
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(NO_TABLES)
    // The session ends: the route is let go, and without its cookies the demo itself answers the write 419.
    await page.unroute('**/plexus/api/knowledge/e2e-tables/documents')
    await page.context().clearCookies()
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText('Your session has ended: reload the page to save.')
    await expect(field(page, 'Name')).toHaveValue('Kept.md')
    await expect(text(page)).toHaveValue('Kept.')
  })

  test('a name of 255 bytes in two-byte letters is saved through the form, and one of 256 is refused under the name', async ({ page, request }) => {
    await made(request, 'e2e-bytes')
    await newDocument(page, 'e2e-bytes')
    // 127 letters of two bytes and one of one are 255 bytes; 128 of two bytes are 256, though they are only 128 characters.
    const fits = `${'é'.repeat(127)}a`
    await field(page, 'Name').fill('é'.repeat(128))
    await text(page).fill('Text.')
    await saveDocument(page).click()
    await expect(page.getByText('name must be at most 255 bytes', { exact: true })).toBeVisible()
    await expect(field(page, 'Name')).toBeFocused()
    await expect(field(page, 'Name')).toHaveValue('é'.repeat(128))
    await expect(page).toHaveURL(/\/documents\/new$/)
    expect(await documentsOf(request, 'e2e-bytes')).toEqual([])

    await field(page, 'Name').fill(fits)
    await saveDocument(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-bytes$/)
    expect((await documentsOf(request, 'e2e-bytes')).map((one) => one.name)).toEqual([fits])
  })

  test('a new document saved to a base deleted meanwhile says so, and the form keeps what was typed', async ({ page, request }) => {
    await made(request, 'e2e-gone-new')
    await newDocument(page, 'e2e-gone-new')
    await field(page, 'Name').fill('Kept.md')
    await text(page).fill('Kept.')
    // Another deletes the base after the form was opened.
    expect((await request.delete('/plexus/api/knowledge/e2e-gone-new', { headers: await headers(request) })).status()).toBe(200)
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText('This knowledge base has been deleted since you opened it: your text is kept here; copy it.')
    await expect(field(page, 'Name')).toHaveValue('Kept.md')
    await expect(text(page)).toHaveValue('Kept.')
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-gone-new\/documents\/new$/)
  })

  test('a text typed in again loses what was said of it at once, in the box or opened wide', async ({ page, request }) => {
    await made(request, 'e2e-retyped-doc')
    await newDocument(page, 'e2e-retyped-doc')
    await field(page, 'Name').fill('Blank.md')
    await saveDocument(page).click()
    await expect(text(page)).toHaveAttribute('aria-invalid', 'true')
    await expect(text(page)).toHaveAccessibleDescription(/text must not be blank/)

    await text(page).pressSequentially('a')
    await expect(text(page)).not.toHaveAttribute('aria-invalid', 'true')
    await expect(text(page)).not.toHaveAccessibleDescription(/text must not be blank/)

    // Opened wide, the same: a keystroke there takes the reason away, in the dialog and under the box.
    await text(page).fill('')
    await saveDocument(page).click()
    await expect(text(page)).toHaveAttribute('aria-invalid', 'true')
    await page.getByRole('button', { name: 'Open wide, Text', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Text', exact: true })
    await expect(dialog.getByRole('alert')).toHaveText('text must not be blank')
    await dialog.getByRole('textbox').pressSequentially('b')
    await expect(dialog.getByRole('alert')).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Done', exact: true }).click()
    await expect(text(page)).toHaveValue('b')
    await expect(text(page)).not.toHaveAttribute('aria-invalid', 'true')
    await expect(text(page)).not.toHaveAccessibleDescription(/text must not be blank/)
  })

  test('a right withdrawn after the form was opened is said, and the form keeps what was typed', async ({ page, request }) => {
    await made(request, 'e2e-withdrawn-doc')
    await newDocument(page, 'e2e-withdrawn-doc')
    await field(page, 'Name').fill('Kept.md')
    await text(page).fill('Kept.')
    // The reader may only view from now on: the demo itself answers the write 403.
    await page.setExtraHTTPHeaders(VIEWER)
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(NOT_ALLOWED)
    await expect(field(page, 'Name')).toHaveValue('Kept.md')
    await expect(text(page)).toHaveValue('Kept.')
  })

  test('without a name to credit the form says the document is saved without one', async ({ page, request }) => {
    await made(request, 'e2e-nameless')
    await page.setExtraHTTPHeaders({})
    await newDocument(page, 'e2e-nameless')
    await expect(page.getByText('Your name could not be read: it is saved without one.', { exact: true })).toBeVisible()
  })

  test('the form at 375 px, with its note filled, scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-phone-doc')
    await page.setViewportSize({ width: 375, height: 800 })
    await newDocument(page, 'e2e-phone-doc')
    await field(page, 'Name').fill('x'.repeat(255))
    await text(page).fill(`${'y'.repeat(300)}\nTwo\nThree\nFour`)
    await expect(page.getByRole('note').locator('pre')).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('an edit of a document', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"Edit" on a row leads to the form with the document\'s name and text, its crumb and its title', async ({ page, request }) => {
    await made(request, 'e2e-edit-doc')
    await added(request, 'e2e-edit-doc', [
      { name: 'Opening hours.md', text: '# Hours\n\nNine to five.' },
      { name: 'Contact.txt', text: 'Ring the bell.' },
    ])
    await page.goto('/plexus/knowledge/e2e-edit-doc')
    const way = page.getByRole('link', { name: 'Edit Opening hours.md', exact: true })
    await expect(way).toHaveText('Edit')
    await way.click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-edit-doc\/documents\/\d+\/edit$/)
    await expect(page.getByRole('heading', { name: 'Edit a document', level: 1 })).toBeFocused()
    await expect(page).toHaveTitle('Edit a document · Plexus')

    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumb).toHaveText(/^Knowledge\s*\/\s*e2e-edit-doc\s*\/\s*Opening hours\.md$/)
    await expect(crumb.getByRole('link', { name: 'e2e-edit-doc', exact: true })).toBeVisible()
    await expect(crumb.getByRole('link', { name: 'Opening hours.md' })).toHaveCount(0)
    await expect(field(page, 'Name')).toHaveValue('Opening hours.md')
    await expect(text(page)).toHaveValue('# Hours\n\nNine to five.')
    await expect(textCount(page)).toHaveText('1 of 256 KiB')
    await expect(page.getByRole('note').locator('pre')).toHaveText('=== Opening hours.md ===\n# Hours\n\nNine to five.')
  })

  test('saved under another name, the row says the new one in its place in the order', async ({ page, request }) => {
    await made(request, 'e2e-rename')
    await added(request, 'e2e-rename', [
      { name: 'A.md', text: 'a' },
      { name: 'B.md', text: 'b' },
      { name: 'C.md', text: 'c' },
    ])
    const [, second] = await documentsOf(request, 'e2e-rename')
    await editDocument(page, 'e2e-rename', second!.id)
    await field(page, 'Name').fill('Renamed.md')
    await saveDocument(page).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-rename$/)
    await expect(page.getByRole('status').filter({ hasText: 'Renamed.md is saved.' })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Documents', exact: true }).getByRole('heading', { level: 3 })).toHaveText(['A.md', 'Renamed.md', 'C.md'])
  })

  test('a text with markup is saved and shown as text', async ({ page, request }) => {
    await made(request, 'e2e-markup')
    await added(request, 'e2e-markup', [{ name: 'Page.md', text: 'plain' }])
    const [document] = await documentsOf(request, 'e2e-markup')
    await editDocument(page, 'e2e-markup', document!.id)
    await text(page).fill(MARKUP)
    await saveDocument(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-markup$/)
    await rowOf(page, 'Page.md').getByText('Its text').click()
    await expect(page.getByText(MARKUP, { exact: true })).toBeVisible()
    expect(await page.title()).not.toBe('broken')
    expect((await documentsOf(request, 'e2e-markup'))[0]!.text).toBe(MARKUP)
  })

  test('a stored text that begins with a byte-order mark, opened and saved unchanged, and saved with only its name changed, is stored byte for byte as it was; the form counts what a save will store', async ({ page, request }) => {
    await made(request, 'e2e-edit-bom')
    // Two marks are posted: the server drops one, so what is stored begins with one.
    await added(request, 'e2e-edit-bom', [
      { name: 'Marked.txt', text: '\uFEFF\uFEFFx' },
      { name: 'Full.txt', text: `\uFEFF\uFEFF${'a'.repeat(256 * 1024 - 3)}` },
    ])
    const [marked, full] = await documentsOf(request, 'e2e-edit-bom')
    expect(marked).toMatchObject({ text: '\uFEFFx', bytes: 4 })
    expect(full!.bytes).toBe(256 * 1024)
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })

    // Unchanged: nothing is edited, so leaving asks nothing, and a save stores what was stored.
    await editDocument(page, 'e2e-edit-bom', marked!.id)
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-edit-bom$/)
    expect(asked).toEqual([])
    await editDocument(page, 'e2e-edit-bom', marked!.id)
    await saveDocument(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-edit-bom$/)
    expect((await documentsOf(request, 'e2e-edit-bom'))[0]).toMatchObject({ name: 'Marked.txt', text: '\uFEFFx', bytes: 4 })

    // Only the name changed.
    await editDocument(page, 'e2e-edit-bom', marked!.id)
    await field(page, 'Name').fill('Renamed.txt')
    await saveDocument(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-edit-bom$/)
    expect((await documentsOf(request, 'e2e-edit-bom'))[0]).toMatchObject({ name: 'Renamed.txt', text: '\uFEFFx', bytes: 4 })

    // The count is of what a save stores: the whole of 256 KiB is not over, and a byte more is.
    await editDocument(page, 'e2e-edit-bom', full!.id)
    await expect(textCount(page)).toHaveText('256 of 256 KiB')
    expect(await textCount(page).evaluate((element) => getComputedStyle(element).color)).not.toBe(FAIL_INK)
    await text(page).pressSequentially('b')
    expect(await textCount(page).evaluate((element) => getComputedStyle(element).color)).toBe(FAIL_INK)
  })

  test('a save after another saved the document is stale: the text is kept, the link opens the base in a new tab, and "Save my text over it" saves with the stamp read again', async ({ page, request }) => {
    await made(request, 'e2e-stale-doc')
    await added(request, 'e2e-stale-doc', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-stale-doc')
    await editDocument(page, 'e2e-stale-doc', document!.id)
    const bodies: { stamp: number | null; text: string }[] = []
    page.on('request', (one) => one.method() === 'PUT' && bodies.push(one.postDataJSON()))

    await resaved(request, 'e2e-stale-doc', document!, 'Contact.txt', 'Another editor was here.')
    await text(page).fill('My text.')
    await saveDocument(page).click()

    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await expect(text(page)).toHaveValue('My text.')
    const read = page.getByRole('link', { name: /^Read it as it is now/ })
    await expect(read).toHaveText('Read it as it is now (opens in a new tab)')
    await expect(read).toHaveAttribute('target', '_blank')
    await expect(read).toHaveAttribute('href', /\/plexus\/knowledge\/e2e-stale-doc$/)
    const over = page.getByRole('button', { name: 'Save my text over it', exact: true })
    await expect(over).toBeVisible()

    const now = (await documentsOf(request, 'e2e-stale-doc'))[0]!.stamp
    await over.click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-stale-doc$/)
    expect(bodies).toHaveLength(2)
    expect(bodies[1]!.stamp).toBe(now)
    expect(bodies[1]!.stamp).not.toBe(bodies[0]!.stamp)
    expect((await documentsOf(request, 'e2e-stale-doc'))[0]!.text).toBe('My text.')
  })

  test('"Save my text over it" follows a rename another made meanwhile when the name was not touched, and the page says so', async ({ page, request }) => {
    // Fails without: `draft.value.name = over.name` in `overwrite()`.
    await made(request, 'e2e-over-follows')
    await added(request, 'e2e-over-follows', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-over-follows')
    await editDocument(page, 'e2e-over-follows', document!.id)

    await resaved(request, 'e2e-over-follows', document!, 'Phone.txt', 'Another.')
    await text(page).fill('My text.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await page.getByRole('button', { name: 'Save my text over it', exact: true }).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-over-follows$/)
    await expect(statusLine(page)).toHaveText('Phone.txt is saved: your text, under the name it was given meanwhile.')
    expect(await documentsOf(request, 'e2e-over-follows')).toMatchObject([{ name: 'Phone.txt', text: 'My text.' }])
  })

  test("a name typed in the form is kept over another's rename, and the page says another had renamed it", async ({ page, request }) => {
    // Fails without: `over.said` announced in `submit()`.
    await made(request, 'e2e-over-keeps')
    await added(request, 'e2e-over-keeps', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-over-keeps')
    await editDocument(page, 'e2e-over-keeps', document!.id)

    await resaved(request, 'e2e-over-keeps', document!, 'Phone.txt', 'Another.')
    await field(page, 'Name').fill('Hours.txt')
    await text(page).fill('My text.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await page.getByRole('button', { name: 'Save my text over it', exact: true }).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-over-keeps$/)
    await expect(statusLine(page)).toHaveText('Hours.txt is saved under the name you typed; another had renamed it Phone.txt.')
    expect(await documentsOf(request, 'e2e-over-keeps')).toMatchObject([{ name: 'Hours.txt', text: 'My text.' }])
  })

  test("a name typed in the form that is the name another gave is saved under it, and the plain sentence is said", async ({ page, request }) => {
    // Fails without: `phpTrim(typed) !== stored` in `overName()`, which says nothing of a name that is the stored one.
    await made(request, 'e2e-over-equal')
    await added(request, 'e2e-over-equal', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-over-equal')
    await editDocument(page, 'e2e-over-equal', document!.id)

    await resaved(request, 'e2e-over-equal', document!, 'Phone.txt', 'Another.')
    await field(page, 'Name').fill('Phone.txt')
    await text(page).fill('My text.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await page.getByRole('button', { name: 'Save my text over it', exact: true }).click()

    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-over-equal$/)
    await expect(statusLine(page)).toHaveText('Phone.txt is saved.')
    expect(await documentsOf(request, 'e2e-over-equal')).toMatchObject([{ name: 'Phone.txt', text: 'My text.' }])
  })

  test('"Save my text over it" whose re-read fails with a 500 says the save failed, and both ways on are still offered', async ({ page, request }) => {
    await made(request, 'e2e-stale-reread-doc')
    await added(request, 'e2e-stale-reread-doc', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-stale-reread-doc')
    await editDocument(page, 'e2e-stale-reread-doc', document!.id)
    await resaved(request, 'e2e-stale-reread-doc', document!, 'Contact.txt', 'Another editor was here.')
    await text(page).fill('My text.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    const over = page.getByRole('button', { name: 'Save my text over it', exact: true })
    const read = page.getByRole('link', { name: /^Read it as it is now/ })
    const writesSent: string[] = []
    page.on('request', (one) => one.method() === 'PUT' && writesSent.push(one.url()))

    await page.route('**/plexus/api/knowledge/e2e-stale-reread-doc/documents/*', (route) =>
      route.request().method() === 'GET' ? route.fulfill({ status: 500, json: { message: 'SQLSTATE secret' } }) : route.fallback(),
    )
    await over.click()
    await expect(page.getByRole('alert')).toHaveText('The document could not be saved.')
    await expect(over).toBeVisible()
    await expect(read).toBeVisible()
    await expect(text(page)).toHaveValue('My text.')
    expect(writesSent).toEqual([])
  })

  test('a second press of "Save the document" on an edit while its PUT is in flight sends one request', async ({ page, request }) => {
    await made(request, 'e2e-twice-put')
    await added(request, 'e2e-twice-put', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-twice-put')
    await editDocument(page, 'e2e-twice-put', document!.id)
    let release: (() => void) | null = null
    let puts = 0
    await page.route('**/plexus/api/knowledge/e2e-twice-put/documents/*', async (route) => {
      if (route.request().method() !== 'PUT') {
        return route.fallback()
      }
      puts++
      await new Promise<void>((resolve) => (release = resolve))
      await route.fallback()
    })
    await text(page).fill('Edited.')
    await saveDocument(page).click()
    const saving = page.getByRole('button', { name: 'Saving…', exact: true })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await saving.click({ force: true })
    await expect.poll(() => release !== null).toBe(true)
    ;(release as unknown as () => void)()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-twice-put$/)
    expect(puts).toBe(1)
    expect((await documentsOf(request, 'e2e-twice-put'))[0]!.text).toBe('Edited.')
  })

  test('a second press of "Save my text over it" while its PUT is in flight sends one request', async ({ page, request }) => {
    await made(request, 'e2e-twice-over')
    await added(request, 'e2e-twice-over', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-twice-over')
    await editDocument(page, 'e2e-twice-over', document!.id)
    await resaved(request, 'e2e-twice-over', document!, 'Contact.txt', 'Another editor was here.')
    let hold = false
    let release: (() => void) | null = null
    let puts = 0
    await page.route('**/plexus/api/knowledge/e2e-twice-over/documents/*', async (route) => {
      if (route.request().method() !== 'PUT') {
        return route.fallback()
      }
      puts++
      if (hold) {
        await new Promise<void>((resolve) => (release = resolve))
      }
      await route.fallback()
    })
    await text(page).fill('My text.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    expect(puts).toBe(1)

    hold = true
    await page.getByRole('button', { name: 'Save my text over it', exact: true }).click()
    const saving = page.getByRole('button', { name: 'Saving…', exact: true })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await saving.click({ force: true })
    await expect.poll(() => release !== null).toBe(true)
    ;(release as unknown as () => void)()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-twice-over$/)
    // The refused save and the one save over it, and no other.
    expect(puts).toBe(2)
    expect((await documentsOf(request, 'e2e-twice-over'))[0]!.text).toBe('My text.')
  })

  test('a save after another deleted the document says it is gone, and keeps the text; "Save my text over it" says so too', async ({ page, request }) => {
    await made(request, 'e2e-gone-doc')
    await added(request, 'e2e-gone-doc', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-gone-doc')
    await editDocument(page, 'e2e-gone-doc', document!.id)
    await request.delete(`/plexus/api/knowledge/e2e-gone-doc/documents/${document!.id}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await text(page).fill('Kept here.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(DOCUMENT_GONE)
    await expect(text(page)).toHaveValue('Kept here.')
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toHaveCount(0)
  })

  test('a document deleted while "Save my text over it" is offered says it is gone when the base is read again', async ({ page, request }) => {
    await made(request, 'e2e-gone-over')
    await added(request, 'e2e-gone-over', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-gone-over')
    await editDocument(page, 'e2e-gone-over', document!.id)
    await resaved(request, 'e2e-gone-over', document!, 'Contact.txt', 'Another.')
    await text(page).fill('Mine.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await request.delete(`/plexus/api/knowledge/e2e-gone-over/documents/${document!.id}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await page.getByRole('button', { name: 'Save my text over it', exact: true }).click()
    await expect(page.getByRole('alert')).toHaveText(DOCUMENT_GONE)
    await expect(text(page)).toHaveValue('Mine.')
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toHaveCount(0)
  })

  test('a base deleted while "Save my text over it" is offered says the base is gone, with its documents, when the document is read again, and both ways on are taken away', async ({ page, request }) => {
    await made(request, 'e2e-gone-base-over')
    await added(request, 'e2e-gone-base-over', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-gone-base-over')
    await editDocument(page, 'e2e-gone-base-over', document!.id)
    await resaved(request, 'e2e-gone-base-over', document!, 'Contact.txt', 'Another.')
    await text(page).fill('Mine.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await request.delete('/plexus/api/knowledge/e2e-gone-base-over', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await page.getByRole('button', { name: 'Save my text over it', exact: true }).click()
    await expect(page.getByRole('alert')).toHaveText(BASE_GONE)
    await expect(text(page)).toHaveValue('Mine.')
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toHaveCount(0)
  })

  test('a save answered after the stale refusal takes its two ways on away: the document is deleted, and the next save says so', async ({ page, request }) => {
    await made(request, 'e2e-stale-then-gone-doc')
    await added(request, 'e2e-stale-then-gone-doc', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-stale-then-gone-doc')
    await editDocument(page, 'e2e-stale-then-gone-doc', document!.id)
    await resaved(request, 'e2e-stale-then-gone-doc', document!, 'Contact.txt', 'Another.')
    await text(page).fill('Mine.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toBeVisible()

    await request.delete(`/plexus/api/knowledge/e2e-stale-then-gone-doc/documents/${document!.id}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(DOCUMENT_GONE)
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toHaveCount(0)
  })

  test('the stale refusal of a document with its two ways on, at 375 px, scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-stale-doc-phone')
    await added(request, 'e2e-stale-doc-phone', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-stale-doc-phone')
    await page.setViewportSize({ width: 375, height: 800 })
    await editDocument(page, 'e2e-stale-doc-phone', document!.id)
    await resaved(request, 'e2e-stale-doc-phone', document!, 'Contact.txt', 'Another.')
    await text(page).fill('Mine.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toBeVisible()
    // The two ways stand under the alert, one above the other: the link and the button do not share a row at this width, which
    // is `flex-wrap` of the row that holds them (the link shrinks, so a row without it would not scroll sideways).
    const readBox = (await page.getByRole('link', { name: /^Read it as it is now/ }).boundingBox())!
    const overBox = (await page.getByRole('button', { name: 'Save my text over it', exact: true }).boundingBox())!
    expect(overBox.y).toBeGreaterThanOrEqual(readBox.y + readBox.height - 1)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('two documents of one base edited in two pages both save', async ({ page, request, browser }) => {
    await made(request, 'e2e-two')
    await added(request, 'e2e-two', [
      { name: 'First.md', text: 'one' },
      { name: 'Second.md', text: 'two' },
    ])
    const [first, second] = await documentsOf(request, 'e2e-two')
    const other = await browser.newPage({ extraHTTPHeaders: NAME })
    try {
      await editDocument(page, 'e2e-two', first!.id)
      await editDocument(other, 'e2e-two', second!.id)
      await text(page).fill('one, edited')
      await text(other).fill('two, edited')
      await saveDocument(page).click()
      await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-two$/)
      await saveDocument(other).click()
      await expect(other).toHaveURL(/\/plexus\/knowledge\/e2e-two$/)
      expect((await documentsOf(request, 'e2e-two')).map((one) => one.text)).toEqual(['one, edited', 'two, edited'])
    } finally {
      await other.close()
    }
  })

  test('an id the base does not hold, one that is no number, and a base the library lacks each say so, with the way back', async ({ page, request }) => {
    await made(request, 'e2e-ids')
    await added(request, 'e2e-ids', [{ name: 'Contact.txt', text: 'x' }])
    const requests = watched(page)

    for (const id of ['999999999', '0', '01', 'x', '1e3', '1234567890123456789']) {
      await page.goto(`/plexus/knowledge/e2e-ids/documents/${id}/edit`)
      await expect(page.getByRole('main').getByRole('status'), id).toHaveText(NO_SUCH_DOCUMENT)
      await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true }), id).toBeVisible()
      await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'e2e-ids', exact: true }), id).toBeVisible()
      await expect(text(page), id).toHaveCount(0)
    }

    for (const address of ['/plexus/knowledge/e2e-nothing/documents/new', '/plexus/knowledge/e2e-nothing/documents/5/edit']) {
      await page.goto(address)
      await expect(page.getByRole('main').getByRole('status')).toHaveText('There is no knowledge base of that name in the library.')
      await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true })).toBeVisible()
      await expect(text(page)).toHaveCount(0)
    }
    expect(writes(requests)).toEqual([])
  })

  test('a document of another base is not edited under this base\'s address', async ({ page, request }) => {
    await made(request, 'e2e-mine')
    await made(request, 'e2e-theirs')
    await added(request, 'e2e-mine', [{ name: 'Mine.md', text: 'x' }])
    await added(request, 'e2e-theirs', [{ name: 'Theirs.md', text: 'y' }])
    const [theirs] = await documentsOf(request, 'e2e-theirs')
    await page.goto(`/plexus/knowledge/e2e-mine/documents/${theirs!.id}/edit`)
    await expect(page.getByRole('main').getByRole('status')).toHaveText(NO_SUCH_DOCUMENT)
    await expect(text(page)).toHaveCount(0)
  })

  test('the form at 375 px scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-phone-edit')
    await added(request, 'e2e-phone-edit', [{ name: 'Opening hours.md', text: '# Hours\n\nNine to five.\nFive.\nSix.' }])
    const [document] = await documentsOf(request, 'e2e-phone-edit')
    await page.setViewportSize({ width: 375, height: 800 })
    await editDocument(page, 'e2e-phone-edit', document!.id)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('leaving a document\'s form', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('without edits asks nothing; with edits, by a link, by Cancel and by the browser\'s back, asks first, and no keeps the text', async ({ page, request }) => {
    await made(request, 'e2e-leave-doc')
    await added(request, 'e2e-leave-doc', [{ name: 'Contact.txt', text: 'Ring.' }])
    const [document] = await documentsOf(request, 'e2e-leave-doc')
    const asked: string[] = []
    let answer = false
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void (answer ? dialog.accept() : dialog.dismiss())
    })

    await editDocument(page, 'e2e-leave-doc', document!.id)
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-leave-doc$/)
    expect(asked).toEqual([])

    // By the row's link, so that the page before this one is of the same document and the browser's back is the router's.
    await page.getByRole('link', { name: 'Edit Contact.txt', exact: true }).click()
    await expect(text(page)).toBeVisible()
    await text(page).fill('Edited.')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Knowledge', exact: true }).click()
    await expect(text(page)).toHaveValue('Edited.')
    expect(asked).toEqual([LEAVE_DOCUMENT, LEAVE_DOCUMENT])

    // The browser's back asks too, and no keeps the form where it is.
    await page.goBack()
    await expect.poll(() => asked.length).toBe(3)
    await expect(page).toHaveURL(/\/documents\/\d+\/edit$/)
    await expect(text(page)).toHaveValue('Edited.')

    answer = true
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-leave-doc$/)
    expect(asked).toEqual([LEAVE_DOCUMENT, LEAVE_DOCUMENT, LEAVE_DOCUMENT, LEAVE_DOCUMENT])

    // A form of a new document, not edited, is left without a question; edited, closing the tab asks.
    await newDocument(page, 'e2e-leave-doc')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-leave-doc$/)
    expect(asked).toHaveLength(4)
    await newDocument(page, 'e2e-leave-doc')
    await field(page, 'Name').fill('Typed.md')
    const unload = page.evaluate(() => new Promise<boolean>((resolve) => {
      const event = new Event('beforeunload', { cancelable: true })
      window.dispatchEvent(event)
      resolve(event.defaultPrevented)
    }))
    expect(await unload).toBe(true)
  })
})

test.describe('names that are anything', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('a document named as markup, a path, a query, 255 bytes with no space and a right-to-left override is shown as text, and its address holds its id alone', async ({ page, request }) => {
    const names = ['<img src=x onerror="document.title=\'broken\'">', '../../x', 'a/b?c#d%2F', 'n'.repeat(255), 'abc\u202Edef.md']
    await made(request, 'e2e-names')
    await added(request, 'e2e-names', names.map((name) => ({ name, text: 'Body.' })))
    await page.setViewportSize({ width: 375, height: 800 })
    await page.goto('/plexus/knowledge/e2e-names')

    for (const name of names) {
      const row = rowOf(page, name)
      await expect(row).toBeVisible()
      const edit = row.getByRole('link', { name: `Edit ${name}`, exact: true })
      await expect(edit).toHaveText('Edit')
      await expect(edit).toHaveAttribute('href', /^\/plexus\/knowledge\/e2e-names\/documents\/\d+\/edit$/)
    }
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    for (const name of names) {
      await page.goto('/plexus/knowledge/e2e-names')
      await rowOf(page, name).getByRole('link', { name: `Edit ${name}`, exact: true }).click()
      await expect(page).toHaveURL(/\/documents\/\d+\/edit$/)
      await expect(field(page, 'Name')).toHaveValue(name)
      const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
      await expect(crumb).toContainText(name)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await saveDocument(page).click()
      await expect(page.getByRole('status').filter({ hasText: `${name} is saved.` })).toBeVisible()
      expect(await page.title()).not.toBe('broken')
    }
    await scan(page)
  })
})

test.describe('what is offered of a document\'s form', () => {
  test('one who may only view is offered neither "Add a document" nor "Edit", and both addresses refuse with the way back, sending nothing', async ({ page, request }) => {
    await made(request, 'e2e-viewed')
    await added(request, 'e2e-viewed', [{ name: 'Contact.txt', text: 'x' }])
    const [document] = await documentsOf(request, 'e2e-viewed')
    await page.setExtraHTTPHeaders(VIEWER)
    const requests = watched(page)

    await page.goto('/plexus/knowledge/e2e-viewed')
    await expect(page.getByRole('heading', { name: 'Contact.txt', level: 3 })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Add a document' })).toHaveCount(0)
    await expect(page.getByRole('link', { name: /^Edit/ })).toHaveCount(0)

    for (const address of ['/plexus/knowledge/e2e-viewed/documents/new', `/plexus/knowledge/e2e-viewed/documents/${document!.id}/edit`]) {
      await page.goto(address)
      await expect(page.getByRole('main').getByRole('status')).toHaveText(NOT_ALLOWED)
      await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true })).toBeVisible()
      await expect(page.getByRole('textbox')).toHaveCount(0)
    }

    expect(writes(requests)).toEqual([])
  })

  test('under a base named "new" nothing is written: both addresses say so, and the crumb does not link it', async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
    const requests = watched(page)

    for (const address of ['/plexus/knowledge/new/documents/new', '/plexus/knowledge/new/documents/5/edit']) {
      await page.goto(address)
      await expect(page.getByRole('main').getByRole('status')).toHaveText(NOT_WRITTEN_UNDER_NEW)
      await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'new' })).toHaveCount(0)
      await expect(page.getByRole('link', { name: 'Back to the knowledge bases', exact: true })).toBeVisible()
      await expect(text(page)).toHaveCount(0)
    }
    expect(writes(requests)).toEqual([])
  })
})

// "Fill from a file": a file is given with buffers, never from the disk, and read in the browser as the server will store it.

const BOM = [0xef, 0xbb, 0xbf]
const UNREAD = 'This file could not be read. Choose it again.'
const NOT_TEXT = 'This is not a text file. Only .txt and .md files of UTF-8 text are read.'
// The suite's TypeScript has no Node types (see import.spec.ts): the three things taken of Buffer are declared here, and
// Playwright runs this file in Node, where it is.
type Bytes = Uint8Array
declare const Buffer: {
  from(data: string | number[], encoding?: 'utf8'): Bytes
  concat(parts: Bytes[]): Bytes
  byteLength(text: string, encoding: 'utf8'): number
}
const bytes = (...parts: (string | number[])[]): Bytes => Buffer.concat(parts.map((part) => (typeof part === 'string' ? Buffer.from(part, 'utf8') : Buffer.from(part))))
const fileInput = (page: Page) => page.locator('input[type="file"]')
const fillFrom = (page: Page, name: string, buffer: Bytes, mimeType = 'text/plain') => fileInput(page).setInputFiles({ name, mimeType, buffer })
const fileReason = (page: Page) => page.getByRole('main').getByText(/^This (is not a text file|file)\b/)

test.describe('Fill from a file', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('is a button that presses a file input kept out of sight, which takes one .txt or .md file and is named for it', async ({ page, request }) => {
    await made(request, 'e2e-fill-input')
    await newDocument(page, 'e2e-fill-input')
    const input = fileInput(page)
    await expect(input).toHaveCount(1)
    await expect(input).toBeHidden()
    await expect(input).toHaveAttribute('accept', '.txt,.md,text/plain,text/markdown')
    await expect(input).not.toHaveAttribute('multiple', /.*/)
    await expect(input).toHaveAttribute('aria-label', 'Fill from a file')

    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Fill from a file', exact: true }).click()
    expect((await chooser).isMultiple()).toBe(false)
  })

  test('a .txt with a byte-order mark and Windows line endings fills the text as stored and the blank name, says so, puts the focus in the text and counts the stored size', async ({ page, request }) => {
    await made(request, 'e2e-fill-txt')
    await newDocument(page, 'e2e-fill-txt')
    await fillFrom(page, 'Parking.txt', bytes(BOM, 'Day:\r\nFree.\r\nNight: paid.\r'))

    await expect(text(page)).toHaveValue('Day:\nFree.\nNight: paid.\n')
    await expect(field(page, 'Name')).toHaveValue('Parking.txt')
    await expect(text(page)).toBeFocused()
    await expect(page.getByRole('main').getByRole('status')).toHaveText('Parking.txt is read into the text.')
    await expect(textCount(page)).toHaveText('1 of 256 KiB')
    await expect(page.getByRole('note').locator('pre')).toHaveText('=== Parking.txt ===\nDay:\nFree.\nNight: paid.')
  })

  test('a file whose name holds a line break names a blank field with each run of them made one space, and the save sends what the field shows', async ({ page, request }) => {
    await made(request, 'e2e-fill-lines')
    await newDocument(page, 'e2e-fill-lines')
    await fillFrom(page, 'Day\r\n\nplan.txt', bytes('Open.'))
    await expect(field(page, 'Name')).toHaveValue('Day plan.txt')
    await expect(text(page)).toHaveValue('Open.')
    await saveDocument(page).click()
    // A save was seen to take longer than 5 s once, under a machine load of 13 to 16: a longer wait, not a retry.
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-fill-lines$/, { timeout: 15_000 })
    expect((await documentsOf(request, 'e2e-fill-lines')).map((one) => one.name)).toEqual(['Day plan.txt'])
  })

  test('a .md leaves a typed name, replaces what the box held, and a save sends the text as stored', async ({ page, request }) => {
    await made(request, 'e2e-fill-md')
    await newDocument(page, 'e2e-fill-md')
    await field(page, 'Name').fill('Typed name.md')
    await text(page).fill('What the box held.')
    await fillFrom(page, 'Other.MD', bytes('# Other\n\nText.'), 'text/markdown')

    await expect(field(page, 'Name')).toHaveValue('Typed name.md')
    await expect(text(page)).toHaveValue('# Other\n\nText.')
    await saveDocument(page).click()
    // A save was seen to take longer than 5 s once, under a machine load of 13 to 16: a longer wait, not a retry.
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-fill-md$/, { timeout: 15_000 })
    expect((await documentsOf(request, 'e2e-fill-md')).map((one) => [one.name, one.text])).toEqual([['Typed name.md', '# Other\n\nText.']])
  })

  test('the same file chosen twice is read twice', async ({ page, request }) => {
    await made(request, 'e2e-fill-twice')
    await newDocument(page, 'e2e-fill-twice')
    await fillFrom(page, 'Same.md', bytes('First.'))
    await expect(text(page)).toHaveValue('First.')
    await expect(page.getByRole('main').getByRole('status')).toHaveText('Same.md is read into the text.')
    await text(page).fill('Typed over it.')
    await watchStatus(page)
    await fillFrom(page, 'Same.md', bytes('First.'))
    await expect(text(page)).toHaveValue('First.')
    // The sentence is the same as before: it is emptied and set, so it is said again. This holds the status line (useSay). It does
    // not hold `input.value = ''` of the page: Playwright's setInputFiles fires the change itself, so a file chosen twice reads
    // twice with or without that line. The test that does, by the real choice of the same file again, is the sibling below.
    await expect.poll(() => statusChanges(page)).toEqual(['', 'Same.md is read into the text.'])
  })

  test('a file that is not UTF-8, an empty one, one over 256 KiB and a .pdf each say their reason under the text, described by it, and leave the text', async ({ page, request }) => {
    await made(request, 'e2e-fill-refused')
    await newDocument(page, 'e2e-fill-refused')
    await field(page, 'Name').fill('Kept.md')
    await text(page).fill('Kept as it was.')

    for (const [name, buffer, reason] of [
      ['Latin.txt', bytes('caf', [0xe9]), NOT_TEXT],
      ['Wide.txt', bytes([0xff, 0xfe], 'a\u0000b\u0000'), NOT_TEXT],
      ['Empty.txt', bytes(''), 'This file holds no text.'],
      ['Blank.md', bytes(' \r\n\t\n'), 'This file holds no text.'],
      ['Big.md', bytes('a'.repeat(256 * 1024 + 1)), 'This file is larger than 256 KiB, the most a document may hold.'],
      ['Plan.pdf', bytes('%PDF-1.4'), NOT_TEXT],
    ] as const) {
      await fillFrom(page, name, buffer)
      await expect(fileReason(page), name).toHaveText(reason)
      // A reader who cannot see it is told: the focus stays on the button, so the reason is an alert.
      await expect(page.getByRole('alert'), name).toHaveText(reason)
      await expect(text(page), name).toHaveAccessibleDescription(new RegExp(reason.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
      await expect(text(page), name).toHaveAttribute('aria-invalid', 'true')
      await expect(text(page), name).toHaveValue('Kept as it was.')
      await expect(field(page, 'Name'), name).toHaveValue('Kept.md')
    }
    await scan(page)

    // A file whose own name is over 255 bytes is refused for it only when the file's name would be the document's: with a name
    // typed that name is not used, and the file is read.
    const longName = `${'n'.repeat(252)}.txt`
    await fillFrom(page, longName, bytes('Long name.'))
    await expect(fileReason(page)).toHaveCount(0)
    await expect(text(page)).toHaveValue('Long name.')
    await expect(field(page, 'Name')).toHaveValue('Kept.md')
    await text(page).fill('Kept as it was.')
    await field(page, 'Name').fill('')
    await fillFrom(page, longName, bytes('Long name.'))
    await expect(fileReason(page)).toHaveText("This file's name is longer than 255 bytes: rename the file.")
    await expect(text(page)).toHaveValue('Kept as it was.')
    await field(page, 'Name').fill('Kept.md')

    // Typing in the box takes the reason away; a file read takes it away too.
    await text(page).pressSequentially('!')
    await expect(fileReason(page)).toHaveCount(0)
    await fillFrom(page, 'Latin.txt', bytes('caf', [0xe9]))
    await expect(fileReason(page)).toHaveCount(1)
    await fillFrom(page, 'Good.txt', bytes('Good.'))
    await expect(fileReason(page)).toHaveCount(0)
    await expect(text(page)).toHaveValue('Good.')
  })

  test('a file refused after one was read empties the status line: it no longer says a file is in the text', async ({ page, request }) => {
    await made(request, 'e2e-fill-status')
    await newDocument(page, 'e2e-fill-status')
    const status = page.getByRole('main').getByRole('status')
    await fillFrom(page, 'Good.md', bytes('Good.'))
    await expect(status).toHaveText('Good.md is read into the text.')
    await fillFrom(page, 'Plan.pdf', bytes('%PDF-1.4'))
    await expect(fileReason(page)).toHaveText(NOT_TEXT)
    await expect(status).toHaveText('')
    await expect(text(page)).toHaveValue('Good.')
  })

  test('a save refused after a file was read empties the status line too', async ({ page, request }) => {
    await made(request, 'e2e-fill-saved')
    await added(request, 'e2e-fill-saved', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await newDocument(page, 'e2e-fill-saved')
    const status = page.getByRole('main').getByRole('status')
    await fillFrom(page, 'Contact.txt', bytes('Another.'))
    await expect(status).toHaveText('Contact.txt is read into the text.')
    await saveDocument(page).click()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(/name is taken by another document of this knowledge base/)
    await expect(status).toHaveText('')
  })

  test('the last file chosen is the one read: a slower read of an earlier choice does not land over it', async ({ page, request }) => {
    await made(request, 'e2e-fill-late')
    await newDocument(page, 'e2e-fill-late')
    // The read of the first choice is held by the test itself: its promise is the test's to resolve, with bytes the test gives. Only
    // the file's read is replaced, and only the first; the page's document is not touched.
    await page.evaluate(() => {
      const w = window as unknown as { letRead: () => Promise<void> }
      const original = File.prototype.arrayBuffer
      let go: () => void = () => undefined
      const held = new Promise<void>((resolve) => (go = resolve))
      let first = true
      File.prototype.arrayBuffer = function (this: File) {
        if (first) {
          first = false

          return held.then(() => new TextEncoder().encode('Slow.').buffer as ArrayBuffer)
        }

        return original.call(this)
      }
      // Lets the read go, and answers a task later: every promise the page chains on it has run by then.
      w.letRead = async () => {
        go()
        await new Promise((resolve) => setTimeout(resolve, 0))
        await new Promise((resolve) => setTimeout(resolve, 0))
      }
    })
    await fillFrom(page, 'Slow.txt', bytes('Slow.'))
    await fillFrom(page, 'Fast.txt', bytes('Fast.'))
    await expect(text(page)).toHaveValue('Fast.')
    await expect(field(page, 'Name')).toHaveValue('Fast.txt')

    await page.evaluate(() => (window as unknown as { letRead: () => Promise<void> }).letRead())
    await expect(text(page)).toHaveValue('Fast.')
    await expect(field(page, 'Name')).toHaveValue('Fast.txt')
    await expect(page.getByRole('main').getByRole('status')).toHaveText('Fast.txt is read into the text.')
  })

  test('a file that cannot be read says so in words of its own, under the text, and leaves the box as it was', async ({ page, request }) => {
    await made(request, 'e2e-fill-unreadable')
    await newDocument(page, 'e2e-fill-unreadable')
    await text(page).fill('Kept as it was.')
    // A file removed between the choice and the read, or a placeholder that is offline: its read fails. The page's own
    // document is not touched, only the file's read in the page.
    await page.evaluate(() => {
      File.prototype.arrayBuffer = () => Promise.reject(new Error('The file is gone.'))
    })
    await fillFrom(page, 'Gone.txt', bytes('Never read.'))
    await expect(fileReason(page)).toHaveText(UNREAD)
    await expect(page.getByRole('alert')).toHaveText(UNREAD)
    await expect(text(page)).toHaveValue('Kept as it was.')
  })

  test('a file one byte over 256 KiB that falls under it once its line endings are Unix ones is read, and one of four-byte characters exactly at the bound is too', async ({ page, request }) => {
    await made(request, 'e2e-fill-bound')
    await newDocument(page, 'e2e-fill-bound')
    await fillFrom(page, 'Windows.txt', bytes('a'.repeat(256 * 1024 - 1), '\r\n'))
    await expect(textCount(page)).toHaveText('256 of 256 KiB')
    expect(await textCount(page).evaluate((element) => getComputedStyle(element).color)).not.toBe(FAIL_INK)
    await expect(fileReason(page)).toHaveCount(0)
    await fillFrom(page, 'Faces.md', bytes('😀'.repeat((256 * 1024) / 4)))
    await expect(textCount(page)).toHaveText('256 of 256 KiB')
    await fillFrom(page, 'Faces-plus.md', bytes('😀'.repeat((256 * 1024) / 4), 'a'))
    await expect(fileReason(page)).toHaveText('This file is larger than 256 KiB, the most a document may hold.')
  })

  test('a text of non-breaking spaces alone is read, as the server does not call it blank', async ({ page, request }) => {
    await made(request, 'e2e-fill-nbsp')
    await newDocument(page, 'e2e-fill-nbsp')
    await fillFrom(page, 'Spaces.txt', bytes('\u00A0\u00A0\u00A0'))
    await expect(fileReason(page)).toHaveCount(0)
    await saveDocument(page).click()
    await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-fill-nbsp$/)
    expect((await documentsOf(request, 'e2e-fill-nbsp'))[0]!.text).toBe('\u00A0\u00A0\u00A0')
  })

  test('what the page counted is what the server stored, byte for byte, for each edge text', async ({ page, request }) => {
    await made(request, 'e2e-fill-stored')
    const edges: [string, Bytes, string][] = [
      ['Bom.txt', bytes(BOM, 'bom'), 'bom'],
      ['Crlf.txt', bytes('a\r\nb\rc'), 'a\nb\nc'],
      ['Two-boms.txt', bytes(BOM, BOM, 'x'), '\uFEFFx'],
      ['Accents.md', bytes('Čia – café – 😀'), 'Čia – café – 😀'],
      // 4100 bytes on disk, 4096 stored: the count is of the second.
      ['Windows.txt', bytes(`${'a'.repeat(1023)}\r\n`.repeat(4)), `${'a'.repeat(1023)}\n`.repeat(4)],
    ]
    for (const [name, buffer, stored] of edges) {
      await newDocument(page, 'e2e-fill-stored')
      await fillFrom(page, name, buffer)
      await expect(fileReason(page), name).toHaveCount(0)
      // What the form counted before the save is what the server then stored, in whole KiB.
      await expect(textCount(page), name).toHaveText(`${Math.ceil(Buffer.byteLength(stored, 'utf8') / 1024)} of 256 KiB`)
      await saveDocument(page).click()
      await expect(page).toHaveURL(/\/plexus\/knowledge\/e2e-fill-stored$/)
      const document = (await documentsOf(request, 'e2e-fill-stored')).find((one) => one.name === name)
      expect(document?.text, name).toBe(stored)
      expect(document?.bytes, name).toBe(Buffer.byteLength(stored, 'utf8'))
    }
  })

  test('at 375 px a refused file says its reason without scrolling sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-fill-phone')
    await page.setViewportSize({ width: 375, height: 800 })
    await newDocument(page, 'e2e-fill-phone')
    await fillFrom(page, 'Plan.pdf', bytes('%PDF'))
    await expect(fileReason(page)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('Open wide, on a document\'s text', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('holds the text the box holds, a keystroke there is in the box, and closing gives the focus back to "Open wide"', async ({ page, request }) => {
    await made(request, 'e2e-wide')
    await newDocument(page, 'e2e-wide')
    await text(page).fill('Held in the box.')
    const open = page.getByRole('button', { name: 'Open wide, Text', exact: true })
    await expect(open).toHaveText('Open wide')
    await expect(text(page)).toHaveCSS('font-family', /JetBrains Mono/)
    await open.click()

    const dialog = page.getByRole('dialog', { name: 'Text', exact: true })
    await expect(dialog).toBeVisible()
    const wide = dialog.getByRole('textbox')
    await expect(wide).toHaveValue('Held in the box.')
    await expect(dialog).toContainText(DOC_TEXT_HELP)
    // The box is monospaced, and opened wide the text keeps its face.
    await expect(wide).toHaveCSS('font-family', /JetBrains Mono/)
    await wide.pressSequentially(' And more.')
    await dialog.getByRole('button', { name: 'Done', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(open).toBeFocused()
    await expect(text(page)).toHaveValue('Held in the box. And more.')
    await expect(textCount(page)).toHaveText('1 of 256 KiB')
  })

  test('says the field\'s problem under its text', async ({ page, request }) => {
    await made(request, 'e2e-wide-problem')
    await newDocument(page, 'e2e-wide-problem')
    await field(page, 'Name').fill('Blank.md')
    await saveDocument(page).click()
    await expect(text(page)).toBeFocused()
    await page.getByRole('button', { name: 'Open wide, Text', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Text', exact: true }).getByRole('alert')).toHaveText('text must not be blank')
  })

  test("says the form's count in KiB, and past 256 KiB in the failing ink, described by it", async ({ page, request }) => {
    // Fails without: `:count="textCount"` on the form's `WideEditor`.
    await made(request, 'e2e-wide-count')
    await newDocument(page, 'e2e-wide-count')
    await text(page).fill('a'.repeat(300 * 1024))
    await page.getByRole('button', { name: 'Open wide, Text', exact: true }).click()

    const dialog = page.getByRole('dialog', { name: 'Text', exact: true })
    const count = dialog.getByText('300 of 256 KiB', { exact: true })
    await expect(count).toBeVisible()
    expect(await count.evaluate((element) => getComputedStyle(element).color)).toBe(FAIL_INK)
    await expect(dialog.getByRole('textbox')).toHaveAccessibleDescription(/300 of 256 KiB/)
  })

  test('at 375 px, open, it scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await made(request, 'e2e-wide-phone')
    await page.setViewportSize({ width: 375, height: 800 })
    await newDocument(page, 'e2e-wide-phone')
    await text(page).fill('Held in the box.')
    await page.getByRole('button', { name: 'Open wide, Text', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Text', exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

// "Upload files", the order and a document's delete on a base's page, on bases of this file's own that hold `Contact.txt`.

const UPLOAD_LEAD = 'Each .txt or .md file becomes a document named as the file, added after the documents the base holds. All are added, or none.'
const HELD = 'The base already has a document of this name. Edit that one, or rename the file.'
const TOO_BIG = 'This file is larger than 256 KiB, the most a document may hold.'
const NO_TEXT = 'This file holds no text.'
const TWICE = 'Another of the files chosen bears this name: a base holds a name once.'

const uploadButton = (page: Page) => page.getByRole('button', { name: 'Upload files', exact: true })
const uploadDialog = (page: Page, base: string) => page.getByRole('dialog', { name: `Upload files to ${base}`, exact: true })
const listed = (dialog: ReturnType<typeof uploadDialog>) => dialog.getByRole('listitem')
const filled = (name: string, content: string | Bytes, mimeType = 'text/plain') => ({ name, mimeType, buffer: typeof content === 'string' ? bytes(content) : content })
const documentNames = (page: Page) => page.getByRole('region', { name: 'Documents', exact: true }).getByRole('heading', { level: 3 }).allInnerTexts()

/** A base of this file's own that holds `Contact.txt`, opened on its page. */
async function baseWithContact(page: Page, api: APIRequestContext, name: string): Promise<void> {
  await made(api, name)
  await added(api, name, [{ name: 'Contact.txt', text: 'Ring the office.' }])
  await page.goto(`/plexus/knowledge/${name}`)
  await expect(uploadButton(page)).toBeVisible()
}

async function openUpload(page: Page, base: string): Promise<ReturnType<typeof uploadDialog>> {
  await uploadButton(page).click()
  const dialog = uploadDialog(page, base)
  await expect(dialog).toBeVisible()

  return dialog
}

test.describe('Upload files', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('is a button at the right of Documents, which opens a dialog of K4\'s words with one button, "Choose files", and a file input kept out of sight', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-open')
    const requests = watched(page)
    const button = uploadButton(page)
    await button.click()

    const dialog = uploadDialog(page, 'e2e-up-open')
    await expect(dialog.getByRole('heading', { name: 'Upload files to e2e-up-open', level: 2 })).toBeVisible()
    await expect(dialog).toHaveAccessibleDescription(UPLOAD_LEAD)
    await expect(dialog.getByRole('button', { name: 'Choose files', exact: true })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeVisible()
    await expect(dialog.getByRole('button', { name: /^Add \d/ })).toHaveCount(0)
    await expect(listed(dialog)).toHaveCount(0)
    const input = fileInput(page)
    await expect(input).toHaveCount(1)
    await expect(input).toBeHidden()
    await expect(input).toHaveAttribute('multiple', /.*/)
    await expect(input).toHaveAttribute('accept', '.txt,.md,text/plain,text/markdown')
    await expect(input).toHaveAttribute('aria-label', 'Choose files')

    const chooser = page.waitForEvent('filechooser')
    await dialog.getByRole('button', { name: 'Choose files', exact: true }).click()
    expect((await chooser).isMultiple()).toBe(true)

    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()
    await button.click()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()
    expect(writes(requests)).toEqual([])
  })

  test('a text file and a Markdown file are listed with their sizes, "Add 2 documents" adds both after Contact.txt in the order chosen, the page says so, and the focus is on "Upload files"', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-add')
    const dialog = await openUpload(page, 'e2e-up-add')
    await fileInput(page).setInputFiles([filled('Parking.md', 'a'.repeat(2049), 'text/markdown'), filled('Fees 2027.txt', 'b'.repeat(5121))])

    await expect(listed(dialog)).toHaveCount(2)
    await expect(listed(dialog).nth(0)).toContainText('Parking.md')
    await expect(listed(dialog).nth(0)).toContainText('3 KiB')
    await expect(listed(dialog).nth(1)).toContainText('Fees 2027.txt')
    await expect(listed(dialog).nth(1)).toContainText('6 KiB')
    await expect(dialog.getByRole('alert')).toHaveCount(0)
    await expect(dialog.getByRole('button', { name: 'Choose files again', exact: true })).toBeVisible()
    const add = dialog.getByRole('button', { name: 'Add 2 documents', exact: true })
    await expect(add).not.toHaveAttribute('aria-disabled', 'true')
    await add.click()

    await expect(dialog).toBeHidden()
    await expect.poll(() => documentNames(page)).toEqual(['Contact.txt', 'Parking.md', 'Fees 2027.txt'])
    await expect(page.getByRole('main').getByRole('status')).toHaveText('2 documents are added.')
    await expect(uploadButton(page)).toBeFocused()
    expect((await documentsOf(request, 'e2e-up-add')).map((one) => one.name)).toEqual(['Contact.txt', 'Parking.md', 'Fees 2027.txt'])

    // One more: the sentence for one document, and a dialog that opens empty again.
    await uploadButton(page).click()
    await expect(listed(dialog)).toHaveCount(0)
    await fileInput(page).setInputFiles([filled('One.txt', 'One.')])
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    // The dialog's own status (how many files are listed) is out of the way once it is closed.
    await expect(dialog).toBeHidden()
    await expect(page.getByRole('main').getByRole('status')).toHaveText('1 document is added.')
  })

  test('a file that was read is listed with the size it will store, and one that was not with its size on disk', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-sizes')
    const dialog = await openUpload(page, 'e2e-up-sizes')
    // 4100 bytes on disk with Windows line endings, 4096 stored: 5 KiB on disk, 4 KiB stored.
    await fileInput(page).setInputFiles([filled('Windows.txt', `${'a'.repeat(1023)}\r\n`.repeat(4)), filled('Plan.pdf', 'p'.repeat(2049), 'application/pdf')])
    await expect(listed(dialog)).toHaveCount(2)
    await expect(listed(dialog).nth(0)).toContainText('4 KiB')
    await expect(listed(dialog).nth(0)).not.toContainText('5 KiB')
    // A file that was never read has only its size on disk to be listed with.
    await expect(listed(dialog).nth(1)).toContainText('3 KiB')
  })

  test('a file that cannot be read is listed with the reason of its own and counts as refused, beside one that is read', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-unread')
    const dialog = await openUpload(page, 'e2e-up-unread')
    // The read of one of the two fails in the page (the file is gone since the choice); the page's document is not touched.
    await page.evaluate(() => {
      const read = File.prototype.arrayBuffer
      File.prototype.arrayBuffer = function (this: File) {
        return this.name === 'Gone.md' ? Promise.reject(new Error('The file is gone.')) : read.call(this)
      }
    })
    await fileInput(page).setInputFiles([filled('Fine.md', 'Sound.'), filled('Gone.md', 'Never read.')])
    await expect(listed(dialog)).toHaveCount(2)
    await expect(listed(dialog).nth(0)).not.toContainText('could not be read')
    await expect(listed(dialog).nth(1)).toContainText(UNREAD)
    await expect(dialog.getByRole('alert')).toHaveText('Nothing is added: 1 of the 2 files cannot be read as a document. Take it out, or choose again.')
    await expect(dialog.getByRole('button', { name: 'Add 2 documents', exact: true })).toHaveAttribute('aria-disabled', 'true')
  })

  test('each file refused is listed under its reason, K4\'s alert is said, "Add 8 documents" is inert and described by it, and nothing is sent', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-refused')
    const requests = watched(page)
    const dialog = await openUpload(page, 'e2e-up-refused')
    await fileInput(page).setInputFiles([
      filled('Latin.txt', bytes('caf', [0xe9])),
      filled('Floor plan.pdf', '%PDF-1.4', 'application/pdf'),
      filled('Empty.txt', ''),
      filled('Big.md', 'a'.repeat(256 * 1024 + 1)),
      filled('Contact.txt', 'Again.'),
      filled('Twin.md', 'One.'),
      filled('Twin.md', 'Two.'),
      filled('Fine.md', 'Sound.'),
    ])

    await expect(listed(dialog)).toHaveCount(8)
    const reasons: [number, string | null][] = [
      [0, NOT_TEXT],
      [1, NOT_TEXT],
      [2, NO_TEXT],
      [3, TOO_BIG],
      [4, HELD],
      [5, TWICE],
      [6, TWICE],
      [7, null],
    ]
    for (const [at, reason] of reasons) {
      if (reason === null) {
        await expect(listed(dialog).nth(at)).not.toContainText(/This|The base/)
      } else {
        await expect(listed(dialog).nth(at)).toContainText(reason)
      }
    }
    const alert = 'Nothing is added: 7 of the 8 files cannot be read as documents. Take them out, or choose again.'
    await expect(dialog.getByRole('alert')).toHaveText(alert)
    const add = dialog.getByRole('button', { name: 'Add 8 documents', exact: true })
    await expect(add).toHaveAttribute('aria-disabled', 'true')
    await expect(add).not.toHaveAttribute('disabled', /.*/)
    await expect(add).toHaveAccessibleDescription(alert)
    await add.click({ force: true })
    await expect(dialog).toBeVisible()
    expect(writes(requests)).toEqual([])
    await scan(page)
  })

  test('one file refused says "this file", one of several says "it", and a file of 256 KiB in four-byte characters is sound', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-words')
    const dialog = await openUpload(page, 'e2e-up-words')
    await fileInput(page).setInputFiles([filled('Plan.pdf', '%PDF', 'application/pdf')])
    await expect(dialog.getByRole('alert')).toHaveText('Nothing is added: this file cannot be read as a document. Choose again.')
    await fileInput(page).setInputFiles([filled('Plan.pdf', '%PDF', 'application/pdf'), filled('Faces.md', '😀'.repeat((256 * 1024) / 4))])
    await expect(dialog.getByRole('alert')).toHaveText('Nothing is added: 1 of the 2 files cannot be read as a document. Take it out, or choose again.')
    await expect(listed(dialog).nth(1)).not.toContainText('This')
    await expect(listed(dialog).nth(1)).toContainText('256 KiB')
  })

  test('"Take out" on each refused file leaves the sound ones, they are weighed again, and they are added; "Choose files again" replaces the list', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-take')
    const dialog = await openUpload(page, 'e2e-up-take')
    await fileInput(page).setInputFiles([filled('Fine.md', 'Sound.'), filled('Plan.pdf', '%PDF', 'application/pdf'), filled('Twin.md', 'One.'), filled('Twin.md', 'Two.'), filled('Contact.txt', 'Again.')])
    await expect(dialog.getByRole('alert')).toHaveText('Nothing is added: 4 of the 5 files cannot be read as documents. Take them out, or choose again.')

    await dialog.getByRole('button', { name: 'Take out Plan.pdf', exact: true }).click()
    await expect(listed(dialog)).toHaveCount(4)
    await dialog.getByRole('button', { name: 'Take out Contact.txt', exact: true }).click()
    await expect(listed(dialog)).toHaveCount(3)
    // One of two of a name is taken out: the other bears it alone, and is sound.
    await expect(dialog.getByRole('alert')).toContainText('2 of the 3 files')
    await dialog.getByRole('button', { name: 'Take out Twin.md', exact: true }).first().click()
    await expect(listed(dialog)).toHaveCount(2)
    await expect(dialog.getByRole('alert')).toHaveCount(0)
    const add = dialog.getByRole('button', { name: 'Add 2 documents', exact: true })
    await expect(add).not.toHaveAttribute('aria-disabled', 'true')

    // Choosing again replaces what was listed.
    await fileInput(page).setInputFiles([filled('Other.txt', 'Other.')])
    await expect(listed(dialog)).toHaveCount(1)
    await expect(listed(dialog).first()).toContainText('Other.txt')
    await fileInput(page).setInputFiles([filled('Fine.md', 'Sound.'), filled('Twin.md', 'Two.')])
    await dialog.getByRole('button', { name: 'Add 2 documents', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect.poll(() => documentNames(page)).toEqual(['Contact.txt', 'Fine.md', 'Twin.md'])
  })

  test('after "Take out" the focus is on the "Take out" of the file now at that place, else the one before it, else "Choose files"', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-focus')
    const dialog = await openUpload(page, 'e2e-up-focus')
    const takeOut = (name: string) => dialog.getByRole('button', { name: `Take out ${name}`, exact: true })
    await fileInput(page).setInputFiles([filled('A.md', 'a'), filled('B.md', 'b'), filled('C.md', 'c')])
    await expect(listed(dialog)).toHaveCount(3)

    // The middle one: the file now at its place is C.
    await takeOut('B.md').click()
    await expect(listed(dialog)).toHaveCount(2)
    await expect(takeOut('C.md')).toBeFocused()
    // The last: no file is at its place, so the one before it.
    await takeOut('C.md').click()
    await expect(listed(dialog)).toHaveCount(1)
    await expect(takeOut('A.md')).toBeFocused()
    // The only one: "Choose files".
    await takeOut('A.md').click()
    await expect(listed(dialog)).toHaveCount(0)
    await expect(dialog.getByRole('button', { name: 'Choose files', exact: true })).toBeFocused()
  })

  test('the dialog says how many files are listed while all are sound, after each choice and each take-out, and leaves the alert to say what is refused', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-count')
    const dialog = await openUpload(page, 'e2e-up-count')
    const status = dialog.getByRole('status')
    await expect(status).toHaveText('')

    await fileInput(page).setInputFiles([filled('One.md', 'a'), filled('Two.txt', 'b')])
    await expect(status).toHaveText('2 files are listed.')
    await dialog.getByRole('button', { name: 'Take out One.md', exact: true }).click()
    await expect(status).toHaveText('1 file is listed.')

    // A new choice of the same count is said again: the line is emptied and set.
    await fileInput(page).setInputFiles([filled('Five.md', 'e')])
    // The line already read so before the choice: wait for what only this choice makes, then for the line.
    await expect(listed(dialog).first()).toContainText('Five.md')
    await expect(status).toHaveText('1 file is listed.')
    await page.evaluate(() => {
      const line = document.querySelector('dialog[open] [role="status"]')!
      const changes: string[] = []
      ;(window as unknown as { listedChanges: string[] }).listedChanges = changes
      new MutationObserver(() => changes.push(line.textContent ?? '')).observe(line, { childList: true, characterData: true, subtree: true })
    })
    await fileInput(page).setInputFiles([filled('Six.md', 'f')])
    await expect.poll(() => page.evaluate(() => (window as unknown as { listedChanges: string[] }).listedChanges)).toEqual(['', '1 file is listed.'])

    // A file refused: the alert speaks, and the status is empty.
    await fileInput(page).setInputFiles([filled('Three.md', 'c'), filled('Plan.pdf', '%PDF', 'application/pdf')])
    await expect(dialog.getByRole('alert')).toBeVisible()
    await expect(status).toHaveText('')
  })

  test('every file taken out leaves the dialog as it was before a choice', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-none')
    const dialog = await openUpload(page, 'e2e-up-none')
    await fileInput(page).setInputFiles([filled('Only.md', 'x')])
    await dialog.getByRole('button', { name: 'Take out Only.md', exact: true }).click()
    await expect(listed(dialog)).toHaveCount(0)
    await expect(dialog.getByRole('button', { name: 'Choose files', exact: true })).toBeVisible()
    await expect(dialog.getByRole('button', { name: /^Add \d/ })).toHaveCount(0)
  })

  test('a name another took after the choice: the server\'s 422 names that file under its reason, nothing is added, and the base\'s page still holds what it held', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-race')
    const dialog = await openUpload(page, 'e2e-up-race')
    await fileInput(page).setInputFiles([filled('First.md', 'First.'), filled('Parking.md', 'Free.'), filled('Third.md', 'Third.')])
    await expect(dialog.getByRole('alert')).toHaveCount(0)
    const [contact] = await documentsOf(request, 'e2e-up-race')
    await added(request, 'e2e-up-race', [{ name: 'Parking.md', text: 'Taken meanwhile.' }])
    const stamp = async () => ((await (await request.get('/plexus/api/knowledge/e2e-up-race')).json()) as { base: { stamp: number | null } }).base.stamp
    const before = await stamp()

    await dialog.getByRole('button', { name: 'Add 3 documents', exact: true }).click()
    await expect(listed(dialog).nth(1)).toContainText(HELD)
    await expect(listed(dialog).nth(0)).not.toContainText(HELD)
    await expect(listed(dialog).nth(2)).not.toContainText(HELD)
    await expect(dialog.getByRole('alert')).toHaveText('Nothing is added: 1 of the 3 files cannot be read as a document. Take it out, or choose again.')
    await expect(dialog.getByRole('alert')).toBeFocused()
    await expect(dialog).toBeVisible()
    // None is stored, and the base's stamp has not moved.
    expect((await documentsOf(request, 'e2e-up-race')).map((one) => one.name)).toEqual([contact!.name, 'Parking.md'])
    expect(await stamp()).toBe(before)

    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    expect(await documentNames(page)).toEqual(['Contact.txt'])
  })

  test('a file the server refused is taken out, and the rest are then added', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-takeout')
    const dialog = await openUpload(page, 'e2e-up-takeout')
    await fileInput(page).setInputFiles([filled('First.md', 'First.'), filled('Parking.md', 'Free.'), filled('Third.md', 'Third.')])
    await added(request, 'e2e-up-takeout', [{ name: 'Parking.md', text: 'Taken meanwhile.' }])
    await dialog.getByRole('button', { name: 'Add 3 documents', exact: true }).click()
    await expect(listed(dialog).nth(1)).toContainText(HELD)

    await dialog.getByRole('button', { name: 'Take out Parking.md', exact: true }).click()
    await expect(listed(dialog)).toHaveCount(2)
    await expect(dialog.getByRole('alert')).toHaveCount(0)
    await expect(dialog.getByText(HELD)).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Add 2 documents', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect.poll(() => documentNames(page)).toEqual(['Contact.txt', 'Parking.md', 'First.md', 'Third.md'])
    expect((await documentsOf(request, 'e2e-up-takeout')).find((one) => one.name === 'Parking.md')?.text).toBe('Taken meanwhile.')
  })

  test('A.txt chosen beside a held a.txt is added: they are two names', async ({ page, request }) => {
    await made(request, 'e2e-up-case')
    await added(request, 'e2e-up-case', [{ name: 'a.txt', text: 'Lower.' }])
    await page.goto('/plexus/knowledge/e2e-up-case')
    await expect(uploadButton(page)).toBeVisible()
    const dialog = await openUpload(page, 'e2e-up-case')
    await fileInput(page).setInputFiles([filled('A.txt', 'Upper.')])
    await expect(listed(dialog)).toHaveCount(1)
    await expect(dialog.getByRole('alert')).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect(dialog).toBeHidden()
    expect((await documentsOf(request, 'e2e-up-case')).map((one) => [one.name, one.text])).toEqual([
      ['a.txt', 'Lower.'],
      ['A.txt', 'Upper.'],
    ])
  })

  test('at 375 px a file of a name of 255 letters with no space or hyphen scrolls nothing sideways, in the page or in the dialog, and axe finds nothing', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-longname')
    await page.setViewportSize({ width: 375, height: 812 })
    const dialog = await openUpload(page, 'e2e-up-longname')
    const longName = `${'n'.repeat(251)}.txt`
    await fileInput(page).setInputFiles([filled(longName, 'Long.'), filled(`${'m'.repeat(251)}.pdf`, '%PDF', 'application/pdf')])
    await expect(listed(dialog)).toHaveCount(2)
    await expect(dialog.getByRole('alert')).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    expect(await dialog.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('a 413 from the host (HTML), a 404 and a 500 are said inside in the page\'s words, with the focus on them, the dialog staying', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-fail')
    let answer: 'large' | 'gone' | 'error' | 'abort' = 'large'
    // Routed: a 413 is the host's web server's, and the demo has no fault to answer 500 or nothing. The 404 is the demo's own.
    await page.route('**/plexus/api/knowledge/e2e-up-fail/documents', (route) => {
      if (route.request().method() !== 'POST' || answer === 'gone') {
        return route.fallback()
      }

      return answer === 'large'
        ? route.fulfill({ status: 413, contentType: 'text/html', body: '<html><body><h1>413 Request Entity Too Large</h1></body></html>' })
        : answer === 'error'
          ? route.fulfill({ status: 500, json: { message: 'SQLSTATE[HY000]: secret.' } })
          : route.abort()
    })
    const dialog = await openUpload(page, 'e2e-up-fail')
    await fileInput(page).setInputFiles([filled('Parking.md', 'Free.')])
    const add = dialog.getByRole('button', { name: 'Add 1 document', exact: true })

    await add.click()
    await expect(dialog.getByRole('alert')).toHaveText('The files are too large together for one request: nothing is added. Choose fewer at a time.')
    await expect(dialog.getByRole('alert')).toBeFocused()
    answer = 'gone'
    // Another deletes the base while the dialog is open: the demo answers the add 404.
    expect((await request.delete('/plexus/api/knowledge/e2e-up-fail', { headers: await headers(request) })).status()).toBe(200)
    await add.click()
    await expect(dialog.getByRole('alert')).toHaveText('This knowledge base has been deleted since you opened it: nothing is added.')
    answer = 'error'
    await add.click()
    await expect(dialog.getByRole('alert')).toHaveText('The documents could not be added.')
    answer = 'abort'
    await add.click()
    await expect(dialog.getByRole('alert')).toHaveText('The documents could not be added.')
    await expect(page.getByText('SQLSTATE')).toHaveCount(0)
    await expect(dialog).toBeVisible()
    await expect(listed(dialog)).toHaveCount(1)
  })

  test('while the files are added, Escape, Cancel and a second press do nothing until the answer comes', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-flight')
    let release: (() => void) | null = null
    let posts = 0
    await page.route('**/plexus/api/knowledge/e2e-up-flight/documents', async (route) => {
      if (route.request().method() !== 'POST') {
        return route.fallback()
      }
      posts++
      await new Promise<void>((resolve) => (release = resolve))
      await route.fallback()
    })
    const dialog = await openUpload(page, 'e2e-up-flight')
    await fileInput(page).setInputFiles([filled('Parking.md', 'Free.')])
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect.poll(() => release !== null).toBe(true)

    const adding = dialog.getByRole('button', { name: 'Adding…', exact: true })
    await expect(adding).toHaveAttribute('aria-disabled', 'true')
    await page.evaluate(() => {
      const shown = document.querySelector('dialog[open]') as HTMLDialogElement & { closes?: number }
      shown.closes = 0
      shown.addEventListener('close', () => (shown.closes = (shown.closes ?? 0) + 1))
    })
    const closes = () => page.evaluate(() => (document.querySelector('dialog[open]') as (HTMLDialogElement & { closes?: number }) | null)?.closes ?? -1)
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    expect(await closes()).toBe(0)
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click({ force: true })
    await expect(dialog).toBeVisible()
    expect(await closes()).toBe(0)
    await adding.click({ force: true })
    await dialog.getByRole('button', { name: 'Take out Parking.md', exact: true }).click({ force: true })
    await expect(listed(dialog)).toHaveCount(1)
    expect(posts).toBe(1)

    ;(release as unknown as () => void)()
    await expect(dialog).toBeHidden()
    await expect.poll(() => documentNames(page)).toEqual(['Contact.txt', 'Parking.md'])
    expect(posts).toBe(1)
  })

  test('a choice whose read ends while the files are added does not replace the list', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-late')
    let release: (() => void) | null = null
    await page.route('**/plexus/api/knowledge/e2e-up-late/documents', async (route) => {
      if (route.request().method() !== 'POST') {
        return route.fallback()
      }
      await new Promise<void>((resolve) => (release = resolve))
      await route.fallback()
    })
    const dialog = await openUpload(page, 'e2e-up-late')
    await fileInput(page).setInputFiles([filled('Parking.md', 'Free.')])
    await expect(listed(dialog)).toHaveCount(1)
    // The read of the next choice is held by the test itself: its promise is the test's to resolve, with bytes the test gives, so
    // that nothing of the real read of the file can take longer than the wait after it. Only the file's read is replaced; the
    // page's document is not touched.
    await page.evaluate(() => {
      const w = window as unknown as { letRead: () => Promise<void> }
      let go: (bytes: ArrayBuffer) => void = () => undefined
      const held = new Promise<ArrayBuffer>((resolve) => (go = resolve))
      File.prototype.arrayBuffer = function () {
        return held
      }
      // Lets the read go, and answers a task later: every promise the page chains on it has run by then.
      w.letRead = async () => {
        go(new TextEncoder().encode('Late.').buffer as ArrayBuffer)
        await new Promise((resolve) => setTimeout(resolve, 0))
        await new Promise((resolve) => setTimeout(resolve, 0))
      }
    })
    await fileInput(page).setInputFiles([filled('Late.md', 'Late.')])
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect.poll(() => release !== null).toBe(true)
    await expect(dialog.getByRole('button', { name: 'Adding…', exact: true })).toHaveAttribute('aria-disabled', 'true')

    await page.evaluate(() => (window as unknown as { letRead: () => Promise<void> }).letRead())
    await expect(listed(dialog)).toHaveCount(1)
    await expect(listed(dialog).first()).toContainText('Parking.md')
    await expect(dialog.getByText('Late.md')).toHaveCount(0)

    ;(release as unknown as () => void)()
    await expect(dialog).toBeHidden()
    // The page reads the base again after its own write: the list follows the dialog.
    await expect.poll(() => documentNames(page)).toEqual(['Contact.txt', 'Parking.md'])
  })

  test('a second upload of one file is said again on the status line: it is emptied and then set', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-again')
    let dialog = await openUpload(page, 'e2e-up-again')
    await fileInput(page).setInputFiles([filled('First.md', 'One.')])
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(statusLine(page)).toHaveText('1 document is added.')

    await watchStatus(page)
    dialog = await openUpload(page, 'e2e-up-again')
    await fileInput(page).setInputFiles([filled('Second.md', 'Two.')])
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(statusLine(page)).toHaveText('1 document is added.')
    // The page reads the base again after its own write, and the sentence that stands is the first upload's: it is no barrier.
    await expect.poll(() => documentNames(page)).toEqual(['Contact.txt', 'First.md', 'Second.md'])
    // Changed twice, to nothing and back: the same sentence said again.
    await expect.poll(() => statusChanges(page)).toEqual(['', '1 document is added.'])
  })

  test('what is stored of each file is what the page read, byte for byte: a mark, line endings, two marks, accents', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-stored')
    const dialog = await openUpload(page, 'e2e-up-stored')
    await fileInput(page).setInputFiles([
      filled('Bom.txt', bytes(BOM, 'bom')),
      filled('Crlf.txt', 'a\r\nb\rc'),
      filled('Two-boms.txt', bytes(BOM, BOM, 'x')),
      filled('Accents.md', 'Čia – café – 😀'),
    ])
    await dialog.getByRole('button', { name: 'Add 4 documents', exact: true }).click()
    await expect(dialog).toBeHidden()

    const stored = await documentsOf(request, 'e2e-up-stored')
    expect(stored.map((one) => [one.name, one.text])).toEqual([
      ['Contact.txt', 'Ring the office.'],
      ['Bom.txt', 'bom'],
      ['Crlf.txt', 'a\nb\nc'],
      ['Two-boms.txt', '\uFEFFx'],
      ['Accents.md', 'Čia – café – 😀'],
    ])
    expect(stored.map((one) => one.bytes)).toEqual(stored.map((one) => Buffer.byteLength(one.text, 'utf8')))
  })

  test('a viewer is offered no "Upload files"', async ({ page, request }) => {
    await made(request, 'e2e-up-viewer')
    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto('/plexus/knowledge/e2e-up-viewer')
    await expect(page.getByRole('region', { name: 'Documents', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Upload files' })).toHaveCount(0)
  })

  test('at 375 px the dialog empty, and with K4\'s four files, scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await baseWithContact(page, request, 'e2e-up-phone')
    await page.setViewportSize({ width: 375, height: 812 })
    const dialog = await openUpload(page, 'e2e-up-phone')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await fileInput(page).setInputFiles([
      filled('Parking.md', 'a'.repeat(2049)),
      filled('Fees 2027.txt', 'b'.repeat(5121)),
      filled('Contact.txt', 'Again.'),
      filled('Floor plan.pdf', 'p'.repeat(412 * 1024), 'application/pdf'),
    ])
    await expect(dialog.getByRole('alert')).toHaveText('Nothing is added: 2 of the 4 files cannot be read as documents. Take them out, or choose again.')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    const box = await dialog.boundingBox()
    expect(box!.x).toBeGreaterThanOrEqual(0)
    expect(box!.x + box!.width).toBeLessThanOrEqual(375)
  })
})

// The order: "Move up" and "Move down" on each document of a base, saved at each press.

const ORDER_STALE = 'The documents of this base have changed since you opened it. They are read again as they are now: nothing was moved.'
const NO_BASE = 'There is no knowledge base of that name in the library.'

const moveUp = (page: Page, name: string) => page.getByRole('button', { name: `Move up ${name}`, exact: true })
const moveDown = (page: Page, name: string) => page.getByRole('button', { name: `Move down ${name}`, exact: true })
const statusLine = (page: Page) => page.getByRole('main').getByRole('status')

/**
 * Watches the page's status line from now on and returns what it was changed to, in order: a status that holds a sentence
 * and is set to it again changes nothing, and so is not said again by a screen reader.
 */
async function watchStatus(page: Page): Promise<void> {
  await page.evaluate(() => {
    const line = document.querySelector('main [role="status"]:not(dialog *)')!
    const changes: string[] = []
    ;(window as unknown as { statusChanges: string[] }).statusChanges = changes
    new MutationObserver(() => changes.push(line.textContent ?? '')).observe(line, { childList: true, characterData: true, subtree: true })
  })
}

const statusChanges = (page: Page) => page.evaluate(() => (window as unknown as { statusChanges: string[] }).statusChanges)

/** A base of this file's own that holds three documents in the order given, opened on its page. */
async function baseWithThree(page: Page, api: APIRequestContext, name: string, names = ['Opening hours.md', 'Services.md', 'Contact.txt']): Promise<void> {
  await made(api, name)
  await added(api, name, names.map((one) => ({ name: one, text: `The text of ${one}.` })))
  await page.goto(`/plexus/knowledge/${name}`)
  await expect(page.getByRole('heading', { name: names[0]!, level: 3, exact: true })).toBeVisible()
}

test.describe('the order of the documents', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"Move down" on the first makes it the second, on the page and after a reload; the status line says its place, and the focus stays on its "Move down"', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-move')
    await moveDown(page, 'Opening hours.md').click()

    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Opening hours.md', 'Contact.txt'])
    await expect(statusLine(page)).toHaveText('Opening hours.md is now 2 of 3.')
    await expect(moveDown(page, 'Opening hours.md')).toBeFocused()
    expect((await documentsOf(request, 'e2e-order-move')).map((one) => one.name)).toEqual(['Services.md', 'Opening hours.md', 'Contact.txt'])

    await page.reload()
    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Opening hours.md', 'Contact.txt'])

    // And up again, from the last place to the middle.
    await moveUp(page, 'Contact.txt').click()
    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Contact.txt', 'Opening hours.md'])
    await expect(statusLine(page)).toHaveText('Contact.txt is now 2 of 3.')
    await expect(moveUp(page, 'Contact.txt')).toBeFocused()
  })

  test('a second press of "Move down" while the base is read again is inert: one PUT is sent, the button says it is busy, and the order and the status line are right', async ({ page, request }) => {
    // Fails without: `moving.value = false` after the reload in `move()` of KnowledgeBase.vue (it is cleared before the read).
    await baseWithThree(page, request, 'e2e-order-twice')
    const requests = watched(page)
    let release: () => void = () => {}
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    let reading = false
    let reached: () => void = () => {}
    const holding = new Promise<void>((resolve) => {
      reached = resolve
    })
    // The read that follows the PUT waits until the test lets it go; the one before it (the page's own) is not held.
    await page.route('**/plexus/api/knowledge/e2e-order-twice', async (route) => {
      if (route.request().method() !== 'GET' || !reading) {
        return route.fallback()
      }

      reached()
      await held
      await route.fallback()
    })
    page.on('request', (one) => {
      if (one.method() === 'PUT') {
        reading = true
      }
    })

    await moveDown(page, 'Opening hours.md').click()
    // The PUT was answered and the read that follows it is on its way, held.
    await holding
    expect(requests.filter((one) => one.method() === 'PUT')).toHaveLength(1)
    await expect(moveDown(page, 'Opening hours.md')).toHaveAttribute('aria-disabled', 'true')
    // Pressed again while the read is held (forced: Playwright waits out a control that says it is disabled).
    await moveDown(page, 'Opening hours.md').click({ force: true })
    expect(requests.filter((one) => one.method() === 'PUT')).toHaveLength(1)

    release()
    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Opening hours.md', 'Contact.txt'])
    await expect(statusLine(page)).toHaveText('Opening hours.md is now 2 of 3.')
    await expect(moveDown(page, 'Opening hours.md')).not.toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByRole('alert')).toHaveCount(0)
    expect(requests.filter((one) => one.method() === 'PUT')).toHaveLength(1)
  })

  test('each write the page makes leaves the stamp the next move sends: after a move, an upload and a delete of a document, on one page without a reload', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-stamps')
    // What each write sent and was answered, in the order made: the stamp of the request and the base's stamp of the answer.
    const log: { path: string; sent: unknown; status: number; stamp: unknown }[] = []
    page.on('response', async (response) => {
      const request = response.request()

      if (request.method() === 'GET' || !response.url().includes('/plexus/api/knowledge/')) {
        return
      }

      const body = request.postData()
      const answer = (await response.json().catch(() => null)) as { written?: { stamp?: unknown } } | null
      log.push({ path: `${request.method()} ${new URL(request.url()).pathname}`, sent: body === null ? undefined : (JSON.parse(body) as { stamp?: unknown }).stamp, status: response.status(), stamp: answer?.written?.stamp })
    })
    // A stamp is a stored second: each write waits for the next one, so that an old stamp would differ from the new.
    const nextSecond = () => page.waitForTimeout(1100)
    const move = async (name: string) => {
      const before = log.length
      await nextSecond()
      await moveDown(page, name).click()
      await expect.poll(() => log.length).toBe(before + 1)
    }

    await move('Opening hours.md')
    await move('Opening hours.md')
    // The second move sent the stamp the first was answered with, and was a 200.
    expect(log[1]).toMatchObject({ path: 'PUT /plexus/api/knowledge/e2e-order-stamps/order', status: 200 })
    expect(typeof log[0]!.stamp).toBe('number')
    expect(log[1]!.sent).toBe(log[0]!.stamp)
    expect(log[1]!.stamp).not.toBe(log[0]!.stamp)

    // An upload (it asks no stamp) and then a move.
    await nextSecond()
    await uploadButton(page).click()
    await fileInput(page).setInputFiles([filled('Added.md', 'Added.')])
    await uploadDialog(page, 'e2e-order-stamps').getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect.poll(() => log.length).toBe(3)
    expect(log[2]).toMatchObject({ path: 'POST /plexus/api/knowledge/e2e-order-stamps/documents', status: 201 })
    await expect(page.getByRole('heading', { name: 'Added.md', level: 3, exact: true })).toBeVisible()
    await move('Services.md')
    expect(log[3]).toMatchObject({ status: 200 })
    expect(log[3]!.sent).toBe(log[2]!.stamp)
    expect(log[3]!.stamp).not.toBe(log[2]!.stamp)

    // A delete of a document (it asks no stamp) and then a move.
    await nextSecond()
    await page.getByRole('button', { name: 'Delete Added.md', exact: true }).click()
    await page.getByRole('dialog', { name: 'Delete Added.md?', exact: true }).getByRole('button', { name: 'Delete the document', exact: true }).click()
    await expect.poll(() => log.length).toBe(5)
    expect(log[4]).toMatchObject({ path: expect.stringMatching(/^DELETE .*\/documents\/\d+$/), status: 200 })
    await expect(page.getByRole('heading', { name: 'Added.md', level: 3, exact: true })).toHaveCount(0)
    await move('Contact.txt')
    expect(log[5]).toMatchObject({ status: 200 })
    expect(log[5]!.sent).toBe(log[4]!.stamp)
    expect(log[5]!.stamp).not.toBe(log[4]!.stamp)
  })

  test('the first\'s "Move up" and the last\'s "Move down" are inert, in the tab order, and send nothing; the others are not', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-ends')
    const requests = watched(page)

    for (const end of [moveUp(page, 'Opening hours.md'), moveDown(page, 'Contact.txt')]) {
      await expect(end).toHaveAttribute('aria-disabled', 'true')
      await expect(end).not.toHaveAttribute('disabled', /.*/)
      await end.click({ force: true })
    }
    for (const live of [moveDown(page, 'Opening hours.md'), moveUp(page, 'Services.md'), moveDown(page, 'Services.md'), moveUp(page, 'Contact.txt')]) {
      await expect(live).not.toHaveAttribute('aria-disabled', 'true')
      await expect(live).not.toHaveAttribute('disabled', /.*/)
    }
    await moveUp(page, 'Opening hours.md').focus()
    await expect(moveUp(page, 'Opening hours.md')).toBeFocused()
    expect(writes(requests)).toEqual([])
    expect(await documentNames(page)).toEqual(['Opening hours.md', 'Services.md', 'Contact.txt'])
  })

  test('a second press while the first is in flight sends one request, and every "Move" is inert until the answer comes', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-flight')
    let release: (() => void) | null = null
    let puts = 0
    await page.route('**/plexus/api/knowledge/e2e-order-flight/order', async (route) => {
      puts++
      await new Promise<void>((resolve) => (release = resolve))
      await route.fallback()
    })
    await moveDown(page, 'Opening hours.md').click()
    await expect.poll(() => release !== null).toBe(true)

    for (const name of ['Opening hours.md', 'Services.md', 'Contact.txt']) {
      await expect(moveUp(page, name)).toHaveAttribute('aria-disabled', 'true')
      await expect(moveDown(page, name)).toHaveAttribute('aria-disabled', 'true')
    }
    await moveDown(page, 'Services.md').click({ force: true })
    await moveUp(page, 'Contact.txt').click({ force: true })
    expect(puts).toBe(1)

    ;(release as unknown as () => void)()
    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Opening hours.md', 'Contact.txt'])
    await expect(moveUp(page, 'Contact.txt')).not.toHaveAttribute('aria-disabled', 'true')
    expect(puts).toBe(1)
  })

  test('an order after another added a document says the stale sentence and shows the four; the next press moves', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-stale', ['A.md', 'B.md', 'C.md'])
    await added(request, 'e2e-order-stale', [{ name: 'D.md', text: 'Added meanwhile.' }])
    const requests = watched(page)

    await moveDown(page, 'A.md').click()
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(ORDER_STALE)
    await expect.poll(() => documentNames(page)).toEqual(['A.md', 'B.md', 'C.md', 'D.md'])
    expect(writes(requests)).toEqual(['PUT /plexus/api/knowledge/e2e-order-stale/order'])

    await moveDown(page, 'A.md').click()
    await expect.poll(() => documentNames(page)).toEqual(['B.md', 'A.md', 'C.md', 'D.md'])
    await expect(statusLine(page)).toHaveText('A.md is now 2 of 4.')
    await expect(page.getByRole('main').getByRole('alert')).toHaveCount(0)
  })

  test('an order after another deleted a document is stale too, and the list is read again', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-stale-delete', ['A.md', 'B.md', 'C.md'])
    const [, second] = await documentsOf(request, 'e2e-order-stale-delete')
    const gone = await request.delete(`/plexus/api/knowledge/e2e-order-stale-delete/documents/${second!.id}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    expect(gone.status()).toBe(200)

    await moveDown(page, 'A.md').click()
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(ORDER_STALE)
    await expect.poll(() => documentNames(page)).toEqual(['A.md', 'C.md'])
  })

  test('a base deleted meanwhile says the page\'s own "no such base"', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-gone')
    await request.delete('/plexus/api/knowledge/e2e-order-gone', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    await moveDown(page, 'Opening hours.md').click()
    await expect(statusLine(page)).toHaveText(NO_BASE)
  })

  test('a 409 without the tables, a 500 and no answer are said over the list in the page\'s words, and the list stays as it was', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-order-fail')
    let answer: 'tables' | 'error' | 'abort' = 'tables'
    await page.route('**/plexus/api/knowledge/e2e-order-fail/order', (route) =>
      answer === 'tables'
        ? route.fulfill({ status: 409, json: { message: NO_TABLES } })
        : answer === 'error'
          ? route.fulfill({ status: 500, json: { message: 'SQLSTATE[HY000]: secret.' } })
          : route.abort(),
    )
    const alert = page.getByRole('main').getByRole('alert')

    await moveDown(page, 'Opening hours.md').click()
    await expect(alert).toHaveText(NO_TABLES)
    answer = 'error'
    await moveDown(page, 'Opening hours.md').click()
    await expect(alert).toHaveText('The order could not be saved.')
    answer = 'abort'
    await moveDown(page, 'Opening hours.md').click()
    await expect(alert).toHaveText('The order could not be saved.')
    await expect(page.getByText('SQLSTATE')).toHaveCount(0)
    expect(await documentNames(page)).toEqual(['Opening hours.md', 'Services.md', 'Contact.txt'])
    await expect(moveDown(page, 'Opening hours.md')).not.toHaveAttribute('aria-disabled', 'true')
  })

  test('one who may only view is offered none of "Upload files", "Move up", "Move down" and "Delete" on any page', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    for (const address of ['/plexus/knowledge', '/plexus/knowledge/harbour-office', '/plexus/knowledge/returns']) {
      await page.goto(address)
      await expect(page.getByRole('heading', { name: /^(Knowledge|harbour-office|returns)$/, level: 1 })).toBeVisible()
      await expect(page.getByRole('button', { name: /^(Upload files|Move up|Move down|Delete)/ })).toHaveCount(0)
    }
    await page.goto('/plexus/knowledge/harbour-office')
    await expect(page.getByRole('heading', { name: 'Opening hours.md', level: 3 })).toBeVisible()
    await expect(page.getByRole('button', { name: /^(Upload files|Move up|Move down|Delete)/ })).toHaveCount(0)
  })

  test('at 375 px a base with three rows of four controls and a name of 255 bytes without a space scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    const long = 'n'.repeat(255)
    await page.setViewportSize({ width: 375, height: 812 })
    await baseWithThree(page, request, 'e2e-order-phone', [long, 'Services.md', 'Contact.txt'])
    for (const name of [long, 'Services.md', 'Contact.txt']) {
      await expect(moveUp(page, name)).toBeVisible()
      await expect(moveDown(page, name)).toBeVisible()
      await expect(page.getByRole('link', { name: `Edit ${name}`, exact: true })).toBeVisible()
      await expect(page.getByRole('button', { name: `Delete ${name}`, exact: true })).toBeVisible()
    }
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

// A document's delete: the same dialog as a base's, asked of a row.

const DELETE_DOCUMENT_TEXT = (base: string) => `It is taken out of ${base}. A version that holds the base keeps the documents it was made with. This cannot be undone.`
const deleteRow = (page: Page, name: string) => page.getByRole('button', { name: `Delete ${name}`, exact: true })

test.describe('a document\'s delete', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('the question is in the dialog\'s words, described by them; Cancel and Escape send nothing and give the focus back to the row\'s "Delete"', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-del-ask')
    const requests = watched(page)
    const button = deleteRow(page, 'Services.md')
    await button.click()

    const dialog = page.getByRole('dialog', { name: 'Delete Services.md?', exact: true })
    await expect(dialog).toBeVisible()
    await expect(dialog).toContainText(DELETE_DOCUMENT_TEXT('e2e-del-ask'))
    await expect(dialog).toHaveAccessibleDescription(DELETE_DOCUMENT_TEXT('e2e-del-ask'))
    await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
    await expect(dialog.getByRole('button', { name: 'Delete the document', exact: true })).toBeVisible()
    await scan(page)

    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()
    await button.click()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()
    expect(writes(requests)).toEqual([])
    expect(await documentNames(page)).toEqual(['Opening hours.md', 'Services.md', 'Contact.txt'])
  })

  test('deleted: the row is gone, the page says so, the focus is on "Documents", and "Move up" of the row now first is inert', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-del-done')
    await deleteRow(page, 'Opening hours.md').click()
    await page.getByRole('dialog', { name: 'Delete Opening hours.md?', exact: true }).getByRole('button', { name: 'Delete the document', exact: true }).click()

    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Contact.txt'])
    await expect(statusLine(page)).toHaveText('Opening hours.md is deleted.')
    const heading = page.getByRole('heading', { name: 'Documents', level: 2, exact: true })
    await expect(heading).toBeFocused()
    await expect(heading).toHaveAttribute('tabindex', '-1')
    await expect(moveUp(page, 'Services.md')).toHaveAttribute('aria-disabled', 'true')
    expect((await documentsOf(request, 'e2e-del-done')).map((one) => one.name)).toEqual(['Services.md', 'Contact.txt'])

    // The base's page counts what is left, and the last document deleted leaves it with none.
    await deleteRow(page, 'Services.md').click()
    await page.getByRole('button', { name: 'Delete the document', exact: true }).click()
    await deleteRow(page, 'Contact.txt').click()
    await page.getByRole('button', { name: 'Delete the document', exact: true }).click()
    await expect(page.getByText('This base has no document yet.', { exact: false })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Documents', level: 2 })).toBeFocused()
  })

  test('a document another deleted meanwhile counts as deleted, and the page reads the base again', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-del-gone')
    const [, second] = await documentsOf(request, 'e2e-del-gone')
    await deleteRow(page, 'Services.md').click()
    const gone = await request.delete(`/plexus/api/knowledge/e2e-del-gone/documents/${second!.id}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })
    expect(gone.status()).toBe(200)
    await added(request, 'e2e-del-gone', [{ name: 'Late.md', text: 'Added meanwhile.' }])
    await page.getByRole('button', { name: 'Delete the document', exact: true }).click()

    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(statusLine(page)).toHaveText('Services.md is deleted.')
    await expect.poll(() => documentNames(page)).toEqual(['Opening hours.md', 'Contact.txt', 'Late.md'])
    await expect(page.getByRole('heading', { name: 'Documents', level: 2 })).toBeFocused()
  })

  test('a document\'s delete sends its stamp; after another saved it the delete is refused as stale, "Read it again" reads the base and gives the focus back, and the next delete goes', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-del-stale')
    const [first] = await documentsOf(request, 'e2e-del-stale')
    await resaved(request, 'e2e-del-stale', first!, 'Opening hours.md', 'Saved meanwhile.')
    const sent: unknown[] = []
    page.on('request', (one) => one.method() === 'DELETE' && sent.push(one.postDataJSON()))

    const button = deleteRow(page, 'Opening hours.md')
    await button.click()
    const dialog = page.getByRole('dialog', { name: 'Delete Opening hours.md?', exact: true })
    await dialog.getByRole('button', { name: 'Delete the document', exact: true }).click()
    await expect(dialog.getByRole('alert')).toHaveText(STALE_DOCUMENT_DELETE)
    await expect(dialog.getByRole('alert')).toBeFocused()
    await expect(dialog.getByRole('button', { name: 'Delete the document', exact: true })).toHaveCount(0)
    expect(sent).toEqual([{ stamp: first!.stamp }])

    const reread = page.waitForResponse((answer) => answer.request().method() === 'GET' && new URL(answer.url()).pathname === '/plexus/api/knowledge/e2e-del-stale')
    await dialog.getByRole('button', { name: 'Read it again', exact: true }).click()
    await reread
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()

    await button.click()
    await dialog.getByRole('button', { name: 'Delete the document', exact: true }).click()
    await expect.poll(() => documentNames(page)).toEqual(['Services.md', 'Contact.txt'])
    await expect(statusLine(page)).toHaveText('Opening hours.md is deleted.')
    expect(sent).toHaveLength(2)
  })

  test('a document named as markup, a path, a query, 255 bytes and a right-to-left override: the dialog, the row\'s four names and the status line say it as text', async ({ page, request }) => {
    const names = ['<img src=x onerror="document.title=\'broken\'">', '../../x', 'a/b?c#d%2F', 'n'.repeat(255), 'abc\u202Edef.md']
    await made(request, 'e2e-del-names')
    await added(request, 'e2e-del-names', names.map((name) => ({ name, text: 'Body.' })))
    await page.setViewportSize({ width: 375, height: 800 })
    await page.goto('/plexus/knowledge/e2e-del-names')

    for (const name of names) {
      const row = rowOf(page, name)
      await expect(row.getByRole('button', { name: `Move up ${name}`, exact: true })).toHaveText('Move up')
      await expect(row.getByRole('button', { name: `Move down ${name}`, exact: true })).toHaveText('Move down')
      await expect(row.getByRole('link', { name: `Edit ${name}`, exact: true })).toHaveText('Edit')
      await expect(row.getByRole('button', { name: `Delete ${name}`, exact: true })).toHaveText('Delete')
    }
    expect(await sideways(page)).toBeLessThanOrEqual(0)

    for (const name of names) {
      await deleteRow(page, name).click()
      const dialog = page.getByRole('dialog', { name: `Delete ${name}?`, exact: true })
      await expect(dialog.getByRole('heading', { level: 2 })).toHaveText(`Delete ${name}?`)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await dialog.getByRole('button', { name: 'Delete the document', exact: true }).click()
      await expect(page.getByRole('dialog')).toHaveCount(0)
      await expect(statusLine(page)).toHaveText(`${name} is deleted.`)
      await expect(rowOf(page, name)).toHaveCount(0)
      expect(await page.title()).not.toBe('broken')
    }
  })

  test('a 409, a 500 and no answer are said inside, the dialog staying; in flight, Escape, Cancel and a second press do nothing', async ({ page, request }) => {
    await baseWithThree(page, request, 'e2e-del-fail')
    let answer: 'tables' | 'error' | 'abort' | 'hold' = 'tables'
    let release: (() => void) | null = null
    let deletes = 0
    await page.route('**/plexus/api/knowledge/e2e-del-fail/documents/*', async (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }
      deletes++
      if (answer === 'hold') {
        await new Promise<void>((resolve) => (release = resolve))

        return route.fallback()
      }

      return answer === 'tables'
        ? route.fulfill({ status: 409, json: { message: NO_TABLES } })
        : answer === 'error'
          ? route.fulfill({ status: 500, json: { message: 'SQLSTATE[HY000]: secret.' } })
          : route.abort()
    })
    await deleteRow(page, 'Contact.txt').click()
    const dialog = page.getByRole('dialog', { name: 'Delete Contact.txt?', exact: true })
    const press = dialog.getByRole('button', { name: 'Delete the document', exact: true })

    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText(NO_TABLES)
    await expect(dialog.getByRole('alert')).toBeFocused()
    answer = 'error'
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('It could not be deleted.')
    answer = 'abort'
    await press.click()
    await expect(dialog.getByRole('alert')).toHaveText('It could not be deleted.')
    await expect(page.getByText('SQLSTATE')).toHaveCount(0)

    answer = 'hold'
    deletes = 0
    await press.click()
    await expect.poll(() => release !== null).toBe(true)
    await expect(dialog.getByRole('button', { name: 'Deleting…', exact: true })).toHaveAttribute('aria-disabled', 'true')
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click({ force: true })
    await expect(dialog).toBeVisible()
    await dialog.getByRole('button', { name: 'Deleting…', exact: true }).click({ force: true })
    expect(deletes).toBe(1)
    ;(release as unknown as () => void)()
    await expect(dialog).toBeHidden()
    await expect.poll(() => documentNames(page)).toEqual(['Opening hours.md', 'Services.md'])
    expect(deletes).toBe(1)
  })

  test('the question before a document\'s delete at 375 px scrolls nothing sideways, and axe finds nothing', async ({ page, request }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await baseWithThree(page, request, 'e2e-del-phone')
    await deleteRow(page, 'Contact.txt').click()
    await expect(page.getByRole('dialog', { name: 'Delete Contact.txt?', exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

// What the page says when the answer of a write that went through could not be read (a proxy that answers HTML), and when a
// field holds half of a character. The sentences are `UNREAD` of src/knowledge/write.ts, word for word.

const UNREAD_ANSWER = {
  document: 'The answer to the save could not be read: the document may be saved. Read the knowledge base again before you save again.',
  base: 'The answer to the save could not be read: the knowledge base may be saved. Read the knowledge base again before you save again.',
  add: 'The answer could not be read: the documents may be added. Read the knowledge base again before you add them again.',
  delete: 'The answer could not be read: it may be deleted.',
  order: 'The answer could not be read: the order may be saved. It is read again as it is now.',
} as const

/** Answers the first write of `method` that matches `url` with HTML in place of JSON; every other request goes through. */
async function unread(page: Page, url: string, method: string, status: number): Promise<void> {
  let spent = false

  await page.route(url, (route) => {
    if (route.request().method() !== method || spent) {
      return route.fallback()
    }
    spent = true

    return route.fulfill({ status, contentType: 'text/html', body: '<html><body>OK</body></html>' })
  })
}

/** Gives a field `before` and half of a character, made in the page: a lone surrogate is not carried through the protocol. */
const halved = (box: Locator, before: string) =>
  box.evaluate((element, value) => {
    ;(element as HTMLInputElement | HTMLTextAreaElement).value = value + String.fromCharCode(0xd800)
    element.dispatchEvent(new Event('input', { bubbles: true }))
  }, before)

test.describe('an answer that could not be read', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test("a document's save says it, keeps the text and stays at the form's address", async ({ page, request }) => {
    // Fails without: `saveFailure(error, what)` at the document form's catch.
    await made(request, 'e2e-unread-doc')
    await added(request, 'e2e-unread-doc', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-unread-doc')
    await editDocument(page, 'e2e-unread-doc', document!.id)
    await unread(page, '**/plexus/api/knowledge/e2e-unread-doc/documents/*', 'PUT', 200)

    await text(page).fill('Edited.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(UNREAD_ANSWER.document)
    await expect(text(page)).toHaveValue('Edited.')
    await expect(page).toHaveURL(new RegExp(`/plexus/knowledge/e2e-unread-doc/documents/${document!.id}/edit$`))
  })

  test("a new base's save says it, keeps what was typed and stays at the form's address", async ({ page }) => {
    // Fails without: `saveFailure(error, what)` at the base form's catch.
    await newForm(page)
    await unread(page, '**/plexus/api/knowledge', 'POST', 201)

    await field(page, 'Name').fill('e2e-unread-base')
    await field(page, 'Description').fill('Kept as typed.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(UNREAD_ANSWER.base)
    await expect(field(page, 'Name')).toHaveValue('e2e-unread-base')
    await expect(field(page, 'Description')).toHaveValue('Kept as typed.')
    await expect(page).toHaveURL(/\/plexus\/knowledge\/new$/)
  })

  test('an upload says it inside the dialog, which stays', async ({ page, request }) => {
    // Fails without: `addFailure(error)` in `UploadFiles.vue`.
    await baseWithContact(page, request, 'e2e-unread-add')
    await unread(page, '**/plexus/api/knowledge/e2e-unread-add/documents', 'POST', 201)

    const dialog = await openUpload(page, 'e2e-unread-add')
    await fileInput(page).setInputFiles([filled('Parking.md', 'Free.')])
    await dialog.getByRole('button', { name: 'Add 1 document', exact: true }).click()
    await expect(dialog.getByRole('alert')).toHaveText(UNREAD_ANSWER.add)
    await expect(dialog).toBeVisible()
  })

  test("a document's delete says it inside the dialog, which offers \"Read it again\"", async ({ page, request }) => {
    // Fails without: `deleteFailure(error)` in `DeleteKnowledge.vue`.
    await baseWithThree(page, request, 'e2e-unread-del')
    await unread(page, '**/plexus/api/knowledge/e2e-unread-del/documents/*', 'DELETE', 200)

    await deleteRow(page, 'Contact.txt').click()
    const dialog = page.getByRole('dialog', { name: 'Delete Contact.txt?', exact: true })
    await dialog.getByRole('button', { name: 'Delete the document', exact: true }).click()
    await expect(dialog.getByRole('alert')).toHaveText(UNREAD_ANSWER.delete)
    await expect(dialog.getByRole('button', { name: 'Read it again', exact: true })).toBeVisible()
  })

  test("a document's delete that was made but whose answer could not be read: \"Read it again\" removes the row and gives the focus to \"Documents\"", async ({ page, request }) => {
    // Fails without: the focus line after the quiet read in `reread()` of KnowledgeBase.vue.
    await baseWithThree(page, request, 'e2e-unread-del-focus')
    // The request reaches the server (the document is deleted) and the answer is HTML.
    await page.route('**/plexus/api/knowledge/e2e-unread-del-focus/documents/*', async (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }

      await route.fetch()

      return route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>OK</body></html>' })
    })

    await deleteRow(page, 'Contact.txt').click()
    const dialog = page.getByRole('dialog', { name: 'Delete Contact.txt?', exact: true })
    await dialog.getByRole('button', { name: 'Delete the document', exact: true }).click()
    await expect(dialog.getByRole('alert')).toHaveText(UNREAD_ANSWER.delete)
    await dialog.getByRole('button', { name: 'Read it again', exact: true }).click()
    await expect(dialog).toBeHidden()

    await expect.poll(() => documentNames(page)).toEqual(['Opening hours.md', 'Services.md'])
    await expect(page.getByRole('heading', { name: 'Documents', level: 2, exact: true })).toBeFocused()
  })

  test('a move says it over the list, and the base is read again after the PUT', async ({ page, request }) => {
    // Fails without: `orderFailure(error)` in `KnowledgeBase.vue`.
    await baseWithThree(page, request, 'e2e-unread-move')
    const requests = watched(page)
    await unread(page, '**/plexus/api/knowledge/e2e-unread-move/order', 'PUT', 200)

    await moveDown(page, 'Opening hours.md').click()
    await expect(page.getByRole('alert')).toHaveText(UNREAD_ANSWER.order)
    const log = () => requests.map((one) => `${one.method()} ${new URL(one.url()).pathname}`)
    await expect
      .poll(() => {
        const at = log().indexOf('PUT /plexus/api/knowledge/e2e-unread-move/order')

        return at === -1 ? false : log().slice(at + 1).includes('GET /plexus/api/knowledge/e2e-unread-move')
      })
      .toBe(true)
  })
})

test.describe('half of a character', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test("in a document's name or text, or a base's description, is refused under its field, and nothing is sent", async ({ page, request }) => {
    // Fails without: the `brokenFields` check in the forms' `submit()`. Tried alone: the text half of the document form's check (`broken.text` taken out of its condition) is seen red at the text's description; the name half and the base form's check were not tried alone.
    await made(request, 'e2e-half')
    await newDocument(page, 'e2e-half')
    const requests = watched(page)

    await halved(field(page, 'Name'), 'Hours')
    await text(page).fill('Some text.')
    await saveDocument(page).click()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(/name must be valid UTF-8/)
    await expect(field(page, 'Name')).toBeFocused()

    await field(page, 'Name').fill('Hours.txt')
    await halved(text(page), 'Some text.')
    await saveDocument(page).click()
    await expect(text(page)).toHaveAccessibleDescription(/text must be valid UTF-8/)
    await expect(text(page)).toBeFocused()

    await editForm(page, 'e2e-half')
    await halved(field(page, 'Description'), 'A line.')
    await save(page).click()
    await expect(field(page, 'Description')).toHaveAccessibleDescription(/description must be valid UTF-8/)
    await expect(field(page, 'Description')).toBeFocused()

    expect(writes(requests)).toEqual([])
  })

  test("after the stale refusal of a document's save, half of a character is refused under its field, and nothing more is sent", async ({ page, request }) => {
    // Fails without: the `brokenFields` check in the document form's `submit()`.
    await made(request, 'e2e-half-stale')
    await added(request, 'e2e-half-stale', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    const [document] = await documentsOf(request, 'e2e-half-stale')
    await editDocument(page, 'e2e-half-stale', document!.id)
    const requests = watched(page)

    await resaved(request, 'e2e-half-stale', document!, 'Contact.txt', 'Another editor was here.')
    await text(page).fill('My text.')
    await saveDocument(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toBeVisible()

    await halved(field(page, 'Name'), 'Hours')
    await saveDocument(page).click()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(/name must be valid UTF-8/)
    await expect(field(page, 'Name')).toBeFocused()
    expect(writes(requests)).toEqual([`PUT /plexus/api/knowledge/e2e-half-stale/documents/${document!.id}`])

    // The stale sentence is still true, so it stands over its two ways, under the field's problem.
    await expect(page.getByRole('alert')).toHaveText(STALE_DOCUMENT)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toBeVisible()
  })

  test("after the stale refusal of a base's save, half of a character is refused under its field, and the stale sentence stands over its two ways", async ({ page, request }) => {
    // Fails without: clearing `alert` after the `brokenFields` check, not before it, in the base form's `submit()`.
    await made(request, 'e2e-half-stale-base')
    await editForm(page, 'e2e-half-stale-base')
    const requests = watched(page)

    await added(request, 'e2e-half-stale-base', [{ name: 'Contact.txt', text: 'Ring the bell.' }])
    await field(page, 'Description').fill('My description.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    await expect(page.getByRole('button', { name: 'Save my description over it', exact: true })).toBeVisible()

    await halved(field(page, 'Description'), 'Half')
    await save(page).click()
    await expect(field(page, 'Description')).toHaveAccessibleDescription(/description must be valid UTF-8/)
    await expect(field(page, 'Description')).toBeFocused()
    expect(writes(requests)).toEqual(['PUT /plexus/api/knowledge/e2e-half-stale-base'])
    await expect(page.getByRole('alert')).toHaveText(STALE_BASE)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save my description over it', exact: true })).toBeVisible()
  })

  // There is no test of a file whose NAME holds half of a character: the browser's `File` constructor takes the name as a
  // USVString and makes each lone surrogate U+FFFD (tried: a file named 'a' + String.fromCharCode(0xd800) + '.txt' was named by
  // the codes 97, 65533, 46, 116, 120, 116), so no file the page can be given has such a name.
})
