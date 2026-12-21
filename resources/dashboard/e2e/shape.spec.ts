import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// The shape of a graph edited in the node's panel, against the demo's seeded flow `editable`
// (workbench/database/seeders/DemoSeeder.php): `start` (a chat trigger) leads to `answer`, which leads to `route`, whose
// `declined` port leads to `declined` and whose `else` port to `answered`. The demo has no login: it allows editing
// unless a request carries a header that takes the ability away.
//
// The tests on `editable` save no version: other tests of the suite count its seeded versions. Each one opens the page
// afresh, edits, and leaves. The block on `shapable` (further down) saves a version of that flow, which no other test
// reads, and so needs a demo that is fresh: `make ui-e2e` starts one.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PATH = '/plexus/flows/editable/versions/1'

// A window wide enough for the five cards of the seed to lie inside the drawing beside the panel, so that each can be
// clicked; the tests of a width of their own say so.
test.use({ viewport: { width: 1920, height: 1080 } })

const panelOf = (page: Page) => page.getByRole('complementary')
const cards = (page: Page) => page.locator('.vue-flow__node')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const idField = (page: Page) => panelOf(page).getByLabel('Id', { exact: true })
const leadsTo = (page: Page, port: string) => panelOf(page).getByLabel(`${port} leads to`, { exact: true })
const standing = (edited: boolean) => `${edited ? 'Edited, not saved. ' : ''}No version is active yet.`
const NOT_AN_ID = 'An id may hold only letters, digits, - and _.'
/** The list of where each port leads, and the group of what the node reads from the run, in the panel. */
const portsOf = (page: Page) => panelOf(page).getByRole('list').filter({ has: page.getByLabel(/ leads to$/) })
const readsOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Reads from the run' })
const saidOf = (page: Page) => page.getByRole('status', { name: 'Edits', exact: true })

/**
 * Opens the flow, and chooses a node when one is given, once the page knows who reads it: until the registry has come,
 * one who may edit is read as one who may only arrange. So this waits until the list of node types holds its types; one
 * who may not edit has no list, and waits for nothing.
 */
async function opened(page: Page, id?: string): Promise<void> {
  await page.goto(PATH)
  const list = page.locator('button[data-row="start"]')
  await expect(list.or(cards(page).first())).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)

  if (id !== undefined) {
    await choose(page, id)
  }
}

async function choose(page: Page, id: string): Promise<void> {
  // The list's row by its `data-row`: with several chosen, the panel's lines are buttons of the same name.
  const line = page.locator(`button[data-row="${id}"]`)
  const card = cardOf(page, id)
  await expect(line.or(card)).toBeVisible()

  if (await line.isVisible()) {
    await line.click()
  } else {
    // A card the drawing does not show whole (a narrower drawing, beside the list of node types) is shown by fitting the view.
    const drawing = (await page.locator('.vue-flow').boundingBox())!
    const at = (await card.boundingBox())!

    if (at.x < drawing.x || at.y < drawing.y || at.x + at.width > drawing.x + drawing.width || at.y + at.height > drawing.y + drawing.height) {
      await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    }

    await card.click()
  }

  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** What an axe scan finds against WCAG 2.1 A and AA; as the suite's other scans do. */
async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

/** The words of the option a select shows. */
const shown = (select: Locator) => select.locator('option:checked')

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a port set to another node and back: the page says it is edited, then no longer', async ({ page }) => {
  await opened(page, 'route')
  const declined = leadsTo(page, 'declined')
  const other = leadsTo(page, 'else')

  await expect(declined).toHaveValue('declined')
  await expect(other).toHaveValue('answered')
  // Nowhere first, then every node that is no trigger: the node itself among them.
  await expect(declined.locator('option')).toHaveText(['nowhere', 'answer', 'route', 'declined', 'answered'])
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()

  await declined.selectOption({ label: 'answered' })
  await expect(declined).toHaveValue('answered')
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Discard edits' })).toBeVisible()

  await declined.selectOption({ label: 'declined' })
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)

  // Leading nowhere is an edit too, and so is leading back.
  await other.selectOption({ label: 'nowhere' })
  await expect(shown(other)).toHaveText('nowhere')
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()
  await other.selectOption({ label: 'answered' })
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
})

test('a rename: the heading and the stored name; a refused id changes nothing; renaming back is no edit', async ({ page }) => {
  await opened(page, 'answer')
  const panel = panelOf(page)
  const field = idField(page)
  const rename = panel.getByRole('button', { name: 'Rename', exact: true })

  await expect(field).toHaveValue('answer')
  await expect(panel.getByText(/^Named |^New: /)).toHaveCount(0)

  await field.fill('writer')
  await rename.click()
  await expect(panel.getByRole('heading', { name: 'writer', level: 2 })).toBeVisible()
  await expect(panel.getByText('Named answer in version 1.', { exact: true })).toBeVisible()
  await expect(saidOf(page)).toHaveText('Renamed from answer. 2 settings that read answer now read writer.')
  await expect(idField(page)).toBeFocused()
  await expect(idField(page)).toHaveValue('writer')
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()
  await expect(cardOf(page, 'writer')).toBeVisible()
  await expect(cardOf(page, 'answer')).toHaveCount(0)

  // Another node's id, and an id with a space: the sentence is said under the field, tied to it, and nothing changes.
  await idField(page).fill('route')
  await idField(page).press('Enter')
  const refusal = panel.getByText('Another node is named route.', { exact: true })
  await expect(refusal).toBeVisible()
  await expect(idField(page)).toHaveAttribute('aria-invalid', 'true')
  const described = await idField(page).getAttribute('aria-describedby')
  expect(described).not.toBeNull()
  await expect(page.locator(`[id="${described!.split(' ').at(-1)}"]`)).toHaveText('Another node is named route.')
  await expect(panel.getByRole('heading', { name: 'writer', level: 2 })).toBeVisible()
  await expect(panel.getByText('Named answer in version 1.', { exact: true })).toBeVisible()

  // Editing the field takes the sentence back.
  await idField(page).fill('a b')
  await expect(refusal).toHaveCount(0)
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(panel.getByText(NOT_AN_ID, { exact: true })).toBeVisible()
  await expect(panel.getByRole('heading', { name: 'writer', level: 2 })).toBeVisible()
  await expect(cards(page)).toHaveCount(5)

  // A second rename says the id the node had just before; renaming to the stored id is no edit.
  await idField(page).fill('answer')
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(panel.getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(saidOf(page)).toHaveText('Renamed from writer. 2 settings that read writer now read answer.')
  await expect(panel.getByText(/^Named /)).toHaveCount(0)
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
})

test('the words of a rename go when the edits are given up, though the node stands under that id', async ({ page }) => {
  await opened(page, 'answer')
  const panel = panelOf(page)
  await idField(page).fill('writer')
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await idField(page).fill('answer')
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(saidOf(page)).toHaveText(/^Renamed from writer\./)

  await choose(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'nowhere' })
  await choose(page, 'answer')
  await expect(saidOf(page)).not.toHaveText(/^Renamed from /)
  await idField(page).fill('writer')
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await idField(page).fill('answer')
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(saidOf(page)).toHaveText(/^Renamed from writer\./)

  page.once('dialog', (dialog) => void dialog.accept())
  await page.getByRole('button', { name: 'Discard edits' }).click()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(saidOf(page)).not.toHaveText(/^Renamed from /)
})

