import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// Connecting a port, against the demo's seeded flow `editable` (workbench/database/seeders/DemoSeeder.php): `start` (a
// chat trigger) leads to `answer`, which leads to `route`, whose `declined` port leads to `declined` and whose `else` port
// to `answered`.
//
// Nothing here stores anything: no version is saved, and every `PUT …/layout` is fulfilled with a made answer and its
// body kept (`layoutsOf`, copied from canvas-several.spec.ts), opened first in every test.
const PATH = '/plexus/flows/editable/versions/1'

test.use({ viewport: { width: 1280, height: 900 } })

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const graphOf = (page: Page) => page.getByRole('region', { name: 'The graph' })
const saidOf = (page: Page) => graphOf(page).getByRole('status', { name: 'Edits', exact: true })
const stateOf = (page: Page) => graphOf(page).getByRole('status', { name: "The graph's state", exact: true })
const panelOf = (page: Page) => page.getByRole('complementary')
const cards = (page: Page) => page.locator('.vue-flow__node[role="option"]')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const leadsTo = (page: Page, port: string) => panelOf(page).getByLabel(`${port} leads to`, { exact: true })
const barOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
const undoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Undo', exact: true })

/** The list of node types while it holds no type: one who may edit has it so until the registry has come. */
const typesUnread = (page: Page) => page.locator('section[aria-label="Node types"]:not(:has(button))')

/**
 * The page opened, and it knows who reads it. Until the registry has come, one who may edit is read as one who may only
 * arrange, so this waits until the list of node types holds its types.
 */
async function opened(page: Page): Promise<void> {
  await page.goto(PATH)
  await expect(cards(page).first().or(page.getByRole('button', { name: /^start /, exact: false }))).toBeVisible()
  await expect(saidOf(page)).toBeVisible()
  await expect(typesUnread(page)).toHaveCount(0)
}

/** A node chosen by its card, the view fitted first when the drawing does not show the card whole. */
async function choose(page: Page, id: string): Promise<void> {
  const card = cardOf(page, id)
  const drawing = (await page.locator('.vue-flow').boundingBox())!
  const at = (await card.boundingBox())!

  if (at.x < drawing.x || at.y < drawing.y || at.x + at.width > drawing.x + drawing.width || at.y + at.height > drawing.y + drawing.height) {
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
  }

  await card.click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/**
 * The check has answered the last edit, or none was made: its line says something, and not "Checking…". An edit and
 * "Checking…" are one step, so once the page has said the edit, this waits for the answer, which can move the drawing.
 */
async function checkAnswered(page: Page): Promise<void> {
  await expect(stateOf(page)).toHaveText(/\S/)
  await expect(stateOf(page)).not.toHaveText(/Checking/)
}

type Positions = Record<string, { x: number; y: number }>

/** Every layout the page asks to save, answered at once by a made `200`, and what was sent. */
async function layoutsOf(page: Page): Promise<Positions[]> {
  const sent: Positions[] = []

  await page.route('**/plexus/api/versions/*/layout', async (route) => {
    if (route.request().method() !== 'PUT') {
      await route.continue()

      return
    }

    const { positions } = route.request().postDataJSON() as { positions: Positions }
    sent.push(positions)
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ positions }) })
  })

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

/** The edit recorded, as Undo's tooltip says it. The check's answer is waited for first: a line of problems moves the bar. */
async function undoSays(page: Page, words: string): Promise<void> {
  await checkAnswered(page)
  await undoOf(page).hover()
  await expect(barOf(page).getByRole('tooltip')).toContainText(words)
  await page.mouse.move(0, 0)
}

test('a port set to another node says where it now leads and where it led, and Undo gives it back', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')

  await leadsTo(page, 'else').selectOption({ label: 'declined' })

  // Fails without: connectedWords(port, to, was) said by connect() in canvasEdits.ts (tried by hand).
  await expect(saidOf(page)).toHaveText('else now leads to declined, not answered.')
  await undoSays(page, 'Undo: connect else to declined')
  await scan(page)

  await undoOf(page).click()
  await expect(leadsTo(page, 'else')).toHaveValue('answered')
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
})

test('a port that led nowhere, set to a node, says it now leads there', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'nowhere' })
  await checkAnswered(page)

  await leadsTo(page, 'else').selectOption({ label: 'declined' })

  // Fails without: the empty `was` of connect() in canvasEdits.ts for a port that led nowhere (reasoned, not tried by hand).
  await expect(saidOf(page)).toHaveText('else now leads to declined.')
  await undoSays(page, 'Undo: connect else to declined')
  await scan(page)
})

test('a port set to the node it already leads to says so and records nothing', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')

  await expect(leadsTo(page, 'declined')).toHaveValue('declined')
  await leadsTo(page, 'declined').selectOption({ label: 'declined' })

  // Fails without: alreadyWords(port, to) said by connect() in canvasEdits.ts when the graph did not change (tried by hand).
  // A person cannot reach this by the keyboard: a select fires no `change` for the option already chosen, while Playwright's
  // selectOption() dispatches one regardless. So the command's own Vitest test is the proof, and this one a pin.
  await expect(saidOf(page)).toHaveText('declined already leads to declined.')
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)
})

/** The options of a port's choice, as the panel shows them. */
const optionsOf = (page: Page, port: string) => leadsTo(page, port).locator('option').allTextContents()

// Fails without: the filter of `triggers` in portTargets() of panelWords.ts (tried by hand).
test('the choice of where a port leads offers no trigger', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')

  expect(await optionsOf(page, 'else')).toEqual(['nowhere', 'answer', 'route', 'declined', 'answered'])
  expect(await optionsOf(page, 'declined')).toEqual(['nowhere', 'answer', 'route', 'declined', 'answered'])
  await scan(page)
})

