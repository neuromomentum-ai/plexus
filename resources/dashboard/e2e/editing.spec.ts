import { expect, test, type APIRequestContext, type Page, type Request } from '@playwright/test'

// Editing a node's settings and saving a version, against the demo's seeded flow `editable`
// (workbench/database/seeders/DemoSeeder.php): one version, five nodes (a chat trigger, the agent `answer`, a condition
// and two outputs), its nodes placed, so that opening it stores nothing.
//
// The demo has no login: it allows `changePlexus`, `editPlexus` and the rest unless a request carries the header below,
// so a test that sends it is one who may only view.
//
// The tests of this file share one database and run in the order written, because saving changes it. The file runs
// only whole, in order, on a freshly seeded database: a single test run alone, or a second run on the same database,
// fails for that reason and no other (make ui-e2e starts the demo afresh each time). Those before
// "a save makes version 2" only edit, check and leave, and find version 1 alone; "a save makes version 2" makes
// version 2; the tests after it (nothing differs, the two refused requests, leaving, the viewer) find versions 1 and 2. Nothing else of the suite
// opens `editable` except as one who may change and edits without saving (layout.spec.ts, accessibility.spec.ts):
// those leave the database as it was.
test.describe.configure({ mode: 'serial' })

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const CANVAS = '/plexus/flows/editable/versions'
const OLD = 'Answer from the documents in one short paragraph.'
const VALID = 'The graph is valid: 5 nodes, 4 connections, 1 node calls a model.'
const NO_INSTRUCTIONS = 'instructions must be a non-empty string'

const panelOf = (page: Page) => page.getByRole('complementary')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const instructions = (page: Page) => panelOf(page).getByLabel('Instructions', { exact: true })
/** The graph's own sentence under the drawing, found by its name (the layout's line is the region's other status). */
const sentenceOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })
const problemsOf = (page: Page) => page.getByRole('list', { name: 'Problems of the graph' })
const saveButton = (page: Page, number: number) => page.getByRole('button', { name: `Save as version ${number}`, exact: true })
const isCheck = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/graphs\/check$/.test(request.url())
const isSave = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/editable\/versions$/.test(request.url())
const standing = (edited: boolean) => `${edited ? 'Edited, not saved. ' : ''}No version is active yet.`

interface Stored {
  id: number
  number: number
  state: string
  author: string | null
  note: string | null
  graph: { nodes: { id: string; config: Record<string, unknown> }[] }
}

/** A version of `editable` as the API answers it. */
async function stored(request: APIRequestContext, number: number): Promise<Stored> {
  const list = (await (await request.get('/plexus/api/flows/editable/versions')).json()) as { versions: { id: number; number: number; state: string; author: string | null; note: string | null }[] }
  const found = list.versions.find((one) => one.number === number)!
  const read = (await (await request.get(`/plexus/api/versions/${found.id}`)).json()) as { version: { graph: Stored['graph'] } }

  return { ...found, graph: read.version.graph }
}

const instructionsOf = (version: Stored): unknown => version.graph.nodes.find((node) => node.id === 'answer')!.config.instructions

/** Opens a version of `editable` and chooses the agent's card, as one who may change. */
async function opened(page: Page, number = 1): Promise<void> {
  await page.goto(`${CANVAS}/${number}`)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await cardOf(page, 'answer').click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(instructions(page)).toBeVisible()
}

/**
 * Opens version 1 of `editable` and adds a node of the demo's type demo.note, an application's type whose form holds the
 * JSON field Extra beside a text and a number: the package's own types draw no JSON box.
 */
async function withNote(page: Page): Promise<void> {
  await opened(page)
  await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'demo.note', exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: NOTE, level: 2 })).toBeVisible()
  await expect(panelOf(page).getByLabel('Extra', { exact: true })).toBeVisible()
}

/** Every request that is not a GET, from now on. */
function writesOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => request.method() !== 'GET' && sent.push(request))

  return sent
}

/**
 * A request of the page that no route matches, awaited to its answer: the demo answers one request at a time, so when it
 * is back any request the page made before it has been sent, and any read has been given to the page.
 */
const applied = (page: Page): Promise<void> =>
  page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })

/**
 * Runs the page's own clock past the check's 400 ms debounce (a test that installed it before its navigation), then
 * awaits a request of the page: a check that the page would send after its delay has been sent by then, and `sent`
 * holds it. For a page that is not edited, which sends none.
 */
async function pastTheCheck(page: Page): Promise<void> {
  await applied(page)
  await page.clock.runFor(1_000)
  await applied(page)
}

/** Waits, for real, to prove that nothing more is sent: a request that is debounced still has this long to show itself. */
async function quiet(page: Page, ms = 700): Promise<void> {
  await page.waitForTimeout(ms)
}

const MODEL = 'claude-opus-5-5'
const OPUS = { model: MODEL, provider: 'anthropic', path: ['output_config', 'effort'], values: ['low', 'medium', 'high'] }
const effortOf = (page: Page) => panelOf(page).getByLabel('Effort', { exact: true })
/** The read-only list of what a node of the package stores that no field draws. */
const alsoOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Also stored in this node', exact: true })
/** The id a node of the demo's type demo.note is given when it is added: its type's last word. */
const NOTE = 'note'
const noteOf = (page: Page) => page.getByLabel(/^Note for version \d+$/)
const addNote = (page: Page) => page.getByRole('button', { name: 'Add a note', exact: true })

