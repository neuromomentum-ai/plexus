import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type Locator, type Page, type Request } from '@playwright/test'
import { openSections } from './head'

// The application's settings: the page, the dialog of a model, the changes
// and the page at the width of a phone. They read the demo (workbench/app/Providers/DemoServiceProvider.php),
// which has no row in the settings' tables when it is seeded: every value is config/plexus.php's (runs kept 90 days, a
// run abandoned after 15 minutes, no ceiling for evaluations, no digest and nobody mailed of a wait), the catalog is the three models the demo
// prices in plexus.prices (demo-agent, demo-judge and demo-model, listed by id) beside the models Plexus brings, and
// the providers are those of laravel/ai's
// config/ai.php, none with a key. The demo allows configurePlexus unless a request carries the viewer's header below.
//
// This file writes: it sets the runs kept to 120 days and goes back to config, and adds the model e2e-model, edits it and
// removes it. A refused remove and a stale save are made answers, never the demo's. Every test begins from the demo as
// seeded and puts back what it changed afterwards, also when it fails (`restore`), so the tests stand alone; what stays
// is the history of changes, which only this file reads. A model added is offered in every node's Model list, so this
// file runs in a project of its own, on a demo and a database of its own, `demo-settings` (playwright.config.ts).

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const NAME = { 'X-Plexus-Demo-Name': 'e2e@example.com' }
const PAGE = '/plexus/settings'
const HISTORY = '/plexus/settings/changes'
const MODEL = 'e2e-model'
const DELETE_MODEL = /\/plexus\/api\/settings\/models\/e2e-model$/
const PUT = /\/plexus\/api\/settings$/

const READ_ONLY = 'You may read these settings; changing them is for one the configurePlexus gate allows.'
const STALE = 'These settings were saved after you opened them: read them again.'
const KEPT = 'Runs are kept, days'
const WAITS = 'A wait for a person is mailed to'
const STEPS = 'The most steps a run may take'
const NAMED = `${MODEL} is named by decide v2 (answer) and decide's case set: it can only be turned off.`

interface Shown {
  value: unknown
  config: unknown
  from: 'here' | 'config'
}

interface Settings {
  stamp: string
  values: Record<string, Shown>
  models: { model: string; provider: string | null; from: string; added: boolean; default: boolean; used_by: number; temperature: number | null }[]
  providers: { name: string; set: boolean; last4: string | null; default: boolean; models: number }[]
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** How far the document scrolls sideways: zero or less when it does not. */
async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

/** The token the demo set in its cookie, as a write sends it back. */
async function token(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

/** The settings as the API answers them now (the read also sets the token's cookie). */
async function read(api: APIRequestContext): Promise<Settings> {
  return (await (await api.get('/plexus/api/settings')).json()) as Settings
}

/** Adds e2e-model through the API, as one who may configure, with the prices given. */
async function added(api: APIRequestContext, prices: Record<string, number> = { input: 1.5, output: 7.5 }): Promise<void> {
  const { stamp } = await read(api)
  const answer = await api.post('/plexus/api/settings/models', {
    data: { model: MODEL, provider: 'anthropic', prices, default: false, stamp },
    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...NAME },
  })
  expect(answer.status(), await answer.text()).toBe(200)
}

/** Puts the demo back as seeded: every value set here back to config, and e2e-model removed. */
async function restore(api: APIRequestContext): Promise<void> {
  const before = await read(api)
  const set = Object.fromEntries(Object.entries(before.values).filter(([, shown]) => shown.from === 'here').map(([key]) => [key, null]))

  if (Object.keys(set).length > 0) {
    const answer = await api.put('/plexus/api/settings', { data: { stamp: before.stamp, values: set }, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api) } })
    expect(answer.status(), await answer.text()).toBe(200)
  }

  const after = await read(api)

  if (after.models.some((model) => model.model === MODEL && model.added)) {
    const answer = await api.delete(`/plexus/api/settings/models/${MODEL}`, { data: { stamp: after.stamp }, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api) } })
    expect(answer.status(), await answer.text()).toBe(200)
  }
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of.
test.afterEach(async ({ page, request }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await restore(request)
})

