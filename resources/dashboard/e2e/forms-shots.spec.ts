import { expect, test, type Locator, type Page, type Route } from '@playwright/test'

// The pictures of the forms' states, from the seeded demo into test-results/forms/<state>-<width>.png at five widths.
// Not part of `make ui-e2e`: its project `forms-shots` exists only when FORMS_SHOTS is set (playwright.config.ts).
// It saves nothing: edits stay unsaved, a made answer gives what cannot be typed, and there are no animations or caret.
const DIR = 'test-results/forms'
const WIDTHS = [375, 768, 1280, 1920, 2560]
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

test.use({ viewport: { width: 1920, height: 1080 } })

type Config = Record<string, unknown>

const panelOf = (page: Page) => page.getByRole('complementary')
const typesOf = (page: Page) => page.getByRole('region', { name: 'Node types' })
const fieldOf = (page: Page, label: string) => panelOf(page).getByLabel(label, { exact: true })
const dialogOf = (page: Page) => page.getByRole('dialog')

/** The width from which the panel stands beside the canvas: from it, a picture is of the panel or the dialog alone. */
const WIDE = 1280

/**
 * The state shown at each width: the whole page under 1280 px; from it, `part` alone (the node's panel or the dialog),
 * scrolled so that `shown` stands at its top. Each is taken once the check has answered and a dialog's buttons are drawn.
 */
async function shoot(page: Page, state: string, part?: Locator, shown?: Locator): Promise<void> {
  for (const width of WIDTHS) {
    await page.setViewportSize({ width, height: 1080 })
    await expect(page.getByText('Checking…', { exact: true })).toHaveCount(0)
    if ((await dialogOf(page).count()) > 0) {
      await expect(dialogOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeVisible()
    }
    await page.waitForLoadState('networkidle')
    await expect(page.getByText('Checking…', { exact: true })).toHaveCount(0)
    if (part !== undefined && width >= WIDE) {
      await shown?.evaluate((element) => element.scrollIntoView({ block: 'start' }))
      await part.screenshot({ path: `${DIR}/${state}-${width}.png`, animations: 'disabled', caret: 'hide' })
    } else {
      await shown?.scrollIntoViewIfNeeded()
      await page.screenshot({ path: `${DIR}/${state}-${width}.png`, animations: 'disabled', caret: 'hide', fullPage: true })
    }
  }
  await page.setViewportSize({ width: 1920, height: 1080 })
}

/** A group of the panel by its name. */
const groupOf = (page: Page, name: string) => panelOf(page).getByRole('group', { name, exact: true })

async function opened(page: Page, slug: string): Promise<void> {
  await page.goto(`/plexus/flows/${slug}/versions/1`)
  await expect(page.locator('.vue-flow__node').first()).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)
}

async function choose(page: Page, id: string): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
  await page.locator(`.vue-flow__node[data-id="${id}"]`).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

async function added(page: Page, words: string, id: string): Promise<void> {
  await typesOf(page).getByRole('button', { name: words, exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Every read of a version gives the node `id` this config beside its own. */
async function storedWith(page: Page, id: string, more: Config): Promise<void> {
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route: Route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { version: { graph: { nodes: { id: string; config: Config }[] } } }
    const node = body.version.graph.nodes.find((one) => one.id === id)!
    node.config = { ...node.config, ...more }
    await route.fulfill({ response, json: body })
  })
}

const THINKING = { model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } }

test('classes', async ({ page }) => {
  await opened(page, 'editable')
  await choose(page, 'start')
  await added(page, 'Classify', 'classify')
  await panelOf(page).getByRole('button', { name: 'Add a class', exact: true }).click()
  await fieldOf(page, 'Name').fill('topic')
  await panelOf(page).getByLabel('Label', { exact: true }).nth(0).fill('refund')
  await panelOf(page).getByLabel('It means', { exact: true }).nth(0).fill('Asks for money back.')
  await panelOf(page).getByLabel('Label', { exact: true }).nth(1).fill('billing')
  await panelOf(page).getByLabel('It means', { exact: true }).nth(1).fill('Asks about a bill.')
  await expect(panelOf(page).getByText('topic, its only class.', { exact: true })).toBeVisible()
  await shoot(page, 'classes', panelOf(page), groupOf(page, 'Classes'))
})

