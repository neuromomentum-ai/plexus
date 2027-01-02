import { expect, test, type Page } from '@playwright/test'
import { saveOf, typesUnread } from './canvas'
import { ARRANGER, VIEWER } from './demo'
import { panelGroupOf, panelOf, scan, sidewaysOfPanel, WIDTHS } from './page'
import { storedTextOf, typeInto } from './values'
import { listOf } from './values-both'

// The four settings a node's panel draws as rows, on the `values` project's own demo
// (workbench/database/seeders/DemoSeeder.php): the flow `rated`, whose tool node `look` calls `look_up` (it names `topic`
// and `language`) and holds a third argument, `extra`; whose output `reply` has data; and whose condition `route` keeps
// its `cases` as a keyed map, `first` comparing the whole number `stars` with the text "5". And the record trigger of
// `paid-order-thanks`, with two conditions. The tests run in order: the first saves version 2 of `rated` without
// `extra`, and the cases are moved and saved on it.

const STARS = 'nodes.rate.structured.stars'

type Stored = { id: string; config: Record<string, unknown> }

const isRatedSaveUrl = (url: string): boolean => /\/plexus\/api\/flows\/rated\/versions$/.test(url)

test.describe.configure({ mode: 'serial' })

/** The newest version of `rated`: its number and its id. */
async function newest(page: Page): Promise<{ id: number; number: number }> {
  const read = (await (await page.request.get('/plexus/api/flows/rated/versions')).json()) as { versions: { id: number; number: number }[] }

  return read.versions.reduce((one, other) => (other.number > one.number ? other : one))
}

/** The nodes a version of `rated` stores, by id. */
async function storedNodes(page: Page, id: number): Promise<Record<string, Stored['config']>> {
  const read = (await (await page.request.get(`/plexus/api/versions/${id}`)).json()) as { version: { graph: { nodes: Stored[] } } }

  return Object.fromEntries(read.version.graph.nodes.map((node) => [node.id, node.config]))
}

/** Opens a flow's version and chooses the card of `id`, once the page knows who reads it. */
async function opened(page: Page, path: string, id: string): Promise<void> {
  await page.goto(path)
  // Under 768 px the nodes are a list, and no drawing.
  await expect(page.locator('button[data-row]').first().or(page.locator('.vue-flow__node').first())).toBeVisible()
  await expect(typesUnread(page)).toHaveCount(0)
  await chosen(page, id)
}

