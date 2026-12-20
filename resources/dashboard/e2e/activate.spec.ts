import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'
import { storedTextOf, typeInto } from './values'

// Activating a version, from the canvas and from the list of versions, against the demo's seeded flow `releasable`
// (workbench/database/seeders/DemoSeeder.php): version 1, a chat trigger and an output, is active; version 2, which calls
// no model either, is a draft; version 3, with an agent and no evaluation, is a draft that may not be activated. The demo
// has no login: it allows activating unless a request carries a header that takes the ability away.
//
// The tests share one database with the rest of the run, and one of them activates version 2. They run in the order
// written: those before "version 2 is activated from the canvas" only look, open and close, and find version 1 active;
// those after it find version 2 active and version 1 retired. Nothing outside this file opens `releasable`, and the file
// needs a demo that is fresh: `make ui-e2e` starts one.
test.describe.configure({ mode: 'serial' })

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const CANVAS = '/plexus/flows/releasable/versions'
const NEEDS_EVALUATION = 'A version that calls a model needs a passed evaluation.'
const UNSAVED = 'Save or discard your edits to evaluate or activate.'
const QUESTION = 'Version 1 answers now: version 2 of Releasable will answer in its place, and version 1 is retired.'
const ON_AT_ONCE = "This version's trigger was turned on before: it starts runs as soon as the version is active."
const LATER = 'A component this version uses has changed since it was made: draft it again and evaluate it.'

test.use({ viewport: { width: 1280, height: 900 } })