// Fails without: the exception for the node the port leads to in portTargets() of panelWords.ts (tried by hand).
test('a stored connection to a trigger is drawn, listed and chosen, until another node is chosen; Undo brings it back', async ({ page }) => {
  await layoutsOf(page)
  // The version's answer is changed so that `else` leads to `start`, as a version stored before the rule would have it.
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { version: { graph: { edges: { from: string; port: string; to: string }[] } } }
    body.version.graph.edges.find((edge) => edge.from === 'route' && edge.port === 'else')!.to = 'start'
    await route.fulfill({ response: real, json: body })
  })
  await opened(page)
  await expect(page.locator('.vue-flow__edge')).toHaveCount(4)
  await choose(page, 'route')

  await expect(leadsTo(page, 'else')).toHaveValue('start')
  expect(await optionsOf(page, 'else')).toEqual(['nowhere', 'start', 'answer', 'route', 'declined', 'answered'])
  // The other port's choice does not offer the trigger.
  expect(await optionsOf(page, 'declined')).not.toContain('start')
  await scan(page)

  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.getByRole('region', { name: 'The graph' }).getByText(/else\s+leads to\s+start$/)).toBeVisible()
  await page.getByRole('button', { name: 'Show as a drawing' }).click()
  await expect(page.locator('.vue-flow__edge')).toHaveCount(4)

  await leadsTo(page, 'else').selectOption({ label: 'declined' })
  await expect(saidOf(page)).toHaveText('else now leads to declined, not start.')
  expect(await optionsOf(page, 'else')).not.toContain('start')
  await scan(page)

  await undoOf(page).click()
  await expect(leadsTo(page, 'else')).toHaveValue('start')
  expect(await optionsOf(page, 'else')).toContain('start')
  await expect(page.locator('.vue-flow__edge')).toHaveCount(4)
})

const CHOOSING = 'Choosing here connects a port without dragging.'

// Fails without: the hint under the rows of choices in NodePanel.vue (tried by hand).
test('under the choices the panel says that choosing connects a port without dragging, once', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')

  const hint = panelOf(page).getByText(CHOOSING, { exact: true })
  await expect(hint).toHaveCount(1)
  await expect(hint).toBeVisible()
  // It stands under the last choice, and reads as the panel's other small muted lines do.
  const last = (await leadsTo(page, 'else').boundingBox())!
  expect((await hint.boundingBox())!.y).toBeGreaterThan(last.y + last.height - 1)
  await scan(page)

  await choose(page, 'declined')
  await expect(panelOf(page).getByText(CHOOSING, { exact: true })).toHaveCount(0)
})

// Fails without: `:described-by` on PortChoice in NodePanel.vue (watched failing before it was written: a screen reader
// tabbing from choice to choice never hears the sentence).
test('each port\'s choice is described by the sentence under the choices', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')

  await expect(leadsTo(page, 'declined')).toHaveAccessibleDescription(CHOOSING)
  await expect(leadsTo(page, 'else')).toHaveAccessibleDescription(CHOOSING)
  await scan(page)
})

for (const [who, headers] of [
  ['only view', { 'X-Plexus-Demo-Viewer': '1' }],
  ['only arrange', { 'X-Plexus-Demo-Arranger': '1' }],
] as const) {
  test.describe(`as one who may ${who}`, () => {
    test.use({ extraHTTPHeaders: headers })

    // A pin: such a reader has no choices, so the panel has no sentence about them (the hint shares the choices' condition).
    test('the panel has no choices and no sentence about them', async ({ page }) => {
      await opened(page)
      await choose(page, 'route')

      await expect(panelOf(page).getByLabel('else leads to', { exact: true })).toHaveCount(0)
      await expect(panelOf(page).getByText(CHOOSING, { exact: true })).toHaveCount(0)
      await scan(page)
    })
  })
}

// A pin: cutting a port in the panel says what it said before a connection said where it leads.
test('a port set to nowhere says what it said before: the node is chosen', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')

  await leadsTo(page, 'else').selectOption({ label: 'nowhere' })

  await expect(saidOf(page)).toHaveText('route chosen')
  await undoSays(page, 'Undo: disconnect else')
  await scan(page)
})

const HINT = 'Drop on an input port to connect. Escape stops.'
const NONE = 'Nothing was connected.'

/** A port's handle, by its row: `route`'s `declined` is p0 and its `else` p1. */
const handleOfPort = (page: Page, id: string, row = 'p0') => cardOf(page, id).locator(`.vue-flow__handle.source[data-handleid="${row}"]`)
const connectionLine = (page: Page) => page.locator('.vue-flow__connection-path')
const chosenCards = (page: Page) => page.locator('[role="option"][aria-selected="true"]')
const listButton = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' })
/** What the list of nodes says of a port: the port, "leads to", and where. */
const listSays = (page: Page, port: string, to: string) => graphOf(page).getByText(new RegExp(`${port}\\s+leads to\\s+${to}$`))

/** The middle of an element's box. */
async function middleOf(target: Locator): Promise<{ x: number; y: number }> {
  const box = (await target.boundingBox())!

  return { x: box.x + box.width / 2, y: box.y + box.height / 2 }
}

/** An element whose box has stopped moving: two readings, a moment apart, that agree (as canvas-several.spec.ts has it). */
async function still(element: Locator): Promise<void> {
  let before = ''
  await expect
    .poll(
      async () => {
        const box = JSON.stringify(await element.boundingBox())
        const same = box === before
        before = box

        return same
      },
      { intervals: [250] },
    )
    .toBe(true)
}

