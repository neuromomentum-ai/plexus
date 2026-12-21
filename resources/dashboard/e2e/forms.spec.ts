import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type Page, type Route } from '@playwright/test'

// A node's panel walked as a person walks it, on the seeded flows `editable`, `reviewed` and `paused`, and the models
// of Settings (PLEXUS_DEMO_FORMS gives demo-agent a highest temperature). It saves and adds models: project `forms`.
// Each state a journey reaches is drawn at five widths: the page never scrolls sideways, and axe finds nothing.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const WIDTHS = [375, 768, 1280, 1920, 2560]

test.use({ viewport: { width: 1920, height: 1080 } })

type Config = Record<string, unknown>
interface GraphOf {
  nodes: { id: string; type: string; config: Config }[]
  edges: { from: string; port: string; to: string }[]
}

const panelOf = (page: Page) => page.getByRole('complementary')
const typesOf = (page: Page) => page.getByRole('region', { name: 'Node types' })
const fieldOf = (page: Page, label: string) => panelOf(page).getByLabel(label, { exact: true })
const leadsTo = (page: Page, port: string) => panelOf(page).getByLabel(`${port} leads to`, { exact: true })
const alsoOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Also stored in this node', exact: true })
const problemsOf = (page: Page) => page.getByRole('list', { name: 'Problems of the graph' })
const saveOf = (page: Page) => page.getByRole('button', { name: /^Save as version \d+$/ })
const labelsOf = (page: Page) => panelOf(page).getByLabel('Label', { exact: true })

/** The box of a class's label that holds `name`. */
async function labelHolding(page: Page, name: string) {
  const at = await labelsOf(page).evaluateAll((inputs, wanted) => inputs.findIndex((input) => (input as HTMLInputElement).value === wanted), name)
  expect(at, `a label holds ${name}`).toBeGreaterThanOrEqual(0)

  return labelsOf(page).nth(at)
}

