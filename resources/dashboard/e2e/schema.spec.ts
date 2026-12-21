import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page, type Request, type Route } from '@playwright/test'
import { storedTextOf } from './values'

// The agent's structured answer as rows, against the demo's seeded flow `editable` (workbench/database/seeders/DemoSeeder.php):
// its agent `answer` asks for `kind`, a text that is `answer` or `decline`, and `text`, a text, both required, in that order.
// The demo has no login: it allows editing. Its `route` reads `structured.kind` and its `answered` reads `structured.text`,
// and a draft that reads a name the answer does not hold is not saved: a test that saves renames and removes only fields it
// added.
//
// No test here stores a version: other tests of the suite count `editable`'s versions, and editing.spec.ts saves one while
// these run, so no test here names the number the next save would make. The test of what a save carries sends it and
// answers it here, in the browser: the request is read, and nothing reaches the server. A node opened again is drawn from
// the draft the page holds, which is what a version saved from it would hold.
//
// The pictures of each state at 375 and 1280 px are kept in test-results/schema/ (ignored by git).
const PATH = '/plexus/flows/editable/versions/1'
const DIR = 'test-results/schema'
const WIDTHS = [375, 768, 1280, 1920, 2560]
const PICTURED = [375, 1280]
const UNSENDABLE = 'A field holds what cannot be sent: mend it to save.'
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

test.use({ viewport: { width: 1920, height: 1080 } })

const panelOf = (page: Page) => page.getByRole('complementary')
const listOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Structured answer', exact: true })
/** A field of the first level by its name. */
const fieldOf = (page: Page, name: string) => listOf(page).getByRole('group', { name, exact: true }).first()
const saveOf = (page: Page) => page.getByRole('button', { name: /^Save as version \d+$/ })
const isCheck = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/graphs\/check$/.test(request.url())
const isSave = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/editable\/versions$/.test(request.url())

type Schema = Record<string, unknown>

/** What a request carried for the config of the node `id`. */
const configIn = (request: Request, id: string): Record<string, unknown> =>
  (request.postDataJSON() as { graph: { nodes: { id: string; config: Record<string, unknown> }[] } }).graph.nodes.find((node) => node.id === id)!.config

/** The agent's structured answer in what a request sent. */
const outputIn = (request: Request): unknown => configIn(request, 'answer').output

/** Opens `editable` and chooses the agent's card. */
async function opened(page: Page): Promise<void> {
  await page.goto(PATH)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await choose(page, 'answer')
}

async function choose(page: Page, id: string): Promise<void> {
  await page.locator(`.vue-flow__node[data-id="${id}"]`).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Every save is answered here, so that nothing is stored; the checks and the saves are what the page sent. */
async function unstored(page: Page, slug = 'editable'): Promise<{ checks: Request[] }> {
  const checks: Request[] = []
  page.on('request', (request) => isCheck(request) && checks.push(request))
  await page.route(`**/plexus/api/flows/${slug}/versions`, (route) => (route.request().method() === 'POST' ? route.abort() : route.fallback()))

  return { checks }
}

/** Every request that is not a GET, from now on. */
function writesOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => request.method() !== 'GET' && sent.push(request))

  return sent
}

/** Every read of the version gives the node `id` this config beside its own: what the rows cannot draw. */
async function storedWith(page: Page, id: string, more: Record<string, unknown>): Promise<void> {
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route: Route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { version: { graph: { nodes: { id: string; config: Record<string, unknown> }[] } } }
    const node = body.version.graph.nodes.find((one) => one.id === id)!
    node.config = { ...node.config, ...more }
    await route.fulfill({ response, json: body })
  })
}

/** What an axe scan finds against WCAG 2.1 A and AA; as the suite's other scans do. */
async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/**
 * The state shown at each of the five widths: no sideways scroll of the page or of the panel, and no finding of axe; at
 * 375 and 1280 px a picture of it too. Back at 1920 px after.
 */