/** The registry with the one effort entry above, and the model among those a node may choose. */
async function withEfforts(page: Page): Promise<void> {
  await page.route('**/plexus/api/registry', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { models: string[]; model_efforts: unknown[] }
    body.models = body.models.includes(MODEL) ? body.models : [...body.models, MODEL]
    body.model_efforts = [OPUS]
    await route.fulfill({ response, json: body })
  })
}

/** Every POST of a save, answered with `status` and `json` and never stored; their bodies, as sent. */
function savesAnswered(page: Page, status: number, json: unknown): Promise<{ note: unknown; graph: { nodes: { id: string; config: Record<string, unknown> }[] } }[]> {
  const bodies: { note: unknown; graph: { nodes: { id: string; config: Record<string, unknown> }[] } }[] = []

  return page
    .route('**/plexus/api/flows/editable/versions', (route) => {
      if (route.request().method() !== 'POST') {
        return route.continue()
      }
      bodies.push(route.request().postDataJSON())

      return route.fulfill({ status, json })
    })
    .then(() => bodies)
}

test('the form of the agent shows its fields, what a save would make, and that nothing is edited', async ({ page }) => {
  // The page's clock is the test's: the check's debounce is run past, not waited for (check.test.ts holds that a page that is not edited asks nothing; this holds that the page is wired so).
  await page.clock.install()
  const sent = writesOf(page)
  await opened(page)
  const panel = panelOf(page)

  for (const label of ['Instructions', 'Prompt', 'Model', 'Provider', 'Max tokens', 'Timeout, seconds', 'Max steps', 'Structured answer']) {
    await expect(panel.getByLabel(label, { exact: true }), label).toBeVisible()
  }
  // A type of the package draws no JSON box, and the agent stores no key its fields leave out.
  await expect(panel.getByLabel('Other settings', { exact: true })).toHaveCount(0)
  await expect(alsoOf(page)).toHaveCount(0)
  for (const legend of ['Knowledge', 'Tools', 'Leave by a port of its own when']) {
    await expect(panel.getByRole('group', { name: legend }), legend).toBeVisible()
  }
  await expect(instructions(page)).toHaveValue(OLD)
  await expect(panel.getByRole('checkbox', { name: 'site' })).toBeChecked()
  // The structured answer is a list of its properties, each a group named by the property, in the order required.
  await expect(panel.getByRole('group', { name: 'Structured answer', exact: true }).getByRole('group')).toHaveText([/^kind/, /^text/])
  // The settings are a form, not the words as stored.
  await expect(panel.getByText('Settings, as stored')).toHaveCount(0)

  await expect(
    panel.getByText("Saving makes version 2 and leaves version 1 as it is. It keeps version 1's documents, but for the library's bases: one is copied in when a node first names it, and left out when none does. A version that calls a model can be activated once its evaluation has passed.", { exact: true }),
  ).toBeVisible()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(saveButton(page, 2)).toHaveAttribute('aria-disabled', 'true')
  await expect(page.getByText(standing(false), { exact: true })).toBeVisible()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)
  await expect(sentenceOf(page)).toHaveText(VALID)

  await pastTheCheck(page)
  expect(sent).toEqual([])
})

test('a registry that cannot be read leaves the settings as stored, says why, and the save says it cannot be made', async ({ page }) => {
  await page.route('**/plexus/api/registry', (route) => route.fulfill({ status: 500, json: { message: 'Broken.' } }))
  await page.goto(`${CANVAS}/1`)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await cardOf(page, 'answer').click()
  const panel = panelOf(page)

  await expect(panel.getByText('Settings, as stored', { exact: true })).toBeVisible()
  await expect(panel.getByRole('status').filter({ hasText: 'The form for these settings could not be read' })).toHaveText('The form for these settings could not be read: they are shown as stored.')
  await expect(panel.getByRole('textbox')).toHaveCount(0)
  await expect(saveButton(page, 2)).toHaveAttribute('aria-disabled', 'true')
  await expect(page.getByText('The form could not be read.', { exact: true })).toBeVisible()
})

test('an edit is said, shown against the old words, checked once, and the check answers', async ({ page }) => {
  const sent = writesOf(page)
  await opened(page)

  await instructions(page).click()
  await page.keyboard.press('End')
  // Three keystrokes within the debounce: one check, after the last.
  const answered = page.waitForResponse((response) => isCheck(response.request()))
  await page.keyboard.type('abc')
  await expect(instructions(page)).toHaveValue(`${OLD}abc`)

  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Discard edits' })).toBeVisible()
  await expect(panelOf(page).getByText(`Instructions is “${OLD}” in version 1.`, { exact: true })).toBeVisible()
  await expect(sentenceOf(page)).toHaveText('Checking…')

  const response = await answered
  expect(response.status()).toBe(200)
  await expect(sentenceOf(page)).toHaveText(VALID)
  // Valid, edited: it can be saved, so there is no reason.
  await expect(page.getByText('Nothing is edited.')).toHaveCount(0)
  await expect(saveButton(page, 2)).not.toHaveAttribute('aria-disabled', 'true')

  await quiet(page)
  expect(sent.map((request) => `${request.method()} ${new URL(request.url()).pathname}`)).toEqual(['POST /plexus/api/graphs/check'])
  // The token goes back as a header, as a write of this dashboard always sends it.
  expect(await sent[0]!.headerValue('x-xsrf-token')).toBeTruthy()
  expect(sent[0]!.postDataJSON().graph.nodes.find((node: { id: string }) => node.id === 'answer').config.instructions).toBe(`${OLD}abc`)
})