/** Chooses a card on the drawing fitted to the view, or its row where the nodes are a list (under 768 px). */
async function chosen(page: Page, id: string): Promise<void> {
  const row = page.locator(`button[data-row="${id}"]`)

  if (await row.isVisible()) {
    await row.click()
  } else {
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
    await page.locator(`.vue-flow__node[data-id="${id}"]`).getByText(id, { exact: true }).click()
  }

  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

// Fails without: an argument the tool names written into the stored map as a placeholder, and the fault of one it does not.
test('an argument is filled with a piece and saved as the placeholder; an argument the tool does not name holds the save until it is removed', async ({ page }) => {
  const from = await newest(page)
  expect(from.number).toBe(1)
  // The condition's and the output's panels opened and left first: what they show is not written.
  await opened(page, '/plexus/flows/rated/versions/1', 'route')
  await chosen(page, 'reply')
  await chosen(page, 'look')
  const argumentsOf = panelGroupOf(page, 'Arguments')
  const language = argumentsOf.getByRole('textbox', { name: 'language', exact: true })

  await expect(argumentsOf.getByRole('alert').filter({ hasText: 'look_up takes no argument named extra' })).toBeVisible()
  await typeInto(language, '')
  await page.keyboard.type('{{')
  await listOf(page).getByRole('option', { name: /^text/ }).first().click()
  expect(await storedTextOf(language)).toBe('{{ input.text }}')
  await expect(language.locator('.cm-piece')).toHaveCount(1)

  // Held while `extra` stands: a press sends nothing.
  let sent = 0
  page.on('request', (request) => request.method() === 'POST' && isRatedSaveUrl(request.url()) && sent++)
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  // Playwright waits for an `aria-disabled` button to be enabled: a reader's click is made anyway.
  await saveOf(page).click({ force: true })
  await page.waitForTimeout(500)
  expect(sent).toBe(0)

  await argumentsOf.getByRole('button', { name: 'Remove extra', exact: true }).click()
  await expect(argumentsOf.getByRole('alert')).toHaveCount(0)
  await expect(saveOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  const saved = page.waitForResponse((response) => response.request().method() === 'POST' && isRatedSaveUrl(response.url()))
  await saveOf(page).click()
  expect((await saved).status()).toBe(201)

  const now = await newest(page)
  expect(now.number).toBe(2)
  const nodes = await storedNodes(page, now.id)
  expect(nodes.look).toEqual({ tool: 'look_up', arguments: { language: '{{ input.text }}', topic: '{{ input.text }}' } })
  // Opened and left, the keyed map is the map it was, its "5" a text, and the data the map it was.
  expect(nodes.reply).toEqual({ text: '{{ nodes.sort.text }}', data: { stars: '{{ nodes.rate.structured.stars }}' } })
  expect(nodes.route).toEqual({ cases: { first: { port: 'five', path: STARS, equals: '5' }, later: { port: 'one', path: STARS, equals: 1 } } })
})

// Fails without: a row added to an output's data, with a name and a text with values of its own.
test("an output's data gains a row with a name and a value", async ({ page }) => {
  await opened(page, '/plexus/flows/rated/versions/1', 'reply')
  const data = panelGroupOf(page, 'Data')
  await expect(data.getByRole('group')).toHaveCount(1)
  await expect(data.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('stars')

  await data.getByRole('button', { name: 'Add a value', exact: true }).click()
  await expect(data.getByRole('group')).toHaveCount(2)
  await data.getByRole('textbox', { name: 'Name', exact: true }).nth(1).fill('mood')
  await expect(data.getByRole('group', { name: 'mood', exact: true })).toBeVisible()
  await expect(page.getByText(/^Edited, not saved\./)).toBeVisible()
})

// Fails without: the keyed map drawn as rows in its order, and written as a list in the new order once a case is moved.
test('the keyed cases are rows; one moved up is saved as a list in the new order, the text "5" still a text', async ({ page }) => {
  const from = await newest(page)
  await opened(page, `/plexus/flows/rated/versions/${from.number}`, 'route')
  const cases = panelGroupOf(page, 'Cases')
  const legends = cases.locator('fieldset > legend')
  await expect(legends).toHaveText(['five', 'one'])
  await expect(cases.getByRole('textbox', { name: 'What it is compared with', exact: true }).first()).toHaveValue('5')
  await expect(cases.getByText('rate › structured › stars is a whole number, and is never equal to a text.', { exact: true })).toBeVisible()

  await cases.getByRole('button', { name: 'Move up one', exact: true }).click()
  await expect(legends).toHaveText(['one', 'five'])
  const saved = page.waitForResponse((response) => response.request().method() === 'POST' && isRatedSaveUrl(response.url()))
  await saveOf(page).click()
  expect((await saved).status()).toBe(201)

  const nodes = await storedNodes(page, (await newest(page)).id)
  expect(nodes.route).toEqual({ cases: [{ port: 'one', path: STARS, equals: 1 }, { port: 'five', path: STARS, equals: '5' }] })
})

// Fails without: each type a tool names filled by its control, saved as a text or an entry, and drawn the same once opened again.
test('a tool step is given an argument of every type, saved and opened again', async ({ page }) => {
  const from = await newest(page)
  await opened(page, `/plexus/flows/rated/versions/${from.number}`, 'look')
  await panelOf(page).getByRole('combobox', { name: 'Tool', exact: true }).selectOption('find_orders')
  const given = panelGroupOf(page, 'Arguments')

  // What another tool was given stays until it is removed.
  for (const name of ['topic', 'language']) {
    await given.getByRole('button', { name: `Remove ${name}`, exact: true }).click()
  }

  await typeInto(given.getByRole('textbox', { name: 'customer', exact: true }), 'Jonas')
  await given.getByRole('combobox', { name: /^status / }).selectOption('paid')
  await given.getByRole('textbox', { name: /^limit / }).fill('5')
  await given.getByRole('combobox', { name: /^gift / }).selectOption('true')
  await given.locator('[id$="--field-tags-add-value"]').click()
  await given.locator('[id*="--field-tags"]').getByRole('textbox').first().fill('late')
  await typeInto(given.getByRole('group', { name: /^placed / }).getByRole('textbox', { name: 'from', exact: true }), '2026-01-01')

  const saved = page.waitForResponse((response) => response.request().method() === 'POST' && isRatedSaveUrl(response.url()))
  await saveOf(page).click()
  expect((await saved).status()).toBe(201)

  const now = await newest(page)
  const written = { customer: 'Jonas', status: 'paid', limit: '5', gift: 'true', tags: { value: ['late'] }, placed: { fields: { from: '2026-01-01' } } }
  expect((await storedNodes(page, now.id)).look).toEqual({ tool: 'find_orders', arguments: written })

  await opened(page, `/plexus/flows/rated/versions/${now.number}`, 'look')
  await expect(given.getByRole('combobox', { name: /^status / })).toHaveValue('paid')
  await expect(given.getByRole('textbox', { name: /^limit / })).toHaveValue('5')
  await expect(given.getByRole('combobox', { name: /^gift / })).toHaveValue('true')
  await expect(given.locator('[id*="--field-tags"]').getByRole('textbox').first()).toHaveValue('late')
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
})

// Fails without: a condition of a record trigger made by choosing its field and how it is compared, with nothing typed.
test("a record trigger's condition is added by choices alone", async ({ page }) => {
  await opened(page, '/plexus/flows/paid-order-thanks/versions/1', 'trigger')
  const conditions = panelGroupOf(page, 'Conditions')
  await expect(conditions.getByRole('combobox', { name: 'Field', exact: true })).toHaveCount(2)

  await conditions.getByRole('button', { name: 'Add a condition', exact: true }).click()
  const field = conditions.getByRole('combobox', { name: 'Field', exact: true }).nth(2)
  await field.selectOption('total')
  await conditions.getByRole('combobox', { name: 'How it is compared', exact: true }).nth(2).selectOption('changed')

  await expect(conditions.locator('fieldset > legend')).toHaveText(['status', 'status', 'total'])
  await expect(conditions.locator('fieldset').nth(2).getByRole('textbox')).toHaveCount(0)
  await expect(page.getByText(/^Edited, not saved\./)).toBeVisible()
})

for (const width of WIDTHS) {
  // Fails without: an argument of every type kept within the panel, and its controls named and in contrast.
  test(`at ${width} px an argument of every type does not scroll sideways and passes the axe check`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 })
    await opened(page, `/plexus/flows/rated/versions/${(await newest(page)).number}`, 'look')
    await expect(panelGroupOf(page, 'Arguments').getByRole('combobox', { name: /^gift / })).toBeVisible()
    expect(await sidewaysOfPanel(page)).toEqual({ panel: 0, page: 0 })
    await scan(page, 'aside')
    await panelGroupOf(page, 'Arguments').screenshot({ path: `test-results/rows/typed-${width}.png`, animations: 'disabled' })
  })

  // Fails without: the rows of the four kept within the panel, and their controls named and in contrast.
  test(`at ${width} px the four row forms do not scroll sideways and pass the axe check`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 })
    const path = `/plexus/flows/rated/versions/1`

    for (const [id, group] of [['look', 'Arguments'], ['reply', 'Data'], ['route', 'Cases']] as const) {
      await opened(page, path, id)
      await expect(panelGroupOf(page, group)).toBeVisible()
      expect(await sidewaysOfPanel(page)).toEqual({ panel: 0, page: 0 })
      await scan(page, 'aside')
      await panelOf(page).screenshot({ path: `test-results/rows/${id}-${width}.png`, animations: 'disabled' })
    }

    await opened(page, '/plexus/flows/paid-order-thanks/versions/1', 'trigger')
    await expect(panelGroupOf(page, 'Conditions')).toBeVisible()
    expect(await sidewaysOfPanel(page)).toEqual({ panel: 0, page: 0 })
    await scan(page, 'aside')
    await panelOf(page).screenshot({ path: `test-results/rows/trigger-${width}.png`, animations: 'disabled' })
  })
}