const activateOf = (page: Page) => page.getByRole('button', { name: 'Activate', exact: true })
const evaluateOf = (page: Page) => page.getByRole('button', { name: 'Evaluate', exact: true })
const rowButtonOf = (page: Page, number: number) => page.getByRole('button', { name: `Activate version ${number}`, exact: true })
const dialogOf = (page: Page) => page.getByRole('dialog', { name: 'Activate version 2?', exact: true })
const cardOf = (page: Page, number: number) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${number}`, level: 2, exact: true }) })
const pickerOf = (page: Page) => page.getByLabel('Version', { exact: true })
const isActivate = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/versions\/\d+\/activate$/.test(request.url())

/** The states of `releasable`'s versions as the API holds them, by number. */
async function states(page: Page): Promise<Record<number, string>> {
  const read = (await (await page.request.get('/plexus/api/flows/releasable/versions')).json()) as { versions: { number: number; state: string }[] }

  return Object.fromEntries(read.versions.map((version) => [version.number, version.state]))
}

/** The id of a version of `releasable`. */
async function idOf(page: Page, number: number): Promise<number> {
  const read = (await (await page.request.get('/plexus/api/flows/releasable/versions')).json()) as { versions: { id: number; number: number }[] }

  return read.versions.find((version) => version.number === number)!.id
}

/** The first eight characters of the hash of a version of `releasable`, as the picker's options say it. */
async function shortOf(page: Page, number: number): Promise<string> {
  const read = (await (await page.request.get('/plexus/api/flows/releasable/versions')).json()) as { versions: { number: number; hash: string }[] }

  return read.versions.find((version) => version.number === number)!.hash.slice(0, 8)
}

/** The words that describe a control: the elements its `aria-describedby` names. */
async function describedBy(control: Locator, page: Page): Promise<string[]> {
  const ids = ((await control.getAttribute('aria-describedby')) ?? '').split(' ').filter((id) => id !== '')

  return Promise.all(ids.map(async (id) => (await page.locator(`[id="${id}"]`).textContent())?.trim() ?? ''))
}

/** Every activation the page sends from now on. */
function activationsOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => isActivate(request) && sent.push(request))

  return sent
}

/** Every read of `releasable`'s versions, the list or one version, the page makes from now on. */
function readsOf(page: Page): Request[] {
  const made: Request[] = []
  page.on('request', (request) => {
    if (request.method() === 'GET' && /\/plexus\/api\/(flows\/releasable\/versions|versions\/\d+)$/.test(request.url())) {
      made.push(request)
    }
  })

  return made
}

/** Two frames of the page: what a press began has been drawn, and a read it began has been sent. */
const twoFrames = (page: Page): Promise<unknown> => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))

/**
 * Waits until the button stands still: a layout being saved has been answered (the first opening of a canvas by one
 * who may change saves the places a moment after the drawing, and the bar may move with it), and the button is where
 * it was two frames before. A forced click checks no target, so one that lands during a reflow would miss.
 */
async function standingStill(page: Page, button: Locator): Promise<void> {
  const layout = page.getByRole('status', { name: 'Layout', exact: true })
  if ((await layout.count()) > 0) {
    await expect(layout).not.toHaveText('Saving the layout…')
  }

  await expect
    .poll(async () => {
      const before = await button.boundingBox()
      await twoFrames(page)

      return JSON.stringify(before) === JSON.stringify(await button.boundingBox())
    })
    .toBe(true)
}

/**
 * Presses a button that says it cannot act, as a hand would, once it stands still, and lets the page settle: two
 * frames, after which a dialog it opened would be open and a read it began would have been sent. Then nothing was
 * opened, nothing read, and the button keeps the focus.
 */
async function pressedInert(page: Page, button: Locator): Promise<void> {
  await standingStill(page, button)
  const reads = readsOf(page)
  await button.click({ force: true })
  await twoFrames(page)

  await expect(button).toBeFocused()
  expect(reads).toEqual([])
  await expect(page.getByRole('dialog')).toHaveCount(0)
}

async function canvasOpened(page: Page, number: number): Promise<void> {
  await page.goto(`${CANVAS}/${number}`)
  await expect(page.getByRole('heading', { name: `Releasable, version ${number}`, level: 1 })).toBeVisible()
  await expect(page.getByRole('status', { name: "The graph's state", exact: true })).toHaveText(/^The graph is valid: /)
}

async function versionsOpened(page: Page): Promise<void> {
  await page.goto(CANVAS)
  await expect(cardOf(page, 3)).toBeVisible()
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

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('version 3 calls a model and has no evaluation: on the canvas Activate says why and opens nothing', async ({ page }) => {
  const sent = activationsOf(page)
  await canvasOpened(page, 3)

  await expect(activateOf(page)).toHaveAttribute('aria-disabled', 'true')
  expect(await describedBy(activateOf(page), page)).toEqual([NEEDS_EVALUATION])
  await expect(page.getByText(NEEDS_EVALUATION, { exact: true })).toBeVisible()

  // Pressed all the same, as a hand would: a button that says it cannot act is still a button.
  await pressedInert(page, activateOf(page))
  expect(sent).toEqual([])
})

type Box = { x: number; y: number; width: number; height: number }

/** The shortest distance between two boxes: 0 when they touch or overlap. */
function apart(a: Box, b: Box): number {
  const dx = Math.max(0, a.x - (b.x + b.width), b.x - (a.x + a.width))
  const dy = Math.max(0, a.y - (b.y + b.height), b.y - (a.y + a.height))

  return Math.hypot(dx, dy)
}

/** Whether a reason stands with its button: on the same row as it, or directly above it. */
function standsWith(reason: Box, button: Box): boolean {
  const sameRow = reason.y < button.y + button.height && button.y < reason.y + reason.height
  const above = reason.y + reason.height <= button.y + 1 && button.y - (reason.y + reason.height) <= 12

  return sameRow || above
}

for (const width of [375, 1280]) {
  test(`at ${width} px, on the canvas of version 3, each reason stands with its own button: Activate's, then Save's, and Evaluate has none`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await canvasOpened(page, 3)
    const save = page.getByRole('button', { name: /^Save as version \d+$/ })
    await expect(activateOf(page)).toHaveAttribute('aria-disabled', 'true')
    await expect(save).toHaveAttribute('aria-disabled', 'true')
    expect(await describedBy(activateOf(page), page)).toEqual([NEEDS_EVALUATION])
    expect(await describedBy(save, page)).toEqual(['Nothing is edited.'])
    await expect(evaluateOf(page)).not.toHaveAttribute('aria-disabled', 'true')
    expect(await describedBy(evaluateOf(page), page)).toEqual([])

    const activateWhy = (await page.getByText(NEEDS_EVALUATION, { exact: true }).boundingBox())!
    const saveWhy = (await page.getByText('Nothing is edited.', { exact: true }).boundingBox())!
    const activate = (await activateOf(page).boundingBox())!
    const saving = (await save.boundingBox())!
    const evaluating = (await evaluateOf(page).boundingBox())!

    expect(standsWith(activateWhy, activate)).toBe(true)
    expect(apart(activateWhy, activate)).toBeLessThan(apart(activateWhy, evaluating))
    expect(standsWith(saveWhy, saving)).toBe(true)
    expect(apart(activateWhy, activate)).toBeLessThan(apart(activateWhy, saving))
    expect(apart(saveWhy, saving)).toBeLessThan(apart(saveWhy, activate))
    // In the buttons' order: Activate's group, then Save's.
    expect(activate.y < saving.y || (activate.y === saving.y && activate.x < saving.x)).toBe(true)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
}

const NO_FILE_EVALUATION = 'The file carries no evaluation: only one that passed and still counts goes with it.'

for (const width of [1920, 1280, 375]) {
  test(`at ${width} px, on Versions, Evaluate and Activate have a row of their own under the other actions, and Activate's reason stands in it`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await versionsOpened(page)
    const card = cardOf(page, 3)
    expect(await describedBy(rowButtonOf(page, 3), page)).toEqual([NEEDS_EVALUATION])

    const others = [
      card.getByRole('link', { name: 'Open the canvas', exact: true }),
      card.getByRole('button', { name: /graph$/ }),
      card.getByRole('link', { name: 'Export to a file', exact: true }),
    ]
    const group = await rowButtonOf(page, 3).evaluateHandle((element) => element.parentElement)
    const activate = (await rowButtonOf(page, 3).boundingBox())!
    const why = (await card.getByText(NEEDS_EVALUATION, { exact: true }).boundingBox())!
    const evaluate = card.getByRole('button', { name: 'Evaluate version 3', exact: true })
    const fileNote = (await card.getByText(NO_FILE_EVALUATION, { exact: true }).boundingBox())!

    // The reason is in Activate's own group, beside the button or directly under it, and no other action is in it.
    expect(await card.getByText(NEEDS_EVALUATION, { exact: true }).evaluate((element, parent) => element.parentElement === parent, group)).toBe(true)
    expect(why.y).toBeLessThanOrEqual(activate.y + activate.height + 12)
    expect(why.y + why.height).toBeGreaterThan(activate.y)
    for (const other of others) {
      const at = (await other.boundingBox())!
      expect(await other.evaluate((element, parent) => element.parentElement === parent, group)).toBe(false)
      // Every other action, and what is said of the file, is above Activate: nothing stands between it and its reason.
      expect(at.y + at.height).toBeLessThanOrEqual(activate.y)
      expect(apart(why, activate)).toBeLessThan(apart(why, at))
    }
    expect(fileNote.y + fileNote.height).toBeLessThanOrEqual(activate.y)

    // Evaluate is the row's first button, at the left edge of the actions above it, and Activate follows it.
    const evaluating = (await evaluate.boundingBox())!
    const opening = (await others[0]!.boundingBox())!
    expect(await evaluate.evaluate((element, parent) => element.parentElement === parent, group)).toBe(true)
    expect(evaluating.x).toBe(opening.x)
    expect(evaluating.y).toBeGreaterThanOrEqual(opening.y + opening.height)
    expect(activate.x).toBeGreaterThan(evaluating.x + evaluating.width)

    // A version that may be activated has its Evaluate and Activate in the same places: a row under the other actions.
    const open = (await cardOf(page, 2).getByRole('link', { name: 'Open the canvas', exact: true }).boundingBox())!
    const first = (await cardOf(page, 2).getByRole('button', { name: 'Evaluate version 2', exact: true }).boundingBox())!
    const live = (await rowButtonOf(page, 2).boundingBox())!
    expect(first.y).toBeGreaterThanOrEqual(open.y + open.height)
    expect(first.x).toBe(open.x)
    expect(live.y).toBe(first.y)
    expect(live.x).toBeGreaterThan(first.x + first.width)
    expect(activate.x).toBe(live.x)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
}