async function atEveryWidth(page: Page, state: string): Promise<void> {
  for (const width of WIDTHS) {
    await page.setViewportSize({ width, height: 1400 })
    await expect
      .poll(() => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${state} at ${width} px`)
      .toBeLessThanOrEqual(0)
    await expect
      .poll(() => panelOf(page).evaluate((panel) => panel.scrollWidth - panel.clientWidth), `the panel of ${state} at ${width} px`)
      .toBeLessThanOrEqual(0)
    await scan(page)
    if (PICTURED.includes(width)) {
      await page.screenshot({ path: `${DIR}/${state}-${width}.png`, animations: 'disabled', caret: 'hide', fullPage: true })
    }
  }
  await page.setViewportSize({ width: 1920, height: 1080 })
}

/** A new field named `name` at the end of a level: the level's own Add button pressed, the name typed. */
async function addField(page: Page, add: string, name: string): Promise<void> {
  await panelOf(page).getByRole('button', { name: add, exact: true }).click()
  await page.keyboard.type(name)
}

// Fails without: the rows drawing a stored answer as fields, with One of as rows and neither folded part drawn on a field that holds none.
test('the rows show kind and then text, each as stored; opening the node edits nothing and sends nothing', async ({ page }) => {
  const sent = writesOf(page)
  await opened(page)

  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text'])
  await expect(panelOf(page).getByText('What the model must answer, as named fields. A condition and a text after this node can read each of them.', { exact: true })).toBeVisible()

  const kind = fieldOf(page, 'kind')
  await expect(kind.getByLabel('Name', { exact: true })).toHaveValue('kind')
  await expect(kind.getByLabel('Type', { exact: true }).locator('option:checked')).toHaveText('Text')
  await expect(kind.getByLabel('Required', { exact: true })).toBeChecked()
  await expect(kind.getByText('One of', { exact: true })).toBeVisible()
  await expect(kind.getByLabel('One of, value 1', { exact: true })).toHaveValue('answer')
  await expect(kind.getByLabel('One of, value 2', { exact: true })).toHaveValue('decline')
  await expect(kind.getByRole('button', { name: 'Move up kind', exact: true })).toHaveAttribute('aria-disabled', 'true')
  await expect(kind.getByRole('button', { name: 'Move down kind', exact: true })).not.toHaveAttribute('aria-disabled', 'true')

  // A field that holds no values and no sentence draws neither, and offers both.
  const text = fieldOf(page, 'text')
  await expect(text.getByLabel('Name', { exact: true })).toHaveValue('text')
  await expect(text.getByText('One of', { exact: true })).toHaveCount(0)
  await expect(text.getByText('What it is', { exact: true })).toHaveCount(0)
  await expect(text.getByRole('button', { name: 'Add values text', exact: true })).toBeVisible()
  await expect(text.getByRole('button', { name: 'Add what it is text', exact: true })).toBeVisible()
  await expect(text.getByRole('button', { name: 'Move down text', exact: true })).toHaveAttribute('aria-disabled', 'true')
  await expect(listOf(page).getByText('The model is asked for the required fields in this order; the others follow by name.', { exact: true })).toBeVisible()
  await expect(panelOf(page).getByRole('button', { name: 'Paste a schema', exact: true })).toBeVisible()

  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  // Nothing is sent, so there is no state to wait on: the wait goes past the check's delay (CHECK_DELAY in
  // graph/check.ts, 400 ms after the last edit) with room for the request to start, so a check this sent would be seen.
  await page.waitForTimeout(700)
  expect(sent).toEqual([])
  await expect(page.getByRole('button', { name: /^Edit as/ })).toHaveCount(0)
  await atEveryWidth(page, 'rows-seeded')
})

// Fails without: the answer sent to the check and the save as the rows hold it, in the order asked.
test('a field added, renamed, made optional, moved and removed: the check is sent it, and so is the save', async ({ page }) => {
  const { checks } = await unstored(page)
  await opened(page)

  // Added: a required text with no name, after the required ones; its name box has the focus, and it holds the rest back.
  await panelOf(page).getByRole('button', { name: 'Add a field', exact: true }).click()
  const added = fieldOf(page, 'New field')
  await expect(added.getByLabel('Name', { exact: true })).toBeFocused()
  await expect(listOf(page).getByText('A field needs a name.', { exact: true })).toBeVisible()
  await expect(added.getByLabel('Name', { exact: true })).toHaveAttribute('aria-invalid', 'true')
  await page.keyboard.type('lang')
  await expect(listOf(page).getByText('A field needs a name.', { exact: true })).toHaveCount(0)
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text', 'lang'])

  await addField(page, 'Add a field', 'tone')
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text', 'lang', 'tone'])

  // Renamed.
  await fieldOf(page, 'tone').getByLabel('Name', { exact: true }).fill('mood')
  // Made optional: it goes among the others, by name.
  await fieldOf(page, 'text').getByLabel('Required', { exact: true }).uncheck()
  await expect(fieldOf(page, 'text').getByLabel('Required', { exact: true })).toBeFocused()
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'lang', 'mood', 'text'])
  // Moved: the focus stays on the button, with the field.
  await fieldOf(page, 'mood').getByRole('button', { name: 'Move up mood', exact: true }).click()
  await fieldOf(page, 'mood').getByRole('button', { name: 'Move up mood', exact: true }).click()
  await expect(listOf(page).locator('legend')).toHaveText(['mood', 'kind', 'lang', 'text'])
  await expect(fieldOf(page, 'mood').getByRole('button', { name: 'Move up mood', exact: true })).toBeFocused()
  // Removed: the focus goes to Add a field.
  await fieldOf(page, 'lang').getByRole('button', { name: 'Remove lang', exact: true }).click()
  await expect(listOf(page).locator('legend')).toHaveText(['mood', 'kind', 'text'])
  await expect(panelOf(page).getByRole('button', { name: 'Add a field', exact: true })).toBeFocused()

  const expected = {
    type: 'object',
    properties: { kind: { type: 'string', enum: ['answer', 'decline'] }, mood: { type: 'string' }, text: { type: 'string' } },
    required: ['mood', 'kind'],
  }
  await expect.poll(() => (checks.length === 0 ? null : outputIn(checks.at(-1)!))).toEqual(expected)
  await expect(saveOf(page)).not.toHaveAttribute('aria-disabled', 'true')

  const saved = page.waitForRequest(isSave)
  await saveOf(page).click()
  expect(outputIn(await saved)).toEqual(expected)
})

// Fails without: a name two fields share holding the save back.
test('a name two fields share holds the save back, and naming them apart sets it free', async ({ page }) => {
  await opened(page)

  await fieldOf(page, 'text').getByLabel('Name', { exact: true }).fill('kind')
  await expect(listOf(page).getByText('Two fields are named kind.', { exact: true }).first()).toBeVisible()
  await expect(listOf(page).locator('input[aria-invalid="true"]').first()).toBeVisible()
  await expect(page.getByText(UNSENDABLE, { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')

  await listOf(page).getByLabel('Name', { exact: true }).last().fill('text')
  await expect(listOf(page).getByText('Two fields are named kind.', { exact: true })).toHaveCount(0)
  await expect(page.getByText(UNSENDABLE)).toHaveCount(0)
})

// Fails without: a group, a list of groups and a value inside them reaching the save and a later node's list of values.
test('a group with two fields and a list of groups under it is saved, read back, and its inner value is chosen in a later node', async ({ page }) => {
  const { checks } = await unstored(page)
  await opened(page)

  await panelOf(page).getByRole('button', { name: 'Add a field', exact: true }).click()
  await page.keyboard.type('en')
  await fieldOf(page, 'en').getByLabel('Type', { exact: true }).selectOption('group')
  // A group with no field waits.
  await expect(listOf(page).getByText('en is a group and needs a field.', { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')

  const en = fieldOf(page, 'en')
  await en.getByRole('button', { name: 'Add a field to en', exact: true }).click()
  await page.keyboard.type('title')
  await en.getByRole('button', { name: 'Add a field to en', exact: true }).click()
  await page.keyboard.type('links')
  await en.getByRole('group', { name: 'links', exact: true }).getByLabel('Type', { exact: true }).selectOption('group[]')
  await en.getByRole('button', { name: 'Add a field to links', exact: true }).click()
  await page.keyboard.type('href')
  await expect(en.locator('legend')).toHaveText(['en', 'title', 'links', 'href'])
  await expect(listOf(page).getByText('is a group and needs a field.')).toHaveCount(0)

  const expected = {
    type: 'object',
    properties: {
      en: {
        type: 'object',
        properties: { links: { type: 'array', items: { type: 'object', properties: { href: { type: 'string' } }, required: ['href'] } }, title: { type: 'string' } },
        required: ['title', 'links'],
      },
      kind: { type: 'string', enum: ['answer', 'decline'] },
      text: { type: 'string' },
    },
    required: ['kind', 'text', 'en'],
  }
  // The group's required fields stand before the others in the order asked; the rest follow by name.
  await expect.poll(() => (checks.length === 0 ? null : outputIn(checks.at(-1)!))).toEqual(expected)
  await expect(saveOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  await atEveryWidth(page, 'rows-group')

  const saved = page.waitForRequest(isSave)
  await saveOf(page).click()
  expect(outputIn(await saved)).toEqual(expected)

  // Read back: another node, then the agent again; the node is drawn anew from the draft the page holds.
  await choose(page, 'route')
  await choose(page, 'answer')
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text', 'en', 'title', 'links', 'href'])
  await expect(fieldOf(page, 'en').getByLabel('Type', { exact: true }).first().locator('option:checked')).toHaveText('Group of fields')

  // A later node chooses a value inside the group.
  await choose(page, 'answered')
  const text = panelOf(page).getByLabel('Text', { exact: true })
  await text.focus()
  await text.press('ControlOrMeta+a')
  await text.press('Delete')
  await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
  await page.getByRole('listbox', { name: 'answer, an agent' }).getByRole('option', { name: /^structured › en › title/ }).click()
  expect(await storedTextOf(text)).toBe('{{ nodes.answer.structured.en.title }}')
})

// Fails without: a number's One of read as numbers, a text in it holding the save back, and the two folded buttons opening their parts.
test('a number takes values through Add values, a sentence through Add what it is, and a value that is no number holds the save back', async ({ page }) => {
  const { checks } = await unstored(page)
  await opened(page)

  await addField(page, 'Add a field', 'fit')
  const fit = fieldOf(page, 'fit')
  await fit.getByLabel('Type', { exact: true }).selectOption('number')
  await expect(fit.getByText('One of', { exact: true })).toHaveCount(0)
  await fit.getByRole('button', { name: 'Add values fit', exact: true }).click()
  await expect(fit.getByText('One of', { exact: true })).toBeVisible()
  await expect(fit.getByLabel('One of, value 1', { exact: true })).toBeFocused()
  await expect(fit.getByText('With none, any number.', { exact: true })).toBeVisible()
  await page.keyboard.type('0.5')
  await expect(fit.getByRole('button', { name: 'Add values fit', exact: true })).toHaveCount(0)

  await fit.getByRole('button', { name: 'Add what it is fit', exact: true }).click()
  await expect(fit.getByLabel('What it is', { exact: true })).toBeFocused()
  await page.keyboard.type('How well it fits, from 0 to 1.')

  await expect
    .poll(() => (checks.length === 0 ? null : (outputIn(checks.at(-1)!) as { properties: Record<string, unknown> }).properties.fit))
    .toEqual({ type: 'number', enum: [0.5], description: 'How well it fits, from 0 to 1.' })

  // A text in a number's One of is said, and nothing is sent while it stands.
  const before = checks.length
  await fit.getByLabel('One of, value 1', { exact: true }).fill('abc')
  await expect(fit.getByText('This is not a number.', { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  await atEveryWidth(page, 'rows-number-values')
  expect(checks.length).toBe(before)

  // On a whole number, 1.5 is none.
  await fit.getByLabel('One of, value 1', { exact: true }).fill('2')
  await fit.getByLabel('Type', { exact: true }).selectOption('integer')
  await fit.getByLabel('One of, value 1', { exact: true }).fill('1.5')
  await expect(fit.getByText('This is not a whole number.', { exact: true })).toBeVisible()
  await fit.getByLabel('One of, value 1', { exact: true }).fill('2')
  await expect(fit.getByText('This is not a whole number.', { exact: true })).toHaveCount(0)
  await expect(saveOf(page)).not.toHaveAttribute('aria-disabled', 'true')
})

// Fails without: a text of a trigger's input taking values through Add values and keeping them when the node is opened again.
test("a trigger's text of the input takes values through Add values, and keeps them when the node is opened again", async ({ page }) => {
  const { checks } = await unstored(page, 'order-note')
  await page.goto('/plexus/flows/order-note/versions/1')
  await expect(page.locator('.vue-flow__node')).not.toHaveCount(0)
  await choose(page, 'start')

  await panelOf(page).getByRole('button', { name: 'Add a field', exact: true }).click()
  await page.keyboard.type('note')
  const note = panelOf(page).getByRole('group', { name: 'note', exact: true })
  await expect(note.getByText('One of', { exact: true })).toHaveCount(0)
  await note.getByRole('button', { name: 'Add values note', exact: true }).click()
  await expect(note.getByLabel('One of, value 1', { exact: true })).toBeFocused()
  await page.keyboard.type('brief')
  await note.getByRole('button', { name: 'Add a value', exact: true }).click()
  await page.keyboard.type('long')

  const sent = (request: Request) => (configIn(request, 'start').input as { name: string; one_of?: string[] }[]).find((one) => one.name === 'note')
  await expect.poll(() => (checks.length === 0 ? null : sent(checks.at(-1)!))).toMatchObject({ name: 'note', type: 'string', one_of: ['brief', 'long'] })

  // Opened again from the draft the page holds, it still has the values.
  await choose(page, 'done')
  await choose(page, 'start')
  await expect(note.getByLabel('One of, value 1', { exact: true })).toHaveValue('brief')
  await expect(note.getByLabel('One of, value 2', { exact: true })).toHaveValue('long')
  await atEveryWidth(page, 'input-values')
})

// Fails without: a pasted schema read into the rows, its extra key listed and removable, and one with anyOf refused whole.
test('a schema pasted is read into the rows, its extra key is listed and removed; one with anyOf is refused whole', async ({ page }) => {
  const { checks } = await unstored(page)
  await opened(page)
  const dialog = page.getByRole('dialog')

  await panelOf(page).getByRole('button', { name: 'Paste a schema', exact: true }).click()
  await expect(dialog.getByRole('heading', { name: 'Paste a schema', level: 2 })).toBeVisible()
  await expect(dialog.getByText('A JSON Schema, as', { exact: false })).toBeVisible()
  await atEveryWidth(page, 'paste-open')

  // Refused: not JSON, then anyOf; the dialog stays, and the rows are as they were.
  await dialog.getByRole('textbox').fill('not json')
  await dialog.getByRole('button', { name: 'Read it into the list', exact: true }).click()
  await expect(dialog.getByText('This is not valid JSON.', { exact: true })).toBeVisible()
  await dialog.getByRole('textbox').fill(JSON.stringify({ type: 'object', properties: { when: { anyOf: [{ type: 'string' }, { type: 'null' }] } } }))
  await dialog.getByRole('button', { name: 'Read it into the list', exact: true }).click()
  await expect(dialog.getByText('The list cannot hold this: the property when holds anyOf. Nothing was changed.', { exact: true })).toBeVisible()
  await atEveryWidth(page, 'paste-refused')
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text'])

  // Read: it takes the place of the rows, and what the rows do not draw is listed.
  const pasted = { type: 'object', additionalProperties: false, properties: { topic: { type: 'string', enum: ['a', 'b'] }, score: { type: 'integer' } }, required: ['topic'] }
  await panelOf(page).getByRole('button', { name: 'Paste a schema', exact: true }).click()
  await dialog.getByRole('textbox').fill(JSON.stringify(pasted))
  await dialog.getByRole('button', { name: 'Read it into the list', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await expect(listOf(page).locator('legend')).toHaveText(['topic', 'score'])
  const also = panelOf(page).getByRole('group', { name: 'Also stored in this answer', exact: true })
  await expect(also.locator('code', { hasText: 'additionalProperties' })).toBeVisible()
  await expect.poll(() => (checks.length === 0 ? null : outputIn(checks.at(-1)!))).toEqual(pasted)
  await atEveryWidth(page, 'paste-read')

  await also.getByRole('button', { name: 'Remove additionalProperties', exact: true }).click()
  await expect(also).toHaveCount(0)
  await expect.poll(() => (checks.length === 0 ? null : (outputIn(checks.at(-1)!) as Schema).additionalProperties)).toBeUndefined()
})

// Fails without: an answer the rows cannot draw shown as stored with its reason and started again with rows.
test('an answer the rows cannot draw is shown as stored with its reason, also after the node is opened again, and starts with rows on request', async ({ page }) => {
  const nested = { type: 'object', properties: { when: { anyOf: [{ type: 'string' }, { type: 'null' }] } }, required: ['when'] }
  await storedWith(page, 'answer', { output: nested })
  await opened(page)
  const reason = 'Rows cannot draw this setting as it is stored. The property when holds anyOf.'

  await expect(panelOf(page).getByText(reason, { exact: true })).toBeVisible()
  await expect(panelOf(page).getByRole('button', { name: 'Add a field', exact: true })).toHaveCount(0)
  await atEveryWidth(page, 'rows-as-stored')

  // Another node, then the agent again: the form is drawn anew.
  await choose(page, 'route')
  await choose(page, 'answer')
  await expect(panelOf(page).getByText(reason, { exact: true })).toBeVisible()
  await expect(panelOf(page).getByRole('button', { name: 'Start with rows', exact: true })).toBeVisible()

  await panelOf(page).getByRole('button', { name: 'Start with rows', exact: true }).click()
  await expect(listOf(page)).toBeVisible()
  await expect(panelOf(page).getByText('No structured answer: the model answers in text.', { exact: true })).toBeVisible()
})

// Fails without: a stored version's answer reading back into the rows it was saved from, with nothing sent.
test('an answer pasted into an agent of a flow of its own is stored, and the stored version reads back into the same rows, untouched', async ({ page }, info) => {
  const slug = `answer-${info.workerIndex}-${Date.now().toString(36)}`
  const answer = {
    type: 'object',
    properties: {
      fit: { type: 'number', enum: [0.5, 2] },
      notes: { type: 'object', properties: { text: { type: 'string', description: 'What it says.' } } },
      tags: { type: 'array', items: { type: 'string' } },
    },
    required: ['fit'],
  }
  await page.goto('/plexus/flows')
  await page.getByRole('button', { name: 'New flow', exact: true }).click()
  const made = page.getByRole('dialog', { name: 'New flow', exact: true })
  await made.getByLabel('Name', { exact: true }).fill('An answer of its own')
  await made.getByLabel('Slug', { exact: true }).fill(slug)
  await made.getByRole('button', { name: 'Make the flow', exact: true }).click()
  await expect(page.locator('.vue-flow__node')).toHaveCount(1)

  await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'Agent', exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: 'agent', level: 2 })).toBeVisible()
  await panelOf(page).getByLabel('Instructions', { exact: true }).fill('Answer in the fields asked.')
  await panelOf(page).getByRole('button', { name: 'Paste a schema', exact: true }).click()
  await page.getByRole('dialog').getByRole('textbox').fill(JSON.stringify(answer))
  await page.getByRole('dialog').getByRole('button', { name: 'Read it into the list', exact: true }).click()
  await expect(listOf(page).locator('legend')).toHaveText(['fit', 'notes', 'text', 'tags'])
  await choose(page, 'start')
  await panelOf(page).getByLabel('out leads to', { exact: true }).selectOption('agent')

  const saved = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith(`/plexus/api/flows/${slug}/versions`))
  await expect(saveOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  await saveOf(page).click()
  expect((await saved).status()).toBe(201)
  await expect(page.getByRole('heading', { name: /, version 2$/, level: 1 })).toBeVisible()

  // The server's copy holds the answer as pasted, and the page reads it into the same rows without sending anything.
  const stored = (await (await page.request.get(`/plexus/api/flows/${slug}/versions`)).json()) as { versions: { id: number; number: number }[] }
  const version = (await (await page.request.get(`/plexus/api/versions/${stored.versions.find((one) => one.number === 2)!.id}`)).json()) as {
    version: { graph: { nodes: { id: string; config: Record<string, unknown> }[] } }
  }
  expect(version.version.graph.nodes.find((node) => node.id === 'agent')!.config.output).toEqual(answer)

  await page.goto(`/plexus/flows/${slug}/versions/2`)
  await expect(page.locator('.vue-flow__node')).toHaveCount(2)
  const sent = writesOf(page)
  await choose(page, 'agent')
  await expect(listOf(page).locator('legend')).toHaveText(['fit', 'notes', 'text', 'tags'])
  await expect(fieldOf(page, 'fit').getByLabel('One of, value 1', { exact: true })).toHaveValue('0.5')
  await expect(fieldOf(page, 'fit').getByLabel('One of, value 2', { exact: true })).toHaveValue('2')
  await page.waitForTimeout(700)
  expect(sent).toEqual([])
})

test.describe("a stored version's panel", () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: a stored version's panel saying each field by its path, its type in words and required, with the keys the rows do not draw.
  test('says each field by its path, its type in words and required, then the keys the rows do not draw', async ({ page }) => {
    await storedWith(page, 'answer', {
      output: {
        type: 'object',
        additionalProperties: false,
        properties: {
          items: { type: 'array', items: { type: 'object', properties: { link: { type: 'string' }, en: { type: 'object', properties: { title: { type: 'string' } }, required: ['title'] } }, required: ['link', 'en'] } },
          kind: { type: 'string', enum: ['answer', 'decline'], description: 'Whether it answers.' },
        },
        required: ['items'],
      },
    })
    await page.goto(PATH)
    await choose(page, 'answer')

    await expect(panelOf(page).getByRole('button', { name: /^Edit as/ })).toHaveCount(0)
    await expect(panelOf(page).getByRole('button', { name: 'Add a field', exact: true })).toHaveCount(0)
    for (const [path, words] of [
      ['items', 'items List of groups, required'],
      ['items › link', 'items › link Text, required'],
      ['items › en', 'items › en Group of fields, required'],
      ['items › en › title', 'items › en › title Text, required'],
      ['kind', 'kind Text, one of answer, declineWhether it answers.'],
    ] as const) {
      await expect(panelOf(page).locator('li').filter({ has: page.locator('code', { hasText: new RegExp(`^${path}$`) }) })).toHaveText(words)
    }
    await expect(panelOf(page).getByRole('group', { name: 'Also stored in this answer', exact: true }).locator('code', { hasText: 'additionalProperties' })).toBeVisible()
    await atEveryWidth(page, 'stored-version')
  })
})
