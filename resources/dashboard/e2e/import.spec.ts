import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'

// Importing a flow file from the Flows page and from a flow's Versions, against the demo's seeded database
// (workbench/database/seeders/DemoSeeder.php). The demo has no login: it allows editing unless a request carries a header
// that takes the ability away. The files are written here, in the test.
//
// A test that imports makes a flow of a slug no seed has (`imported-one`, `imported-passed`), and only this file names
// those slugs. A second run on the same database would find them made already, so the file needs a demo that is fresh:
// `make ui-e2e` starts one. A flow made here is one more card on Flows; no other test counts the cards.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const NOT_TAKEN = "The file's evaluation was not taken: an import in the browser never carries one. Use plexus:import to carry it."

test.use({ viewport: { width: 1280, height: 900 } })

const buttonOf = (page: Page) => page.getByRole('button', { name: 'Import a flow file', exact: true })
const dialogOf = (page: Page) => page.getByRole('dialog', { name: 'Import a flow file', exact: true })
const fileOf = (page: Page) => dialogOf(page).getByLabel('Flow file', { exact: true })
const importOf = (page: Page) => dialogOf(page).getByRole('button', { name: 'Import the file', exact: true })
const isImport = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/import$/.test(request.url())

/** A small flow that calls no model: a chat trigger and an output, placed. */
const ONE = {
  plexus: 1,
  flow: { slug: 'imported-one', name: 'Imported one' },
  version: {
    note: 'Says hello.',
    graph: {
      schema: 1,
      nodes: [
        { id: 'start', type: 'trigger.chat', position: { x: 0, y: 80 } },
        { id: 'reply', type: 'output', position: { x: 320, y: 80 }, config: { text: 'Hello.' } },
      ],
      edges: [{ from: 'start', port: 'out', to: 'reply' }],
    },
  },
}

/** A file with three problems: its format, its slug and its graph. */
const THREE = { plexus: 2, flow: { slug: 'Bad Slug', name: 'Bad' }, version: { graph: [] } }

/**
 * Chooses a file written here, as the file field would hold it once chosen: a File made in the page and given to the
 * field, then the field's change event. (The suite's TypeScript has no Node types, so no Buffer for `setInputFiles`.)
 */
async function choose(page: Page, content: unknown, name = 'flow.json'): Promise<void> {
  const text = typeof content === 'string' ? content : JSON.stringify(content)

  await fileOf(page).evaluate(
    (input, [text, name]) => {
      const chosen = new DataTransfer()
      chosen.items.add(new File([text], name, { type: 'application/json' }))
      ;(input as HTMLInputElement).files = chosen.files
      input.dispatchEvent(new Event('change', { bubbles: true }))
    },
    [text, name] as const,
  )
}

/** Opens a page by its address, waits for it, and opens the dialog by its button. */
async function opened(page: Page, path = '/plexus/flows'): Promise<void> {
  await page.goto(path)
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
  await expect(buttonOf(page)).toBeVisible()
  await buttonOf(page).click()
  await expect(dialogOf(page)).toBeVisible()
  await expect(fileOf(page)).toBeFocused()
}

/** Every import the page sends from now on. */
function importsOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => isImport(request) && sent.push(request))

  return sent
}

/** The words that describe a control: the elements its `aria-describedby` names. */
async function describedBy(control: Locator, page: Page): Promise<string[]> {
  const ids = ((await control.getAttribute('aria-describedby')) ?? '').split(' ').filter((id) => id !== '')

  return Promise.all(ids.map(async (id) => (await page.locator(`[id="${id}"]`).textContent())?.trim() ?? ''))
}

/** What an axe scan finds against WCAG 2.1 A and AA; as the suite's other scans do. */
async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