const region = (page: Page, name: string) => page.getByRole('region', { name, exact: true })
const field = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true })
/** The row of a field: the field, where its value comes from, and its way back to config. */
const besideField = (page: Page, name: string) => page.locator('div').filter({ has: field(page, name) }).last()
/** The rows of a list of addresses: the group, and the box of each row by its number from 1. */
const addresses = (page: Page, name: string) => page.getByRole('group', { name, exact: true })
const addressOf = (page: Page, name: string, number: number) => page.getByRole('textbox', { name: `${name}, address ${number}`, exact: true })
const addAddress = async (page: Page, name: string, text: string, number: number) => {
  await addresses(page, name).getByRole('button', { name: 'Add an address', exact: true }).click()
  await addressOf(page, name, number).fill(text)
}
/** The whole entry of a list of addresses: its label with where its value comes from, and the rows. */
const entryOf = (page: Page, name: string) => page.locator('div').filter({ has: addresses(page, name) }).filter({ has: page.getByText(name, { exact: true }) }).last()
const saveOf = (page: Page) => page.getByRole('button', { name: 'Save the settings', exact: true })
const savedOf = (page: Page) => page.getByRole('status').filter({ hasText: 'The settings are saved.' })
const rowOf = (page: Page, model: string) => region(page, 'Models').getByRole('row').filter({ has: page.getByText(model, { exact: true }) })
const dialogOf = (page: Page) => page.getByRole('dialog')

/** The cells of a model's row, but its actions. */
async function cellsOf(row: Locator): Promise<string[]> {
  return (await row.getByRole('cell').allTextContents()).slice(0, 8).map((text) => text.replace(/\s+/g, ' ').trim())
}

async function opened(page: Page): Promise<void> {
  await page.goto(PAGE)
  await expect(page.getByRole('heading', { name: 'Settings', level: 1 })).toBeVisible()
  await expect(region(page, 'Models')).toBeVisible()
}