/** Every card shown whole, the view fitted and at rest, so that a drag's boxes are measured where they stay. */
async function shownWhole(page: Page): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
  await checkAnswered(page)
  await still(cardOf(page, 'answered'))
}

/** Presses the pointer on the outer part of a handle: the half of it that lies outside the card, on the drawing's ground. */
async function press(page: Page, handle: Locator): Promise<void> {
  const box = (await handle.boundingBox())!

  await page.mouse.move(box.x + box.width - 1.5, box.y + box.height / 2)
  await page.mouse.down()
}

/** Moves the pointer, held down, to a point, in steps as a hand moves. */
async function moveTo(page: Page, point: { x: number; y: number }): Promise<void> {
  await page.mouse.move(point.x, point.y, { steps: 20 })
}

async function letGo(page: Page): Promise<void> {
  await page.mouse.up()
}

/** A point of the drawing's bare ground with nothing but the ground for 60 px around it, so that no handle is near. */
async function bareGround(page: Page): Promise<{ x: number; y: number }> {
  const ground = (await page.locator('.vue-flow__pane').boundingBox())!
  const points: { x: number; y: number }[] = []

  for (let x = ground.x + 80; x < ground.x + ground.width - 80; x += 40) {
    for (let y = ground.y + 80; y < ground.y + ground.height - 80; y += 40) {
      points.push({ x, y })
    }
  }

  const found = await page.evaluate(
    (points) =>
      points.find(({ x, y }) =>
        [-60, 0, 60].every((dx) => [-60, 0, 60].every((dy) => document.elementFromPoint(x + dx, y + dy)?.classList.contains('vue-flow__pane') === true)),
      ),
    points,
  )
  expect(found).toBeDefined()

  return found!
}

// Its keyboard twin: "a port set to another node says where it now leads and where it led, and Undo gives it back".
// Fails without: `@connect-start` saying CONNECTING.hint in Canvas.vue (the sentence after the drop is the connect command's own).
test('@drag a port dragged onto another card says the hint while held, then where it now leads and where it led', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(saidOf(page)).toHaveText(HINT)
  await expect(connectionLine(page)).toHaveCount(1)
  await expect(cardOf(page, 'declined').locator('.vue-flow__handle-valid')).toHaveCount(1)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText('else now leads to declined, not answered.')
  await scan(page)
  await undoSays(page, 'Undo: connect else to declined')
  await listButton(page).click()
  await expect(listSays(page, 'else', 'declined')).toBeVisible()
})

// Its keyboard twin: "a port set to the node it already leads to says so and records nothing".
// Fails without: `@connect-start` saying CONNECTING.hint in Canvas.vue (the sentence after the drop is the connect command's own).
test('@drag a port let go on the card it already leads to says the hint while held, then that it already leads there, and records nothing', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'answered')))
  await expect(saidOf(page)).toHaveText(HINT)
  await letGo(page)

  await expect(saidOf(page)).toHaveText('else already leads to answered.')
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(undoOf(page)).toHaveAccessibleDescription('Nothing to undo.')
  await scan(page)
})

// Its keyboard twin: "the choice of where a port leads offers no trigger".
// Fails without: `dropOn(connection.source, target) === 'valid'` as the source handle's rule in NodeCard.vue (the trigger's
// handle would be valid and the port connected to it).
test('@drag a port let go on a trigger connects nothing and says so', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'start')))
  await expect(saidOf(page)).toHaveText(HINT)
  await expect(connectionLine(page)).toHaveCount(1)
  await expect(cardOf(page, 'start').locator('.vue-flow__handle-connecting')).toHaveCount(1)
  await expect(cardOf(page, 'start').locator('.vue-flow__handle-valid')).toHaveCount(0)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)
  await listButton(page).click()
  await expect(listSays(page, 'else', 'answered')).toBeVisible()
  await expect(listSays(page, 'else', 'start')).toHaveCount(0)
})

// The panel's choice offers the port's own node (a stored connection to it is drawn and kept); the drag does not, and has
// no keyboard twin beyond the choice left as it was.
// Fails without: `@connect-none` saying CONNECTING.none in Canvas.vue (the status line would keep the hint).
test('@drag a port let go on its own card connects nothing and says so', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'route')))
  await expect(saidOf(page)).toHaveText(HINT)
  await expect(cardOf(page, 'route').locator('.vue-flow__handle-valid')).toHaveCount(0)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(cardOf(page, 'route')).toHaveAttribute('aria-selected', 'false')
  await scan(page)
})

// Its keyboard twin is the panel's choice left as it was.
// Fails without: `@connect-none` saying CONNECTING.none in Canvas.vue (the status line would keep the hint).
test('@drag a port let go on bare ground connects nothing and says so', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const bare = await bareGround(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, bare)
  await expect(saidOf(page)).toHaveText(HINT)
  await letGo(page)

  await expect(connectionLine(page)).toHaveCount(0)
  await expect(saidOf(page)).toHaveText(NONE)
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)
})

// Fails without: the listener of connectOver() in GraphCanvas.vue that clears `dragEnded` once the release's own click is past.
test('@drag after a port\'s drag a click that no press came before chooses its card', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const bare = await bareGround(page)

  // A click with no press chooses, as a card's click does: assistive technology may send one.
  await cardOf(page, 'declined').dispatchEvent('click')
  await expect(saidOf(page)).toHaveText('declined chosen')

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, bare)
  await expect(saidOf(page)).toHaveText(HINT)
  await letGo(page)
  await expect(saidOf(page)).toHaveText(NONE)

  await cardOf(page, 'answer').dispatchEvent('click')
  await expect(saidOf(page)).toHaveText('answer chosen')
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
})