for (const [who, headers] of [
  ['one who may only view', VIEWER],
  ['one who may only arrange', ARRANGER],
] as const) {
  test.describe(who, () => {
    test.use({ extraHTTPHeaders: headers })

    test('sees no Import a flow file on Flows or on Versions, and is refused by the route', async ({ page }) => {
      await page.goto('/plexus/flows')
      await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
      await expect(buttonOf(page)).toHaveCount(0)
      await page.goto('/plexus/flows/decide/versions')
      await expect(page.getByRole('heading', { name: 'Version 1', level: 2 })).toBeVisible()
      await expect(buttonOf(page)).toHaveCount(0)
      await expect(page.getByRole('dialog')).toHaveCount(0)

      const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
      const answer = await page.request.post('/plexus/api/flows/import', {
        data: { ...ONE, flow: { slug: 'imported-refused', name: 'Refused' } },
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
      })
      expect(answer.status()).toBe(403)
      expect((await page.request.get('/plexus/api/flows/imported-refused/versions')).status()).toBe(404)
    })
  })
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('opened, the dialog says what a file is and holds an empty status; it is scanned', async ({ page }) => {
  await opened(page)
  await expect(dialogOf(page).getByText('A file exported from a version, or written by hand. It comes in as a draft: a version the flow already holds is not made again, and a file\'s evaluation is not taken here.', { exact: true })).toBeVisible()
  // The region that will say what was done is there from the start, so that a screen reader hears it filled.
  await expect(dialogOf(page).getByRole('status')).toHaveCount(1)
  await expect(dialogOf(page).getByRole('status')).toHaveText('')
  await scan(page)
})

test('no file chosen: the field says to choose one, keeps the focus, and nothing is sent', async ({ page }) => {
  const sent = importsOf(page)
  await opened(page)
  await importOf(page).click()

  await expect(dialogOf(page).getByText('Choose a flow file.', { exact: true })).toBeVisible()
  await expect(fileOf(page)).toHaveAttribute('aria-invalid', 'true')
  await expect(fileOf(page)).toBeFocused()
  expect(await describedBy(fileOf(page), page)).toContain('Choose a flow file.')
  expect(sent).toEqual([])

  // A file chosen takes the sentence back.
  await choose(page, 'not json')
  await expect(dialogOf(page).getByText('Choose a flow file.')).toHaveCount(0)
  await expect(fileOf(page)).not.toHaveAttribute('aria-invalid', 'true')
})

test('a file that is not JSON is refused in the dialog, which stays for another file', async ({ page }) => {
  await opened(page)
  await choose(page, 'not json')
  await importOf(page).click()

  const alert = dialogOf(page).getByRole('alert')
  await expect(alert).toHaveText('The file must be a JSON object.')
  await expect(alert).toBeFocused()
  await expect(fileOf(page)).toBeVisible()
  await expect(importOf(page)).toBeVisible()
})

test('a file with three problems lists them, and nothing is made', async ({ page }) => {
  await opened(page)
  await choose(page, THREE)
  await importOf(page).click()

  const alert = dialogOf(page).getByRole('alert')
  await expect(alert.getByText('The file was not imported.', { exact: true })).toBeVisible()
  await expect(alert).toBeFocused()
  await expect(alert.getByRole('list', { name: 'Problems in the file (3)' }).getByRole('listitem')).toHaveText([
    'plexus must be 1',
    'flow.slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters',
    'version.graph must be an object',
  ])
  await scan(page)
})

test('the file is read from the field when Import is pressed, and a file that could not be sent is said so', async ({ page }) => {
  await opened(page)
  await choose(page, THREE)
  await importOf(page).click()
  await expect(dialogOf(page).getByRole('alert').getByRole('listitem')).toHaveCount(3)

  // The field given another file with no change event, as a file chosen again from the same path fires none: what is
  // sent is what the field holds now.
  await fileOf(page).evaluate((input) => {
    const chosen = new DataTransfer()
    chosen.items.add(new File(['not json'], 'flow.json', { type: 'application/json' }))
    ;(input as HTMLInputElement).files = chosen.files
  })
  await importOf(page).click()
  await expect(dialogOf(page).getByRole('alert')).toHaveText('The file must be a JSON object.')

  // No answer at all, as when the browser cannot read a file changed on disk since it was chosen.
  await page.route('**/plexus/api/flows/import', (route) => route.abort())
  await importOf(page).click()
  await expect(dialogOf(page).getByRole('alert')).toHaveText('The file could not be sent: choose it again and import.')
})

const UNREAD = 'The answer could not be read: the flow may have been imported. Look at the flows before you import it again.'

/** A flow of a slug no other test names. */
const UNREAD_FLOW = { ...ONE, flow: { slug: 'imported-unread', name: 'Imported unread' } }

test('an answer that cannot be read says the flow may have been imported, and the list behind is read again', async ({ page }) => {
  // The request reaches the server, which stores the flow; the browser is given a proxy's page in place of its answer.
  await page.route('**/plexus/api/flows/import', async (route) => {
    const response = await route.fetch()

    await route.fulfill({ status: response.status(), contentType: 'text/html', body: '<html><body>Bad gateway page</body></html>' })
  })
  await page.goto('/plexus/flows')
  await expect(page.getByRole('link', { name: 'Imported unread' })).toHaveCount(0)
  await buttonOf(page).click()
  await choose(page, UNREAD_FLOW)
  await importOf(page).click()

  const alert = dialogOf(page).getByRole('alert')

  await expect(alert).toHaveText(UNREAD)
  await expect(alert).toBeFocused()
  await expect(dialogOf(page)).toBeVisible()
  await expect(importOf(page)).toBeVisible()
  await expect(dialogOf(page)).not.toContainText('was made')

  await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialogOf(page)).toBeHidden()
  await expect(page.getByText('Imported unread', { exact: true })).toBeVisible()
})

