import { expect, test, type Page, type Request, type Response } from '@playwright/test'
import { VIEWER } from './demo'
import { articleNamed } from './page'

// "What changed" on the versions page, against the demo's seeded database (workbench/database/seeders/DemoSeeder.php):
// the flow `revised` has three versions that call no model.
//   1 to 2: one setting of `quiet` ("Hello." to "Hello there.") and the text of the document Hours.txt; nothing else.
//   2 to 3: `thanks` added with its connection, `legacy` removed with its connection, the port `shout` renamed `loud`
//           (so the condition `check` changes, one connection is removed and one added), and of `loud` the long `text`
//           changed, `data › pitch` set and `data › volume` unset. Its first sentence is SENTENCE below.
// Nothing here writes: the one test that opens a canvas does so as a viewer, whose canvas saves no layout. So the
// tests share the database without an order.
const SENTENCE = 'One node added, 1 removed, 2 changed, 2 connections added and 2 removed.'
const HOURS = 'The Harbour Office opens at'
const PANEL = 'What changed'

const changesPanelOf = (page: Page) => page.getByRole('region', { name: PANEL })
const from = (page: Page) => changesPanelOf(page).getByRole('combobox', { name: 'From', exact: true })
const to = (page: Page) => changesPanelOf(page).getByRole('combobox', { name: 'To', exact: true })
const compare = (page: Page) => changesPanelOf(page).getByRole('button', { name: 'Compare' })
const lit = (page: Page) => changesPanelOf(page).locator('.vue-flow__node:has(.border-accent)')
/** A line of the panel's own text: the form's status line repeats the first sentence for a screen reader, and is not it. */
const changesLineOf = (page: Page, text: string) => changesPanelOf(page).getByText(text, { exact: true }).and(page.locator(':not([role="status"])'))

/** The address of the request `appliedMarked` makes: a test that counts every request leaves it out. */
const APPLIED = '/plexus/api/flows?applied'

/**
 * A request of the page that no route matches, awaited to its answer, and two frames: the demo answers one request at
 * a time, so when it is back any earlier request is answered and drawn. Proves an action sent nothing, in place of a
 * wait: no page of this file has a timer that sends.
 */
async function appliedMarked(page: Page): Promise<void> {
  await page.evaluate(async (address) => {
    await fetch(address)
    await new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done())))
  }, APPLIED)
}

async function ids(page: Page): Promise<Record<number, number>> {
  const found = (await (await page.request.get('/plexus/api/flows/revised/versions')).json()) as { versions: { id: number; number: number }[] }

  return Object.fromEntries(found.versions.map((version) => [version.number, version.id]))
}

/** The first eight characters of each version's hash, by number: what a column head says beside the number. */
async function shorts(page: Page): Promise<Record<number, string>> {
  const found = (await (await page.request.get('/plexus/api/flows/revised/versions')).json()) as { versions: { number: number; hash: string }[] }

  return Object.fromEntries(found.versions.map((version) => [version.number, version.hash.slice(0, 8)]))
}