test('the words of a rename go when another node is chosen', async ({ page }) => {
  await opened(page, 'answer')
  await idField(page).fill('writer')
  await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(saidOf(page)).toHaveText(/^Renamed from answer\./)

  await choose(page, 'route')
  await expect(saidOf(page)).not.toHaveText(/^Renamed from /)
  await choose(page, 'writer')
  await expect(saidOf(page)).not.toHaveText(/^Renamed from /)
  await expect(panelOf(page).getByText('Named answer in version 1.', { exact: true })).toBeVisible()
})

// On the seeded flow `rated`, which it does not save: its output `reply` reads `sort`, and its cases and their judge name it.
// Fails without: the rename's words on the status line, said again with the flow's cases once the check answers.
test("a rename's status line says the setting that follows, the case and the cases' judge; the reader's piece names the new id; one Undo takes both back", async ({ page }) => {
  await page.goto('/plexus/flows/rated/versions/1')
  await expect(cards(page).first()).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)
  await choose(page, 'sort')

  await idField(page).fill('rank')
  await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(saidOf(page)).toHaveText(
    "Renamed from sort. 1 setting that reads sort now reads rank. 1 case names sort; it is not changed. The cases' judge is shown nodes.sort.text, and the graph has no node sort.",
  )
  await choose(page, 'reply')
  const piece = panelOf(page).getByRole('textbox', { name: 'Text', exact: true }).locator('.cm-piece')
  await expect(piece).toHaveAttribute('data-path', 'nodes.rank.text')
  await expect(piece.locator('span').first()).toHaveText('rank › text')

  await page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true }).click()
  await expect(saidOf(page)).toHaveText('Undone: rename sort to rank.')
  await expect(cardOf(page, 'sort')).toBeVisible()
  await expect(cardOf(page, 'rank')).toHaveCount(0)
  // Undo gives the choice back as it stood before the rename.
  await choose(page, 'reply')
  await expect(piece).toHaveAttribute('data-path', 'nodes.sort.text')
  await expect(piece.locator('span').first()).toHaveText('sort › text')
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
})

test('each port that leads to a node has a button that goes to it, and nowhere has none', async ({ page }) => {
  await opened(page, 'route')
  const panel = panelOf(page)

  await expect(panel.getByRole('button', { name: 'Go to declined', exact: true })).toBeVisible()
  await expect(panel.getByRole('button', { name: 'Go to declined', exact: true })).toHaveAccessibleDescription('declined')
  await expect(panel.getByRole('button', { name: 'Go to answered', exact: true })).toHaveAccessibleDescription('else')
  await panel.getByRole('button', { name: 'Go to answered', exact: true }).click()
  await expect(panel.getByRole('heading', { name: 'answered', level: 2 })).toBeFocused()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()

  await choose(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'nowhere' })
  await expect(panel.getByRole('button', { name: /^Go to answered/ })).toHaveCount(0)
  // Of the ports: what the node reads has a button of its own, to the node it reads.
  await expect(portsOf(page).getByRole('button', { name: /^Go to / })).toHaveCount(1)

  // Two ports to one node: two buttons of one name, told apart by their ports.
  await leadsTo(page, 'else').selectOption({ label: 'declined' })
  const both = portsOf(page).getByRole('button', { name: 'Go to declined', exact: true })
  await expect(both).toHaveCount(2)
  await expect(both.nth(0)).toHaveAccessibleDescription('declined')
  await expect(both.nth(1)).toHaveAccessibleDescription('else')
})

test('deleting a node another port leads to: gone at once, said, the port leads nowhere, nothing is chosen, and discarding gives it back', async ({ page }) => {
  await opened(page, 'answered')
  const asked: string[] = []
  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()

  // No dialog is answered: one left standing would be dismissed by Playwright, and nothing would be deleted.
  await expect(cards(page)).toHaveCount(4)
  await expect(cardOf(page, 'answered')).toHaveCount(0)
  await expect(page.getByRole('status', { name: 'Edits', exact: true })).toHaveText('Deleted answered and its connection. Ctrl+Z brings it back.')
  // Nothing is chosen: the panel that takes its place says so, and the focus is on the drawing, where Ctrl+Z acts.
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  await expect(page.getByRole('listbox', { name: 'The drawing', exact: true })).toBeFocused()
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()

  await choose(page, 'route')
  await expect(shown(leadsTo(page, 'else'))).toHaveText('nowhere')
  await expect(leadsTo(page, 'else').locator('option')).toHaveText(['nowhere', 'answer', 'route', 'declined'])

  page.once('dialog', async (dialog) => {
    asked.push(dialog.message())
    await dialog.accept()
  })
  await page.getByRole('button', { name: 'Discard edits' }).click()
  expect(asked).toEqual(['Discard your edits to version 1?'])
  await expect(cards(page)).toHaveCount(5)
  await expect(cardOf(page, 'answered')).toBeVisible()
  await expect(shown(leadsTo(page, 'else'))).toHaveText('answered')
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
})

test('the panel says what a node reads from the run, and goes to the node a reading names; one who may only look reads it too', async ({ page, browser }) => {
  await opened(page, 'route')

  await expect(readsOf(page).getByRole('listitem')).toHaveText(['nodes.answer.structured.kind Go to answer'])
  await expect(panelOf(page).getByText("in the type's code")).toHaveCount(0)
  await expect(readsOf(page).getByRole('button', { name: 'Go to answer', exact: true })).toHaveAccessibleDescription('nodes.answer.structured.kind')
  await readsOf(page).getByRole('button', { name: 'Go to answer', exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeFocused()
  // The agent has no prompt of its own: its type's default reads the message, which is no node.
  await expect(readsOf(page).getByRole('listitem')).toHaveText(['input.text'])
  await expect(readsOf(page).getByRole('button')).toHaveCount(0)
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()

  // A node that reads nothing has no such list.
  await choose(page, 'start')
  await expect(panelOf(page).getByRole('heading', { name: 'Reads from the run', level: 3 })).toHaveCount(0)

  const context = await browser.newContext({ extraHTTPHeaders: VIEWER, viewport: { width: 1920, height: 1080 } })
  const viewer = await context.newPage()
  await opened(viewer, 'answered')
  await expect(readsOf(viewer).getByRole('listitem')).toHaveText(['nodes.answer.structured.text Go to answer'])
  await context.close()
})

test('a reading of a node the graph no longer has is said in the panel of the node that reads it', async ({ page }) => {
  await opened(page, 'answer')
  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'answer')).toHaveCount(0)

  await choose(page, 'route')
  await expect(readsOf(page).getByRole('listitem')).toHaveText(['nodes.answer.structured.kind The graph has no node answer.'])
  await expect(readsOf(page).getByRole('button')).toHaveCount(0)
  await expect(problemsOf(page).getByRole('button')).toHaveText([
    'answered: no connection reaches this node from the trigger',
    'answered: reads nodes.answer.structured.text, and the graph has no node answer',
    'declined: no connection reaches this node from the trigger',
    'route: no connection reaches this node from the trigger',
    'route: reads nodes.answer.structured.kind, and the graph has no node answer',
  ])
})