test('on Versions, version 3 says why it cannot be activated, version 2 may be, and the active version 1 has no Activate', async ({ page }) => {
  const sent = activationsOf(page)
  await versionsOpened(page)

  await expect(rowButtonOf(page, 3)).toHaveAttribute('aria-disabled', 'true')
  expect(await describedBy(rowButtonOf(page, 3), page)).toEqual([NEEDS_EVALUATION])
  await expect(cardOf(page, 3).getByText(NEEDS_EVALUATION, { exact: true })).toBeVisible()
  await expect(rowButtonOf(page, 2)).not.toHaveAttribute('aria-disabled', 'true')
  await expect(rowButtonOf(page, 1)).toHaveCount(0)
  await expect(cardOf(page, 1).getByText('Active', { exact: true })).toBeVisible()

  await pressedInert(page, rowButtonOf(page, 3))
  expect(sent).toEqual([])
})

test('with an edit not saved, one sentence says to save or discard it, for Evaluate and Activate; the edit changed back, both may act again', async ({ page }) => {
  await canvasOpened(page, 2)
  await expect(page.getByText('Version 1 is active.', { exact: true })).toBeVisible()
  await expect(activateOf(page)).not.toHaveAttribute('aria-disabled', 'true')

  await page.locator('.vue-flow__node[data-id="reply"]').click()
  const text = page.getByRole('complementary').getByLabel('Text', { exact: true })
  expect(await storedTextOf(text)).toBe('Hello. How can I help?')
  await typeInto(text, 'Hello. How may I help?')
  await expect(page.getByText('Edited, not saved. Version 1 is active.', { exact: true })).toBeVisible()
  await expect(activateOf(page)).toHaveAttribute('aria-disabled', 'true')
  expect(await describedBy(activateOf(page), page)).toEqual([UNSAVED])
  await expect(evaluateOf(page)).toHaveAttribute('aria-disabled', 'true')
  expect(await describedBy(evaluateOf(page), page)).toEqual([UNSAVED])
  await expect(page.getByText(UNSAVED, { exact: true })).toHaveCount(1)

  await pressedInert(page, activateOf(page))
  await pressedInert(page, evaluateOf(page))

  await text.fill('Hello. How can I help?')
  await expect(page.getByText('Version 1 is active.', { exact: true })).toBeVisible()
  await expect(activateOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  await expect(evaluateOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  await expect(page.getByText(UNSAVED, { exact: true })).toHaveCount(0)
})

test('version 2\'s dialog names version 1 as the one that answers now; Cancel and Escape change nothing and give focus back', async ({ page }) => {
  const sent = activationsOf(page)
  await canvasOpened(page, 2)

  await activateOf(page).click()
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page).getByText(QUESTION, { exact: true })).toBeVisible()
  // A grave act: focus starts on Cancel.
  await expect(dialogOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await expect(dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true })).toBeVisible()
  await scan(page)

  await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(activateOf(page)).toBeFocused()

  // By keyboard alone: Enter opens it, Escape closes it.
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(activateOf(page)).toBeFocused()

  // And Enter on Cancel, reached by Tab from the other button. The dialog opens once the page has read again.
  await page.keyboard.press('Enter')
  await expect(dialogOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true })).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(activateOf(page)).toBeFocused()

  expect(sent).toEqual([])
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