async function overflow(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map((violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`)

  expect(lines, lines.join('\n')).toEqual([])
}

/** The state shown, at each of the five widths: no sideways scroll of the page, and no finding of axe. Back at 1920 px after. */
async function atEveryWidth(page: Page, state: string): Promise<void> {
  for (const width of WIDTHS) {
    await page.setViewportSize({ width, height: 1080 })
    await expect.poll(() => overflow(page), `${state} at ${width} px`).toBeLessThanOrEqual(0)
    await scan(page)
  }
  await page.setViewportSize({ width: 1920, height: 1080 })
}

/** Opens a version of a flow, once the list of node types holds its types (until then one who may edit reads as one who may only arrange). */
async function opened(page: Page, slug: string, number = 1): Promise<void> {
  await page.goto(`/plexus/flows/${slug}/versions/${number}`)
  await expect(page.locator('.vue-flow__node').first()).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)
}

/** Chooses a node by its card, the whole graph fitted in view first. */
async function choose(page: Page, id: string): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
  await page.locator(`.vue-flow__node[data-id="${id}"]`).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Adds a node of a type from the list of types; it is chosen. */
async function added(page: Page, words: string, id: string): Promise<void> {
  await typesOf(page).getByRole('button', { name: words, exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Saves the edits as a new version and gives its number. */
async function saved(page: Page): Promise<number> {
  const button = saveOf(page)
  await expect(button).not.toHaveAttribute('aria-disabled', 'true')
  const number = Number((await button.textContent())!.replace(/\D/g, ''))
  const made = page.waitForResponse((response) => response.request().method() === 'POST' && /\/plexus\/api\/flows\/[^/]+\/versions$/.test(response.url()))
  await button.click()
  expect((await made).status()).toBe(201)
  await expect(page.getByRole('heading', { name: new RegExp(`, version ${number}$`), level: 1 })).toBeVisible()

  return number
}

/** The graph of a version as the API gives it. */
async function graphOf(request: APIRequestContext, slug: string, number: number): Promise<GraphOf> {
  const list = (await (await request.get(`/plexus/api/flows/${slug}/versions`)).json()) as { versions: { id: number; number: number }[] }
  const found = list.versions.find((one) => one.number === number)!

  return ((await (await request.get(`/plexus/api/versions/${found.id}`)).json()) as { version: { graph: GraphOf } }).version.graph
}

const configOf = (graph: GraphOf, id: string): Config => graph.nodes.find((node) => node.id === id)!.config

/** The config of the node `guard` in the body of a check or a save; null where it holds none. */
const guardIn = (body: unknown): Config | null => (body as { graph: GraphOf }).graph.nodes.find((node) => node.id === 'guard')?.config ?? null

/** Every read of a version gives the node `id` this config beside its own: what the dashboard can no longer type. */
async function storedWith(page: Page, id: string, more: Config): Promise<void> {
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route: Route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { version: { graph: GraphOf } }
    const node = body.version.graph.nodes.find((one) => one.id === id)!
    node.config = { ...node.config, ...more }
    await route.fulfill({ response, json: body })
  })
}

test.describe('classes on the canvas', () => {
  // Fails without: the classes drawn as rows by ClassesField, a label of the routing class renamed taking its edge.
  test('a class added, its edges set, a label renamed with its edge following, saved and read back; a label removed leaves its edge and the server says so', async ({ page }) => {
    await opened(page, 'editable')
    await choose(page, 'start')
    await added(page, 'Classify', 'classify')

    await panelOf(page).getByRole('button', { name: 'Add a class', exact: true }).click()
    await expect(fieldOf(page, 'Name')).toBeFocused()
    await fieldOf(page, 'Name').fill('topic')
    const labels = labelsOf(page)
    const meanings = panelOf(page).getByLabel('It means', { exact: true })
    await labels.nth(0).fill('refund')
    await meanings.nth(0).fill('Asks for money back.')
    await labels.nth(1).fill('billing')
    await meanings.nth(1).fill('Asks about a bill.')
    await fieldOf(page, 'Instructions').fill('Sort the message.')
    await expect(panelOf(page).getByText('topic, its only class.', { exact: true })).toBeVisible()
    await atEveryWidth(page, "a classify node's classes")

    await leadsTo(page, 'refund').selectOption('answer')
    await leadsTo(page, 'billing').selectOption('answer')
    await choose(page, 'start')
    await leadsTo(page, 'out').selectOption('classify')
    await choose(page, 'classify')

    // The labels are drawn in the order of their names once the form is drawn again: each is found by what it holds.
    await (await labelHolding(page, 'billing')).fill('bills')
    await expect(leadsTo(page, 'bills')).toHaveValue('answer')
    await expect(leadsTo(page, 'billing')).toHaveCount(0)

    const number = await saved(page)
    const graph = await graphOf(page.request, 'editable', number)
    expect(configOf(graph, 'classify').classes).toEqual({ topic: { labels: { refund: 'Asks for money back.', bills: 'Asks about a bill.' } } })
    expect(graph.edges.filter((edge) => edge.from === 'classify').map((edge) => edge.port).sort()).toEqual(['bills', 'refund'])

    await choose(page, 'classify')
    const at = await labelsOf(page).evaluateAll((inputs, name) => inputs.findIndex((input) => (input as HTMLInputElement).value === name), 'bills')
    await panelOf(page).getByRole('button', { name: `Remove label ${at + 1} of class 1`, exact: true }).click()
    await expect(problemsOf(page).getByText('connection classify.bills -> answer: node classify has no port bills', { exact: true })).toBeVisible()
  })

  // Fails without: the route taken out with the class it names (NodeForm's setClasses()), so the only class left routes.
  test('the routing class removed: the route goes with it, the class left routes, and the edges leave by its labels, saved and read back', async ({ page }) => {
    await opened(page, 'editable')
    await choose(page, 'start')
    await added(page, 'Classify', 'classify')
    const names = panelOf(page).getByLabel('Name', { exact: true })
    const meanings = panelOf(page).getByLabel('It means', { exact: true })
    const add = panelOf(page).getByRole('button', { name: 'Add a class', exact: true })

    await add.click()
    await names.nth(0).fill('topic')
    await labelsOf(page).nth(0).fill('refund')
    await meanings.nth(0).fill('Asks for money back.')
    await labelsOf(page).nth(1).fill('billing')
    await meanings.nth(1).fill('Asks about a bill.')
    await add.click()
    await names.nth(1).fill('mood')
    await labelsOf(page).nth(2).fill('refund')
    await meanings.nth(2).fill('Wants it undone.')
    await labelsOf(page).nth(3).fill('billing')
    await meanings.nth(3).fill('Wants it explained.')
    await fieldOf(page, 'Instructions').fill('Sort the message.')
    await fieldOf(page, 'Leaves by the labels of').selectOption('topic')
    await leadsTo(page, 'refund').selectOption('answer')
    await leadsTo(page, 'billing').selectOption('answer')
    await choose(page, 'start')
    await leadsTo(page, 'out').selectOption('classify')
    await choose(page, 'classify')

    const at = await names.evaluateAll((inputs) => inputs.findIndex((input) => (input as HTMLInputElement).value === 'topic'))
    await panelOf(page).getByRole('button', { name: `Remove class ${at + 1}`, exact: true }).click()
    await expect(panelOf(page).getByText('mood, its only class.', { exact: true })).toBeVisible()
    await expect(leadsTo(page, 'refund')).toHaveValue('answer')
    await expect(leadsTo(page, 'billing')).toHaveValue('answer')

    const number = await saved(page)
    const graph = await graphOf(page.request, 'editable', number)
    expect(configOf(graph, 'classify').classes).toEqual({ mood: { labels: { refund: 'Wants it undone.', billing: 'Wants it explained.' } } })
    expect(configOf(graph, 'classify')).not.toHaveProperty('route')
    expect(graph.edges.filter((edge) => edge.from === 'classify').map((edge) => `${edge.port} -> ${edge.to}`).sort()).toEqual(['billing -> answer', 'refund -> answer'])
  })
})

test.describe("the model's block", () => {
  // Fails without: providerFor() setting the provider of the model chosen, and the temperature written by ModelSettings.
  test('a model chosen sets its provider, a temperature typed for claude-haiku-4-5 is saved and read back', async ({ page }) => {
    await opened(page, 'editable')
    await choose(page, 'answer')
    await expect(fieldOf(page, 'Temperature')).toHaveCount(0)

    await fieldOf(page, 'Model').selectOption('claude-haiku-4-5')
    await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')
    await fieldOf(page, 'Temperature').fill('0.7')
    await atEveryWidth(page, "the model's block with a model chosen")

    const number = await saved(page)
    expect(configOf(await graphOf(page.request, 'editable', number), 'answer')).toMatchObject({ model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 0.7 })
  })

  // Fails without: the field off beside a thinking that is on (ModelSettings' `off`), and on again once the thinking is removed.
  test('thinking on puts the Temperature field off with its sentence and the number readable; removed, the field is on', async ({ page }) => {
    await storedWith(page, 'answer', { model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } })
    await opened(page, 'editable')
    await choose(page, 'answer')

    const temperature = fieldOf(page, 'Temperature')
    await expect(temperature).toHaveValue('0.7')
    await expect(temperature).toHaveAttribute('readonly', '')
    await expect(panelOf(page).getByText('With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.', { exact: true })).toBeVisible()
    await atEveryWidth(page, "the model's block with thinking on")

    await alsoOf(page).getByRole('button', { name: 'Remove options › thinking', exact: true }).click()
    await expect(temperature).not.toHaveAttribute('readonly', '')
    await expect(temperature).toHaveValue('0.7')
  })

  // Fails without: the provider that followed a model given back by an Undo with the model, and following again on the same choice.
  test('after a model change whose provider followed, an Undo and the same model chosen again end with its provider', async ({ page }) => {
    await opened(page, 'editable')
    await choose(page, 'answer')
    await fieldOf(page, 'Model').selectOption('claude-haiku-4-5')
    await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')

    await page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true }).click()
    await expect(fieldOf(page, 'Model')).toHaveValue('')
    await expect(fieldOf(page, 'Provider')).toHaveValue('')
    await fieldOf(page, 'Model').selectOption('claude-haiku-4-5')
    await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')
  })

  test.describe('a model of another provider', () => {
    const OPENAI = 'e2e-forms-openai'

    test.beforeAll(async ({ browser }) => {
      const page = await browser.newPage()
      await page.goto('/plexus/settings')
      await page.getByRole('button', { name: 'Add a model', exact: true }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByRole('textbox', { name: 'Model id', exact: true }).fill(OPENAI)
      await dialog.getByRole('combobox', { name: 'Provider', exact: true }).selectOption('openai')
      await dialog.getByRole('button', { name: 'Add the model', exact: true }).click()
      await expect(dialog).toBeHidden()
      await page.close()
    })

    /** A model chosen whose provider follows it, then the provider's default: the provider stays, and the form remembers it followed. */
    async function followedThenDefault(page: Page): Promise<void> {
      await opened(page, 'editable')
      await choose(page, 'answer')
      await fieldOf(page, 'Model').selectOption('claude-haiku-4-5')
      await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')
      await fieldOf(page, 'Model').selectOption('')
      await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')
    }

    // Fails without: the memory of a followed provider made anew when another node is opened (Canvas.vue's panelHolder).
    test('after another node is opened and the node again, a model of another provider leaves the provider as it is', async ({ page }) => {
      await followedThenDefault(page)
      await choose(page, 'start')
      await choose(page, 'answer')

      await fieldOf(page, 'Model').selectOption(OPENAI)
      await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')
    })

    // Fails without: the memory of a followed provider kept while the panel stays open, through an Undo's redraw of the form.
    test('in one open panel, after an Undo, the model of another provider chosen again sets its provider', async ({ page }) => {
      await followedThenDefault(page)
      await fieldOf(page, 'Model').selectOption(OPENAI)
      await expect(fieldOf(page, 'Provider')).toHaveValue('openai')

      await page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true }).click()
      await expect(fieldOf(page, 'Model')).toHaveValue('')
      await expect(fieldOf(page, 'Provider')).toHaveValue('anthropic')
      await fieldOf(page, 'Model').selectOption(OPENAI)
      await expect(fieldOf(page, 'Provider')).toHaveValue('openai')
    })
  })
})

test.describe('a guard', () => {
  // Fails without: GuardOptions drawing the rows of OptionRows for a guard that says no fields.
  test('a guard nobody described asks each option as a kind; a kind changed empties the value and the row stays', async ({ page }) => {
    await opened(page, 'editable')
    await choose(page, 'answer')
    await added(page, 'Guard', 'guard')
    await fieldOf(page, 'Guard').selectOption('house_rule')

    const options = panelOf(page).getByRole('group', { name: 'Options of house_rule', exact: true })
    await expect(options.getByText('words', { exact: true })).toBeVisible()
    const kind = options.getByLabel('Asked as', { exact: true }).first()
    await expect(kind.locator('option')).toHaveText(['Text', 'Number', 'Yes or no', 'List of texts'])
    await expect(kind).toHaveValue('Text')
    await options.getByLabel('Value', { exact: true }).first().fill('no')
    await atEveryWidth(page, 'a guard nobody described')

    await kind.selectOption('Number')
    await expect(options.getByText('words', { exact: true })).toBeVisible()
    await expect(options.getByLabel('Value', { exact: true }).first()).toHaveValue('')
    await kind.selectOption('List of texts')
    await expect(options.getByRole('button', { name: 'Add a text', exact: true })).toBeVisible()
  })

  // Fails without: an emptied option taken out of the config, and the check's refusal said under that option's box (refusalsOf()).
  test('withhold with its fallback typed, then emptied: after the check answers, the refusal stands under the Fallback box and in the problems, and the server refuses the save', async ({ page }) => {
    await opened(page, 'editable')
    await choose(page, 'answer')
    await added(page, 'Guard', 'guard')
    await fieldOf(page, 'Guard').selectOption('withhold')
    await fieldOf(page, 'Pattern').fill('/secret/')
    const fallback = fieldOf(page, 'Fallback')
    await fallback.fill('Held back.')
    const checked = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/plexus/api/graphs/check') && guardIn(request.postDataJSON())?.fallback !== 'Held back.')
    await fallback.fill('')
    const refusal = 'the withhold guard needs the option fallback'
    const sent = (await checked).postDataJSON() as { graph: GraphOf; from: unknown }

    // The form holds nothing for the emptied box: the key is gone from what it sends.
    expect(guardIn(sent)).toEqual({ use: 'withhold', pattern: '/secret/' })
    await expect(problemsOf(page).getByRole('button', { name: `guard: ${refusal}`, exact: true })).toBeVisible()
    await expect(fallback).toHaveAttribute('aria-invalid', 'true')
    const described = (await fallback.getAttribute('aria-describedby')) ?? ''
    const said = await page.evaluate((ids) => ids.split(' ').map((id) => document.getElementById(id)?.textContent ?? '').join(' '), described)
    expect(said).toContain(refusal)
    await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
    await atEveryWidth(page, 'a guard with fields and an emptied required option after the check')

    const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
    const save = await page.request.post('/plexus/api/flows/editable/versions', { data: { graph: sent.graph, from: sent.from, note: null }, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token } })
    expect(save.status()).toBe(422)
    expect(await save.text()).toContain(refusal)
  })
})

test.describe('waits', () => {
  // Fails without: DurationField writing a number and a unit as the server reads them.
  test("an approval's limit in days and a delay's wait in minutes, each saved as a number and a unit", async ({ page }) => {
    await opened(page, 'reviewed')
    await choose(page, 'review')
    await expect(fieldOf(page, 'Limit, unit').locator('option')).toHaveText(['hours', 'days'])
    await fieldOf(page, 'Limit').fill('2')
    await fieldOf(page, 'Limit, unit').selectOption('day')
    await atEveryWidth(page, "an approval's limit")
    const review = await saved(page)
    expect(configOf(await graphOf(page.request, 'reviewed', review), 'review').limit).toBe('2 days')

    await opened(page, 'paused')
    await choose(page, 'wait')
    await expect(fieldOf(page, 'Wait for')).toHaveValue('2')
    await expect(fieldOf(page, 'Wait for, unit').locator('option')).toHaveText(['minutes', 'hours', 'days'])
    await fieldOf(page, 'Wait for').fill('30')
    await fieldOf(page, 'Wait for, unit').selectOption('minute')
    const wait = await saved(page)
    expect(configOf(await graphOf(page.request, 'paused', wait), 'wait').for).toBe('30 minutes')
  })
})

test.describe('Also stored in this node', () => {
  const LONG = 'x'.repeat(5000)

  // Fails without: AlsoStored listing a key no field draws, and its Remove taking it out with the focus kept in the list.
  test('a stored temperature with no model says why it is not sent; a key removed, the focus after each Remove; a long value does not widen the panel', async ({ page }) => {
    await storedWith(page, 'answer', { temperature: 0.7, note: LONG, tag: 'kept' })
    await opened(page, 'editable')
    await choose(page, 'answer')
    const also = alsoOf(page)

    await expect(also.getByText('No model is chosen, so it is not sent.', { exact: true })).toBeVisible()
    await expect(also.getByRole('listitem').filter({ has: page.getByText('note', { exact: true }) })).toBeVisible()
    await atEveryWidth(page, 'Also stored in this node with its sorts')

    await also.getByRole('button', { name: 'Remove note', exact: true }).click()
    await expect(also.getByRole('listitem').filter({ has: page.getByText('note', { exact: true }) })).toHaveCount(0)
    await expect(also.getByRole('button', { name: 'Remove tag', exact: true })).toBeFocused()
    await also.getByRole('button', { name: 'Remove tag', exact: true }).click()
    await expect(also.getByRole('button', { name: 'Remove temperature', exact: true })).toBeFocused()
    await also.getByRole('button', { name: 'Remove temperature', exact: true }).click()
    await expect(alsoOf(page)).toHaveCount(0)
    await expect(panelOf(page).locator(':focus')).toHaveCount(1)
  })
})

test.describe("a stored version's panel", () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: the reason a temperature is not sent said under its row in the panel of one who may only read.
  test('the note under a temperature beside thinking, as one who may only read', async ({ page }) => {
    await storedWith(page, 'answer', { model: 'claude-haiku-4-5', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } })
    await page.goto('/plexus/flows/editable/versions/1')
    await page.locator('.vue-flow__node[data-id="answer"]').click()
    await expect(panelOf(page).getByText('With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.', { exact: true })).toBeVisible()
    await atEveryWidth(page, "a stored version's panel of an agent")
  })

  // Fails without: the reason said under a text value and beside a value that is long JSON.
  test('the note under a temperature stored as text with no model, beside a long value, as one who may only read', async ({ page }) => {
    await storedWith(page, 'answer', { temperature: '0.7', note: { lines: Array.from({ length: 40 }, (_, at) => `Line ${at + 1} of a long value.`) } })
    await page.goto('/plexus/flows/editable/versions/1')
    await page.locator('.vue-flow__node[data-id="answer"]').click()
    await expect(panelOf(page).getByText('No model is chosen, so it is not sent.', { exact: true })).toBeVisible()
    await atEveryWidth(page, "a stored version's panel with a long value")
  })
})

test.describe('Settings', () => {
  const MODEL = 'e2e-forms-model'

  // Fails without: the highest temperature sent by AddModel.vue, shown in the models' table, and the taking-away sentence of a provider the SDK decides for.
  test('a model added with a highest temperature shows it; its provider changed to anthropic says the number is taken away, saved, and the changes say so', async ({ page }) => {
    await page.goto('/plexus/settings')
    await page.getByRole('button', { name: 'Add a model', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('textbox', { name: 'Model id', exact: true }).fill(MODEL)
    await dialog.getByRole('combobox', { name: 'Provider', exact: true }).selectOption('openai')
    await dialog.getByLabel('Highest temperature', { exact: true }).fill('1.5')
    await dialog.getByRole('button', { name: 'Add the model', exact: true }).click()
    await expect(dialog).toBeHidden()
    const row = page.getByRole('region', { name: 'Models', exact: true }).getByRole('row').filter({ has: page.getByText(MODEL, { exact: true }) })
    await expect(row.getByRole('cell').nth(5)).toHaveText('1.5')
    await atEveryWidth(page, "Settings' models table")

    await page.getByRole('button', { name: `Edit ${MODEL}`, exact: true }).click()
    await expect(dialog.getByLabel('Highest temperature', { exact: true })).toHaveValue('1.5')
    await dialog.getByRole('combobox', { name: 'Provider', exact: true }).selectOption('anthropic')
    await expect(dialog.getByText('The highest temperature set here, 1.5, is taken away when this is saved.', { exact: true })).toBeVisible()
    await scan(page)
    await dialog.getByRole('button', { name: /^Save/ }).click()
    await expect(dialog).toBeHidden()
    await expect(row.getByRole('cell').nth(5)).toHaveText('none')

    await page.getByRole('link', { name: 'Changes', exact: true }).click()
    const edited = page.getByRole('row').filter({ hasText: MODEL }).filter({ hasText: 'no highest temperature set here' })
    await expect(edited).toHaveCount(1)
    await expect(edited.getByRole('cell').nth(1)).toHaveText('provider openai, highest temperature 1.5')
    await expect(edited.getByRole('cell').nth(2)).toHaveText('provider anthropic, no highest temperature set here')
  })

  // Fails without: the dialog's box holding the number set here alone (temperature_here), and a save that changes nothing recording no change.
  test("a model config alone gives a highest temperature: the table says it, the dialog's box is empty, an untouched save records nothing, 0.7 typed sets it here", async ({ page }) => {
    const CONFIGURED = 'demo-agent'
    const changes = async (): Promise<string> => JSON.stringify(await (await page.request.get('/plexus/api/settings/changes')).json())
    const here = async (): Promise<unknown> =>
      ((await (await page.request.get('/plexus/api/settings')).json()) as { models: { model: string; temperature_here: unknown }[] }).models.find((one) => one.model === CONFIGURED)!.temperature_here
    const dialog = page.getByRole('dialog')
    const box = dialog.getByLabel('Highest temperature', { exact: true })
    const edit = async (): Promise<void> => {
      await page.getByRole('button', { name: `Edit ${CONFIGURED}`, exact: true }).click()
      await expect(dialog.getByRole('heading', { name: `Edit ${CONFIGURED}`, level: 2 })).toBeVisible()
    }

    await page.goto('/plexus/settings')
    const row = page.getByRole('region', { name: 'Models', exact: true }).getByRole('row').filter({ has: page.getByText(CONFIGURED, { exact: true }) })
    await expect(row.getByRole('cell').nth(5)).toHaveText('0.7')
    const before = await changes()

    await edit()
    await expect(box).toHaveValue('')
    await dialog.getByRole('button', { name: 'Save the model', exact: true }).click()
    await expect(dialog).toBeHidden()
    expect(await changes()).toBe(before)
    expect(await here()).toBeNull()

    await edit()
    await box.fill('0.7')
    await dialog.getByRole('button', { name: 'Save the model', exact: true }).click()
    await expect(dialog).toBeHidden()
    expect(await here()).toBe(0.7)
    expect(await changes()).not.toBe(before)
  })
})