test('a reading no setting holds is said to be in the code of the type, with what that means, and counts in the sentence of deleting', async ({ page }) => {
  // The demo registers no type of its own: the version is answered as if `declined` were of one that reads two nodes in its code.
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const response = await route.fetch()
    const body = await response.json()

    for (const node of body.version.graph.nodes) {
      if (node.id === 'declined') {
        node.reads = ['nodes.answer.text', 'nodes.lost.turn', 'input.text']
      }
    }

    await route.fulfill({ response, json: body })
  })
  await opened(page, 'declined')

  await expect(readsOf(page).getByRole('listitem')).toHaveText([
    "nodes.answer.text in the type's code Go to answer",
    "nodes.lost.turn in the type's code The graph has no node lost.",
    'input.text',
  ])
  await expect(readsOf(page).getByText("A reading in the type's code is not changed by a setting: the graph needs a node of that id.", { exact: true })).toBeVisible()
  await scan(page)
  expect(await sideways(page)).toBe(0)

  await readsOf(page).getByRole('button', { name: 'Go to answer', exact: true }).click()
  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(page.getByRole('status', { name: 'Edits', exact: true })).toHaveText(
    'Deleted answer and its 2 connections. The nodes answered, declined and route read it. Ctrl+Z brings it back.',
  )
})

test('more than three nodes that are not reached are one line, which goes to the node no connection leads to; three have a line each', async ({ page }) => {
  await opened(page, 'start')
  await leadsTo(page, 'out').selectOption({ label: 'nowhere' })

  await expect(sentenceOf(page)).toHaveText('1 problem')
  await expect(problemsOf(page).getByRole('listitem')).toHaveText(['4 nodes are not reached from the trigger: no connection leads to answer.'])
  await problemsOf(page).getByRole('button').click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeFocused()

  // Three: `start` leads to `answer` again, and `answer` nowhere.
  await choose(page, 'start')
  await leadsTo(page, 'out').selectOption({ label: 'answer' })
  await choose(page, 'answer')
  await leadsTo(page, 'out').selectOption({ label: 'nowhere' })
  await expect(sentenceOf(page)).toHaveText('3 problems')
  await expect(problemsOf(page).getByRole('button')).toHaveText([
    'answered: no connection reaches this node from the trigger',
    'declined: no connection reaches this node from the trigger',
    'route: no connection reaches this node from the trigger',
  ])
})

test('a new node that takes the id of a deleted stored node says it replaces that node; deleted again and discarded, as stored', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page, 'declined')
  const panel = panelOf(page)
  await panel.getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'declined')).toHaveCount(0)

  // An Output added is named output; renamed to declined, the id of the stored node just deleted, it is new by origin.
  await typeOf(page, 'Output').click()
  await expect(panel.getByRole('heading', { name: 'output', level: 2 })).toBeFocused()
  await expect(panel.getByText('New: version 1 has no node output.', { exact: true })).toBeVisible()
  await idField(page).fill('declined')
  await panel.getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(panel.getByRole('heading', { name: 'declined', level: 2 })).toBeVisible()
  await expect(panel.getByText('New: it replaces the node declined of version 1.', { exact: true })).toBeVisible()
  await expect(panel.getByText('New: version 1 has no node declined.')).toHaveCount(0)

  await panel.getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'declined')).toHaveCount(0)
  page.once('dialog', (dialog) => void dialog.accept())
  await page.getByRole('button', { name: 'Discard edits' }).click()
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(cardOf(page, 'declined')).toBeVisible()
  expect(sent).toEqual([])
})

test('deleting every node leaves the panel saying nothing is chosen, with the focus on the drawing', async ({ page }) => {
  await opened(page, 'start')

  for (const [at, id] of ['start', 'answer', 'route', 'declined', 'answered'].entries()) {
    const left = 5 - at
    await choose(page, id)
    await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(cards(page)).toHaveCount(left - 1)

    if (left === 5) {
      // The trigger is gone: the check says what the graph now lacks, under the graph.
      await expect(problemsOf(page).getByText('a graph needs exactly one trigger, found 0', { exact: true })).toBeVisible()
    }
  }

  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  await expect(page.getByRole('listbox', { name: 'The drawing', exact: true })).toBeFocused()
})

const typesOf = (page: Page) => page.getByRole('region', { name: 'Node types' })
const typeOf = (page: Page, words: string) => typesOf(page).getByRole('button', { name: words, exact: true })
const foldOf = (page: Page) => page.getByRole('button', { name: 'Add a node', exact: true })
const searchOf = (page: Page) => typesOf(page).getByRole('searchbox', { name: 'Add a node', exact: true })

/** Whether the card lies whole inside the drawing, as a reader sees it. */
async function inDrawing(page: Page, id: string): Promise<boolean> {
  const drawing = (await page.locator('.vue-flow').boundingBox())!
  const card = (await cardOf(page, id).boundingBox())!

  return card.x >= drawing.x - 0.5 && card.y >= drawing.y - 0.5 && card.x + card.width <= drawing.x + drawing.width + 0.5 && card.y + card.height <= drawing.y + drawing.height + 0.5
}

/**
 * Every request that is not a read or a check: a save of a version or of a layout. None of the tests of the list sends
 * one.
 */
function sentOf(page: Page): string[] {
  const sent: string[] = []
  page.on('request', (request) => {
    if (request.method() !== 'GET' && !/\/api\/graphs\/check$/.test(request.url())) {
      sent.push(`${request.method()} ${new URL(request.url()).pathname}`)
    }
  })

  return sent
}

test('a type pressed in the list of types adds a node of it, chosen and in view; again, another; both deleted, nothing is edited', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page, 'answered')
  const panel = panelOf(page)
  await expect(typesOf(page).getByRole('heading', { level: 2 })).toHaveText(['A model decides', 'Code decides', 'Start and end', 'People and time', 'From your app'])

  await typeOf(page, 'Agent').click()
  await expect(panel.getByRole('heading', { name: 'agent', level: 2 })).toBeFocused()
  await expect(panel.getByText('New: version 1 has no node agent.', { exact: true })).toBeVisible()
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()
  // Right of the chosen node, which stood at the drawing's right edge: the drawing has brought it into view.
  await expect(cardOf(page, 'agent')).toBeVisible()
  await expect.poll(() => inDrawing(page, 'agent')).toBe(true)
  // Its ports are the check's to say: once it has answered, the panel has a choice for each.
  await expect(leadsTo(page, 'out')).toBeVisible()

  await typeOf(page, 'Agent').click()
  await expect(panel.getByRole('heading', { name: 'agent-2', level: 2 })).toBeFocused()
  await expect(panel.getByText('New: version 1 has no node agent-2.', { exact: true })).toBeVisible()
  await expect(cards(page)).toHaveCount(7)

  // The list of nodes holds both, the last one chosen.
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.getByRole('button', { name: /^agent Agent\b/ })).toBeVisible()
  await expect(page.locator('button[data-row="agent-2"]')).toHaveAttribute('aria-pressed', 'true')
  await page.getByRole('button', { name: 'Show as a drawing' }).click()

  for (const id of ['agent-2', 'agent']) {
    await choose(page, id)
    await panel.getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(cardOf(page, id)).toHaveCount(0)
  }

  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  expect(sent).toEqual([])
})

