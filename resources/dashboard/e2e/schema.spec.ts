import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page, type Request } from '@playwright/test'

// The agent's structured answer as a list of properties, against the demo's seeded flow `editable`
// (workbench/database/seeders/DemoSeeder.php): its agent `answer` asks for `kind`, a text that is `answer` or `decline`,
// and `text`, a text, both required, in that order. The demo has no login: it allows editing. Its `route` reads
// `structured.kind` and its `answered` reads `structured.text`, and a draft that reads a property the answer does not
// have is not saved: a test that saves renames and removes only properties it added.
//
// No test here stores a version: other tests of the suite count `editable`'s versions, and editing.spec.ts saves one
// while these run, so no test here names the number the next save would make. The test of what a save carries sends it
// and answers it here, in the browser: the request is read, and nothing reaches the server.
const PATH = '/plexus/flows/editable/versions/1'
const SEEDED = {
  type: 'object',
  properties: { kind: { type: 'string', enum: ['answer', 'decline'] }, text: { type: 'string' } },
  required: ['kind', 'text'],
}
const UNSENDABLE = 'A field holds what cannot be sent: mend it to save.'

test.use({ viewport: { width: 1920, height: 1080 } })

const panelOf = (page: Page) => page.getByRole('complementary')
const listOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Structured answer', exact: true })
const propertyOf = (page: Page, name: string) => listOf(page).getByRole('group', { name, exact: true })
const jsonOf = (page: Page) => panelOf(page).getByRole('textbox', { name: 'Structured answer', exact: true })
const toJson = (page: Page) => panelOf(page).getByRole('button', { name: 'Edit as JSON', exact: true })
const toList = (page: Page) => panelOf(page).getByRole('button', { name: 'Edit as a list', exact: true })
const saveOf = (page: Page) => page.getByRole('button', { name: /^Save as version \d+$/ })
const isCheck = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/graphs\/check$/.test(request.url())
const isSave = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/editable\/versions$/.test(request.url())

/** The agent's structured answer in what a request sent. */
const outputIn = (request: Request): unknown =>
  (request.postDataJSON() as { graph: { nodes: { id: string; config: { output?: unknown } }[] } }).graph.nodes.find((node) => node.id === 'answer')!.config.output

/** Opens `editable` and chooses the agent's card. */
async function opened(page: Page): Promise<void> {
  await page.goto(PATH)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
}

/** Every request that is not a GET, from now on. */
function writesOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => request.method() !== 'GET' && sent.push(request))

  return sent
}

/** What an axe scan finds against WCAG 2.1 A and AA; as the suite's other scans do. */
async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

test('the list shows kind and then text, each as stored; opening the node edits nothing and sends nothing', async ({ page }) => {
  const sent = writesOf(page)
  await opened(page)

  await expect(listOf(page).getByRole('group')).toHaveCount(2)
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text'])

  const kind = propertyOf(page, 'kind')
  await expect(kind.getByLabel('Name', { exact: true })).toHaveValue('kind')
  await expect(kind.getByLabel('Type', { exact: true }).locator('option:checked')).toHaveText('Text')
  await expect(kind.getByLabel('Required', { exact: true })).toBeChecked()
  await expect(kind.getByLabel('One of', { exact: true })).toHaveValue('answer\ndecline')
  await expect(kind.getByRole('button', { name: 'Move up kind', exact: true })).toHaveAttribute('aria-disabled', 'true')
  await expect(kind.getByRole('button', { name: 'Move down kind', exact: true })).not.toHaveAttribute('aria-disabled', 'true')

  const text = propertyOf(page, 'text')
  await expect(text.getByLabel('Name', { exact: true })).toHaveValue('text')
  await expect(text.getByLabel('One of', { exact: true })).toHaveValue('')
  await expect(text.getByRole('button', { name: 'Move down text', exact: true })).toHaveAttribute('aria-disabled', 'true')
  await expect(listOf(page).getByText('The model is asked for the required properties in this order; the others follow by name.', { exact: true })).toBeVisible()

  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  // Nothing is sent, so there is no state to wait on: the wait goes past the check's delay (CHECK_DELAY in
  // graph/check.ts, 400 ms after the last edit) with room for the request to start, so a check this sent would be seen.
  await page.waitForTimeout(700)
  expect(sent).toEqual([])
  await scan(page)
})