test('an edit changed back by hand is not an edit', async ({ page }) => {
  await opened(page)

  await instructions(page).fill(`${OLD}!`)
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()

  await instructions(page).fill(OLD)
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(page.getByText(standing(false), { exact: true })).toBeVisible()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)
  await expect(panelOf(page).getByText(/^Instructions is /)).toHaveCount(0)
})

test('a problem is named on the card, in the panel and under the graph, and the save says why it cannot be made', async ({ page }) => {
  const sent = writesOf(page)
  await opened(page)

  await instructions(page).fill('')
  await expect(sentenceOf(page)).toHaveText('1 problem')

  await expect(cardOf(page, 'answer').getByText('1 problem', { exact: true })).toBeVisible()
  await expect(panelOf(page).getByRole('heading', { name: '1 problem', level: 3 })).toBeVisible()
  await expect(panelOf(page).getByText(NO_INSTRUCTIONS, { exact: true })).toBeVisible()
  const button = problemsOf(page).getByRole('button', { name: `answer: ${NO_INSTRUCTIONS}`, exact: true })
  await expect(button).toBeVisible()
  await expect(panelOf(page).getByText(`Instructions is “${OLD}” in version 1.`, { exact: true })).toBeVisible()

  // The button takes the reader to the node: another is chosen first, so that the press has something to do.
  await cardOf(page, 'start').click()
  await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
  await button.click()
  const heading = panelOf(page).getByRole('heading', { name: 'answer', level: 2 })
  await expect(heading).toBeVisible()
  await expect(heading).toBeFocused()

  const save = saveButton(page, 2)
  await expect(save).toHaveAttribute('aria-disabled', 'true')
  await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
  // Playwright waits for an `aria-disabled` button to be enabled: a reader's click is made anyway.
  await save.click({ force: true })
  await quiet(page)
  expect(sent.filter(isSave)).toEqual([])
})

test('JSON that does not parse is named, keeps its text, and blocks the save', async ({ page }) => {
  await withNote(page)
  const others = panelOf(page).getByLabel('Extra', { exact: true })
  const error = panelOf(page).getByText('This is not valid JSON.', { exact: true })

  await others.fill('{')
  await expect(error).toBeVisible()
  await expect(page.getByText('A field holds what cannot be sent: mend it to save.', { exact: true })).toBeVisible()
  await expect(saveButton(page, 2)).toHaveAttribute('aria-disabled', 'true')

  // Typing elsewhere keeps what was typed here, and the error with it.
  await panelOf(page).getByLabel('Title', { exact: true }).fill('Say it twice.')
  await expect(panelOf(page).getByLabel('Title', { exact: true })).toHaveValue('Say it twice.')
  await expect(others).toHaveValue('{')
  await expect(error).toBeVisible()
  await expect(page.getByText('A field holds what cannot be sent: mend it to save.', { exact: true })).toBeVisible()

  // Emptied, it holds nothing that cannot be sent.
  await others.fill('')
  await expect(error).toHaveCount(0)
  await expect(page.getByText('A field holds what cannot be sent: mend it to save.')).toHaveCount(0)
})

test('discarding asks, and gives back the stored settings and the page\'s heading', async ({ page }) => {
  await opened(page)
  await instructions(page).fill(`${OLD} More.`)
  await expect(page.getByText('Edited, not saved.')).toBeVisible()

  const asked: string[] = []
  page.once('dialog', (dialog) => {
    asked.push(dialog.message())
    void dialog.dismiss()
  })
  await page.getByRole('button', { name: 'Discard edits' }).click()
  await expect.poll(() => asked).toEqual(['Discard your edits to version 1?'])
  await expect(instructions(page)).toHaveValue(`${OLD} More.`)

  page.once('dialog', (dialog) => {
    asked.push(dialog.message())
    void dialog.accept()
  })
  await page.getByRole('button', { name: 'Discard edits' }).click()
  await expect(instructions(page)).toHaveValue(OLD)
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'Editable, version 1', level: 1 })).toBeFocused()
  expect(asked).toEqual(['Discard your edits to version 1?', 'Discard your edits to version 1?'])
})

test('a session that ended while checking says so, and the edit stays', async ({ page }) => {
  await page.route('**/plexus/api/graphs/check', (route) => route.fulfill({ status: 419, json: { message: 'CSRF token mismatch.' } }))
  await opened(page)

  await instructions(page).fill(`${OLD}!`)
  await expect(sentenceOf(page)).toHaveText('Your session has ended: reload the page to go on editing.')
  await expect(instructions(page)).toHaveValue(`${OLD}!`)
  await expect(page.getByText('Edited, not saved.')).toBeVisible()
})

test('where an edit could not be checked, the panel says its readings may be out of date, until a check answers', async ({ page }) => {
  // Fails without: the paragraph `v-if="unchecked"` of NodePanel.vue's readings.
  let broken = true
  await page.route('**/plexus/api/graphs/check', (route) => (broken ? route.fulfill({ status: 500, json: { message: 'Broken.' } }) : route.continue()))
  await opened(page)
  const reads = panelOf(page).getByRole('group', { name: 'Reads from the run' })
  await expect(reads.getByText('May be out of date: your edits could not be checked.')).toHaveCount(0)

  await instructions(page).fill(`${OLD}!`)
  await expect(reads.getByText('May be out of date: your edits could not be checked.')).toBeVisible()

  // The next check is on its way (400 ms): the sentence stays, so it does not come and go with each keystroke.
  await instructions(page).fill(`${OLD}!!`)
  // The proof that the sentence stays through the next check is the unit test in check.test.ts; this line only looks at the page.
  await expect(reads.getByText('May be out of date: your edits could not be checked.')).toBeVisible({ timeout: 200 })

  broken = false
  await instructions(page).fill(`${OLD}!!!`)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await expect(reads.getByText('May be out of date: your edits could not be checked.')).toHaveCount(0)
})