test.describe('the page', () => {
  test('is reached by Settings, the last section of the head, and by Set in Settings on Components', async ({ page }) => {
    await page.goto('/plexus/flows')
    const sections = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')
    await expect(sections.last()).toHaveText('Settings')
    await sections.last().click()
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`))
    await expect(page.getByRole('heading', { name: 'Settings', level: 1 })).toBeVisible()
    await expect(page).toHaveTitle('Settings · Plexus')
    await expect(sections.last()).toHaveAttribute('aria-current', 'page')

    await page.goto('/plexus/components')
    await page.getByRole('link', { name: 'Set in Settings', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`))
  })

  test('for one who may only view: every part, read only, and no button that changes anything', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await opened(page)

    await expect(page.getByText(READ_ONLY, { exact: true })).toBeVisible()
    for (const name of ['Providers', 'Models', 'Limits', 'Keeping and mail', "The application's wiring"]) {
      await expect(region(page, name), name).toBeVisible()
    }
    await expect(page.getByRole('button', { name: 'Add a model' })).toHaveCount(0)
    await expect(saveOf(page)).toHaveCount(0)
    await expect(region(page, 'Models').getByRole('button')).toHaveCount(0)
    await expect(field(page, KEPT)).toHaveAttribute('readonly', '')
    await expect(field(page, KEPT)).toHaveValue('90')
    // The demo's providers hold no key, so no last four characters stand here for anyone; that only one who may
    // configure is given them is held by the PHP tests (tests/Feature/Dashboard/SettingsEndpointTest.php).
    await expect(region(page, 'Providers').getByText(/…/)).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Changes', exact: true })).toHaveAttribute('href', HISTORY)
    await scan(page)
  })

  test('for one who may configure: the providers, the models with where each comes from, the values with theirs, and the wiring, as J1 draws them', async ({ page }) => {
    const settings = await read(page.request)
    await opened(page)
    await expect(page.getByText(READ_ONLY)).toHaveCount(0)

    // Each provider of config/ai.php, in its order, with its key's state and the default named.
    const providers = region(page, 'Providers').getByRole('table').getByRole('row')
    await expect(providers).toHaveCount(settings.providers.length + 1)
    for (const [at, provider] of settings.providers.entries()) {
      const cells = providers.nth(at + 1).getByRole('cell')
      await expect(cells.nth(0)).toHaveText(provider.name)
      await expect(cells.nth(1)).toHaveText(provider.set ? /^Set/ : 'Not set')
      await expect(cells.nth(3)).toHaveText(provider.default ? 'The default provider' : '')
    }

    // The catalog: the demo's priced models from the config, and the models Plexus brings.
    const models = region(page, 'Models').getByRole('table').getByRole('row')
    await expect(models).toHaveCount(settings.models.length + 1)
    await expect(models.first().getByRole('columnheader')).toHaveText(['Model', 'Provider', 'Input', 'Output', 'Cache read', 'Highest temperature', 'From', 'Used by', 'Actions'])
    const uses = (model: string) => {
      const count = settings.models.find((one) => one.model === model)!.used_by

      return count === 0 ? 'none' : count === 1 ? '1 node' : `${count} nodes`
    }
    const highest = (model: string) => String(settings.models.find((one) => one.model === model)!.temperature ?? 'none')
    expect(await cellsOf(rowOf(page, 'demo-model'))).toEqual(['demo-model', 'unknown', '1.00', '5.00', '0.10', highest('demo-model'), 'config', uses('demo-model')])
    const brought = settings.models.find((model) => model.from === 'plexus')!
    expect((await cellsOf(rowOf(page, brought.model)))[6]).toBe('Plexus')
    expect((await cellsOf(rowOf(page, brought.model)))[1]).toBe('anthropic')
    // A model of the config or of Plexus with nothing set here is edited, never removed nor sent back.
    await expect(rowOf(page, 'demo-model').getByRole('button')).toHaveText(['Edit'])
    await expect(rowOf(page, 'demo-model').getByRole('button', { name: 'Edit demo-model' })).toBeVisible()

    // The values, each with where it comes from: the config's, and off in config/plexus.php where the file turns it off.
    await expect(field(page, KEPT)).toHaveValue('90')
    await expect(besideField(page, KEPT).getByText('config', { exact: true })).toBeVisible()
    await expect(besideField(page, KEPT).getByRole('button')).toHaveCount(0)
    await expect(field(page, 'The most a model call may send, in bytes')).toHaveValue('1048576')
    await expect(field(page, 'The most a model call may send, in bytes')).toHaveAccessibleDescription(/^1 MiB\. /)
    await expect(field(page, 'Evaluations may spend a month, USD')).toHaveValue('')
    await expect(besideField(page, 'Evaluations may spend a month, USD').getByText('Off in config/plexus.php', { exact: true })).toBeVisible()
    // The two lists of addresses are rows: with nothing set there is no row, only "Add an address".
    for (const name of ['The weekly digest goes to', WAITS]) {
      await expect(addresses(page, name), name).toBeVisible()
      await expect(addresses(page, name).getByRole('textbox'), name).toHaveCount(0)
      await expect(addresses(page, name).getByRole('button', { name: 'Add an address', exact: true }), name).toBeVisible()
      await expect(entryOf(page, name).getByText('Off in config/plexus.php', { exact: true }), name).toBeVisible()
    }
    await expect(field(page, 'Evaluations may spend a month, USD')).toHaveAccessibleDescription(/spent this month/)

    // The wiring, read only.
    const wiring = region(page, "The application's wiring")
    await expect(wiring.getByRole('term')).toHaveText(['Path', 'Database connection', 'Queue', 'Hooks'])
    await expect(wiring.getByRole('definition').first()).toHaveText('/plexus')
    await expect(wiring.getByRole('textbox')).toHaveCount(0)

    await expect(saveOf(page)).toBeVisible()
    await scan(page)
  })
})