test('model-chosen', async ({ page }) => {
  await opened(page, 'editable')
  await choose(page, 'answer')
  await fieldOf(page, 'Model').selectOption('claude-haiku-4-5')
  await fieldOf(page, 'Temperature').fill('0.7')
  await shoot(page, 'model-chosen', panelOf(page), fieldOf(page, 'Model'))
})

test('model-thinking-on', async ({ page }) => {
  await storedWith(page, 'answer', THINKING)
  await opened(page, 'editable')
  await choose(page, 'answer')
  await expect(panelOf(page).getByText('With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.', { exact: true })).toBeVisible()
  await shoot(page, 'model-thinking-on', panelOf(page), groupOf(page, 'Settings of claude-haiku-4-5'))
})

// The three sorts: a temperature the model takes none of, keys of the node, and a key of options no field names.
const STRAY = { model: 'claude-opus-5-5', provider: 'anthropic', temperature: 0.7, options: { foo: 1 }, note: 'x'.repeat(400), tag: 'kept' }
const STRAY_PATHS = ['temperature', 'note', 'tag', 'options › foo']

test('also-stored', async ({ page }) => {
  await storedWith(page, 'answer', STRAY)
  await opened(page, 'editable')
  await choose(page, 'answer')
  const also = panelOf(page).getByRole('group', { name: 'Also stored in this node', exact: true })
  for (const path of STRAY_PATHS) {
    await expect(also.getByRole('button', { name: `Remove ${path}`, exact: true })).toBeVisible()
  }
  await shoot(page, 'also-stored', panelOf(page), also)
})

// Every entry removed: the lines that say what was removed stand in the list's place, the focus on the last.
test('also-stored-after-last-remove', async ({ page }) => {
  await storedWith(page, 'answer', STRAY)
  await opened(page, 'editable')
  await choose(page, 'answer')
  const also = panelOf(page).getByRole('group', { name: 'Also stored in this node', exact: true })
  for (const path of STRAY_PATHS) {
    await also.getByRole('button', { name: `Remove ${path}`, exact: true }).click()
  }
  await expect(also).toHaveCount(0)
  await expect(panelOf(page).locator('p[tabindex="-1"]').last()).toBeFocused()
  await shoot(page, 'also-stored-after-last-remove', panelOf(page), panelOf(page).locator('p[tabindex="-1"]').first())
})

test('guard-refused-option', async ({ page }) => {
  await opened(page, 'editable')
  await choose(page, 'answer')
  await added(page, 'Guard', 'guard')
  await fieldOf(page, 'Guard').selectOption('withhold')
  await fieldOf(page, 'Pattern').fill('/secret/')
  await expect(panelOf(page).getByRole('group', { name: 'Options of withhold', exact: true }).getByText('the withhold guard needs the option fallback')).toBeVisible()
  await shoot(page, 'guard-refused-option', panelOf(page), fieldOf(page, 'Guard'))
})

test('guard-not-described', async ({ page }) => {
  await opened(page, 'editable')
  await choose(page, 'answer')
  await added(page, 'Guard', 'guard')
  await fieldOf(page, 'Guard').selectOption('house_rule')
  const options = panelOf(page).getByRole('group', { name: 'Options of house_rule', exact: true })
  await options.getByLabel('Value', { exact: true }).first().fill('no')
  await shoot(page, 'guard-not-described', panelOf(page), options)
})

test('approval-limit', async ({ page }) => {
  await opened(page, 'reviewed')
  await choose(page, 'review')
  await fieldOf(page, 'Limit').fill('2')
  await fieldOf(page, 'Limit, unit').selectOption('day')
  await shoot(page, 'approval-limit', panelOf(page), fieldOf(page, 'Limit'))
})