// Vue Flow begins a connection at the press on a handle, so a press let go in place is a drag that connected nothing.
// Fails without: `emit('connectNone')` in connectOver() of GraphCanvas.vue (the status line would keep the hint). That the
// press chooses no node is a pin of `dragEnded` in GraphCanvas.vue.
test('@drag a press on a port\'s handle let go in place says that nothing was connected, and chooses no node', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  // The page opens with the trigger chosen.
  await expect(chosenCards(page)).toHaveCount(1)
  await expect(cardOf(page, 'start')).toHaveAttribute('aria-selected', 'true')

  await press(page, handleOfPort(page, 'route', 'p1'))
  await expect(saidOf(page)).toHaveText(HINT)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(chosenCards(page)).toHaveCount(1)
  await expect(cardOf(page, 'start')).toHaveAttribute('aria-selected', 'true')
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)
})

/** The words at the line's end while a port is held over a card that takes it: drawn for the eye alone. */
const wordsOf = (page: Page) => page.locator('.plexus-connect-words')
/** A card's note, while a port is held over a card that cannot take it, and the mark of a card refused: for the eye alone. */
const noteOf = (page: Page) => page.locator('.plexus-connect-note')
const refusedOf = (page: Page, id: string) => cardOf(page, id).locator('.plexus-refused')

/**
 * The element lies inside the drawing's box, is seen whole there (what is found 4 px inside each of its corners is the
 * element or inside it), and is not under the pointer's own point. It takes no pointer events, so that it never stands
 * between the pointer and a card, and `elementFromPoint()` would pass through it: they are given back to it for the reading
 * alone, while nothing moves.
 */
async function seenWhole(page: Page, element: Locator, pointer: { x: number; y: number }): Promise<void> {
  const found = await element.evaluate((element: HTMLElement, pointer) => {
    const drawing = document.querySelector('.vue-flow')!.getBoundingClientRect()
    const at = element.getBoundingClientRect()
    const was = element.style.pointerEvents
    element.style.pointerEvents = 'auto'
    const corners = (
      [
        [at.left + 4, at.top + 4],
        [at.right - 4, at.top + 4],
        [at.left + 4, at.bottom - 4],
        [at.right - 4, at.bottom - 4],
      ] as const
    ).map(([x, y]) => element.contains(document.elementFromPoint(x, y)))
    element.style.pointerEvents = was
    const said = `${Math.round(at.left)},${Math.round(at.top)} to ${Math.round(at.right)},${Math.round(at.bottom)} in the drawing's ${Math.round(drawing.left)},${Math.round(drawing.top)} to ${Math.round(drawing.right)},${Math.round(drawing.bottom)}`

    return {
      inside: at.left >= drawing.left && at.top >= drawing.top && at.right <= drawing.right && at.bottom <= drawing.bottom,
      corners,
      onPointer: pointer.x >= at.left && pointer.x <= at.right && pointer.y >= at.top && pointer.y <= at.bottom,
      said,
    }
  }, pointer)

  expect(found.inside, `inside the drawing's box: ${found.said}`).toBe(true)
  expect(found.corners, `each corner is the element itself: ${found.said}`).toEqual([true, true, true, true])
  expect(found.onPointer, `not under the pointer's point: ${found.said}`).toBe(false)
}

// Its keyboard twin: "a port set to another node says where it now leads and where it led, and Undo gives it back" (the
// panel's choice says the same command's sentence once chosen).
// Fails without: `<ConnectNote v-if="pointed !== null" …>` in GraphCanvas.vue (watched failing before it was written).
test('@drag a port held over a card that takes it says at the line\'s end what letting go would connect, for the eye', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  const over = await middleOf(cardOf(page, 'declined'))
  await moveTo(page, over)
  await expect(saidOf(page)).toHaveText(HINT)
  await expect(wordsOf(page)).toHaveText('Connect else to declined')
  await expect(wordsOf(page)).toHaveAttribute('aria-hidden', 'true')
  // The ids are in the mono face, as every id the drawing shows.
  expect(await wordsOf(page).locator('.font-mono').allTextContents()).toEqual(['else', 'declined'])
  await expect(cardOf(page, 'declined').locator('.vue-flow__handle-valid')).toHaveCount(1)
  await seenWhole(page, wordsOf(page), over)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText('else now leads to declined, not answered.')
  await expect(wordsOf(page)).toHaveCount(0)
})

// Its keyboard twin: "a port set to the node it already leads to says so and records nothing".
// Fails without: `:already` on ConnectNote in GraphCanvas.vue (watched failing before it was written: "Connect else to
// answered" over the card the port already leads to).
test('@drag a port held over the card it already leads to says so at the line\'s end, and over another card what letting go would connect', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  const over = await middleOf(cardOf(page, 'answered'))
  await moveTo(page, over)
  await expect(saidOf(page)).toHaveText(HINT)
  await expect(wordsOf(page)).toHaveText('else already leads to answered')
  await expect(wordsOf(page)).toHaveAttribute('aria-hidden', 'true')
  expect(await wordsOf(page).locator('.font-mono').allTextContents()).toEqual(['else', 'answered'])
  // The card keeps the marks of a card that takes the port: its ring, the dot at the line's end, the dashed accent line.
  await expect(cardOf(page, 'answered').locator('.vue-flow__handle-valid')).toHaveCount(1)
  await expect(targetOf(page, 'answered')).toHaveCSS('border-color', 'rgb(200, 38, 10)')
  expect((await endDot(targetOf(page, 'answered'))).content).toBe('""')
  await expect.poll(() => lineDrawn(page)).toBe('rgb(200, 38, 10) 2px 6px, 4px')
  await expect(refusedOf(page, 'answered')).toHaveCount(0)
  await seenWhole(page, wordsOf(page), over)
  await scan(page)

  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(wordsOf(page)).toHaveText('Connect else to declined')
  await moveTo(page, over)
  await expect(wordsOf(page)).toHaveText('else already leads to answered')
  await letGo(page)

  await expect(saidOf(page)).toHaveText('else already leads to answered.')
  await expect(wordsOf(page)).toHaveCount(0)
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)
})