test('a session that ended while saving says so, and the edit stays', async ({ page }) => {
  const saves: Request[] = []
  await page.route('**/plexus/api/flows/editable/versions', (route) => {
    if (route.request().method() !== 'POST') {
      return route.continue()
    }
    saves.push(route.request())

    return route.fulfill({ status: 419, json: { message: 'CSRF token mismatch.' } })
  })
  await opened(page)

  await instructions(page).fill(`${OLD}!`)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await saveButton(page, 2).click()

  await expect(page.getByText('Your session has ended: reload the page to save. Your edits are still here.', { exact: true })).toBeVisible()
  expect(saves).toHaveLength(1)
  await expect(instructions(page)).toHaveValue(`${OLD}!`)
  await expect(page.getByText('Edited, not saved.')).toBeVisible()
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/1$`))
})

test('a save refused with problems the check did not show lists them, marks the card, and the next edit gives them back to the check', async ({ page }) => {
  await page.route('**/plexus/api/flows/editable/versions', (route) => {
    if (route.request().method() !== 'POST') {
      return route.continue()
    }

    return route.fulfill({
      status: 422,
      json: {
        message: 'The graph has problems.',
        problems: ['a graph needs exactly one trigger, found 2'],
        nodes: { answer: [NO_INSTRUCTIONS] },
      },
    })
  })
  await opened(page)

  // The check, which is the real one, finds this graph valid.
  await instructions(page).fill(`${OLD}!`)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await saveButton(page, 2).click()

  await expect(page.getByText('The graph has problems: they are listed under the graph.', { exact: true })).toBeVisible()
  await expect(sentenceOf(page)).toHaveText('2 problems')
  await expect(problemsOf(page).getByText('a graph needs exactly one trigger, found 2', { exact: true })).toBeVisible()
  await expect(problemsOf(page).getByRole('button', { name: `answer: ${NO_INSTRUCTIONS}`, exact: true })).toBeVisible()
  await expect(cardOf(page, 'answer').getByText('1 problem', { exact: true })).toBeVisible()
  await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()

  // One more keystroke: the list is the check's again, and the check finds none.
  await instructions(page).press('End')
  await page.keyboard.type('?')
  await expect(problemsOf(page)).toHaveCount(0)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await expect(page.getByText('The graph has problems: they are listed under the graph.')).toHaveCount(0)
  await expect(cardOf(page, 'answer').getByText('1 problem', { exact: true })).toHaveCount(0)
})

test('a save refused with problems stops saying so once the edit is changed back by hand', async ({ page }) => {
  await page.route('**/plexus/api/flows/editable/versions', (route) => {
    if (route.request().method() !== 'POST') {
      return route.continue()
    }

    return route.fulfill({ status: 422, json: { message: 'The graph has problems.', problems: ['a graph needs exactly one trigger, found 2'] } })
  })
  await opened(page)

  await instructions(page).fill(`${OLD}!`)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await saveButton(page, 2).click()
  await expect(page.getByText('The graph has problems: they are listed under the graph.', { exact: true })).toBeVisible()

  await instructions(page).fill(OLD)
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(page.getByText('The graph has problems: they are listed under the graph.')).toHaveCount(0)
  await expect(problemsOf(page)).toHaveCount(0)
})

// A long text and a JSON field open wide, in a dialog over the page. They edit what the form edits: nothing here saves.
const openWide = (page: Page, label: string) => panelOf(page).getByRole('button', { name: `Open ${label} wide`, exact: true })
const wideOf = (page: Page, label: string, id = 'answer') => page.getByRole('dialog', { name: `${id}: ${label}`, exact: true })
const wideText = (page: Page, label: string, id = 'answer') => wideOf(page, label, id).getByRole('textbox', { name: `${id}: ${label}`, exact: true })

test('a long text opens wide with its stored words and its length, and what is typed there is the field\'s', async ({ page }) => {
  await opened(page)
  await expect(wideOf(page, 'Instructions')).toHaveCount(0)
  await openWide(page, 'Instructions').click()

  const wide = wideOf(page, 'Instructions')
  await expect(wide).toBeVisible()
  await expect(wide.getByRole('heading', { name: 'answer: Instructions', level: 2 })).toBeVisible()
  await expect(wide.getByText('The system instructions the model is given, to which the documents of the knowledge are appended. Required.', { exact: true })).toBeVisible()
  await expect(wideText(page, 'Instructions')).toHaveValue(OLD)
  await expect(wide.getByText(`${OLD.length} characters, 1 line`, { exact: true })).toBeVisible()
  await expect(wide.getByText('Edited, not saved.')).toHaveCount(0)

  const NEW = `${OLD}\nThen say where it came from.`
  await wideText(page, 'Instructions').fill(NEW)
  await expect(wide.getByText(`${NEW.length} characters, 2 lines`, { exact: true })).toBeVisible()
  await expect(wide.getByText(`Instructions is “${OLD}” in version 1.`, { exact: true })).toBeVisible()
  // Behind the dialog the page already knows.
  await expect(page.getByText('Edited, not saved.')).toBeVisible()
  await expect(sentenceOf(page)).toHaveText(VALID)

  await wide.getByRole('button', { name: 'Done', exact: true }).click()
  await expect(wide).toHaveCount(0)
  // A closed dialog holds no copy of the text and of the lines under it.
  await expect(page.locator('dialog.wide-editor > *')).toHaveCount(0)
  await expect(instructions(page)).toHaveValue(NEW)
  await expect(panelOf(page).getByText(`Instructions is “${OLD}” in version 1.`, { exact: true })).toBeVisible()
  await expect(openWide(page, 'Instructions')).toBeFocused()

  // What is typed in the panel is seen in the dialog the next time it opens.
  await instructions(page).fill(`${NEW} More.`)
  await openWide(page, 'Instructions').click()
  await expect(wideText(page, 'Instructions')).toHaveValue(`${NEW} More.`)
})

test('Escape closes the wide view, loses nothing, and puts the focus back on the button that opened it', async ({ page }) => {
  await opened(page)
  await openWide(page, 'Instructions').click()
  await wideText(page, 'Instructions').fill(`${OLD} Edited.`)
  await page.keyboard.press('Escape')

  await expect(wideOf(page, 'Instructions')).toHaveCount(0)
  await expect(openWide(page, 'Instructions')).toBeFocused()
  await expect(instructions(page)).toHaveValue(`${OLD} Edited.`)

  // The backdrop closes it too.
  await openWide(page, 'Instructions').click()
  await expect(wideOf(page, 'Instructions')).toBeVisible()
  await page.mouse.click(2, 2)
  await expect(wideOf(page, 'Instructions')).toHaveCount(0)
  await expect(openWide(page, 'Instructions')).toBeFocused()
  await expect(instructions(page)).toHaveValue(`${OLD} Edited.`)
})

test('a JSON field opened wide holds its text as typed and its error, closed and opened again', async ({ page }) => {
  await withNote(page)
  await openWide(page, 'Extra').click()
  const wide = wideOf(page, 'Extra', NOTE)
  await expect(wide).toBeVisible()
  await expect(wide.getByText('This is not valid JSON.')).toHaveCount(0)

  await wideText(page, 'Extra', NOTE).fill('{')
  await expect(wide.getByText('This is not valid JSON.', { exact: true })).toBeVisible()
  await expect(page.getByText('A field holds what cannot be sent: mend it to save.', { exact: true })).toBeVisible()

  await wide.getByRole('button', { name: 'Done', exact: true }).click()
  await expect(wide).toHaveCount(0)
  await expect(page.locator('dialog.wide-editor > *')).toHaveCount(0)
  await expect(panelOf(page).getByLabel('Extra', { exact: true })).toHaveValue('{')
  await expect(panelOf(page).getByText('This is not valid JSON.', { exact: true })).toBeVisible()

  await openWide(page, 'Extra').click()
  await expect(wideText(page, 'Extra', NOTE)).toHaveValue('{')
  await expect(wide.getByText('This is not valid JSON.', { exact: true })).toBeVisible()

  // Mended there, mended everywhere.
  await wideText(page, 'Extra', NOTE).fill('{}')
  await expect(wide.getByText('This is not valid JSON.')).toHaveCount(0)
  await wide.getByRole('button', { name: 'Done', exact: true }).click()
  await expect(page.locator('dialog.wide-editor > *')).toHaveCount(0)
  await expect(panelOf(page).getByText('This is not valid JSON.')).toHaveCount(0)
  await expect(page.getByText('A field holds what cannot be sent: mend it to save.')).toHaveCount(0)
})

test('with the wide view open and an edit made, leaving the page asks, as the closed page does', async ({ page }) => {
  const asked: string[] = []
  page.on('dialog', (dialog) => {
    asked.push(dialog.type())
    void dialog.dismiss()
  })
  await opened(page)
  await openWide(page, 'Instructions').click()
  await wideText(page, 'Instructions').click()
  await wideText(page, 'Instructions').fill(`${OLD} Edited.`)
  await expect(page.getByText('Edited, not saved.')).toBeVisible()

  await page.close({ runBeforeUnload: true })
  await expect.poll(() => asked).toEqual(['beforeunload'])
  expect(page.isClosed()).toBe(false)
  await expect(wideText(page, 'Instructions')).toHaveValue(`${OLD} Edited.`)
})

test('a text of fifty thousand characters opens wide, and the textarea scrolls, not the page', async ({ page }) => {
  await opened(page)
  const before = await page.evaluate(() => document.documentElement.scrollHeight)
  await openWide(page, 'Instructions').click()
  const area = wideText(page, 'Instructions')

  // Fifty lines of a thousand characters: the browser takes a multi-line fill one line at a time, so more lines would test the browser.
  await area.fill(`${'word '.repeat(199)}word\n`.repeat(50))
  await expect(wideOf(page, 'Instructions').getByText('50,000 characters, 51 lines', { exact: true })).toBeVisible()

  const found = await area.evaluate((element) => ({ scrolls: element.scrollHeight > element.clientHeight * 4, height: element.clientHeight }))
  expect(found.scrolls, 'the text scrolls inside the textarea').toBe(true)
  const now = await page.evaluate(() => ({ height: document.documentElement.scrollHeight, window: window.innerHeight }))
  // Behind the dialog the field gains its changed line, a few dozen pixels: the text itself would add thousands.
  expect(now.height - before, 'the page did not grow with the text').toBeLessThanOrEqual(100)
  expect(found.height).toBeLessThan(now.window)
})

test('a built-in trigger has its Input field, and does not say it has no settings', async ({ page }) => {
  // Fails without: the `input` field of the chat trigger's form().
  await opened(page)
  await cardOf(page, 'start').click()

  await expect(panelOf(page).getByLabel('Input', { exact: true })).toBeVisible()
  await expect(panelOf(page).getByText('A trigger has no settings.', { exact: true })).toHaveCount(0)
})

test('"Add a note" stands only while edited; its row takes the focus, the note is posted, kept after a refusal, and cleared by Discard', async ({ page }) => {
  // Fails without: the button "Add a note" and the note's row of Canvas.vue.
  const bodies = await savesAnswered(page, 422, { message: 'note must be text of at most 2,000 characters.' })
  await opened(page)
  await expect(addNote(page)).toHaveCount(0)

  await instructions(page).fill(`${OLD} More.`)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await addNote(page).click()
  await expect(noteOf(page)).toBeFocused()
  await expect(page.getByText('Note for version 2', { exact: true })).toBeVisible()
  await expect(noteOf(page)).toHaveAccessibleDescription("Shown with the version on the versions' page (optional). At most 2,000 characters.")
  await expect(noteOf(page)).toHaveAttribute('maxlength', '2000')
  await expect(addNote(page)).toHaveCount(0)

  await noteOf(page).fill('Softer decline.')
  await saveButton(page, 2).click()
  await expect(page.getByText('note must be text of at most 2,000 characters.', { exact: true })).toBeVisible()
  expect(bodies.map((body) => body.note)).toEqual(['Softer decline.'])
  await expect(noteOf(page)).toHaveValue('Softer decline.')

  page.once('dialog', (dialog) => void dialog.accept())
  await page.getByRole('button', { name: 'Discard edits' }).click()
  await expect(noteOf(page)).toHaveCount(0)
  await instructions(page).fill(`${OLD} Again.`)
  await expect(addNote(page)).toBeVisible()
  await expect(noteOf(page)).toHaveCount(0)
})

test('the note is no edit: Undo back to the version hides its row and keeps its text, and a blank note is posted as null', async ({ page }) => {
  // Fails without: `isEdited` in the row's v-if of Canvas.vue (the row would stand over an unedited graph).
  const bodies = await savesAnswered(page, 500, { message: 'Broken.' })
  await opened(page)
  await instructions(page).fill(`${OLD} More.`)
  await addNote(page).click()
  await noteOf(page).fill('Kept.')

  await page.getByRole('region', { name: 'The graph' }).getByRole('button', { name: /^Undo/ }).click()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(noteOf(page)).toHaveCount(0)
  await instructions(page).fill(`${OLD} More.`)
  await expect(noteOf(page)).toHaveValue('Kept.')

  await noteOf(page).fill('   ')
  await expect(sentenceOf(page)).toHaveText(VALID)
  await saveButton(page, 2).click()
  await expect.poll(() => bodies.length).toBe(1)
  expect(bodies[0]!.note).toBeNull()
})

test('the note row and its field are reached by the keyboard from the save group', async ({ page }) => {
  // Fails without: the button standing first in the save group, before "Save as version N".
  await opened(page)
  await instructions(page).fill(`${OLD} More.`)
  await page.getByRole('button', { name: 'Discard edits' }).focus()
  await page.keyboard.press('Tab')
  await expect(addNote(page)).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(noteOf(page)).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await expect(saveButton(page, 2)).toBeFocused()
})

test('Effort stands in the settings of the model the catalog names efforts for; a value chosen is posted at its path, and Not given is no key', async ({ page }) => {
  // Fails without: the EffortField in the model's settings in ModelSettings.vue.
  await withEfforts(page)
  const bodies = await savesAnswered(page, 500, { message: 'Broken.' })
  await opened(page)
  await expect(effortOf(page)).toHaveCount(0)

  await panelOf(page).getByLabel('Model', { exact: true }).selectOption(MODEL)
  await expect(effortOf(page).locator('option')).toHaveText(['Not given', 'low', 'medium', 'high'])
  await expect(effortOf(page)).toHaveValue('')
  await expect(effortOf(page)).toHaveAccessibleDescription(/^How much the model reasons before it answers; the provider's default when not set\. Stored as options\.output_config\.effort\./)

  // By keyboard: Model, Add a model under it, then Provider; the settings of the model follow the row of its limits.
  await panelOf(page).getByLabel('Model', { exact: true }).focus()
  await page.keyboard.press('Tab')
  await expect(panelOf(page).getByRole('button', { name: 'Add a model', exact: true })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(panelOf(page).getByLabel('Provider', { exact: true })).toBeFocused()
  await panelOf(page).getByLabel('Timeout, seconds', { exact: true }).focus()
  await page.keyboard.press('Tab')
  await expect(effortOf(page)).toBeFocused()

  await effortOf(page).selectOption('high')
  await expect(alsoOf(page)).toHaveCount(0)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await saveButton(page, 2).click()
  await expect.poll(() => bodies.length).toBe(1)
  const answer = bodies[0]!.graph.nodes.find((node) => node.id === 'answer')!
  expect(answer.config.model).toBe(MODEL)
  expect(answer.config.options).toEqual({ output_config: { effort: 'high' } })

  await effortOf(page).selectOption('')
  await saveButton(page, 2).click()
  await expect.poll(() => bodies.length).toBe(2)
  expect(Object.keys(bodies[1]!.graph.nodes.find((node) => node.id === 'answer')!.config)).not.toContain('options')
})

test('an effort chosen, then a model with no choice of effort: the key is listed under Also stored in this node, and kept', async ({ page }) => {
  // Fails without: the keys of options that the model's settings do not draw listed by alsoStored() in values.ts.
  await withEfforts(page)
  await opened(page)
  await panelOf(page).getByLabel('Model', { exact: true }).selectOption(MODEL)
  await effortOf(page).selectOption('high')

  await panelOf(page).getByLabel('Model', { exact: true }).selectOption('claude-haiku-4-5')
  await expect(effortOf(page)).toHaveCount(0)
  await expect(alsoOf(page).getByRole('listitem').filter({ has: page.getByText('options › output_config', { exact: true }) }).getByText('{"effort":"high"}', { exact: true })).toBeVisible()
  await expect(alsoOf(page).getByRole('button', { name: 'Remove options › output_config', exact: true })).toBeVisible()
})

test('a stored effort opens in Effort with nothing edited, and a save of another edit posts it as stored', async ({ page }) => {
  // Fails without: valueAt() read for the select's value (the stored "high" would show as "Not given"), or the held path of the effort among the keys alsoStored() draws (the key would show under Also stored in this node).
  await withEfforts(page)
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { version: { graph: { nodes: { id: string; config: Record<string, unknown> }[] } } }
    const answer = body.version.graph.nodes.find((node) => node.id === 'answer')!
    answer.config = { ...answer.config, model: MODEL, options: { output_config: { effort: 'high' } } }
    await route.fulfill({ response, json: body })
  })
  const bodies = await savesAnswered(page, 500, { message: 'Broken.' })
  await opened(page)

  await expect(effortOf(page)).toHaveValue('high')
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(alsoOf(page)).toHaveCount(0)
  await expect(saveButton(page, 2)).toHaveAttribute('aria-disabled', 'true')

  await instructions(page).fill(`${OLD} More.`)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await saveButton(page, 2).click()
  await expect.poll(() => bodies.length).toBe(1)
  expect(bodies[0]!.graph.nodes.find((node) => node.id === 'answer')!.config.options).toEqual({ output_config: { effort: 'high' } })
})

test('a save makes version 2, opens it with the new words, and leaves version 1 as it was', async ({ page }) => {
  const saves: Request[] = []
  page.on('request', (request) => isSave(request) && saves.push(request))
  const NEW = 'Answer from the documents in two short paragraphs.'
  await opened(page)

  await instructions(page).fill(NEW)
  await expect(sentenceOf(page)).toHaveText(VALID)
  await addNote(page).click()
  await noteOf(page).fill('Two paragraphs now.')
  const made = page.waitForResponse((response) => isSave(response.request()))
  await saveButton(page, 2).click()
  expect((await made).status()).toBe(201)

  await expect(page).toHaveURL(new RegExp(`${CANVAS}/2$`))
  await expect(page.getByRole('heading', { name: 'Editable, version 2', level: 1 })).toBeVisible()
  await expect(page.getByText('Saved as version 2. It is a draft: it answers nobody until it is evaluated and activated.', { exact: true })).toBeVisible()
  expect(saves).toHaveLength(1)
  await cardOf(page, 'answer').click()
  await expect(instructions(page)).toHaveValue(NEW)
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)

  // The note went with the save, and the move left no note behind: a new edit offers the button again.
  await instructions(page).fill(`${NEW} Again.`)
  await expect(addNote(page)).toBeVisible()
  await expect(noteOf(page)).toHaveCount(0)
  await instructions(page).fill(NEW)

  // What the API holds: version 1 as it was, version 2 a draft with the new words, and an author or none.
  const one = await stored(page.request, 1)
  const two = await stored(page.request, 2)
  expect(instructionsOf(one)).toBe(OLD)
  expect(instructionsOf(two)).toBe(NEW)
  expect(two.state).toBe('draft')
  // The demo has no login, so nobody is named.
  expect(two.author).toBeNull()
  expect(two.number).toBe(2)
  expect(two.note).toBe('Two paragraphs now.')

  // The words are said once: a reload does not say them again.
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Editable, version 2', level: 1 })).toBeVisible()
  await expect(page.getByText('Saved as version 2.')).toHaveCount(0)
})

test('a graph that equals a version the flow holds makes none, and says which', async ({ page }) => {
  await opened(page, 2)
  const before = await stored(page.request, 2)

  // Version 1's words put back on version 2: the graph is version 1's.
  await instructions(page).fill(OLD)
  await expect(sentenceOf(page)).toHaveText(VALID)
  const answered = page.waitForResponse((response) => isSave(response.request()))
  await saveButton(page, 3).click()
  expect((await answered).status()).toBe(200)

  // The sentence and, in the same status, the link to the version that holds the graph.
  await expect(page.getByRole('status').filter({ hasText: 'Nothing differs' })).toHaveText('Nothing differs from version 1: no version was made. Open version 1')
  const link = page.getByRole('link', { name: 'Open version 1', exact: true })
  await expect(link).toHaveAttribute('href', `${CANVAS}/1`)
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/2$`))
  await expect(instructions(page)).toHaveValue(OLD)

  // No version 3, and version 2 is as it was.
  const list = (await (await page.request.get('/plexus/api/flows/editable/versions')).json()) as { versions: { number: number }[] }
  expect(list.versions.map((one) => one.number).sort()).toEqual([1, 2])
  expect(instructionsOf(await stored(page.request, 2))).toBe(instructionsOf(before))
})