test.describe('as one who may only read', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('stored-agent-panel', async ({ page }) => {
    await storedWith(page, 'answer', THINKING)
    await page.goto('/plexus/flows/editable/versions/1')
    await page.locator('.vue-flow__node[data-id="answer"]').click()
    await expect(panelOf(page).getByText('With thinking on, claude-haiku-4-5 takes no temperature, so none is sent.', { exact: true })).toBeVisible()
    await shoot(page, 'stored-agent-panel', panelOf(page), panelOf(page).getByRole('heading', { name: 'Settings, as stored', level: 3 }))
  })
})

test.describe('Settings', () => {
  const MODEL = 'shots-model'

  async function settings(page: Page): Promise<void> {
    await page.goto('/plexus/settings')
    await expect(page.getByRole('region', { name: 'Models', exact: true })).toBeVisible()
  }

  test('settings-models', async ({ page }) => {
    await settings(page)
    await shoot(page, 'settings-models')
  })

  // The narrow list's line of a model that takes no temperature and that no node uses; the list is drawn under 1024 px.
  test('settings-narrow-line', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 1080 })
    await settings(page)
    const line = page.getByRole('listitem').filter({ hasText: 'Highest temperature none · no nodes' }).first()
    for (const width of [375, 768]) {
      await page.setViewportSize({ width, height: 1080 })
      await expect(line).toBeVisible()
      await line.screenshot({ path: `${DIR}/settings-narrow-line-${width}.png`, animations: 'disabled', caret: 'hide' })
    }
  })

  test('settings-dialog-field', async ({ page }) => {
    await settings(page)
    await page.getByRole('button', { name: 'Add a model', exact: true }).click()
    await dialogOf(page).getByRole('textbox', { name: 'Model id', exact: true }).fill(MODEL)
    await dialogOf(page).getByRole('combobox', { name: 'Provider', exact: true }).selectOption('openai')
    await dialogOf(page).getByLabel('Highest temperature', { exact: true }).fill('1.5')
    await shoot(page, 'settings-dialog-field', dialogOf(page))
  })

  test('settings-dialog-sdk', async ({ page }) => {
    await settings(page)
    await page.getByRole('button', { name: 'Add a model', exact: true }).click()
    await dialogOf(page).getByRole('textbox', { name: 'Model id', exact: true }).fill(MODEL)
    await dialogOf(page).getByRole('combobox', { name: 'Provider', exact: true }).selectOption('anthropic')
    await expect(dialogOf(page).getByLabel('Highest temperature', { exact: true })).toHaveCount(0)
    await shoot(page, 'settings-dialog-sdk', dialogOf(page))
  })

  // A model added here with a highest temperature, given by a made answer, its provider changed to one the SDK decides for.
  test('settings-dialog-taken-away', async ({ page }) => {
    await page.route(/\/plexus\/api\/settings$/, async (route: Route) => {
      if (route.request().method() !== 'GET') {
        return route.abort()
      }
      const response = await route.fetch()
      const body = (await response.json()) as { models: Record<string, unknown>[] }
      const like = body.models.find((one) => one.model === 'demo-model')!
      body.models.push({ ...like, model: MODEL, provider: 'openai', added: true, default: false, used_by: 0, temperature: 1.5, temperature_here: 1.5 })
      await route.fulfill({ response, json: body })
    })
    await settings(page)
    await page.getByRole('button', { name: `Edit ${MODEL}`, exact: true }).first().click()
    await dialogOf(page).getByRole('combobox', { name: 'Provider', exact: true }).selectOption('anthropic')
    await expect(dialogOf(page).getByText('The highest temperature set here, 1.5, is taken away when this is saved.', { exact: true })).toBeVisible()
    await shoot(page, 'settings-dialog-taken-away', dialogOf(page))
  })
})