// Fails without: the `?? null` of pointerMoved() in GraphCanvas.vue, by which the card under the pointer is forgotten off
// the cards (tried by hand: the words of the last card the pointer was over stay).
test('@drag a port held over a card and then over bare ground says nothing at the line\'s end, and nothing is left after the release', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const bare = await bareGround(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(wordsOf(page)).toHaveText('Connect else to declined')
  await moveTo(page, bare)
  await expect(wordsOf(page)).toHaveCount(0)
  await expect(noteOf(page)).toHaveCount(0)
  await expect(saidOf(page)).toHaveText(HINT)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(wordsOf(page)).toHaveCount(0)
  await expect(noteOf(page)).toHaveCount(0)
})

// The keyboard twins: over the trigger, "the choice of where a port leads offers no trigger"; over the port's own card, the
// panel's choice left as it was.
for (const [id, why] of [
  ['start', 'start is a trigger and takes no input. Letting go here connects nothing.'],
  ['route', "route is this port's own node. Letting go here connects nothing."],
] as const) {
  // Fails without: the note drawn by ConnectNote.vue for a card whose drop is not valid, and `pointed` of GraphCanvas.vue
  // keeping such a card (watched failing before they were written); the mark, without `:refused` on NodeCard in GraphCanvas.vue
  // (tried by hand).
  test(`@drag a port held over ${id} says at the card why letting go connects nothing, and marks the card refused, for the eye`, async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await shownWhole(page)

    await press(page, handleOfPort(page, 'route', 'p1'))
    const over = await middleOf(cardOf(page, id))
    await moveTo(page, over)
    await expect(saidOf(page)).toHaveText(HINT)
    await expect(noteOf(page)).toHaveText(why)
    await expect(noteOf(page)).toHaveAttribute('aria-hidden', 'true')
    expect(await noteOf(page).locator('.font-mono').allTextContents()).toEqual([id])
    await expect(wordsOf(page)).toHaveCount(0)
    // Marked by more than a colour: a dashed edge and the sign of refusal where the line would end.
    await expect(refusedOf(page, id)).toHaveCount(1)
    await expect(refusedOf(page, id).locator('svg.plexus-refused-sign')).toHaveCount(1)
    await expect(cardOf(page, id).locator('.vue-flow__handle-valid')).toHaveCount(0)
    await seenWhole(page, noteOf(page), over)
    await scan(page)
    await letGo(page)

    await expect(saidOf(page)).toHaveText(NONE)
    await expect(noteOf(page)).toHaveCount(0)
    await expect(refusedOf(page, id)).toHaveCount(0)
  })
}

/** Whether two boxes share any point. */
const overlap = (a: { x: number; y: number; width: number; height: number }, b: { x: number; y: number; width: number; height: number }): boolean =>
  a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height

// Fails without: the refused card's own left padding of its header in NodeCard.vue (watched failing before it was written:
// the sign stands on the id's first letter); and `text-muted` on the refused card's id there (tried by hand).
test('@drag a refused card keeps its size, its sign clear of its id, and its id in the muted ink', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const card = cardOf(page, 'start')
  const size = async () => {
    const box = (await card.boundingBox())!

    return `${Math.round(box.width)}x${Math.round(box.height)}`
  }
  const before = await size()

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(card))
  await expect(refusedOf(page, 'start')).toHaveCount(1)
  const sign = (await card.locator('svg.plexus-refused-sign').boundingBox())!
  const id = card.locator('span[title="start"]')

  expect(overlap(sign, (await id.boundingBox())!)).toBe(false)
  // The muted ink, #52525b.
  await expect(id).toHaveCSS('color', 'rgb(82, 82, 91)')
  expect(await size()).toBe(before)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(id).toHaveCSS('color', 'rgb(24, 24, 27)')
})

/**
 * The dot drawn at the end of the line on a card's own handle, as computed: what it shows, its ground, size and rings, and
 * how far its middle is from the line's end, in the drawing's own units.
 */
async function endDot(handle: Locator): Promise<{ content: string; looks: string; apart: number }> {
  return handle.evaluate((handle: HTMLElement) => {
    const dot = getComputedStyle(handle, '::before')
    const own = getComputedStyle(handle)
    const box = handle.getBoundingClientRect()
    const scale = box.width / handle.offsetWidth
    const middle = {
      x: box.left + (parseFloat(own.borderLeftWidth) + parseFloat(dot.left) + parseFloat(dot.width) / 2) * scale,
      y: box.top + (parseFloat(own.borderTopWidth) + parseFloat(dot.top) + parseFloat(dot.height) / 2) * scale,
    }
    const path = document.querySelector<SVGPathElement>('.vue-flow__connection-path')!
    const end = path.getPointAtLength(path.getTotalLength()).matrixTransform(path.getScreenCTM()!)

    return {
      content: dot.content,
      looks: `${dot.backgroundColor} ${dot.width} by ${dot.height} ${dot.boxShadow} ${dot.pointerEvents}`,
      apart: Math.hypot(middle.x - end.x, middle.y - end.y) / scale,
    }
  })
}