test('the check and the save are refused to a request without the token, and nothing is stored', async ({ page }) => {
  const list = async () => (await (await page.request.get('/plexus/api/flows/editable/versions')).json()) as { versions: { id: number; number: number }[] }
  const before = await list()
  const one = before.versions.find((version) => version.number === 1)!
  const read = (await (await page.request.get(`/plexus/api/versions/${one.id}`)).json()) as { version: { graph: unknown } }
  // A sound body, whole: only the token is missing.
  const headers = { Accept: 'application/json' }

  const check = await page.request.post('/plexus/api/graphs/check', { data: { graph: read.version.graph }, headers })
  expect(check.status()).toBe(419)
  const save = await page.request.post('/plexus/api/flows/editable/versions', { data: { graph: read.version.graph, from: one.id }, headers })
  expect(save.status()).toBe(419)

  expect(await list()).toEqual(before)
})

test('leaving with an edit asks first: staying keeps it, leaving goes', async ({ page }) => {
  const question = 'Leave without saving? Your edits to version 1 are not stored.'
  const asked: string[] = []
  let answer: 'dismiss' | 'accept' = 'dismiss'
  page.on('dialog', (dialog) => {
    asked.push(dialog.type() === 'confirm' ? dialog.message() : `a ${dialog.type()} dialog`)
    void (answer === 'dismiss' ? dialog.dismiss() : dialog.accept())
  })
  await opened(page)
  await instructions(page).fill(`${OLD} Edited.`)
  await expect(page.getByText('Edited, not saved.')).toBeVisible()

  // The breadcrumb's Flows.
  const flows = page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Flows' })
  await flows.click()
  await expect.poll(() => asked).toEqual([question])
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/1$`))
  await expect(instructions(page)).toHaveValue(`${OLD} Edited.`)

  // Another version of the picker, opened with "Open".
  const picker = page.getByLabel('Version', { exact: true })
  await picker.selectOption('2')
  await page.getByRole('button', { name: 'Open', exact: true }).click()
  await expect.poll(() => asked).toEqual([question, question])
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/1$`))
  await expect(picker).toHaveValue('1')
  await expect(instructions(page)).toHaveValue(`${OLD} Edited.`)

  answer = 'accept'
  await picker.selectOption('2')
  await page.getByRole('button', { name: 'Open', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/2$`))
  expect(asked).toEqual([question, question, question])
  await cardOf(page, 'answer').click()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(instructions(page)).toHaveValue('Answer from the documents in two short paragraphs.')

  // Back on version 1 with an edit, the Flows link leaves when it is answered "leave".
  await opened(page)
  await instructions(page).fill(`${OLD} Edited again.`)
  await flows.click()
  await expect(page).toHaveURL(/\/plexus\/flows$/)
  expect(asked).toEqual([question, question, question, question])
})

test('agreeing to open another version gives the edits up at once, not when that version has loaded', async ({ page }) => {
  const asked: string[] = []
  page.on('dialog', (dialog) => {
    asked.push(dialog.type() === 'confirm' ? dialog.message() : `a ${dialog.type()} dialog`)
    void dialog.accept()
  })
  await opened(page)
  await instructions(page).fill(`${OLD} Edited.`)
  await expect(page.getByText('Edited, not saved.')).toBeVisible()

  // The other version's read is held: the page is still on what it has of this one, and loading.
  const two = await stored(page.request, 2)
  let release = (): void => {}
  const held = new Promise<void>((resolve) => (release = resolve))
  await page.route(`**/plexus/api/versions/${two.id}`, async (route) => {
    await held
    await route.fallback()
  })
  await page.getByLabel('Version', { exact: true }).selectOption('2')
  await page.getByRole('button', { name: 'Open', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`${CANVAS}/2$`))

  // Leaving the site now asks nothing: the edits were given up with the answer "leave".
  await page.goto('/plexus/flows')
  release()
  await expect(page.getByRole('heading', { name: 'Flows', level: 1 })).toBeVisible()
  expect(asked).toEqual(['Leave without saving? Your edits to version 1 are not stored.'])
})

test.describe('one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('sees the settings as stored, no way to edit or save, and sends nothing but GET', async ({ page }) => {
    // The page's clock is the test's: the check's debounce is run past, not waited for.
    await page.clock.install()
    const sent = writesOf(page)
    const requests: string[] = []
    page.on('request', (request) => requests.push(`${request.method()} ${new URL(request.url()).pathname}`))
    await page.goto(`${CANVAS}/1`)
    await expect(page.locator('.vue-flow__node')).toHaveCount(5)
    await cardOf(page, 'answer').click()
    const panel = panelOf(page)

    await expect(panel.getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
    await expect(panel.getByText('Settings, as stored', { exact: true })).toBeVisible()
    await expect(panel.getByText(OLD, { exact: true })).toBeVisible()
    await expect(panel.getByRole('textbox')).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Save as version/ })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)
    await expect(page.getByText('Nothing is edited.')).toHaveCount(0)
    await expect(page.getByText('Saving makes version')).toHaveCount(0)
    await expect(sentenceOf(page)).toHaveText(VALID)

    await pastTheCheck(page)
    expect(sent).toEqual([])
    expect(requests.filter((one) => !one.startsWith('GET '))).toEqual([])
  })
})