test('an answer that is JSON but no flow report is said as one that cannot be read, and no flow is shown as made', async ({ page }) => {
  // A proxy that answers JSON of its own: the browser is given `{}` with a 200.
  await page.route('**/plexus/api/flows/import', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: '{}' }))
  await page.goto('/plexus/flows')
  await buttonOf(page).click()
  await choose(page, { ...ONE, flow: { slug: 'imported-empty-json', name: 'Imported empty json' } })
  await importOf(page).click()

  const alert = dialogOf(page).getByRole('alert')

  await expect(alert).toHaveText(UNREAD)
  await expect(alert).toBeFocused()
  await expect(importOf(page)).toBeVisible()
  await expect(dialogOf(page)).not.toContainText('was made')
  await expect(dialogOf(page).getByRole('link', { name: /Open version/ })).toHaveCount(0)
})

test('at 375 px, an answer that cannot be read lies inside the dialog and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await page.route('**/plexus/api/flows/import', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>Bad gateway page</body></html>' }))
  await page.goto('/plexus/flows')
  await buttonOf(page).click()
  await choose(page, THREE)
  await importOf(page).click()

  const alert = dialogOf(page).getByRole('alert')

  await expect(alert).toHaveText(UNREAD)
  const at = (await alert.boundingBox())!
  const box = (await dialogOf(page).boundingBox())!

  expect(at.x).toBeGreaterThanOrEqual(box.x)
  expect(at.x + at.width).toBeLessThanOrEqual(box.x + box.width)
  expect(await sideways(page)).toBeLessThanOrEqual(0)
})