test('the search keeps the types whose words, line or name hold what is typed, and says when none does', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page)
  const status = typesOf(page).getByRole('status')
  await expect(status).toBeAttached()
  await expect(status).toHaveText('')
  await expect(typesOf(page).getByRole('button')).toHaveCount(17)

  await searchOf(page).fill('label')
  await expect(typesOf(page).getByRole('button')).toHaveCount(1)
  await expect(typeOf(page, 'Classify')).toBeVisible()
  await expect(typesOf(page).getByRole('heading', { level: 2 })).toHaveText(['A model decides'])

  await searchOf(page).fill('qwxz zzz')
  await expect(status).toHaveText('No type is named so.')
  await expect(typesOf(page).getByRole('button')).toHaveCount(0)
  await expect(typesOf(page).getByRole('heading')).toHaveCount(0)

  await searchOf(page).fill('')
  await expect(typesOf(page).getByRole('button')).toHaveCount(17)
  await expect(status).toHaveText('')
  expect(sent).toEqual([])
})

test('a type\'s line is the description of its button', async ({ page }) => {
  await opened(page)
  await expect(typeOf(page, 'Judge')).toHaveAccessibleDescription('Checks a reply')
  await expect(typeOf(page, 'Chat trigger')).toHaveAccessibleDescription('A message starts a run')
  await expect(typeOf(page, 'Schedule trigger')).toHaveAccessibleDescription('Times set on the flow start a run')
  await expect(typeOf(page, 'Webhook trigger')).toHaveAccessibleDescription('A call from another service starts a run')
})

test('"Start and end" names its types in order, and the schedule trigger and the webhook trigger draw marks of their own', async ({ page }) => {
  await opened(page)
  const group = typesOf(page).locator(':scope > div').filter({ has: page.getByRole('heading', { name: 'Start and end', level: 2 }) })
  await expect(group.getByRole('button')).toHaveText([/^Chat trigger/, /^Manual trigger/, /^Schedule trigger/, /^Webhook trigger/, /^Record trigger/, /^Event trigger/, /^Output/])

  for (const words of ['Schedule trigger', 'Webhook trigger']) {
    await expect(typeOf(page, words).locator('svg path[d^="M6.5 3.5L2 9"]')).toHaveCount(0)
  }
  await expect(typeOf(page, 'Schedule trigger').locator('svg circle')).toHaveCount(1)
  // The webhook's mark is its own: an arrow into a bar, no circle.
  const webhook = typeOf(page, 'Webhook trigger').locator('svg')
  await expect(webhook.locator('circle')).toHaveCount(0)
  await expect(webhook.locator('path')).toHaveAttribute('d', 'M2.3 9h9M7.9 5.6l3.4 3.4l-3.4 3.4M14.6 3.4v11.2')
})

test.describe('at 768 px', () => {
  test.use({ viewport: { width: 768, height: 900 } })

  test('the list of types is behind "Add a node", closed at first, and closes once a node is added', async ({ page }) => {
    const sent = sentOf(page)
    await opened(page)
    const fold = foldOf(page)
    await expect(fold).toHaveAttribute('aria-expanded', 'false')
    await expect(typesOf(page)).toBeHidden()

    await fold.click()
    await expect(fold).toHaveAttribute('aria-expanded', 'true')
    await expect(typesOf(page)).toBeVisible()
    await typeOf(page, 'Output').click()

    await expect(panelOf(page).getByRole('heading', { name: 'output', level: 2 })).toBeFocused()
    await expect(fold).toHaveAttribute('aria-expanded', 'false')
    await expect(typesOf(page)).toBeHidden()
    await expect(cardOf(page, 'output')).toBeVisible()
    expect(sent).toEqual([])
  })
})

for (const width of [375, 1280]) {
  test.describe(`the list of types open at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('passes the axe check and does not scroll sideways', async ({ page }) => {
      await opened(page)

      if (width < 1024) {
        await foldOf(page).click()
      }

      await expect(typeOf(page, 'Agent')).toBeVisible()
      await scan(page)
      await searchOf(page).fill('qwxz')
      await expect(typesOf(page).getByText('No type is named so.', { exact: true })).toBeVisible()
      await scan(page)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
    })
  })
}

for (const [who, headers] of [
  ['a viewer', VIEWER],
  ['an arranger', ARRANGER],
] as const) {
  test.describe(`${who}`, () => {
    test.use({ extraHTTPHeaders: headers })

    test('has no list of node types and no way to add a node, and no control of the shape in the panel', async ({ page }) => {
      const sent = sentOf(page)
      await opened(page, 'route')

      await test.step('has no list of node types and no way to add a node', async () => {
        await expect(panelOf(page).getByText('Settings, as stored', { exact: true })).toBeVisible()
        await expect(typesOf(page)).toHaveCount(0)
        await expect(foldOf(page)).toHaveCount(0)
        await expect(page.getByLabel('Add a node')).toHaveCount(0)
      })

      await test.step('has no control of the shape in the panel', async () => {
        const panel = panelOf(page)

        await expect(panel.getByText('Settings, as stored', { exact: true })).toBeVisible()
        await expect(panel.getByRole('button', { name: 'Rename' })).toHaveCount(0)
        await expect(panel.getByRole('button', { name: 'Delete this node' })).toHaveCount(0)
        await expect(panel.getByLabel(/leads to$/)).toHaveCount(0)
        await expect(panel.getByRole('combobox')).toHaveCount(0)
        await expect(panel.getByLabel('Id', { exact: true })).toHaveCount(0)
        // Where each port leads is said in words.
        await expect(panel.getByText(/declined\s+leads to/)).toBeVisible()
        // Fails without: a choice that stays in the page (tried by hand with `pick()` of Canvas.vue sending a POST: it is listed).
        expect(await settled(sent)).toEqual([])
      })
    })
  })
}

for (const width of [375, 768, 1280, 1920, 2560]) {
  test.describe(`the panel with the controls of the shape at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('passes the axe check and does not scroll sideways', async ({ page }) => {
      await opened(page, 'route')
      await expect(leadsTo(page, 'declined')).toBeVisible()
      await expect(panelOf(page).getByRole('button', { name: 'Delete this node', exact: true })).toBeVisible()
      await scan(page)
      expect(await sideways(page)).toBeLessThanOrEqual(0)

      // Renamed to a long id, with a refusal under the field, the status line's words and the stored name all shown.
      const long = `a-very-long-node-id-${'x'.repeat(60)}`
      await idField(page).fill(long)
      await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
      await expect(panelOf(page).getByText(`Named route in version 1.`, { exact: true })).toBeVisible()
      await expect(saidOf(page)).toHaveText(/^Renamed from route\./)
      await idField(page).fill('a b')
      await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
      await expect(panelOf(page).getByText(NOT_AN_ID, { exact: true })).toBeVisible()

      await scan(page)
      expect(await sideways(page)).toBeLessThanOrEqual(0)

      for (const control of await panelOf(page).locator('select, input, button').all()) {
        const at = (await control.boundingBox())!
        const panel = (await panelOf(page).boundingBox())!
        expect(at.height, 'a control is at least 24 px tall').toBeGreaterThanOrEqual(24)
        expect(at.x + at.width, 'a control ends inside the panel').toBeLessThanOrEqual(panel.x + panel.width + 0.5)
      }

      // A case's "When" opens the list in the panel, which stays inside it; Escape gives the focus back to the choice.
      const when = panelOf(page).getByRole('group', { name: 'declined', exact: true }).getByRole('button', { name: /^When / })
      await when.click()
      await expect(panelOf(page).getByRole('dialog', { name: 'Choose a value', exact: true })).toBeVisible()
      await scan(page)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await page.keyboard.press('Escape')
      await expect(panelOf(page).getByRole('dialog', { name: 'Choose a value', exact: true })).toHaveCount(0)
      await expect(when).toBeFocused()

      // A new case compared with a value of each row, its kind's choice beside the box.
      await panelOf(page).getByRole('button', { name: 'Add a case', exact: true }).click()
      const added = panelOf(page).getByRole('group', { name: 'New case', exact: true })
      await added.getByLabel('How it is compared', { exact: true }).selectOption('in')
      await added.getByRole('button', { name: 'Add a value', exact: true }).click()
      await added.getByRole('button', { name: 'Add a value', exact: true }).click()
      await added.getByLabel('is one of, value 2, kind', { exact: true }).selectOption('number')
      await expect(added.getByText('This is not a number.', { exact: true })).toBeVisible()
      await scan(page)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      for (const control of await panelOf(page).locator('select, input, button').all()) {
        const at = (await control.boundingBox())!
        const panel = (await panelOf(page).boundingBox())!
        expect(at.x + at.width, 'a control ends inside the panel').toBeLessThanOrEqual(panel.x + panel.width + 0.5)
      }
    })
  })
}