// Fails without: the paragraph of a trigger that comes on at once in the dialog that activates a version.
test('where the read says the trigger would be on at once, version 2\'s dialog says so and is described by it; Escape changes nothing', async ({ page }) => {
  const sent = activationsOf(page)
  await page.route('**/plexus/api/flows/releasable/versions', async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { versions: { number: number; trigger_on?: boolean }[] }
    for (const version of body.versions) {
      version.trigger_on = version.number === 2
    }
    await route.fulfill({ response: answer, json: body })
  })
  await versionsOpened(page)

  await rowButtonOf(page, 2).click()
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page).getByText(ON_AT_ONCE, { exact: true })).toBeVisible()
  expect(await describedBy(dialogOf(page), page)).toEqual([ON_AT_ONCE])

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  expect(sent).toEqual([])
})

// Fails without: the version's `times_misfit` drawn in the dialog, which describes it; the press is not stopped by it.
test("where a time of the flow gives what version 2 does not take, version 2's dialog says so and its button stays", async ({ page }) => {
  const misfit = 'The time morning gives an input that version 2 does not take: order is required. Its runs are refused until the time is changed.'
  const sent = activationsOf(page)
  await page.route('**/plexus/api/flows/releasable/versions', async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { versions: { number: number; times_misfit?: string[] }[] }
    for (const version of body.versions) {
      version.times_misfit = version.number === 2 ? [misfit] : []
    }
    await route.fulfill({ response: answer, json: body })
  })
  await versionsOpened(page)

  await rowButtonOf(page, 2).click()
  await expect(dialogOf(page).getByText(misfit, { exact: true })).toBeVisible()
  expect(await describedBy(dialogOf(page), page)).toEqual([misfit])
  await expect(dialogOf(page).getByRole('button', { name: 'Activate version 2' })).not.toHaveAttribute('aria-disabled', 'true')
  await scan(page)

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  expect(sent).toEqual([])
})