// Fails without: the `::before` of a card's own handle that takes the port, under `.plexus-graph.is-connecting`, in
// styles.css (watched failing before it was written); its place, without `--plexus-end-y` on the card's own handle in
// NodeCard.vue (tried by hand: the dot stands at the card's top corner, 18.5 units from the line's end).
test('@drag the line ends on a card that takes the port in a dot of the accent, ringed in white and haloed', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(wordsOf(page)).toHaveText('Connect else to declined')
  const dot = await endDot(targetOf(page, 'declined'))

  expect(dot.content).toBe('""')
  // The accent, r 6.5 with a white stroke of 2 (a ground of 11 px, ringed 2 px in white) and a halo to r 13 at 18%.
  expect(dot.looks).toBe('rgb(200, 38, 10) 11px by 11px rgb(255, 255, 255) 0px 0px 0px 2px, rgba(200, 38, 10, 0.18) 0px 0px 0px 7.5px none')
  // The line's end lies under the dot.
  expect(dot.apart).toBeLessThan(5.5)
  // The card's ring and tint stay.
  await expect(targetOf(page, 'declined')).toHaveCSS('border-color', 'rgb(200, 38, 10)')
  await scan(page)

  // A card that refuses the port has no dot.
  await moveTo(page, await middleOf(cardOf(page, 'start')))
  await expect(refusedOf(page, 'start')).toHaveCount(1)
  expect(await targetOf(page, 'start').evaluate((handle) => getComputedStyle(handle, '::before').content)).toBe('none')
  await letGo(page)
  await expect(saidOf(page)).toHaveText(NONE)
})

/** How a port's row is marked: its handle's ground and edge, and its name's ink and weight. */
async function portLooks(page: Page, id: string, row: string, port: string): Promise<string> {
  const handle = await handleOfPort(page, id, row).evaluate((handle) => `${getComputedStyle(handle).backgroundColor} ${getComputedStyle(handle).borderColor}`)
  const name = await cardOf(page, id)
    .locator(`span[title="${port}"]`)
    .evaluate((name) => `${getComputedStyle(name).color} ${getComputedStyle(name).fontWeight}`)

  return `${handle} ${name}`
}

// Fails without: `:dragged` on NodeCard in GraphCanvas.vue (watched failing before it was written).
test('@drag the dragged port is marked in the accent while it is dragged, and its card keeps its size', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const card = cardOf(page, 'route')
  const size = async () => {
    const box = (await card.boundingBox())!

    return `${Math.round(box.width)}x${Math.round(box.height)}`
  }
  const before = await size()
  const plain = 'rgb(255, 255, 255) rgb(82, 82, 91) rgb(24, 24, 27) 400'

  expect(await portLooks(page, 'route', 'p1', 'else')).toBe(plain)
  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(wordsOf(page)).toHaveText('Connect else to declined')

  // The handle filled with the accent, the name bold in it; the other port as it was.
  expect(await portLooks(page, 'route', 'p1', 'else')).toBe('rgb(200, 38, 10) rgb(200, 38, 10) rgb(200, 38, 10) 600')
  expect(await portLooks(page, 'route', 'p0', 'declined')).toBe(plain)
  expect(await size()).toBe(before)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText('else now leads to declined, not answered.')
  expect(await portLooks(page, 'route', 'p1', 'else')).toBe(plain)
})

/** Two frames drawn, so that what the last move of the pointer changed is on the page. */
async function framesDrawn(page: Page): Promise<void> {
  await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))))
}

// Fails without: the card taken from a card's own stretched handle, `.closest('.vue-flow__handle.target')`, in pointerMoved()
// of GraphCanvas.vue (watched failing before it was written: the port's own card is marked refused as the drag begins).
test('@drag a port\'s drag that has not yet left its handle marks no card refused and says nothing at the pointer', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const handle = handleOfPort(page, 'route', 'p1')
  const box = (await handle.boundingBox())!

  // The press is on the handle's outer half, outside the card; the pointer moves within that half (fitted, the handle is
  // drawn about 4 px wide).
  await press(page, handle)
  await page.mouse.move(box.x + box.width - 1.5, box.y + box.height / 2 - 1.5, { steps: 2 })
  await expect(saidOf(page)).toHaveText(HINT)
  await framesDrawn(page)
  await expect(noteOf(page)).toHaveCount(0)
  await expect(wordsOf(page)).toHaveCount(0)
  await expect(page.locator('.plexus-refused')).toHaveCount(0)
  await scan(page)

  // Over the middle of its card, the port's own card is refused.
  await moveTo(page, await middleOf(cardOf(page, 'route')))
  await expect(refusedOf(page, 'route')).toHaveCount(1)
  await letGo(page)
  await expect(saidOf(page)).toHaveText(NONE)
})

// Fails without: the card taken from a card's own stretched handle, `.closest('.vue-flow__handle.target')`, in pointerMoved()
// of GraphCanvas.vue (watched failing before it was written: the outer half says "Connect else to answer").
test('@drag a port held over another card\'s port handle says only what letting go there would do', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const other = (await handleOfPort(page, 'answer').boundingBox())!

  await press(page, handleOfPort(page, 'route', 'p1'))
  // The outer half of `answer`'s port handle, outside its card: a release there connects nothing.
  await moveTo(page, { x: other.x + other.width - 1.5, y: other.y + other.height / 2 })
  await expect(saidOf(page)).toHaveText(HINT)
  await framesDrawn(page)
  await expect(wordsOf(page)).toHaveCount(0)
  await expect(noteOf(page)).toHaveCount(0)
  await expect(page.locator('.plexus-refused')).toHaveCount(0)
  await scan(page)

  // The inner half, inside the card, where the card's own handle is stretched over it: a release there connects to it.
  await moveTo(page, { x: other.x + 1, y: other.y + other.height / 2 })
  await expect(wordsOf(page)).toHaveText('Connect else to answer')
  await letGo(page)
  await expect(saidOf(page)).toHaveText('else now leads to answer, not answered.')
})