/** The source handle of a card's port row `p0`, `p1`... */
const handleOfPort = (page: Page, id: string, row = 'p0') => cardOf(page, id).locator(`.vue-flow__handle.source[data-handleid="${row}"]`)

/** The middle of an element's box. */
async function middleOf(target: Locator): Promise<{ x: number; y: number }> {
  const box = (await target.boundingBox())!

  return { x: box.x + box.width / 2, y: box.y + box.height / 2 }
}

/**
 * Drags from the outer part of a handle (the half of it that lies outside the card, on the drawing's ground for one who
 * cannot connect, so that no card is dragged by it) to a point, in steps as a hand moves, and lets go.
 */
async function dragHandle(page: Page, handle: Locator, to: { x: number; y: number }): Promise<void> {
  const box = (await handle.boundingBox())!

  await page.mouse.move(box.x + box.width - 1.5, box.y + box.height / 2)
  await page.mouse.down()
  await page.mouse.move(box.x + box.width + 30, box.y + box.height / 2 + 5, { steps: 4 })
  await page.mouse.move(to.x, to.y, { steps: 20 })
  await page.mouse.up()
}

/**
 * Every card's place relative to the first card's, so that the whole view panning (a drag on the ground) is not a move.
 */
async function places(page: Page): Promise<Record<string, { x: number; y: number }>> {
  const ids = ['start', 'answer', 'route', 'declined', 'answered']
  const boxes = await Promise.all(ids.map(async (id) => (await cardOf(page, id).boundingBox())!))

  return Object.fromEntries(ids.map((id, i) => [id, { x: Math.round(boxes[i]!.x - boxes[0]!.x), y: Math.round(boxes[i]!.y - boxes[0]!.y) }]))
}

/**
 * Waits until the drawing can be dragged from: a source handle has Vue Flow's `connectable` class once the page may
 * edit.
 */
async function ready(page: Page): Promise<void> {
  await expect(handleOfPort(page, 'start')).toHaveClass(/\bconnectable\b/)
}

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree. */
async function settled<T>(sent: T[]): Promise<T[]> {
  let before = -1
  await expect
    .poll(async () => {
      const same = sent.length === before
      before = sent.length

      return same
    }, { intervals: [300] })
    .toBe(true)

  return sent
}

const listButton = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' })
/** What the list of nodes says of a port: the port, "leads to", and where. */
const says = (page: Page, port: string, to: string) => page.getByRole('region', { name: 'The graph' }).getByText(new RegExp(`${port}\\s+leads to\\s+${to}$`))

test('a port dragged from its handle to the middle of another card leads there; onto the card it led to, or onto bare ground, nothing changes', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page)
  await expect.poll(() => inDrawing(page, 'declined')).toBe(true)
  await expect.poll(() => inDrawing(page, 'start')).toBe(true)
  await ready(page)
  const before = await places(page)

  // Onto bare ground: no card, no handle under the pointer, and the drawing's own ground is.
  const ground = (await page.locator('.vue-flow__pane').boundingBox())!
  const bare = { x: ground.x + ground.width / 2, y: ground.y + ground.height - 160 }
  expect(await page.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.className ?? '', bare)).toContain('vue-flow__pane')
  await dragHandle(page, handleOfPort(page, 'start'), bare)
  await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()

  // Onto the card the port already leads to: the connection is the one it was.
  await dragHandle(page, handleOfPort(page, 'start'), await middleOf(cardOf(page, 'answer')))
  await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)

  // Onto the middle of another card: a line is drawn while the button is down, the card is marked, and the port leads there.
  const box = (await handleOfPort(page, 'start').boundingBox())!
  const target = await middleOf(cardOf(page, 'declined'))
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
  await page.mouse.down()
  await page.mouse.move(target.x, target.y, { steps: 20 })
  await expect(page.locator('.vue-flow__connection-path')).toHaveCount(1)
  await expect(cardOf(page, 'declined').locator('.vue-flow__handle-valid')).toHaveCount(1)
  await page.mouse.up()
  await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()

  expect(await places(page)).toEqual(before)
  await choose(page, 'start')
  await expect(leadsTo(page, 'out')).toHaveValue('declined')
  await listButton(page).click()
  await expect(says(page, 'out', 'declined')).toBeVisible()
  expect(await settled(sent)).toEqual([])
})

test('a port let go on its own card\'s middle connects nothing, chooses no node and moves no focus', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page, 'start')
  await expect.poll(() => inDrawing(page, 'answer')).toBe(true)
  await ready(page)
  const before = await places(page)
  const panel = panelOf(page)

  await dragHandle(page, handleOfPort(page, 'answer'), await middleOf(cardOf(page, 'answer')))
  await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
  await expect(panel.getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
  await expect(panel.getByRole('heading', { level: 2 })).not.toBeFocused()

  // The same port, still leading where it led.
  await choose(page, 'answer')
  await expect(leadsTo(page, 'out')).toHaveValue('route')
  expect(await places(page)).toEqual(before)
  expect(await settled(sent)).toEqual([])
})