// Fails without: the dialog's notes held to its width where a time's sentence is long.
for (const width of [375, 768, 1280, 1920, 2560]) {
  test(`at ${width} px version 2's dialog with a time it does not take stands whole in the window`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    const misfit = 'The time morning gives an input that version 2 does not take: order is required; tone must be one of warm, plain. Its runs are refused until the time is changed.'
    await page.route('**/plexus/api/flows/releasable/versions', async (route) => {
      const answer = await route.fetch()
      const body = (await answer.json()) as { versions: { number: number; times_misfit?: string[] }[] }
      for (const version of body.versions) {
        version.times_misfit = version.number === 2 ? [misfit] : []
      }
      await route.fulfill({ response: answer, json: body })
    })
    await versionsOpened(page)

    await rowButtonOf(page, 2).click()
    await expect(dialogOf(page).getByText(misfit, { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/activate/times-misfit-${width}.png`, animations: 'disabled' })
  })
}

// Fails without: the `trigger_on` of the version's own answer, which the canvas reads, handed to the dialog.
test('the dialog from the canvas says so too, by what the version itself answers; Escape changes nothing', async ({ page }) => {
  const sent = activationsOf(page)
  await page.route('**/plexus/api/versions/*', async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { version: { trigger_on?: boolean } }
    body.version.trigger_on = true
    await route.fulfill({ response: answer, json: body })
  })
  await canvasOpened(page, 2)

  await activateOf(page).click()
  await expect(dialogOf(page).getByText(ON_AT_ONCE, { exact: true })).toBeVisible()

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  expect(sent).toEqual([])
})

test('a refusal that arrives after the page was read is said in the dialog, which stays; nothing is activated', async ({ page }) => {
  await page.route('**/plexus/api/versions/*/activate', (route) => route.fulfill({ status: 409, json: { message: LATER, notes: [] } }))
  await versionsOpened(page)

  await rowButtonOf(page, 2).click()
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page).getByText(QUESTION, { exact: true })).toBeVisible()
  const reads = readsOf(page)
  await dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true }).click()

  const alert = dialogOf(page).getByRole('alert')
  await expect(alert).toHaveText(LATER)
  await expect(alert).toBeFocused()
  // A refusal says the page was stale: the list behind the dialog is read again.
  await expect.poll(() => reads.filter((request) => request.url().endsWith('/plexus/api/flows/releasable/versions')).length).toBe(1)
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true })).not.toHaveAttribute('aria-disabled', 'true')
  await scan(page)

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(rowButtonOf(page, 2)).toBeFocused()
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

test('the list is read again when Activate is pressed: the dialog names the version that answers by then, and a double press opens it once', async ({ page }) => {
  const sent = activationsOf(page)
  let reads = 0
  // The first read is the page's own; any read after it answers that version 3 became active meanwhile.
  await page.route('**/plexus/api/flows/releasable/versions', async (route) => {
    reads++
    if (reads === 1) {
      await route.fallback()

      return
    }
    const answer = await route.fetch()
    const body = (await answer.json()) as { versions: { number: number; state: string }[] }
    for (const version of body.versions) {
      version.state = version.number === 3 ? 'active' : version.number === 1 ? 'retired' : version.state
    }
    await route.fulfill({ response: answer, json: body })
  })
  await versionsOpened(page)
  expect(reads).toBe(1)

  await rowButtonOf(page, 2).dblclick()
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page).getByText('Version 3 answers now: version 2 of Releasable will answer in its place, and version 3 is retired.', { exact: true })).toBeVisible()
  expect(reads).toBe(2)

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  expect(sent).toEqual([])
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

test('on Versions, when the list cannot be read again, Activate opens nothing and the card says so; the next press that reads opens the dialog', async ({ page }) => {
  // Fails without: "if (!came)" in activate() of Versions.vue
  const UNREAD = 'The versions could not be read again: try once more, or reload the page.'
  const sent = activationsOf(page)
  // The list's read answers a made 500 (a final answer, never tried again) while `failing` is set, and the real one otherwise.
  let failing = false
  await page.route('**/plexus/api/flows/releasable/versions', (route) => (failing ? route.fulfill({ status: 500, json: { message: 'no' } }) : route.fallback()))
  await versionsOpened(page)

  failing = true
  await rowButtonOf(page, 2).focus()
  await page.keyboard.press('Enter')

  await expect(cardOf(page, 2).getByText(UNREAD, { exact: true })).toBeVisible()
  await expect(heardOf(page, UNREAD)).toHaveText(UNREAD)
  expect(await isDrawn(heardOf(page, UNREAD))).toBe(false)
  // Said once to the eye, in the card of the button that was pressed.
  await expect(page.getByRole('article').getByText(UNREAD, { exact: true })).toHaveCount(1)
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(rowButtonOf(page, 2)).toBeVisible()
  await expect(rowButtonOf(page, 2)).toBeFocused()
  await scan(page)

  failing = false
  await page.keyboard.press('Enter')

  await expect(dialogOf(page)).toBeVisible()
  await expect(page.getByText(UNREAD, { exact: true })).toHaveCount(0)

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  expect(sent).toEqual([])
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

test("on Versions, when the list's read gets no answer, Activate says so after ten seconds and opens nothing; the next press that reads opens the dialog", async ({ page }) => {
  // Fails without: the limit's timer of a quiet read in read() (resource.ts)
  // Modelled on the test above, with the page's clock as the test's (see evaluate.spec.ts): the list's read is held, and the
  // page gives it up after ten seconds.
  const UNREAD = 'The versions could not be read again: try once more, or reload the page.'
  const sent = activationsOf(page)
  await page.clock.install()
  let holding = false
  let letGo: () => void = () => {}
  const held = new Promise<void>((resolve) => (letGo = resolve))
  await page.route('**/plexus/api/flows/releasable/versions', async (route) => {
    if (!holding) {
      await route.fallback()

      return
    }

    await held
    try {
      await route.abort()
    } catch {
      // The page has aborted the request by now.
    }
  })
  await versionsOpened(page)

  holding = true
  await rowButtonOf(page, 2).focus()
  await page.keyboard.press('Enter')
  await page.clock.runFor(9_000)
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(cardOf(page, 2).getByText(UNREAD, { exact: true })).toHaveCount(0)

  await page.clock.runFor(2_000)
  await expect(cardOf(page, 2).getByText(UNREAD, { exact: true })).toBeVisible()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(rowButtonOf(page, 2)).toBeFocused()

  holding = false
  letGo()
  await page.keyboard.press('Enter')

  await expect(dialogOf(page)).toBeVisible()
  await expect(page.getByText(UNREAD, { exact: true })).toHaveCount(0)

  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  expect(sent).toEqual([])
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

/** The page's line for a screen reader: there from the start, never drawn (what is seen is said in the card). */
const heardOf = (page: Page, words: string) => page.getByRole('status').filter({ hasText: words })
const isDrawn = (line: Locator) => line.evaluate((element) => !element.classList.contains('sr-only'))

/** Answers every read of `releasable`'s list after the page's first with what `change` makes of each version, and `may` of what the reader may do. */
async function listChangedAfterFirst(
  page: Page,
  change: (version: { number: number; state: string; why_not_activatable: string | null }) => void,
  may: (can: { activate: boolean }) => void = () => {},
): Promise<void> {
  let reads = 0
  await page.route('**/plexus/api/flows/releasable/versions', async (route) => {
    reads++
    if (reads === 1) {
      await route.fallback()

      return
    }
    const answer = await route.fetch()
    const body = (await answer.json()) as { versions: { number: number; state: string; why_not_activatable: string | null }[]; can: { activate: boolean } }
    body.versions.forEach(change)
    may(body.can)
    await route.fulfill({ response: answer, json: body })
  })
}

test('on Versions, when the read finds the version already active, its card says so where the button was, in a window scrolled down the list, and the focus goes to the heading', async ({ page }) => {
  // A window so low that the card of version 2 is under its bottom: reaching the button scrolls the page's top away.
  await page.setViewportSize({ width: 1280, height: 420 })
  const sent = activationsOf(page)
  await listChangedAfterFirst(page, (version) => {
    version.state = version.number === 2 ? 'active' : version.number === 1 ? 'retired' : version.state
  })
  await versionsOpened(page)

  await rowButtonOf(page, 2).focus()
  expect(await page.evaluate(() => window.scrollY)).toBeGreaterThan(0)
  await page.keyboard.press('Enter')

  const seen = cardOf(page, 2).getByText('Version 2 is already active.', { exact: true })
  await expect(seen).toBeInViewport({ ratio: 1 })
  await expect(heardOf(page, 'Version 2 is already active.')).toHaveText('Version 2 is already active.')
  expect(await isDrawn(heardOf(page, 'Version 2 is already active.'))).toBe(false)
  await expect(page.getByText('Version 2 is already active.', { exact: true })).toHaveCount(2)
  await expect(rowButtonOf(page, 2)).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'Versions', level: 1, exact: true })).toBeFocused()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(sent).toEqual([])
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

test('on Versions, when the read finds the permission gone, the card of the button pressed says so, and no Activate is left', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 420 })
  const sent = activationsOf(page)
  await listChangedAfterFirst(
    page,
    () => {},
    (can) => {
      can.activate = false
    },
  )
  await versionsOpened(page)

  await rowButtonOf(page, 2).focus()
  await page.keyboard.press('Enter')

  await expect(cardOf(page, 2).getByText('You may no longer activate a version.', { exact: true })).toBeInViewport({ ratio: 1 })
  await expect(heardOf(page, 'You may no longer activate a version.')).toHaveText('You may no longer activate a version.')
  // Said once to the eye: in the card of the button that was pressed, not in every card.
  await expect(page.getByRole('article').getByText('You may no longer activate a version.', { exact: true })).toHaveCount(1)
  await expect(page.getByRole('button', { name: /^Activate/ })).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'Versions', level: 1, exact: true })).toBeFocused()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(sent).toEqual([])
})

test('on Versions, when the read finds a reason, the page says it, the button says it cannot act and keeps the focus', async ({ page }) => {
  const sent = activationsOf(page)
  await listChangedAfterFirst(page, (version) => {
    version.why_not_activatable = version.number === 2 ? LATER : version.why_not_activatable
  })
  await versionsOpened(page)

  await rowButtonOf(page, 2).focus()
  await page.keyboard.press('Enter')

  await expect(heardOf(page, LATER)).toHaveText(LATER)
  expect(await isDrawn(heardOf(page, LATER))).toBe(false)
  // To the eye the reason stands once, beside its button.
  await expect(cardOf(page, 2).getByText(LATER, { exact: true })).toHaveCount(1)
  await expect(rowButtonOf(page, 2)).toHaveAttribute('aria-disabled', 'true')
  expect(await describedBy(rowButtonOf(page, 2), page)).toEqual([LATER])
  await expect(rowButtonOf(page, 2)).toBeFocused()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(sent).toEqual([])
})

test('on the canvas, when the read finds the version already active, the page says so and the focus goes to its heading', async ({ page }) => {
  const sent = activationsOf(page)
  const id = await idOf(page, 2)
  let reads = 0
  // The first read of the version is the page's own; any after it answers that it became the active one meanwhile.
  await page.route(`**/plexus/api/versions/${id}`, async (route) => {
    reads++
    if (reads === 1) {
      await route.fallback()

      return
    }
    const answer = await route.fetch()
    const body = (await answer.json()) as { version: { state: string } }
    body.version.state = 'active'
    await route.fulfill({ response: answer, json: body })
  })
  await canvasOpened(page, 2)

  await activateOf(page).focus()
  await page.keyboard.press('Enter')

  await expect(page.getByRole('status').filter({ hasText: 'Version 2 is already active.' })).toHaveText('Version 2 is already active.')
  await expect(activateOf(page)).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'Releasable, version 2', level: 1 })).toBeFocused()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(sent).toEqual([])
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

for (const read of ['the version', 'the list'] as const) {
  test(`on the canvas, when ${read} cannot be read again, Activate opens nothing and the page says so; the next press that reads opens the dialog`, async ({ page }) => {
    // Fails without: "if (!came)" in activateNow() of Canvas.vue
    const UNREAD = 'The versions could not be read again: try once more, or reload the page.'
    const sent = activationsOf(page)
    const id = await idOf(page, 2)
    // The read answers a made 500 (a final answer, never tried again) while `failing` is set, and the real one otherwise; the canvas's other reads go on answering.
    let failing = false
    const address = read === 'the version' ? `**/plexus/api/versions/${id}` : '**/plexus/api/flows/releasable/versions'
    await page.route(address, (route) => (failing ? route.fulfill({ status: 500, json: { message: 'no' } }) : route.fallback()))
    await canvasOpened(page, 2)

    failing = true
    await activateOf(page).focus()
    await page.keyboard.press('Enter')

    await expect(heardOf(page, UNREAD)).toHaveText(UNREAD)
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(activateOf(page)).toBeVisible()
    await expect(activateOf(page)).toBeFocused()
    await scan(page)

    failing = false
    await page.keyboard.press('Enter')

    await expect(dialogOf(page)).toBeVisible()
    await expect(page.getByText(UNREAD, { exact: true })).toHaveCount(0)

    await page.keyboard.press('Escape')
    await expect(dialogOf(page)).toHaveCount(0)
    expect(sent).toEqual([])
    expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
  })
}

test('on the canvas, one who lost every right before the question is told so', async ({ page }) => {
  // Fails without: `|| activated !== ''` in the `v-if` of the bar's group that holds the status line.
  // Fails without: `|| reading` in the same `v-if` (the line held before the press is taken out of the page, and another holds the words).
  const sent = activationsOf(page)
  const id = await idOf(page, 2)
  let reads = 0
  // The first read of the version is the page's own; any after it answers that the reader may do nothing at all.
  await page.route(`**/plexus/api/versions/${id}`, async (route) => {
    reads++
    if (reads === 1) {
      await route.fallback()

      return
    }
    const answer = await route.fetch()
    const body = (await answer.json()) as { version: { can: Record<string, boolean> } }
    for (const right of Object.keys(body.version.can)) {
      body.version.can[right] = false
    }
    await route.fulfill({ response: answer, json: body })
  })
  await canvasOpened(page, 2)
  // The bar's status line as it is before the press: the first `p[role="status"]` that a group around Activate holds as its own.
  const line = await activateOf(page).evaluateHandle((button) => {
    for (let at = button.parentElement; at !== null; at = at.parentElement) {
      const found = at.querySelector(':scope > p[role="status"]')

      if (found !== null) {
        return found
      }
    }

    throw new Error('No status line around Activate.')
  })

  await activateOf(page).focus()
  await page.keyboard.press('Enter')

  await expect(page.getByText('You may no longer activate a version.', { exact: true })).toBeVisible()
  expect(await line.evaluate((one) => one.isConnected)).toBe(true)
  expect(await line.evaluate((one) => (one.textContent ?? '').trim())).toBe('You may no longer activate a version.')
  await expect(activateOf(page)).toHaveCount(0)
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(sent).toEqual([])
})

test('on Versions, the words that a version was activated are taken back when another activation starts', async ({ page }) => {
  let answers = 0
  // The first answer says version 2 was activated, though nothing was; the next is a refusal.
  await page.route('**/plexus/api/versions/*/activate', (route) => {
    answers++

    return answers === 1
      ? route.fulfill({
          status: 200,
          json: { version: { id: 0, number: 2, state: 'active' }, flow: { slug: 'releasable', name: 'Releasable', active_version: { id: 0, number: 2 } }, retired: null, notes: [] },
        })
      : route.fulfill({ status: 409, json: { message: LATER, notes: [] } })
  })
  await versionsOpened(page)
  const said = cardOf(page, 2).getByText('Version 2 is active.', { exact: true })
  const heard = heardOf(page, 'Version 2 is active.')

  await rowButtonOf(page, 2).click()
  await dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true }).click()
  await expect(said).toBeVisible()
  await expect(heard).toHaveText('Version 2 is active.')
  expect(await isDrawn(heard)).toBe(false)

  await rowButtonOf(page, 2).click()
  await expect(dialogOf(page)).toBeVisible()
  await expect(said).toHaveCount(0)
  await expect(heard).toHaveCount(0)
  await dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true }).click()
  await expect(dialogOf(page).getByRole('alert')).toHaveText(LATER)
  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(said).toHaveCount(0)
  expect(await states(page)).toEqual({ 1: 'active', 2: 'draft', 3: 'draft' })
})

test('at 375 px the dialog, with a refusal, lies inside the window and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 700 })
  await page.route('**/plexus/api/versions/*/activate', (route) => route.fulfill({ status: 409, json: { message: LATER, notes: [] } }))

  for (const open of [
    async () => {
      await versionsOpened(page)
      await rowButtonOf(page, 2).click()
    },
    async () => {
      await canvasOpened(page, 2)
      await activateOf(page).click()
    },
  ]) {
    await open()
    await expect(dialogOf(page)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)

    await dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true }).click()
    await expect(dialogOf(page).getByRole('alert')).toHaveText(LATER)
    const at = (await dialogOf(page).boundingBox())!
    expect(at.x).toBeGreaterThanOrEqual(15.5)
    expect(at.x + at.width).toBeLessThanOrEqual(375 - 15.5)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    expect(await dialogOf(page).evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
  }
})

test('version 2 is activated from the canvas, by keyboard, by one who may activate and not edit: the page says so, version 1 is retired, and Activate is gone', async ({ page }) => {
  const sent = activationsOf(page)
  // The version as one who may activate and not edit reads it: once it is active, nothing of the bar is theirs but the
  // words that say so, and they must still be there.
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const answer = await route.fetch()
    const body = (await answer.json()) as { version: { can: Record<string, boolean> } }
    body.version.can.edit = false
    await route.fulfill({ response: answer, json: body })
  })
  await canvasOpened(page, 2)
  await expect(page.getByRole('button', { name: /^Save as version/ })).toHaveCount(0)

  await activateOf(page).focus()
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toBeVisible()
  await page.keyboard.press('Tab')
  await expect(dialogOf(page).getByRole('button', { name: 'Activate version 2', exact: true })).toBeFocused()
  await page.keyboard.press('Enter')

  await expect(page.getByRole('status').filter({ hasText: 'Version 2 is active.' })).toHaveText('Version 2 is active.')
  await expect(dialogOf(page)).toHaveCount(0)
  // The page read again moves focus to its heading.
  await expect(page.getByRole('heading', { name: 'Releasable, version 2', level: 1 })).toBeFocused()
  await expect(activateOf(page)).toHaveCount(0)
  await expect(page.getByText('This is the active version.', { exact: true })).toBeVisible()
  await expect(pickerOf(page).locator('option')).toHaveText([
    `Version 3 (${await shortOf(page, 3)}), draft`,
    `Version 2 (${await shortOf(page, 2)}), active`,
    `Version 1 (${await shortOf(page, 1)}), retired`,
  ])
  expect(sent).toHaveLength(1)
  expect(await states(page)).toEqual({ 1: 'retired', 2: 'active', 3: 'draft' })
  await scan(page)
})

test('after it, Versions shows version 2 active with no Activate, and version 1 retired', async ({ page }) => {
  await versionsOpened(page)

  await expect(cardOf(page, 2).getByText('Active', { exact: true })).toBeVisible()
  await expect(rowButtonOf(page, 2)).toHaveCount(0)
  await expect(cardOf(page, 1).getByText('Retired', { exact: true })).toBeVisible()
  // A retired version that calls no model may answer again.
  await expect(rowButtonOf(page, 1)).not.toHaveAttribute('aria-disabled', 'true')
  await expect(rowButtonOf(page, 3)).toHaveAttribute('aria-disabled', 'true')

  await rowButtonOf(page, 1).click()
  const dialog = page.getByRole('dialog', { name: 'Activate version 1?', exact: true })
  await expect(dialog.getByText('Version 2 answers now: version 1 of Releasable will answer in its place, and version 2 is retired.', { exact: true })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
})

for (const [who, headers] of [
  ['one who may only view', VIEWER],
  ['one who may only arrange', ARRANGER],
] as const) {
  test.describe(who, () => {
    test.use({ extraHTTPHeaders: headers })

    test('sees no Activate on the canvas or on Versions, and is refused by the route', async ({ page }) => {
      await canvasOpened(page, 3)
      await expect(page.getByText(NEEDS_EVALUATION)).toHaveCount(0)
      await expect(activateOf(page)).toHaveCount(0)
      await canvasOpened(page, 1)
      await expect(activateOf(page)).toHaveCount(0)

      await versionsOpened(page)
      await expect(page.getByRole('button', { name: /^Activate/ })).toHaveCount(0)
      await expect(page.getByText(NEEDS_EVALUATION)).toHaveCount(0)

      const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
      const answer = await page.request.post(`/plexus/api/versions/${await idOf(page, 1)}/activate`, {
        data: {},
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
      })
      expect(answer.status()).toBe(403)
      expect(await states(page)).toEqual({ 1: 'retired', 2: 'active', 3: 'draft' })
    })
  })
}