test.describe('the values', () => {
  test('a value saved says Set here, and Back to config names the value it returns to and returns to it; the changes list both saves', async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
    await opened(page)

    await field(page, KEPT).fill('120')
    await saveOf(page).click()
    await expect(savedOf(page)).toBeVisible()
    await expect(field(page, KEPT)).toHaveValue('120')
    await expect(besideField(page, KEPT).getByText(/^Set here · \d{1,2} [A-Z][a-z]{2}$/)).toBeVisible()
    const back = besideField(page, KEPT).getByRole('button', { name: 'Back to config (90)', exact: true })
    await expect(back).toBeVisible()
    expect((await read(page.request)).values.retention_days).toMatchObject({ value: 120, from: 'here' })
    // The changes gather into one save those made at the same second: a second apart, the two saves are two.
    await page.waitForTimeout(1100)

    // Back to config puts the config's value in the field, and is saved with the others.
    await back.click()
    await expect(field(page, KEPT)).toHaveValue('90')
    await expect(field(page, KEPT)).toBeFocused()
    await expect(field(page, KEPT)).toHaveAccessibleDescription(/^Goes back to config when the settings are saved\./)
    await expect(besideField(page, KEPT).getByText('config', { exact: true })).toBeVisible()
    await saveOf(page).click()
    await expect(savedOf(page)).toBeVisible()
    await expect(besideField(page, KEPT).getByText('config', { exact: true })).toBeVisible()
    await expect(besideField(page, KEPT).getByRole('button')).toHaveCount(0)
    expect((await read(page.request)).values.retention_days).toMatchObject({ value: 90, from: 'config' })

    // Every save, newest first, by whom and how, and what the setting was and became.
    await page.getByRole('link', { name: 'Changes', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`${HISTORY}$`))
    await expect(page.getByRole('heading', { name: 'Changes of the settings', level: 1 })).toBeVisible()
    await expect(page).toHaveTitle('Changes of the settings · Plexus')
    // No command writes these settings yet: the lead names the page alone.
    const lead = page.getByRole('main').getByRole('paragraph').filter({ hasText: 'Every save, newest first' })
    await expect(lead).toContainText('Every save, newest first, from the Settings page.')
    await expect(lead).not.toContainText('console')
    await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Settings' })).toHaveAttribute('href', PAGE)
    const saves = page.getByRole('main').getByRole('listitem')
    await expect(saves.nth(0)).toContainText('by e2e@example.com, in the dashboard')
    await expect(saves.nth(0).getByRole('row').nth(1).getByRole('cell')).toHaveText(['Runs are kept', '120', 'config'])
    await expect(saves.nth(1)).toContainText('by e2e@example.com, in the dashboard')
    await expect(saves.nth(1).getByRole('row').nth(1).getByRole('cell')).toHaveText(['Runs are kept', 'config', '120'])
    await expect(page.getByText('Fifty to a page. A change is never pruned.', { exact: true })).toBeVisible()
    await scan(page)
  })

  // Fails without: the rows for who is mailed of a wait, the row's own sentence, its way back, or the address text the rows save.
  test('who is mailed of a wait is rows: a word that is no address is refused in its row and holds the save, and two addresses are saved and read again', async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
    await opened(page)

    await addAddress(page, WAITS, 'nope', 1)
    await expect(addressOf(page, WAITS, 1)).toHaveAttribute('aria-invalid', 'true')
    await expect(addressOf(page, WAITS, 1)).toHaveAccessibleDescription('This is not an e-mail address.')
    await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')

    await addressOf(page, WAITS, 1).fill('editor@example.com')
    await addAddress(page, WAITS, 'chief@example.com', 2)
    await expect(addressOf(page, WAITS, 1)).not.toHaveAttribute('aria-invalid', 'true')
    await saveOf(page).click()
    await expect(savedOf(page)).toBeVisible()
    await page.reload()
    await expect(addressOf(page, WAITS, 1)).toHaveValue('editor@example.com')
    await expect(addressOf(page, WAITS, 2)).toHaveValue('chief@example.com')
    expect((await read(page.request)).values['waits.to']).toMatchObject({ value: 'editor@example.com, chief@example.com', from: 'here' })
    await expect(addresses(page, WAITS)).toHaveAccessibleDescription(/The mail holds the text the person is asked about\./)
    await expect(addresses(page, WAITS)).not.toHaveAccessibleDescription(/parted by commas/)
    await expect(entryOf(page, WAITS).getByText(/^Set here · \d{1,2} [A-Z][a-z]{2}$/)).toBeVisible()
    await scan(page)

    await entryOf(page, WAITS).getByRole('button', { name: 'Back to config (off in config/plexus.php)', exact: true }).click()
    await expect(addresses(page, WAITS).getByRole('textbox')).toHaveCount(0)
    await saveOf(page).click()
    await expect(savedOf(page)).toBeVisible()
    expect((await read(page.request)).values['waits.to']).toMatchObject({ value: null, from: 'config' })
  })

  // Fails without: an empty row holding the save and the row's sentence under it.
  test('an empty row is said under it and holds the save until it is filled or removed', async ({ page }) => {
    await opened(page)

    await addresses(page, WAITS).getByRole('button', { name: 'Add an address', exact: true }).click()
    await expect(addressOf(page, WAITS, 1)).toHaveAccessibleDescription('Type an address, or remove the row.')
    await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
    await addresses(page, WAITS).getByRole('button', { name: 'Remove this address', exact: true }).click()
    await expect(addresses(page, WAITS).getByRole('textbox')).toHaveCount(0)
    await expect(saveOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  })

  test('a zero is refused under its field as turning the value off, and nothing is stored', async ({ page }) => {
    await opened(page)
    const before = (await read(page.request)).stamp

    await field(page, STEPS).fill('0')
    await saveOf(page).click()
    const alert = page.getByRole('alert')
    await expect(alert).toContainText('The settings have problems.')
    await expect(alert).toBeFocused()
    await expect(field(page, STEPS)).toHaveAttribute('aria-invalid', 'true')
    await expect(field(page, STEPS)).toHaveAccessibleDescription(
      /The most steps a run may take is changed here, never turned off: set a value, or go back to the value in config\/plexus\.php\./,
    )
    expect((await read(page.request)).stamp).toBe(before)
    await scan(page)
  })

  test('a stale save says so with Read them again, which reads the page anew and keeps nothing typed', async ({ page }) => {
    const sent: Request[] = []
    await page.route(PUT, async (route) => {
      if (route.request().method() !== 'PUT') {
        return route.fallback()
      }
      sent.push(route.request())

      return route.fulfill({ status: 409, json: { message: STALE } })
    })
    await opened(page)

    await field(page, KEPT).fill('45')
    await saveOf(page).click()
    const alert = page.getByRole('alert')
    await expect(alert).toContainText(STALE)
    expect(sent).toHaveLength(1)
    expect(sent[0]!.postDataJSON()).toEqual({ stamp: expect.stringMatching(/^[0-9a-f]{64}$/), values: { retention_days: 45 } })

    await alert.getByRole('button', { name: 'Read them again' }).click()
    await expect(page.getByRole('alert')).toHaveCount(0)
    await expect(field(page, KEPT)).toHaveValue('90')
  })
})