for (const [who, headers] of [
  ['a viewer', VIEWER],
  ['an arranger', ARRANGER],
] as const) {
  test.describe(`${who}, dragging a port's handle`, () => {
    test.use({ extraHTTPHeaders: headers })

    test('connects nothing, draws no line and sends nothing but reads', async ({ page }) => {
      const sent = sentOf(page)
      await opened(page)
      await expect.poll(() => inDrawing(page, 'declined')).toBe(true)
      // The page has finished loading as this person: the graph's line is said, the panel is there, and the handle cannot connect.
      await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })).toHaveText(/^The graph is valid: /)
      await expect(panelOf(page).getByRole('heading', { level: 2 })).toBeVisible()
      await expect(handleOfPort(page, 'start')).not.toHaveClass(/\bconnectable\b/)
      const before = await places(page)

      const box = (await handleOfPort(page, 'start').boundingBox())!
      const target = await middleOf(cardOf(page, 'declined'))
      await page.mouse.move(box.x + box.width - 1.5, box.y + box.height / 2)
      await page.mouse.down()
      await page.mouse.move(box.x + 60, box.y + 60, { steps: 4 })
      await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
      await page.mouse.move(target.x, target.y, { steps: 20 })
      await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
      await page.mouse.up()

      await expect(page.locator('.vue-flow__connection-path')).toHaveCount(0)
      // A drag on the ground may pan the whole view; no card moves against another.
      expect(await places(page)).toEqual(before)
      await listButton(page).click()
      await expect(says(page, 'out', 'answer')).toBeVisible()
      await expect(says(page, 'out', 'declined')).toHaveCount(0)
      expect(await settled(sent)).toEqual([])
    })
  })
}

test('a port set in the panel to its own node is a connection the drawing draws, and Vue Flow warns of none', async ({ page }) => {
  const sent = sentOf(page)
  const warned: string[] = []
  page.on('console', (message) => message.type() === 'warning' && warned.push(message.text()))
  await opened(page, 'route')
  const edges = page.locator('.vue-flow__edge')
  await expect(edges).toHaveCount(4)

  await leadsTo(page, 'else').selectOption({ label: 'route' })
  await expect(shown(leadsTo(page, 'else'))).toHaveText('route')
  await expect(page.getByText(standing(true), { exact: true })).toBeVisible()
  // `else` led to another node and now leads to this one: the same number of connections is drawn.
  await expect(edges).toHaveCount(4)

  await listButton(page).click()
  await expect(says(page, 'else', 'route')).toBeVisible()
  await page.getByRole('button', { name: 'Show as a drawing' }).click()
  await expect(edges).toHaveCount(4)
  expect(warned.filter((text) => /edge|connection/i.test(text))).toEqual([])
  expect(await settled(sent)).toEqual([])
})

// The seeded flow `shapable` (workbench/database/seeders/DemoSeeder.php): `start` (a chat trigger) leads to `answer`, an
// agent, which leads to `route`, a condition with the ports `declined`, `review` and `else`: `declined` leads to the
// output `declined`, `else` to the output `answered`, and `review` nowhere. Its nodes are placed as below, so that opening
// it sends no layout.
//
// These tests share one database with the rest of the run, and some of them send a layout of version 1 and one saves
// version 2. They run in the order written, so each knows what the earlier ones left, and nothing outside this block
// opens `shapable`. Those before "the whole is saved as version 2" leave version 1's layout as it was seeded.
const SHAPABLE = '/plexus/flows/shapable/versions'
const SEEDED = {
  start: { x: 0, y: 80 },
  answer: { x: 320, y: 40 },
  route: { x: 640, y: 40 },
  declined: { x: 960, y: 0 },
  answered: { x: 960, y: 220 },
}
const SEEDED_EDGES = ['answer.out>route', 'route.declined>declined', 'route.else>answered', 'start.out>answer']
const sentenceOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })
const problemsOf = (page: Page) => page.getByRole('list', { name: 'Problems of the graph' })
const saveOf = (page: Page, number: number) => page.getByRole('button', { name: `Save as version ${number}`, exact: true })
const isSave = (request: { method(): string; url(): string }) => request.method() === 'POST' && /\/plexus\/api\/flows\/shapable\/versions$/.test(request.url())
const isLayout = (request: { method(): string; url(): string }) => request.method() === 'PUT' && /\/plexus\/api\/versions\/\d+\/layout$/.test(request.url())
const edgeNames = (edges: { from: string; port: string; to: string }[]) => edges.map((edge) => `${edge.from}.${edge.port}>${edge.to}`).sort()

interface Read {
  id: number
  number: number
  state: string
  graph: { nodes: { id: string; type: string; config: Record<string, unknown> }[]; edges: { from: string; port: string; to: string }[] }
  positions: Record<string, { x: number; y: number }>
}

/** A version of `shapable` as the API answers it, to the same person as the page. */
async function readShapable(page: Page, number: number): Promise<Read> {
  const list = (await (await page.request.get('/plexus/api/flows/shapable/versions')).json()) as { versions: { id: number; number: number; state: string }[] }
  const found = list.versions.find((one) => one.number === number)!
  const read = (await (await page.request.get(`/plexus/api/versions/${found.id}`)).json()) as { version: Pick<Read, 'graph' | 'positions'> }

  return { ...found, graph: read.version.graph, positions: read.version.positions }
}

/** Every layout request the page sends from now on, as the positions it holds. */
function layoutsOf(page: Page): Record<string, { x: number; y: number }>[] {
  const sent: Record<string, { x: number; y: number }>[] = []
  page.on('request', (request) => {
    if (isLayout(request)) {
      sent.push((request.postDataJSON() as { positions: Record<string, { x: number; y: number }> }).positions)
    }
  })

  return sent
}

async function shapableOpened(page: Page, id?: string, number = 1): Promise<void> {
  await page.goto(`${SHAPABLE}/${number}`)
  await expect(cards(page).first()).toBeVisible()
  await expect(sentenceOf(page)).toHaveText(/^The graph is valid: /)

  if (id !== undefined) {
    await choose(page, id)
  }
}