test('a property added, renamed, made optional, moved and removed: the check is sent it, and so is the save', async ({ page }) => {
  const checks: Request[] = []
  page.on('request', (request) => isCheck(request) && checks.push(request))
  // The save is answered here: nothing is stored, and the request is what is read.
  await page.route('**/plexus/api/flows/editable/versions', (route) => (route.request().method() === 'POST' ? route.abort() : route.fallback()))
  await opened(page)

  // Added: a required text with no name, after the required ones; its name field has the focus, and it holds the rest back.
  await listOf(page).getByRole('button', { name: 'Add a property', exact: true }).click()
  const added = propertyOf(page, 'New property')
  await expect(added.getByLabel('Name', { exact: true })).toBeFocused()
  await expect(listOf(page).getByRole('alert')).toHaveText('A property needs a name.')
  await expect(added.getByLabel('Name', { exact: true })).toHaveAttribute('aria-invalid', 'true')
  await page.keyboard.type('lang')
  await expect(listOf(page).getByRole('alert')).toHaveCount(0)
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text', 'lang'])

  await listOf(page).getByRole('button', { name: 'Add a property', exact: true }).click()
  await page.keyboard.type('tone')
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text', 'lang', 'tone'])

  // Renamed.
  await propertyOf(page, 'tone').getByLabel('Name', { exact: true }).fill('mood')
  // Made optional: it goes among the others, by name.
  await propertyOf(page, 'text').getByLabel('Required', { exact: true }).uncheck()
  await expect(propertyOf(page, 'text').getByLabel('Required', { exact: true })).toBeFocused()
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'lang', 'mood', 'text'])
  // Moved: the focus stays on the button, with the property.
  await propertyOf(page, 'mood').getByRole('button', { name: 'Move up mood', exact: true }).click()
  await propertyOf(page, 'mood').getByRole('button', { name: 'Move up mood', exact: true }).click()
  await expect(listOf(page).locator('legend')).toHaveText(['mood', 'kind', 'lang', 'text'])
  await expect(propertyOf(page, 'mood').getByRole('button', { name: 'Move up mood', exact: true })).toBeFocused()
  // Removed: the focus goes to Add a property.
  await propertyOf(page, 'lang').getByRole('button', { name: 'Remove lang', exact: true }).click()
  await expect(listOf(page).locator('legend')).toHaveText(['mood', 'kind', 'text'])
  await expect(listOf(page).getByRole('button', { name: 'Add a property', exact: true })).toBeFocused()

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

test('Edit as JSON shows the same structure, and Edit as a list comes back to it; focus follows the switch', async ({ page }) => {
  const sent = writesOf(page)
  await opened(page)

  await toJson(page).click()
  await expect(jsonOf(page)).toBeVisible()
  expect(JSON.parse(await jsonOf(page).inputValue())).toEqual(SEEDED)
  await expect(toList(page)).toBeFocused()
  await expect(listOf(page)).toHaveCount(0)

  await toList(page).click()
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text'])
  await expect(toJson(page)).toBeFocused()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  // Nothing is sent, so there is no state to wait on: the wait goes past the check's delay (CHECK_DELAY in
  // graph/check.ts, 400 ms after the last edit) with room for the request to start, so a check this sent would be seen.
  await page.waitForTimeout(700)
  expect(sent).toEqual([])
})