test.describe('a valid file', () => {
  test.describe.configure({ mode: 'serial' })

  test('makes a flow; what was done is said in the status the dialog held, and Open version 1 leads to its canvas', async ({ page }) => {
    const sent = importsOf(page)
    await opened(page)
    // The status the dialog opened with is marked, to tell it from one made with the words.
    await dialogOf(page).getByRole('status').evaluate((element) => element.setAttribute('data-test-held', ''))
    await choose(page, ONE)
    await importOf(page).click()

    const status = dialogOf(page).getByRole('status')
    await expect(status.locator('p')).toHaveText(['The flow imported-one was made.', 'Imported one: version 1 was made, a draft.'])
    await expect(status).toHaveAttribute('data-test-held', '')
    const open = dialogOf(page).getByRole('link', { name: 'Open version 1', exact: true })
    await expect(open).toBeFocused()
    expect(sent).toHaveLength(1)
    await scan(page)

    // The list behind the dialog was read again: the new flow has its card.
    await expect(page.getByRole('heading', { name: 'Imported one', level: 2, exact: true })).toBeAttached()

    await open.click()
    await expect(page).toHaveURL(/\/plexus\/flows\/imported-one\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Imported one, version 1', level: 1 })).toBeVisible()
    await expect(dialogOf(page)).toHaveCount(0)
  })

  test('the same file again makes no version, and says so; Close by keyboard gives the focus back', async ({ page }) => {
    await opened(page, '/plexus/flows/imported-one/versions')
    await choose(page, ONE)
    await importOf(page).press('Enter')

    await expect(dialogOf(page).getByRole('status')).toHaveText('Imported one: the file is version 1, which this flow already holds. No version was made.')
    await expect(dialogOf(page).getByRole('link', { name: 'Open version 1', exact: true })).toBeFocused()
    await page.keyboard.press('Shift+Tab')
    await expect(dialogOf(page).getByRole('button', { name: 'Close', exact: true })).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(dialogOf(page)).toHaveCount(0)
    await expect(buttonOf(page)).toBeFocused()

    const read = (await (await page.request.get('/plexus/api/flows/imported-one/versions')).json()) as { versions: { number: number }[] }
    expect(read.versions.map((version) => version.number)).toEqual([1])
  })
})

/** A flow of a graph that starts at a trigger that is neither the chat's nor the manual one, placed like ONE's. */
const startingAt = (slug: string, name: string, type: string) => ({
  plexus: 1,
  flow: { slug, name },
  version: {
    graph: {
      schema: 1,
      nodes: [
        { id: 'start', type, position: { x: 0, y: 80 } },
        { id: 'reply', type: 'output', position: { x: 320, y: 80 }, config: { text: 'Hello.' } },
      ],
      edges: [{ from: 'start', port: 'out', to: 'reply' }],
    },
  },
})

for (const [slug, type, words] of [
  ['imported-scheduled', 'trigger.schedule', 'Schedule trigger'],
  ['imported-hooked', 'trigger.webhook', 'Webhook trigger'],
] as const) {
  test(`a file that starts at a ${words.toLowerCase()} is imported, and its canvas draws the card whole and takes the node's panel`, async ({ page }) => {
    // The flow is made through the API, as the test of a viewer's refusal above calls it: the dialog's own import of a file
    // is held by the tests of this file that choose one, and this test is about the canvas of what it made.
    await page.goto('/plexus/flows')
    const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
    const made = await page.request.post('/plexus/api/flows/import', {
      data: startingAt(slug, slug, type),
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    })
    expect(made.status()).toBe(201)
    expect(((await made.json()) as { version: { number: number; state: string } }).version).toMatchObject({ number: 1, state: 'draft' })

    await page.goto(`/plexus/flows/${slug}/versions/1`)
    const card = page.locator('.vue-flow__node[data-id="start"]')
    await expect(card).toBeVisible()
    const name = card.locator(`span[title="${words}"]`)
    await expect(name).toHaveText(words)
    // Read once the fonts are in, as the words' width is the font's.
    expect(await name.evaluate(async (span) => {
      await document.fonts.ready
      return span.scrollWidth <= span.clientWidth
    })).toBe(true)
    await expect(card.getByText('out', { exact: true })).toHaveCount(1)
    await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })).toHaveText(/^The graph is valid: /)
    await expect(page.getByRole('list', { name: 'Problems of the graph' })).toHaveCount(0)

    await card.click()
    const panel = page.getByRole('complementary')
    await expect(panel.getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    await expect(panel.getByText(words, { exact: true })).toBeVisible()
    await scan(page)

    // A draft is edited in its panel, which holds a form (a trigger's holds none); read by one who may only view, the
    // panel gives the settings as stored, and a chat trigger's says there are none.
    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto(`/plexus/flows/${slug}/versions/1`)
    await card.click()
    await expect(panel.getByText(words, { exact: true })).toBeVisible()
    await expect(panel.getByText('No settings.', { exact: true })).toBeVisible()
    await scan(page)
  })
}

test('a passed version\'s export, imported under another slug, is a draft, and the evaluation\'s sentence is shown', async ({ page }) => {
  const read = (await (await page.request.get('/plexus/api/flows/contact/versions')).json()) as { versions: { id: number; state: string }[] }
  const passed = read.versions.find((version) => version.state === 'passed')!
  const exported = (await (await page.request.get(`/plexus/api/versions/${passed.id}/export`)).json()) as { flow: { slug: string; name: string }; evaluation: unknown; hash: string }
  expect(exported.evaluation).not.toBeNull()
  // The hash covers the graph, the knowledge, the cases and the evaluation, not the flow's slug or name: it still holds.
  exported.flow = { ...exported.flow, slug: 'imported-passed', name: 'Imported, passed' }

  await opened(page)
  await choose(page, exported, 'contact-1.json')
  await importOf(page).click()

  await expect(dialogOf(page).getByRole('status').locator('p')).toHaveText([
    'The flow imported-passed was made.',
    'Imported, passed: version 1 was made, a draft.',
    NOT_TAKEN,
  ])
  const made = (await (await page.request.get('/plexus/api/flows/imported-passed/versions')).json()) as { versions: { number: number; state: string; passed_at: string | null }[] }
  expect(made.versions.map(({ number, state, passed_at }) => ({ number, state, passed_at }))).toEqual([{ number: 1, state: 'draft', passed_at: null }])
})