test.describe('the models', () => {
  test("Add a model opens J2 and adds a model, which its row then shows as added here and a node's Model list offers", async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
    await opened(page)

    await page.getByRole('button', { name: 'Add a model', exact: true }).click()
    const dialog = dialogOf(page)
    await expect(dialog.getByRole('heading', { name: 'Add a model', level: 2 })).toBeVisible()
    await expect(dialog.getByRole('textbox', { name: 'Model id', exact: true })).toBeFocused()
    await expect(dialog.getByRole('combobox', { name: 'Provider', exact: true }).getByRole('option', { name: 'anthropic (no key set)' })).toBeAttached()
    await expect(dialog.getByText('A price left empty counts as zero.', { exact: true })).toBeVisible()
    await dialog.getByRole('textbox', { name: 'Model id', exact: true }).fill(MODEL)
    await dialog.getByRole('combobox', { name: 'Provider', exact: true }).selectOption('anthropic')
    await dialog.getByRole('textbox', { name: 'Input', exact: true }).fill('1.5')
    await dialog.getByRole('textbox', { name: 'Output', exact: true }).fill('7.5')
    await scan(page)
    await dialog.getByRole('button', { name: 'Add the model', exact: true }).click()

    await expect(dialog).toBeHidden()
    await expect(page.getByRole('status').filter({ hasText: `${MODEL} is added.` })).toBeVisible()
    const cells = await cellsOf(rowOf(page, MODEL))
    expect(cells.slice(0, 5)).toEqual([MODEL, 'anthropic', '1.50', '7.50', '0.00'])
    expect(cells[5]).toBe('none')
    expect(cells[6]).toMatch(/^Added here · \d{1,2} [A-Z][a-z]{2}$/)
    expect(cells[7]).toBe('none')
    await expect(rowOf(page, MODEL).getByRole('button')).toHaveText(['Edit', 'Remove'])

    // A node's Model choice offers it under its provider, as Components lists it among the priced models.
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(page.locator('.vue-flow__node')).toHaveCount(5)
    await page.locator('.vue-flow__node[data-id="answer"]').click()
    const model = page.getByRole('complementary').getByLabel('Model', { exact: true })
    await expect(model).toBeVisible()
    await expect(model.locator(`optgroup[label="anthropic"] option[value="${MODEL}"]`)).toHaveCount(1)
    await page.goto('/plexus/components')
    await expect(page.getByRole('main').getByText(MODEL, { exact: true })).toBeVisible()
  })

  test("Edit opens J2 with the model's own fields, and sends only the price changed, which keeps the others", async ({ page }) => {
    await added(page.request)
    await opened(page)

    await rowOf(page, MODEL).getByRole('button', { name: `Edit ${MODEL}` }).click()
    const dialog = dialogOf(page)
    await expect(dialog.getByRole('heading', { name: `Edit ${MODEL}`, level: 2 })).toBeVisible()
    await expect(dialog.getByRole('combobox', { name: 'Provider', exact: true })).toBeFocused()
    await expect(dialog.getByRole('textbox', { name: 'Model id', exact: true })).toHaveCount(0)
    await expect(dialog.getByRole('textbox', { name: 'Input', exact: true })).toHaveValue('1.50')
    await expect(dialog.getByRole('textbox', { name: 'Output', exact: true })).toHaveValue('7.50')
    await expect(dialog.getByRole('checkbox', { name: /^Turned off: / })).not.toBeChecked()

    await dialog.getByRole('textbox', { name: 'Output', exact: true }).fill('8')
    const patched = page.waitForRequest((request) => request.method() === 'PATCH')
    await dialog.getByRole('button', { name: 'Save the model', exact: true }).click()
    expect((await patched).postDataJSON()).toEqual({ prices: { output: 8 }, stamp: expect.stringMatching(/^[0-9a-f]{64}$/) })

    await expect(dialog).toBeHidden()
    await expect(page.getByRole('status').filter({ hasText: `${MODEL} is saved.` })).toBeVisible()
    expect((await cellsOf(rowOf(page, MODEL))).slice(2, 4)).toEqual(['1.50', '8.00'])
  })

  test('a refused remove says what names the model, and the model stays', async ({ page }) => {
    await added(page.request)
    await page.route(DELETE_MODEL, (route) =>
      route.request().method() === 'DELETE'
        ? route.fulfill({ status: 422, json: { message: NAMED, problems: { model: [NAMED] }, uses: { nodes: [{ flow: 'decide', version: 2, node: 'answer' }], judges: ['decide'] } } })
        : route.fallback(),
    )
    await opened(page)

    await rowOf(page, MODEL).getByRole('button', { name: `Remove ${MODEL}` }).click()
    const alert = region(page, 'Models').getByRole('alert')
    await expect(alert).toHaveText(NAMED)
    await expect(alert).toBeFocused()
    await expect(rowOf(page, MODEL)).toBeVisible()
    await expect(page.getByRole('status').filter({ hasText: `${MODEL} is removed.` })).toHaveCount(0)
    await scan(page)
  })

  test('Remove removes a model added here, and its row is gone', async ({ page }) => {
    await added(page.request)
    await opened(page)

    await rowOf(page, MODEL).getByRole('button', { name: `Remove ${MODEL}` }).click()
    await expect(page.getByRole('status').filter({ hasText: `${MODEL} is removed.` })).toBeVisible()
    await expect(rowOf(page, MODEL)).toHaveCount(0)
    expect((await read(page.request)).models.some((model) => model.model === MODEL)).toBe(false)
  })
})