/** Every request that is not a GET, and every answer's body, from here on. */
function watch(page: Page): { sent: string[]; bodies: Promise<string>[] } {
  const sent: string[] = []
  const bodies: Promise<string>[] = []
  page.on('request', (request: Request) => request.method() !== 'GET' && sent.push(`${request.method()} ${request.url()}`))
  page.on('response', (response: Response) => bodies.push(response.text().catch(() => '')))

  return { sent, bodies }
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('the versions page of revised arrives comparing version 2 with version 3: what differs, its settings, the permission to export, its folds, its status line, its refusal and the other way round', async ({ page }) => {
  await page.goto('/plexus/flows/revised/versions')

  await test.step('arrives comparing version 2 with version 3, and says what differs', async () => {
    await expect(page.getByRole('heading', { name: 'Version 3', level: 2 })).toBeVisible()
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    await expect(changesLineOf(page, 'The other 2 nodes, the other 2 connections and the documents are the same.')).toBeVisible()
    await expect(from(page)).toHaveValue('2')
    await expect(to(page)).toHaveValue('3')
    await expect(page).toHaveURL(/\/versions$/)
  })

  await test.step('a setting gained and a setting lost say "not set" on the side that lacks it', async () => {
    const settings = changesPanelOf(page).getByRole('region', { name: 'Settings of loud' })
    const row = (name: string) => settings.getByRole('row').filter({ has: page.getByRole('rowheader', { name, exact: true }) })
    await expect(changesLineOf(page, '3 settings changed')).toBeVisible()
    await expect(settings.getByRole('rowheader')).toHaveText(['data › pitch', 'data › volume', 'text'])
    await expect(row('data › pitch').getByRole('cell')).toHaveText(['not set', 'shrill'])
    await expect(row('data › volume').getByRole('cell')).toHaveText(['high', 'not set'])
  })

  await test.step('one who may export is not told of a missing permission', async () => {
    await expect(page.getByRole('link', { name: 'Export to a file' })).toHaveCount(3)
    await expect(page.getByText(/needs a permission you do not have/)).toHaveCount(0)
  })

  await test.step('a long setting is folded on both sides, unfolds one side at a time, and folds again', async () => {
    const settings = changesPanelOf(page).getByRole('region', { name: 'Settings of loud' })
    const showAll = settings.getByRole('button', { name: /^Show all [\d,]+ characters$/ })
    await expect(showAll).toHaveCount(2)
    await expect(showAll.first()).toHaveAttribute('aria-expanded', 'false')
    await expect(showAll.last()).toHaveAttribute('aria-expanded', 'false')
    const foldedTexts = settings.getByText(/…$/).filter({ visible: true })
    const unfolded = settings.getByRole('group', { name: /^text of loud, version \d$/ })
    await expect(foldedTexts).toHaveCount(2)
    await expect(unfolded).toHaveCount(0)

    await showAll.first().click()
    const less = settings.getByRole('button', { name: 'Show less' })
    await expect(less).toHaveCount(1)
    await expect(less).toHaveAttribute('aria-expanded', 'true')
    await expect(showAll).toHaveCount(1)
    await expect(showAll).toHaveAttribute('aria-expanded', 'false')
    await expect(unfolded).toHaveAccessibleName('text of loud, version 2')
    await expect(unfolded).toContainText('keep the reply to a single line')
    await expect(foldedTexts).toHaveCount(1)

    await less.click()
    await expect(showAll).toHaveCount(2)
    await expect(settings.getByRole('button', { name: 'Show less' })).toHaveCount(0)
    await expect(unfolded).toHaveCount(0)
  })

  await test.step('the summary\'s first sentence is shown once: the form\'s status line says it to a screen reader only', async () => {
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    const status = changesPanelOf(page).locator('p[role="status"]').first()
    await expect(status).toHaveText(SENTENCE)
    await expect(status).toHaveClass(/\bsr-only\b/)
    const shown = await changesPanelOf(page).getByText(SENTENCE, { exact: true }).evaluateAll((all) =>
      all.filter((one) => one.getBoundingClientRect().width > 1 && one.getBoundingClientRect().height > 1).length,
    )
    expect(shown).toBe(1)

    // A refusal is said nowhere else, so the eye reads it there.
    await from(page).selectOption('2')
    await to(page).selectOption('2')
    await compare(page).click()
    await expect(status).toHaveText('Choose two different versions.')
    await expect(status).not.toHaveClass(/\bsr-only\b/)
    await expect(status).toBeVisible()
  })

  await test.step('the same version in both says "Choose two different versions." and leaves the address alone', async () => {
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    // The step before left its refusal on the page, and no choice takes it away but a Compare, which would change the address
    // this step holds: the page is read again, so that the refusal below comes of this step's own press.
    await page.goto('/plexus/flows/revised/versions')
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    await expect(changesPanelOf(page).getByRole('status').filter({ hasText: 'Choose two different versions.' })).toHaveCount(0)
    await from(page).selectOption('2')
    await to(page).selectOption('2')
    await compare(page).click()
    await expect(changesPanelOf(page).getByRole('status').filter({ hasText: 'Choose two different versions.' })).toBeVisible()
    await expect(page).toHaveURL(/\/versions$/)
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
  })

  await test.step('asked backwards, what the other way adds is removed, and the columns name the versions in the order asked', async () => {
    const under = (heading: string) => changesPanelOf(page).getByRole('heading', { name: heading }).locator('xpath=following-sibling::ul')
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    await expect(under('Nodes added').getByText('thanks', { exact: true })).toBeVisible()
    await expect(under('Nodes removed').getByText('legacy', { exact: true })).toBeVisible()
    await expect(changesPanelOf(page).getByRole('region', { name: 'Settings of loud' }).getByRole('columnheader')).toHaveText(['Setting', `Version 2 hash ${(await shorts(page))[2]}`, `Version 3 hash ${(await shorts(page))[3]}`])

    await page.goto('/plexus/flows/revised/versions?from=3&to=2')
    await expect(from(page)).toHaveValue('3')
    await expect(to(page)).toHaveValue('2')
    await expect(under('Nodes added').getByText('legacy', { exact: true })).toBeVisible()
    await expect(under('Nodes removed').getByText('thanks', { exact: true })).toBeVisible()
    await expect(under('Nodes added').getByText('thanks', { exact: true })).toHaveCount(0)
    await expect(under('Nodes removed').getByText('legacy', { exact: true })).toHaveCount(0)
    await expect(changesPanelOf(page).getByRole('region', { name: 'Settings of loud' }).getByRole('columnheader')).toHaveText(['Setting', `Version 3 hash ${(await shorts(page))[3]}`, `Version 2 hash ${(await shorts(page))[2]}`])
    await expect(under('Connections added')).toContainText('check: whisper leads to legacy')
    await expect(changesLineOf(page, 'The map shows version 2.')).toBeVisible()
  })
})

test.describe('at the width of a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('a choice changes nothing until "Compare" is pressed; then the address, the page\'s place and the focus stay with the button', async ({ page }) => {
    const requests: string[] = []
    await page.goto('/plexus/flows/revised/versions')
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    await appliedMarked(page)

    page.on('request', (request) => !request.url().endsWith(APPLIED) && !request.url().includes('/api/waits') && requests.push(request.url()))
    await from(page).selectOption('1')
    await to(page).selectOption('2')
    await appliedMarked(page)
    await expect(page).toHaveURL(/\/versions$/)
    await expect(changesLineOf(page, SENTENCE)).toBeVisible()
    expect(requests).toEqual([])

    await compare(page).scrollIntoViewIfNeeded()
    const before = await page.evaluate(() => window.scrollY)
    await compare(page).click()
    await expect(page).toHaveURL(/\/versions\?from=1&to=2$/)
    await expect(changesLineOf(page, 'One node changed and 1 document changed.')).toBeVisible()
    await expect(compare(page)).toBeFocused()
    expect(await page.evaluate(() => window.scrollY)).toBe(before)

    // The one changed setting, with its value in both versions, and the changed document by its name.
    const settings = changesPanelOf(page).getByRole('region', { name: 'Settings of quiet' })
    await expect(settings.getByRole('listitem')).toHaveText([`textVersion 1 hash ${(await shorts(page))[1]}Hello.Version 2 hash ${(await shorts(page))[2]}Hello there.`])
    await expect(changesLineOf(page, '1 setting changed')).toBeVisible()
    await expect(changesLineOf(page, 'Hours.txt in site: changed')).toBeVisible()
    await expect(changesPanelOf(page).getByRole('region', { name: /^Settings of / })).toHaveCount(1)
  })
})