/** How the dragged line is drawn: its stroke, its width and its dashes, as computed. */
async function lineDrawn(page: Page): Promise<string> {
  return connectionLine(page).evaluate((path) => {
    const style = getComputedStyle(path)

    return `${style.stroke} ${style.strokeWidth} ${style.strokeDasharray}`
  })
}

// Fails without: `'is-refusing': refused !== null` on the drawing's root in GraphCanvas.vue (tried by hand: the line stays
// the accent's over a refused card); and `stroke-dasharray: 6 4` of the dragged line in styles.css (tried by hand: solid).
test('@drag the dragged line is dashed in the accent over a card that takes the port, and grey, thinner and dashed over a trigger', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(wordsOf(page)).toHaveText('Connect else to declined')
  // The accent, #c8260a, 2 px, dashes 6 4.
  await expect.poll(() => lineDrawn(page)).toBe('rgb(200, 38, 10) 2px 6px, 4px')

  await moveTo(page, await middleOf(cardOf(page, 'start')))
  await expect(refusedOf(page, 'start')).toHaveCount(1)
  // A connection's grey, #71717a, 1.5 px, dashes 5 4.
  await expect.poll(() => lineDrawn(page)).toBe('rgb(113, 113, 122) 1.5px 5px, 4px')
  await scan(page)

  await letGo(page)
  await expect(saidOf(page)).toHaveText(NONE)
})

/** Whether the dragged line is drawn: its computed `display`. */
const lineShown = (page: Page) => connectionLine(page).evaluate((path) => getComputedStyle(path).display)

// The port's own card is grey and dashed already, with its sign and its note: a line curled into it would add nothing.
// Fails without: `'is-over-own'` on the drawing's root in GraphCanvas.vue, or the rule of styles.css that hides the line
// under it (watched failing before they were written: the line is drawn over the port's own card; the rule alone tried by
// hand).
test('@drag over the port\'s own card the dragged line is not drawn, and off it the line is back', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  const bare = await bareGround(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  const own = await middleOf(cardOf(page, 'route'))
  await moveTo(page, own)
  await expect(refusedOf(page, 'route')).toHaveCount(1)
  await expect(noteOf(page)).toHaveText("route is this port's own node. Letting go here connects nothing.")
  // Vue Flow's line is there, hidden.
  await expect(connectionLine(page)).toHaveCount(1)
  await expect.poll(() => lineShown(page)).toBe('none')
  // The card refused, its sign, its note, and the dragged port in the accent stay.
  await expect(refusedOf(page, 'route').locator('svg.plexus-refused-sign')).toHaveCount(1)
  expect(await portLooks(page, 'route', 'p1', 'else')).toBe('rgb(200, 38, 10) rgb(200, 38, 10) rgb(200, 38, 10) 600')
  await seenWhole(page, noteOf(page), own)
  await scan(page)

  // On bare ground it is drawn again, dashed in the accent.
  await moveTo(page, bare)
  await expect(noteOf(page)).toHaveCount(0)
  await expect.poll(() => lineShown(page)).not.toBe('none')
  await expect.poll(() => lineDrawn(page)).toBe('rgb(200, 38, 10) 2px 6px, 4px')

  // Over the trigger it is drawn, grey, thinner and dashed.
  await moveTo(page, await middleOf(cardOf(page, 'start')))
  await expect(refusedOf(page, 'start')).toHaveCount(1)
  await expect.poll(() => lineShown(page)).not.toBe('none')
  await expect.poll(() => lineDrawn(page)).toBe('rgb(113, 113, 122) 1.5px 5px, 4px')

  await letGo(page)
  await expect(saidOf(page)).toHaveText(NONE)
})

const drawingConnecting = (page: Page) => page.locator('.plexus-graph.is-connecting')
const drawingOf = (page: Page) => page.getByRole('listbox', { name: 'The drawing', exact: true })
/** A card's own handle, where a port's line ends. */
const targetOf = (page: Page, id: string) => cardOf(page, id).locator('.vue-flow__handle.target')

/** How an element looks: its colours and its size. */
async function looksOf(element: Locator): Promise<string> {
  return element.evaluate((element) => {
    const style = getComputedStyle(element)
    const box = element.getBoundingClientRect()

    return `${style.backgroundColor} ${style.borderColor} ${style.borderWidth} ${Math.round(box.width)}x${Math.round(box.height)}`
  })
}

// Its keyboard twin is the panel's choice left as it was.
// Fails without: `endConnection()` and the end of the drag at Escape in walk() of GraphCanvas.vue (the line and the hint
// stay until the release), and the guard of connected() that lets only a drag in `said` connect, not one `stopped` (tried by
// hand, as a flag of its own before the drag's state was one value: the release on declined's handle connects else to it).
test('@drag Escape while a port is held over a card ends the drag, and the release that follows connects nothing; the next drag connects', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)
  // The page opens with the trigger chosen.
  await expect(chosenCards(page)).toHaveCount(1)
  await expect(cardOf(page, 'start')).toHaveAttribute('aria-selected', 'true')
  const handleLooked = await looksOf(targetOf(page, 'declined'))

  await press(page, handleOfPort(page, 'route', 'p1'))
  // A press on a port's handle puts the focus on the drawing.
  await expect(drawingOf(page)).toBeFocused()
  const over = await middleOf(cardOf(page, 'declined'))
  await moveTo(page, over)
  await expect(saidOf(page)).toHaveText(HINT)
  await expect(wordsOf(page)).toHaveText('Connect else to declined')
  await page.keyboard.press('Escape')

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(connectionLine(page)).toHaveCount(0)
  await expect(wordsOf(page)).toHaveCount(0)
  await expect(drawingConnecting(page)).toHaveCount(0)
  await expect(drawingOf(page)).toBeFocused()
  await scan(page)
  // The pointer, still held, moves on over the card and onto its own handle, and is let go there: nothing marks the card.
  await moveTo(page, { x: over.x + 10, y: over.y + 5 })
  await moveTo(page, await middleOf(targetOf(page, 'declined')))
  await expect(connectionLine(page)).toHaveCount(0)
  await expect(wordsOf(page)).toHaveCount(0)
  // Vue Flow still judges the handle under the pointer one that takes the port, so the release there emits `connect`, and
  // only the drawing's own guard keeps it from connecting.
  await expect(targetOf(page, 'declined')).toHaveClass(/\bvue-flow__handle-valid\b/)
  expect(await looksOf(targetOf(page, 'declined'))).toBe(handleLooked)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(drawingOf(page)).toBeFocused()
  await expect(chosenCards(page)).toHaveCount(1)
  await expect(cardOf(page, 'start')).toHaveAttribute('aria-selected', 'true')
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')

  // The next drag, on the same drawing, connects as any drag does: its sentence says that the first connected nothing.
  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(saidOf(page)).toHaveText(HINT)
  await letGo(page)

  await expect(saidOf(page)).toHaveText('else now leads to declined, not answered.')
  await undoSays(page, 'Undo: connect else to declined')
})