test.describe('the changes', () => {
  test('a page past the last says it holds no change, and keeps Newer changes', async ({ page }) => {
    await page.goto(`${HISTORY}?page=999`)
    await expect(page.getByText('This page holds no change: the changes end on an earlier page.', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Newer changes' })).toBeVisible()
    await expect(page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Settings', exact: true })).toHaveAttribute('aria-current', 'true')
  })
})

// 1280 and 1920 px are not run: the page is held to 1120 px (`max-w-[1120px]` in Settings.vue) and its rules are at 640, 768 and 1024 px, so from about 1180 px it is one box and 1280 and 1920 px are 2560 px.
for (const width of [375, 768, 2560]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('the page, the dialog of a model, a refused save and the changes do not scroll sideways', async ({ page }) => {
      await opened(page)
      expect(await sideways(page), 'the page').toBeLessThanOrEqual(0)
      await scan(page)

      await page.getByRole('button', { name: 'Add a model', exact: true }).click()
      await expect(dialogOf(page).getByRole('heading', { name: 'Add a model' })).toBeVisible()
      expect(await sideways(page), 'the dialog').toBeLessThanOrEqual(0)
      await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()
      await expect(dialogOf(page)).toBeHidden()

      await field(page, STEPS).fill('0')
      await saveOf(page).click()
      await expect(page.getByRole('alert')).toBeVisible()
      expect(await sideways(page), 'a refused save').toBeLessThanOrEqual(0)

      await addAddress(page, 'The weekly digest goes to', 'editor@example.com', 1)
      await addAddress(page, 'The weekly digest goes to', 'chief@example.com', 2)
      await addAddress(page, WAITS, 'editor@example.com', 1)
      await addAddress(page, WAITS, 'nope', 2)
      await expect(page.getByText('This is not an e-mail address.', { exact: true })).toBeVisible()
      await page.screenshot({ path: `test-results/settings/addresses-${width}.png`, animations: 'disabled', fullPage: true })
      expect(await sideways(page), 'a row refused').toBeLessThanOrEqual(0)
      await scan(page)

      page.on('dialog', (question) => void question.accept())
      await page.goto(HISTORY)
      await expect(page.getByRole('heading', { name: 'Changes of the settings', level: 1 })).toBeVisible()
      expect(await sideways(page), 'the changes').toBeLessThanOrEqual(0)
    })
  })
}

test.describe('at 375 px, as J4 draws it', () => {
  test.use({ viewport: { width: 375, height: 900 } })

  test('the providers are lines, the models a list, and Changes stands under the heading', async ({ page }) => {
    const settings = await read(page.request)
    await opened(page)

    await expect(region(page, 'Providers').getByRole('table')).toBeHidden()
    const lines = region(page, 'Providers').getByRole('listitem')
    await expect(lines).toHaveCount(settings.providers.length)
    const first = settings.providers[0]!
    await expect(lines.first()).toContainText(`${first.name} · key ${first.set ? 'set' : 'not set'}`)

    await expect(region(page, 'Models').getByRole('table')).toBeHidden()
    await expect(region(page, 'Models').getByRole('listitem')).toHaveCount(settings.models.length)
    const demo = region(page, 'Models').getByRole('listitem').filter({ has: page.getByText('demo-model', { exact: true }) })
    await expect(demo).toContainText('unknown · 1.00 in / 5.00 out')
    await expect(demo.getByRole('button', { name: 'Edit demo-model' })).toBeVisible()

    const heading = (await page.getByRole('heading', { name: 'Settings', level: 1 }).boundingBox())!
    const changes = (await page.getByRole('link', { name: 'Changes', exact: true }).boundingBox())!
    expect(changes.y).toBeGreaterThanOrEqual(heading.y + heading.height - 1)
    expect(Math.abs(changes.x - heading.x)).toBeLessThanOrEqual(1)
    await openSections(page)
    await expect(page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Settings', exact: true })).toHaveAttribute('aria-current', 'page')
    await scan(page)
  })
})