test('no document\'s text is on the page in any state of the panel, or in any answer to it', async ({ page }) => {
  const { sent, bodies } = watch(page)
  await page.goto('/plexus/flows/revised/versions')
  await expect(changesLineOf(page, SENTENCE)).toBeVisible()
  await expect(changesPanelOf(page).locator('.vue-flow__node')).toHaveCount(5)

  const states: (() => Promise<void>)[] = [
    async () => undefined,
    async () => {
      await changesPanelOf(page).getByRole('button', { name: /^Show all/ }).first().click()
    },
    async () => {
      await from(page).selectOption('1')
      await to(page).selectOption('2')
      await compare(page).click()
      await expect(changesLineOf(page, 'Hours.txt in site: changed')).toBeVisible()
    },
    async () => {
      await from(page).selectOption('3')
      await to(page).selectOption('1')
      await compare(page).click()
      await expect(page).toHaveURL(/\?from=3&to=1$/)
      await expect(changesLineOf(page, 'Hours.txt in site: changed')).toBeVisible()
    },
  ]

  for (const reach of states) {
    await reach()
    await appliedMarked(page)
    expect(await page.locator('body').innerText()).not.toContain(HOURS)
    expect(await page.content()).not.toContain(HOURS)
  }

  const answers = await Promise.all(bodies)
  expect(answers.length).toBeGreaterThan(3)
  expect(answers.filter((body) => body.includes(HOURS))).toEqual([])
  expect(sent).toEqual([])
})