// Fails without: the read-only panel drawing the four as rows of words with their pieces to one who may view, and as stored to one who may arrange.
test("a stored version's panel shows the four with nothing to press: as rows of words with pieces to one who may view, as stored to one who may arrange", async ({ browser }) => {
  const four = [
    ['/plexus/flows/rated/versions/1', 'look', 'Arguments', 1, '"topic": "{{ input.text }}"'],
    ['/plexus/flows/rated/versions/1', 'reply', 'Data', 1, '"stars": "{{ nodes.rate.structured.stars }}"'],
    ['/plexus/flows/rated/versions/1', 'route', 'Cases', 2, `"path": "${STARS}"`],
    ['/plexus/flows/paid-order-thanks/versions/1', 'trigger', 'Conditions', 0, '"field": "status"'],
  ] as const

  for (const headers of [VIEWER, ARRANGER]) {
    const context = await browser.newContext({ extraHTTPHeaders: headers, viewport: { width: 1600, height: 1000 } })
    const page = await context.newPage()

    for (const [path, id, name, count, stored] of four) {
      await page.goto(path)
      await expect(page.locator('.vue-flow__node').first()).toBeVisible()
      await chosen(page, id)
      const settings = panelOf(page).getByRole('definition')
      await expect(settings.first()).toBeVisible()
      await expect(settings.locator('button, input, select, textarea, [contenteditable="true"]')).toHaveCount(0)

      if (headers === VIEWER) {
        const shown = panelOf(page).getByLabel(name, { exact: true })
        await expect(shown).toBeVisible()
        await expect(shown.locator('.cm-piece')).toHaveCount(count)
      } else {
        // One who may arrange reads no registry: the setting is its stored text.
        await expect(settings.filter({ hasText: stored })).toHaveCount(1)
        await expect(panelOf(page).locator('.cm-piece')).toHaveCount(0)
      }
    }

    await context.close()
  }
})