test.describe('on shapable', () => {
  test.describe.configure({ mode: 'serial' })

  test('a node added is named output, has what the check says it lacks, and a port set to lead to it mends that; put back and deleted, nothing is edited', async ({ page }) => {
    const sent = sentOf(page)
    await shapableOpened(page, 'route')
    const panel = panelOf(page)
    await expect(sentenceOf(page)).toHaveText('The graph is valid: 5 nodes, 4 connections, 1 node calls a model.')
    await expect(shown(leadsTo(page, 'review'))).toHaveText('nowhere')

    await typeOf(page, 'Output').click()
    await expect(panel.getByRole('heading', { name: 'output', level: 2 })).toBeFocused()
    await expect(panel.getByText('New: version 1 has no node output.', { exact: true })).toBeVisible()
    await expect(cardOf(page, 'output')).toBeVisible()
    // An output leaves by no port: the panel has no choice of one, and the check says the node is not reached.
    await expect(panel.getByLabel(/leads to$/)).toHaveCount(0)
    await expect(sentenceOf(page)).toHaveText('1 problem')
    await expect(problemsOf(page).getByRole('button')).toHaveText(['output: no connection reaches this node from the trigger'])
    await expect(saveOf(page, 2)).toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()

    await choose(page, 'route')
    await leadsTo(page, 'review').selectOption({ label: 'output' })
    await expect(sentenceOf(page)).toHaveText('The graph is valid: 6 nodes, 5 connections, 1 node calls a model.')
    await expect(problemsOf(page)).toHaveCount(0)
    await expect(saveOf(page, 2)).not.toHaveAttribute('aria-disabled', 'true')
    await listButton(page).click()
    await expect(says(page, 'review', 'output')).toBeVisible()
    await page.getByRole('button', { name: 'Show as a drawing' }).click()

    // Led nowhere again, the node is reached by nothing; deleted, the graph is the stored one.
    await leadsTo(page, 'review').selectOption({ label: 'nowhere' })
    await expect(sentenceOf(page)).toHaveText('1 problem')
    // After "Show as a drawing" the card can lie under the minimap, since the edit bar above the drawing makes it a row
    // shorter: the view is fitted first (it moves the view only, and changes nothing the test guards), then the card is
    // pressed by its head, near the top-left corner, where the minimap never lies.
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    await cardOf(page, 'output').click({ position: { x: 20, y: 14 } })
    await expect(panel.getByRole('heading', { name: 'output', level: 2 })).toBeVisible()
    await panel.getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(cardOf(page, 'output')).toHaveCount(0)
    await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
    await expect(page.getByText('Edited, not saved.')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)
    expect(await settled(sent)).toEqual([])
  })

  test('a rename is refused for a taken id and for a space, accepted otherwise; the connections follow, and the status line says no setting read the old id', async ({ page }) => {
    const sent = sentOf(page)
    await shapableOpened(page, 'declined')
    const panel = panelOf(page)

    await idField(page).fill('answered')
    await panel.getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(panel.getByText('Another node is named answered.', { exact: true })).toBeVisible()
    await expect(panel.getByRole('heading', { name: 'declined', level: 2 })).toBeVisible()
    await idField(page).fill('a b')
    await panel.getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(panel.getByText(NOT_AN_ID, { exact: true })).toBeVisible()
    await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()

    await idField(page).fill('refused')
    await panel.getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(panel.getByRole('heading', { name: 'refused', level: 2 })).toBeVisible()
    await expect(panel.getByText('Named declined in version 1.', { exact: true })).toBeVisible()
    await expect(saidOf(page)).toHaveText('Renamed from declined.')
    await expect(cardOf(page, 'refused')).toBeVisible()
    await expect(cardOf(page, 'declined')).toHaveCount(0)
    // The connection from `route` follows, and nothing reads the old id, so the graph is still valid.
    await choose(page, 'route')
    await expect(leadsTo(page, 'declined')).toHaveValue('refused')
    await expect(sentenceOf(page)).toHaveText('The graph is valid: 5 nodes, 4 connections, 1 node calls a model.')
    await listButton(page).click()
    await expect(says(page, 'declined', 'refused')).toBeVisible()
    expect(await settled(sent)).toEqual([])
  })

  test('a delete that leaves a reading of the gone id is named under the graph on the node that reads, a save is refused until it is mended, and Undo mends it', async ({ page }) => {
    const sent = sentOf(page)
    await shapableOpened(page, 'answer')
    const panel = panelOf(page)

    await panel.getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(cardOf(page, 'answer')).toHaveCount(0)
    await expect(sentenceOf(page)).toHaveText('5 problems')
    await expect(problemsOf(page).getByRole('button')).toHaveText([
      'answered: no connection reaches this node from the trigger',
      'answered: reads nodes.answer.structured.text, and the graph has no node answer',
      'declined: no connection reaches this node from the trigger',
      'route: no connection reaches this node from the trigger',
      'route: reads nodes.answer.structured.kind, and the graph has no node answer',
    ])
    await expect(saveOf(page, 2)).toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()

    await page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true }).click()
    await expect(sentenceOf(page)).toHaveText('The graph is valid: 5 nodes, 4 connections, 1 node calls a model.')
    await expect(problemsOf(page)).toHaveCount(0)
    await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
    expect(await settled(sent)).toEqual([])
  })

  test('the card of an added node is dragged: no layout is sent, and the stored layout is as seeded', async ({ page }) => {
    const layouts = layoutsOf(page)
    await shapableOpened(page)
    await ready(page)
    await typeOf(page, 'Output').click()
    await expect(panelOf(page).getByRole('heading', { name: 'output', level: 2 })).toBeFocused()
    await expect.poll(() => inDrawing(page, 'output')).toBe(true)
    expect(layouts).toEqual([])

    const box = (await cardOf(page, 'output').boundingBox())!
    const from = { x: box.x + box.width / 2, y: box.y + 14 }
    await page.mouse.move(from.x, from.y)
    await page.mouse.down()
    await page.mouse.move(from.x + 20, from.y + 50, { steps: 5 })
    await page.mouse.move(from.x + 40, from.y + 90, { steps: 5 })
    await page.mouse.up()

    // The card did move; no layout is sent, once no more could come.
    await expect.poll(async () => {
      const after = (await cardOf(page, 'output').boundingBox())!

      return Math.abs(after.x - box.x) + Math.abs(after.y - box.y)
    }).toBeGreaterThan(20)
    expect(await settled(layouts)).toEqual([])
    expect((await readShapable(page, 1)).positions).toEqual(SEEDED)
  })

  // Fails without: the card a drag carries handed to Vue Flow where the drag has it (GraphCanvas.vue): the answer put it back, and its drop was lost.
  test('a card that is being dragged when the check answers stays under the pointer, and stays where it is let go', async ({ page }) => {
    let answer = (): void => {}
    const held = new Promise<void>((resolve) => (answer = resolve))
    await page.route('**/plexus/api/graphs/check', async (route) => {
      await held
      await route.continue()
    })
    await shapableOpened(page)
    await ready(page)
    await typeOf(page, 'Output').click()
    await expect.poll(() => inDrawing(page, 'output')).toBe(true)
    // Against another card, both read at once: the answer's problem makes the drawing shorter, which moves the view.
    const place = () =>
      cards(page).evaluateAll((all) => {
        const [card, start] = ['output', 'start'].map((id) => all.find((one) => one.getAttribute('data-id') === id)!.getBoundingClientRect())

        return { x: Math.round(card!.x - start!.x), y: Math.round(card!.y - start!.y) }
      })
    const added = await place()

    const box = (await cardOf(page, 'output').boundingBox())!
    await page.mouse.move(box.x + box.width / 2, box.y + 14)
    await page.mouse.down()
    await page.mouse.move(box.x + box.width / 2 + 40, box.y + 104, { steps: 5 })
    const dragged = await place()
    expect(dragged).not.toEqual(added)

    answer()
    await expect(sentenceOf(page)).toHaveText('1 problem')
    expect(await place()).toEqual(dragged)
    await page.mouse.up()
    await expect(cardOf(page, 'output')).not.toHaveClass(/\bdragging\b/)
    expect(await place()).toEqual(dragged)
  })

  test('"Tidy up" while a node is added sends a layout of the stored version\'s nodes only, and Undo puts them back', async ({ page }) => {
    const layouts = layoutsOf(page)
    await shapableOpened(page)
    await ready(page)
    await typeOf(page, 'Output').click()
    await expect(cardOf(page, 'output')).toBeVisible()

    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Tidy up', exact: true }).click()
    await expect.poll(() => layouts.length).toBe(1)
    expect(Object.keys(layouts[0]!).sort()).toEqual(Object.keys(SEEDED).sort())
    // Tidy moved something: what it sent is not the seeded places.
    expect(layouts[0]).not.toEqual(SEEDED)
    await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })).toHaveText('Layout saved.')
    expect((await readShapable(page, 1)).positions).toEqual(layouts[0])

    await page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true }).click()
    await expect.poll(() => layouts.length).toBe(2)
    expect(layouts[1]).toEqual(SEEDED)
    await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })).toHaveText('Layout saved.')
    expect((await readShapable(page, 1)).positions).toEqual(SEEDED)
  })

  test('a stored node deleted keeps its place: "Tidy up" sends every stored id, the deleted one where it was seeded, Undo puts all back, and discarding gives the node back', async ({ page }) => {
    const layouts = layoutsOf(page)
    await shapableOpened(page, 'declined')
    await ready(page)
    await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(cardOf(page, 'declined')).toHaveCount(0)
    expect(layouts).toEqual([])

    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Tidy up', exact: true }).click()
    await expect.poll(() => layouts.length).toBe(1)
    // The copy lacks the node, the version does not: the page kept its place, and the others moved.
    expect(Object.keys(layouts[0]!).sort()).toEqual(Object.keys(SEEDED).sort())
    expect(layouts[0]!.declined).toEqual(SEEDED.declined)
    expect(layouts[0]).not.toEqual(SEEDED)
    await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })).toHaveText('Layout saved.')

    await page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true }).click()
    await expect.poll(() => layouts.length).toBe(2)
    expect(layouts[1]).toEqual(SEEDED)
    await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })).toHaveText('Layout saved.')
    expect((await readShapable(page, 1)).positions).toEqual(SEEDED)

    page.once('dialog', (dialog) => void dialog.accept())
    await page.getByRole('button', { name: 'Discard edits' }).click()
    await listButton(page).click()
    await expect(page.getByRole('button', { name: /^declined Output\b/ })).toBeVisible()
    expect(await settled(layouts)).toHaveLength(2)
  })

  test('the whole is saved as version 2: a node added and led to, one renamed, one deleted; what is sent and what is stored agree, and version 1 is as seeded', async ({ page }) => {
    const sent = sentOf(page)
    await shapableOpened(page)
    const panel = panelOf(page)
    const one = await readShapable(page, 1)
    expect(one.state).toBe('draft')

    await typeOf(page, 'Output').click()
    await expect(cardOf(page, 'output')).toBeVisible()
    await choose(page, 'route')
    await leadsTo(page, 'review').selectOption({ label: 'output' })

    await choose(page, 'declined')
    await idField(page).fill('refused')
    await panel.getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(panel.getByRole('heading', { name: 'refused', level: 2 })).toBeVisible()

    // `route`'s `else` port leads to `answered`: deleting it leaves the port leading nowhere.
    await choose(page, 'answered')
    await panel.getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(page.getByRole('status', { name: 'Edits', exact: true })).toHaveText('Deleted answered and its connection. Ctrl+Z brings it back.')
    await expect(cardOf(page, 'answered')).toHaveCount(0)
    await expect(sentenceOf(page)).toHaveText('The graph is valid: 5 nodes, 4 connections, 1 node calls a model.')
    await expect(saveOf(page, 2)).not.toHaveAttribute('aria-disabled', 'true')

    const saving = page.waitForRequest(isSave)
    await saveOf(page, 2).click()
    const body = (await saving).postDataJSON() as {
      from: number
      graph: { schema: number; nodes: { id: string; type: string; position?: { x: number; y: number } }[]; edges: { from: string; port: string; to: string }[] }
    }

    // What is sent: the node ids, no connection that names the deleted node, a place for each node.
    expect(body.from).toBe(one.id)
    expect(body.graph.nodes.map((node) => node.id).sort()).toEqual(['answer', 'output', 'refused', 'route', 'start'])
    expect(JSON.stringify(body.graph.edges)).not.toContain('answered')
    expect(edgeNames(body.graph.edges)).toEqual(['answer.out>route', 'route.declined>refused', 'route.review>output', 'start.out>answer'])
    for (const node of body.graph.nodes) {
      expect(typeof node.position?.x, `${node.id} has a place`).toBe('number')
      expect(typeof node.position?.y, `${node.id} has a place`).toBe('number')
    }
    expect(body.graph.nodes.find((node) => node.id === 'refused')!.position).toEqual(SEEDED.declined)
    expect(body.graph.nodes.find((node) => node.id === 'route')!.position).toEqual(SEEDED.route)

    await expect(page).toHaveURL(/\/plexus\/flows\/shapable\/versions\/2$/)
    await expect(page.getByRole('heading', { name: 'Shapable, version 2', level: 1 })).toBeVisible()
    await expect(page.getByText('Saved as version 2. It is a draft: it answers nobody until it is evaluated and activated.', { exact: true })).toBeVisible()
    await expect(cards(page)).toHaveCount(5)
    await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
    // Saving starts the list again.
    const undone = page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true })
    await expect(undone).toHaveAttribute('aria-disabled', 'true')
    await expect(undone).toHaveAccessibleDescription('Nothing to undo.')

    // Read back, as the same person: the nodes, the connections and the places that were sent.
    const two = await readShapable(page, 2)
    expect(two.state).toBe('draft')
    expect(two.graph.nodes.map((node) => `${node.id}:${node.type}`).sort()).toEqual(['answer:agent', 'output:output', 'refused:output', 'route:condition', 'start:trigger.chat'])
    expect(edgeNames(two.graph.edges)).toEqual(['answer.out>route', 'route.declined>refused', 'route.review>output', 'start.out>answer'])
    expect(two.positions).toEqual(Object.fromEntries(body.graph.nodes.map((node) => [node.id, node.position])))
    expect(two.graph.nodes.find((node) => node.id === 'answer')!.config).toEqual(one.graph.nodes.find((node) => node.id === 'answer')!.config)

    // Version 1 as seeded: its nodes, its connections and its places (the layouts the tests before this one sent left them so).
    const first = await readShapable(page, 1)
    expect(first.id).toBe(one.id)
    expect(first.graph.nodes.map((node) => node.id).sort()).toEqual(['answer', 'answered', 'declined', 'route', 'start'])
    expect(edgeNames(first.graph.edges)).toEqual(SEEDED_EDGES)
    expect(first.positions).toEqual(SEEDED)

    // Of everything sent, the one save: the new version is placed, so opening it stores no layout.
    expect(await settled(sent)).toEqual(['POST /plexus/api/flows/shapable/versions'])
  })
})