test('an address naming a version the flow lacks shows the default pair and leaves the address alone', async ({ page }) => {
  await page.goto('/plexus/flows/revised/versions?from=1&to=9')
  await expect(changesLineOf(page, SENTENCE)).toBeVisible()
  await expect(from(page)).toHaveValue('2')
  await expect(to(page)).toHaveValue('3')
  await expect(page).toHaveURL(/\/versions\?from=1&to=9$/)
})

test.describe('the map', () => {
  // As a viewer: a lit node opens the canvas, which would place and save a layout for one who may change.
  test.use({ extraHTTPHeaders: VIEWER })

  test('lights the nodes that changed or were added, says which version it shows and what is not on it, and a lit node opens that canvas', async ({ page }) => {
    const numbered = await ids(page)
    const answer = (await (await page.request.get(`/plexus/api/versions/${numbered[3]}/compare/${numbered[2]}`)).json()) as {
      comparison: { nodes: { changed: unknown[]; added: unknown[]; removed: unknown[] } }
    }
    const { changed, added, removed } = answer.comparison.nodes

    await page.goto('/plexus/flows/revised/versions')
    await expect(changesPanelOf(page).getByRole('heading', { name: 'Where it sits in the flow' })).toBeVisible()
    await expect(changesPanelOf(page).locator('.vue-flow__node')).toHaveCount(5)
    await expect(lit(page)).toHaveCount(changed.length + added.length)
    await expect(lit(page)).toHaveCount(3)
    await expect(changesLineOf(page, 'The map shows version 3.')).toBeVisible()
    await expect(changesLineOf(page, '1 removed node is not on it.')).toBeVisible()
    expect(removed).toHaveLength(1)
    await expect(changesPanelOf(page).locator('.vue-flow__node[data-id="legacy"]')).toHaveCount(0)

    await lit(page).first().click()
    await expect(page).toHaveURL(/\/plexus\/flows\/revised\/versions\/3$/)
    await expect(page.getByRole('heading', { name: 'Revised twice, version 3', level: 1 })).toBeVisible()
  })

  test('is not shown when only a document differs', async ({ page }) => {
    // No pair of the seed differs by a document alone (1 to 2 changes a setting too), so the answer for that pair is
    // given without its nodes and connections: the page is shown what the engine reports for graphs that are alike.
    await page.route(/\/api\/versions\/\d+\/compare\/\d+$/, async (route) => {
      const real = await route.fetch()
      const body = (await real.json()) as { comparison: { nodes: Record<string, unknown[]>; edges: Record<string, unknown[]> } }
      body.comparison.nodes.changed = []
      body.comparison.nodes.added = []
      body.comparison.nodes.removed = []
      body.comparison.edges.added = []
      body.comparison.edges.removed = []
      await route.fulfill({ response: real, json: body })
    })

    await page.goto('/plexus/flows/revised/versions?from=1&to=2')
    await expect(changesLineOf(page, 'Hours.txt in site: changed')).toBeVisible()
    await expect(changesLineOf(page, 'One document changed.')).toBeVisible()
    await appliedMarked(page)
    await expect(changesPanelOf(page).getByRole('heading', { name: 'Where it sits in the flow' })).toHaveCount(0)
    await expect(changesPanelOf(page).locator('.vue-flow__node')).toHaveCount(0)
  })
})

test('a flow of one version says there is nothing to compare, and shows no form', async ({ page }) => {
  await page.goto('/plexus/flows/decide/versions')
  await expect(changesLineOf(page, 'This flow has one version: there is nothing to compare it with.')).toBeVisible()
  await expect(changesPanelOf(page).getByRole('combobox')).toHaveCount(0)
  await expect(compare(page)).toHaveCount(0)
})