// Fails without: the end of a port's drag at Escape in walk() of GraphCanvas.vue (the hint stays).
test('@drag a port pressed while the focus is in a field of the panel takes the focus to the drawing, where Escape ends the drag; the field keeps its text', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await choose(page, 'route')
  await shownWhole(page)
  const field = panelOf(page).getByLabel('Id', { exact: true })
  await field.focus()
  await expect(field).toBeFocused()

  await press(page, handleOfPort(page, 'route', 'p1'))
  await expect(drawingOf(page)).toBeFocused()
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await expect(saidOf(page)).toHaveText(HINT)
  await page.keyboard.press('Escape')

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(connectionLine(page)).toHaveCount(0)
  await expect(drawingConnecting(page)).toHaveCount(0)
  await expect(drawingOf(page)).toBeFocused()
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
  await expect(field).toHaveValue('route')
  await expect(leadsTo(page, 'else')).toHaveValue('answered')
  await checkAnswered(page)
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)
})

// A touch pan that the browser takes over cancels the pointer, which then moves no more over the drawing.
// Fails without: `@pointercancel="pointerLeft"` on the drawing's root in GraphCanvas.vue (the note stays).
test('@drag a cancelled pointer leaves no note of a port held over a trigger', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'start')))
  await expect(noteOf(page)).toHaveText('start is a trigger and takes no input. Letting go here connects nothing.')
  await page.locator('.plexus-graph').dispatchEvent('pointercancel')

  await expect(noteOf(page)).toHaveCount(0)
  await expect(refusedOf(page, 'start')).toHaveCount(0)
  await expect(saidOf(page)).toHaveText(HINT)
  await scan(page)
  await letGo(page)

  await expect(saidOf(page)).toHaveText(NONE)
})

// A pin: with no drag under way Escape still closes a menu and puts away a tooltip of the bar, and says nothing new in the
// status line. The `dragging` guard of the Escape in walk() is proved by GraphCanvas.test.ts ("leaves Escape alone").
test('@drag after a drag has ended Escape says nothing in the status line, and still puts away a tooltip of the bar and closes a menu', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await shownWhole(page)

  await press(page, handleOfPort(page, 'route', 'p1'))
  await moveTo(page, await middleOf(cardOf(page, 'declined')))
  await letGo(page)
  const connected = 'else now leads to declined, not answered.'
  await expect(saidOf(page)).toHaveText(connected)
  await checkAnswered(page)

  await undoOf(page).hover()
  await expect(barOf(page).getByRole('tooltip')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(barOf(page).getByRole('tooltip')).toHaveCount(0)
  await expect(saidOf(page)).toHaveText(connected)
  await page.mouse.move(0, 0)

  await cardOf(page, 'answer').click({ button: 'right' })
  await expect(page.getByRole('menu', { name: 'Node answer', exact: true })).toBeVisible()
  await expect(saidOf(page)).toHaveText('answer chosen')
  await page.keyboard.press('Escape')
  await expect(page.getByRole('menu')).toHaveCount(0)
  await expect(saidOf(page)).toHaveText('answer chosen')
  await scan(page)
})

for (const [who, headers] of [
  ['only view', { 'X-Plexus-Demo-Viewer': '1' }],
  ['only arrange', { 'X-Plexus-Demo-Arranger': '1' }],
] as const) {
  test.describe(`as one who may ${who}`, () => {
    test.use({ extraHTTPHeaders: headers })

    // A pin: such a reader drags no port, and the drawing's `connecting` keeps the drag's sentences from such a reader.
    // shape.spec.ts's "connects nothing, draws no line and sends nothing but reads" holds the rest.
    test('@drag a drag from a port\'s handle draws no line and leaves the status line as it was', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await shownWhole(page)
      await expect(handleOfPort(page, 'route', 'p1')).not.toHaveClass(/\bconnectable\b/)
      const before = (await saidOf(page).textContent()) ?? ''

      await press(page, handleOfPort(page, 'route', 'p1'))
      await moveTo(page, await middleOf(cardOf(page, 'declined')))
      await expect(connectionLine(page)).toHaveCount(0)
      await expect(saidOf(page)).toHaveText(before)
      await expect(wordsOf(page)).toHaveCount(0)
      await letGo(page)

      await expect(connectionLine(page)).toHaveCount(0)
      await expect(saidOf(page)).toHaveText(before)
      await scan(page)
    })
  })
}