test('by keyboard alone: Enter opens the dialog on its field, Escape closes it and gives the focus back', async ({ page }) => {
  await page.goto('/plexus/flows')
  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  await buttonOf(page).focus()
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toBeVisible()
  await expect(fileOf(page)).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(buttonOf(page)).toBeFocused()

  // At once again, as a quick hand would: the dialog opens whole.
  await page.keyboard.press('Enter')
  await expect(fileOf(page)).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(dialogOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(buttonOf(page)).toBeFocused()
})

test('a flow that exists keeps its settings and cases: the dialog says each note, in order, after the version', async ({ page }) => {
  const settings = "The flow decide already exists here and keeps its own settings; the file's settings differ from them and were not taken."
  const cases = "The flow decide already exists here and keeps its own cases; the file's cases differ from them and were not taken."
  // A made answer, fulfilled without the real request: the demo is written nothing. A pin of the dialog, which says each note it is given.
  await page.route('**/plexus/api/flows/import', (route) =>
    route.fulfill({
      status: 200,
      json: {
        flow: { slug: 'decide', name: 'Decide, then act', created: false },
        version: { id: 1, number: 1, state: 'active', hash: 'a'.repeat(64) },
        created: false,
        notes: [settings, cases],
        evaluation: null,
      },
    }),
  )
  await opened(page)
  await choose(page, ONE)
  await importOf(page).click()

  await expect(dialogOf(page).getByRole('status').locator('p')).toHaveText([
    'Decide, then act: the file is version 1, which this flow already holds. No version was made.',
    `Note: ${settings}`,
    `Note: ${cases}`,
  ])
  await scan(page)
})

test('a file imported on Versions reads the box of how the flow is started again, with the list', async ({ page }) => {
  let imported = false
  // Made answers, fulfilled without the real requests: nothing is written. The flow's answer changes once the file is imported.
  await page.route('**/plexus/api/flows/import', (route) => {
    imported = true

    return route.fulfill({
      status: 200,
      json: {
        flow: { slug: 'sketch', name: 'Sketch', created: false },
        version: { id: 1, number: 1, state: 'draft', hash: 'a'.repeat(64) },
        created: false,
        notes: [],
        evaluation: null,
      },
    })
  })
  await page.route(/\/plexus\/api\/flows\/sketch$/, async (route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { flow: { active_version: unknown }; trigger: Record<string, unknown> }
    body.trigger = { ...body.trigger, kind: imported ? 'trigger.manual' : 'trigger.chat' }
    body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 2 }
    await route.fulfill({ response: real, json: body })
  })
  await opened(page, '/plexus/flows/sketch/versions')
  await expect(page.getByText('How this flow is started: by a chat')).toBeVisible()
  await choose(page, ONE)
  await importOf(page).click()

  await expect(page.getByText("How this flow is started: by hand, from the application's code or the console")).toBeVisible()
  await expect(page.getByText('How this flow is started: by a chat')).toHaveCount(0)
})

test("an answer that cannot be read on Versions reads the flow's list of versions again", async ({ page }) => {
  // Fails without: `@unread="readAgain"` on the ImportFlow of pages/Versions.vue (no read of the list follows the alert).
  // Nothing is written: the answer is made, a proxy's page in place of a 200.
  await page.route('**/plexus/api/flows/import', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>Bad gateway page</body></html>' }))
  const reads: string[] = []
  page.on('request', (request) => request.method() === 'GET' && /\/plexus\/api\/flows\/revised\/versions$/.test(new URL(request.url()).pathname) && reads.push(request.url()))
  await opened(page, '/plexus/flows/revised/versions')
  const before = reads.length
  expect(before).toBeGreaterThan(0)

  await choose(page, UNREAD_FLOW)
  await importOf(page).click()
  await expect(dialogOf(page).getByRole('alert')).toHaveText(UNREAD)
  await expect.poll(() => reads.length).toBe(before + 1)
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 700 } })

  for (const [where, path] of [
    ['Flows', '/plexus/flows'],
    ['Versions', '/plexus/flows/revised/versions'],
  ] as const) {
    test(`on ${where}, the dialog with three problems lies inside the window and nothing scrolls sideways`, async ({ page }) => {
      await page.goto(path)
      await expect(buttonOf(page)).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await buttonOf(page).click()
      await expect(dialogOf(page)).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)

      await choose(page, THREE)
      await importOf(page).click()
      await expect(dialogOf(page).getByRole('alert').getByRole('listitem')).toHaveCount(3)
      const at = (await dialogOf(page).boundingBox())!
      expect(at.x).toBeGreaterThanOrEqual(15.5)
      expect(at.x + at.width).toBeLessThanOrEqual(375 - 15.5)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      expect(await dialogOf(page).evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
    })
  }
})