test('the flow this application cannot run has one version: nothing to compare, nothing to export', async ({ page }) => {
  await page.goto('/plexus/flows/stored/versions')
  await expect(page.getByText('This application cannot run this version: it is shown as stored.')).toBeVisible()
  await expect(changesLineOf(page, 'This flow has one version: there is nothing to compare it with.')).toBeVisible()
  await expect(compare(page)).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'Export to a file' })).toHaveCount(0)
})

test('"Export to a file" downloads the version as a flow file, documents included', async ({ page }) => {
  await page.goto('/plexus/flows/revised/versions')
  const card = articleNamed(page, 'Version 2')
  await expect(card.getByRole('link', { name: 'Export to a file' })).toBeVisible()

  const download = page.waitForEvent('download')
  await card.getByRole('link', { name: 'Export to a file' }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('revised-version-2.json')

  const decoder = new TextDecoder()
  let text = ''
  for await (const chunk of (await file.createReadStream())!) {
    text += decoder.decode(chunk as Uint8Array, { stream: true })
  }
  const body = JSON.parse(text) as {
    plexus: number
    flow: { slug: string }
    version: { graph: { nodes: { id: string; config?: { text?: string } }[] }; knowledge: { site: { documents: { name: string; text: string }[] } } }
  }
  expect(body.plexus).toBe(1)
  expect(body.flow.slug).toBe('revised')
  expect(body.version.graph.nodes.map((node) => node.id).sort()).toEqual(['check', 'legacy', 'loud', 'quiet', 'start'])
  expect(body.version.graph.nodes.find((node) => node.id === 'quiet')!.config!.text).toBe('Hello there.')
  expect(body.version.knowledge.site.documents).toEqual([{ name: 'Hours.txt', text: 'The Harbour Office opens at ten on weekdays.' }])
})

test.describe('a viewer, who may look and may not export', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('sees no "Export to a file" and is told once why, and the address answers 403', async ({ page }) => {
    await page.goto('/plexus/flows/revised/versions')
    await expect(page.getByRole('heading', { name: 'Version 2', level: 2 })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Export to a file' })).toHaveCount(0)
    await expect(page.getByText(/^The file carries no evaluation/)).toHaveCount(0)
    await expect(page.getByText('Exporting a version to a file needs a permission you do not have.', { exact: true })).toHaveCount(1)

    const numbered = await ids(page)
    expect((await page.request.get(`/plexus/api/versions/${numbered[2]}/export`)).status()).toBe(403)
    expect((await page.request.get('/plexus/api/versions/999999/export')).status()).toBe(403)
  })
})

for (const [who, headers] of [
  ['one who may change', {}],
  ['a viewer', VIEWER],
] as const) {
  test.describe(who, () => {
    test.use({ extraHTTPHeaders: headers })

    test('sends nothing but GETs while arriving, comparing twice, unfolding and opening a card\'s map', async ({ page }) => {
      const { sent } = watch(page)
      await page.goto('/plexus/flows/revised/versions')
      await expect(changesLineOf(page, SENTENCE)).toBeVisible()
      await expect(changesPanelOf(page).locator('.vue-flow__node')).toHaveCount(5)

      await from(page).selectOption('1')
      await to(page).selectOption('2')
      await compare(page).click()
      await expect(page).toHaveURL(/\?from=1&to=2$/)
      await expect(changesLineOf(page, 'Hours.txt in site: changed')).toBeVisible()

      await from(page).selectOption('3')
      await to(page).selectOption('2')
      await compare(page).click()
      await expect(page).toHaveURL(/\?from=3&to=2$/)
      await changesPanelOf(page).getByRole('button', { name: /^Show all/ }).first().click()
      await expect(changesPanelOf(page).getByRole('button', { name: 'Show less' })).toBeVisible()

      const card = articleNamed(page, 'Version 1')
      await card.getByRole('button', { name: 'Show its graph' }).click()
      await expect(card.locator('.vue-flow__node')).toHaveCount(5)
      await appliedMarked(page)

      expect(sent).toEqual([])
    })
  })
}