test('an edit in the list keeps what the list does not show, and the required order with the new name in the old one\'s place', async ({ page }) => {
  const checks: Request[] = []
  page.on('request', (request) => isCheck(request) && checks.push(request))
  await opened(page)
  await toJson(page).click()

  const shape = {
    type: 'object',
    properties: {
      kind: { type: 'string', enum: ['a', 'b'] },
      lang: { type: 'string', enum: ['en', 'lt'] },
      text: { type: 'string' },
      subject: { type: 'string' },
    },
    required: ['kind', 'lang', 'text', 'subject'],
    additionalProperties: false,
  }
  await jsonOf(page).fill(JSON.stringify(shape))
  await toList(page).click()
  await expect(listOf(page).locator('legend')).toHaveText(['kind', 'lang', 'text', 'subject'])
  await expect(listOf(page).getByText('Also holds additionalProperties, kept as it is: edit as JSON to change it.', { exact: true })).toBeVisible()

  await propertyOf(page, 'lang').getByLabel('Name', { exact: true }).fill('language')

  const renamed = (request: Request) => {
    const output = outputIn(request) as { properties?: Record<string, unknown> }

    return output.properties !== undefined && Object.hasOwn(output.properties, 'language')
  }
  await expect.poll(() => checks.some(renamed)).toBe(true)
  const output = outputIn(checks.filter(renamed).at(-1)!) as { required: string[]; additionalProperties?: unknown; properties: Record<string, unknown> }
  expect(output.additionalProperties).toBe(false)
  expect(output.required).toEqual(['kind', 'language', 'text', 'subject'])
  expect(Object.keys(output.properties).sort()).toEqual(['kind', 'language', 'subject', 'text'])
})

test('a name two properties share holds the save back, and the switch to JSON with it', async ({ page }) => {
  await opened(page)

  await propertyOf(page, 'text').getByLabel('Name', { exact: true }).fill('kind')
  await expect(listOf(page).getByRole('alert')).toHaveText('Two properties are named kind.')
  for (const name of await listOf(page).getByLabel('Name', { exact: true }).all()) {
    await expect(name).toHaveAttribute('aria-invalid', 'true')
  }
  await expect(page.getByText(UNSENDABLE, { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(toJson(page)).toHaveAttribute('aria-disabled', 'true')
  await toJson(page).click({ force: true })
  await expect(jsonOf(page)).toHaveCount(0)

  // Named apart again, it may be sent.
  await listOf(page).getByLabel('Name', { exact: true }).last().fill('text')
  await expect(listOf(page).getByRole('alert')).toHaveCount(0)
  await expect(page.getByText(UNSENDABLE)).toHaveCount(0)
  await expect(toJson(page)).not.toHaveAttribute('aria-disabled', 'true')
})

test('a structure with a nested object, set as JSON, stays JSON with its reason, also when the node is opened again', async ({ page }) => {
  await opened(page)
  await toJson(page).click()

  const nested = { type: 'object', properties: { kind: { type: 'object', properties: { label: { type: 'string' } } } }, required: ['kind'] }
  await jsonOf(page).fill(JSON.stringify(nested, null, 2))
  const reason = 'This structure holds what the list cannot show (the property kind holds properties), so it is edited as JSON.'
  await expect(panelOf(page).getByText(reason, { exact: true })).toBeVisible()
  await expect(toList(page)).toHaveCount(0)

  // Another node, then the agent again: the form is drawn anew from the edited settings.
  await page.locator('.vue-flow__node[data-id="route"]').click()
  await expect(panelOf(page).getByRole('heading', { name: 'route', level: 2 })).toBeVisible()
  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(jsonOf(page)).toBeVisible()
  expect(JSON.parse(await jsonOf(page).inputValue())).toEqual(nested)
  await expect(panelOf(page).getByText(reason, { exact: true })).toBeVisible()
  await expect(toList(page)).toHaveCount(0)
  await expect(listOf(page)).toHaveCount(0)
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 800 } })

  test('the list of properties does not scroll sideways, and is scanned', async ({ page }) => {
    await page.goto(PATH)
    await page.getByRole('button', { name: /^answer / }).click()
    await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
    await expect(listOf(page).locator('legend')).toHaveText(['kind', 'text'])
    await listOf(page).getByRole('button', { name: 'Add a property', exact: true }).click()
    await page.keyboard.type('a_property_with_a_long_name_that_has_no_space_to_break_at')

    await expect(listOf(page).locator('legend')).toHaveCount(3)
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})
