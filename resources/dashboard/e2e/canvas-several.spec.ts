import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// Several nodes chosen at once (slice 3 of the canvas editor), against the demo's seeded flow `editable`
// (workbench/database/seeders/DemoSeeder.php): `start` leads to `answer`, which leads to `route`, whose `declined` port
// leads to `declined` and whose `else` port to `answered`. The design's examples name a node `decide`; `editable` has
// none, so `route` stands in for it.
//
// Nothing here stores anything: no version is saved, and every `PUT …/layout` is fulfilled with a made answer and its
// body kept (`layoutsOf`, copied from canvas-history.spec.ts), opened first in every test.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PATH = '/plexus/flows/editable/versions/1'

test.use({ viewport: { width: 1920, height: 1080 } })

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const graphOf = (page: Page) => page.getByRole('region', { name: 'The graph' })
const saidOf = (page: Page) => graphOf(page).getByRole('status', { name: 'Edits', exact: true })
const panelOf = (page: Page) => page.getByRole('complementary')
const cards = (page: Page) => page.locator('.vue-flow__node[role="option"]')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const listboxOf = (page: Page) => page.getByRole('listbox', { name: 'The drawing' })
const menuOf = (page: Page, name: string) => page.getByRole('menu', { name, exact: true })
const anyMenu = (page: Page) => page.getByRole('menu')
/** The list's row of a node: by its `data-row`, since the panel for several has a line button of the same name. */
const rowOf = (page: Page, id: string) => page.locator(`button[data-row="${id}"]`)
/** The list's rows marked chosen: each a toggle button pressed. */
const markedRows = (page: Page) => page.locator('[data-row][aria-pressed="true"]')
/** The ⋯ of a row of the list, which opens its node's menu. */
const dotsOf = (page: Page, id: string) => page.getByRole('button', { name: `Actions for ${id}`, exact: true })
const toListButton = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' })
const stateOf = (page: Page) => graphOf(page).getByRole('status', { name: "The graph's state", exact: true })
/** The box the page draws while Shift and a drag are held on bare ground (ChoiceBox.vue), hidden from assistive technology. */
const choiceBoxOf = (page: Page) => page.locator('.plexus-choice-box')
/** The cards that carry Vue Flow's `selected` (its `selected` class): fed from the page's choice, and raised by Vue Flow. */
const fedCards = (page: Page) => page.locator('.vue-flow__node.selected[role="option"]')
/** Where the view stands: Vue Flow's transform of the drawing, which a pan changes. */
const transformOf = (page: Page) => page.locator('.vue-flow__transformationpane').getAttribute('style')

/**
 * The check has answered the last edit, or none was made: its line says something, and not "Checking…". An edit and
 * "Checking…" are one step (graph/check.ts), so once the page has said the edit, this waits for the answer, which can move
 * the drawing (slice 2's race); before any edit the line says the graph as stored at once.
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

/** The list of node types while it holds no type: one who may edit has it so until the registry has come. */
const typesUnread = (page: Page) => page.locator('section[aria-label="Node types"]:not(:has(button))')

/** The page opened and drawn: its first card (or row) and its status line, whether the registry has come or not. */
async function shown(page: Page): Promise<void> {
  await page.goto(PATH)
  await expect(cards(page).first().or(page.getByRole('button', { name: /^start /, exact: false }))).toBeVisible()
  await expect(saidOf(page)).toBeVisible()
}

/**
 * The page opened, and it knows who reads it. Until the registry has come, Canvas.vue's `editing` is false and one who may
 * edit is read as one who may only arrange: a key is refused, a menu opened is an arranger's and closes when the registry
 * comes. So for one who may edit this waits until the list of node types holds its types; one who may not edit has no list,
 * and waits for nothing.
 */
async function opened(page: Page): Promise<void> {
  await shown(page)
  await expect(typesUnread(page)).toHaveCount(0)
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** The listbox names the card as its active option: its `aria-activedescendant` is the id the card's wrapper has. */
async function activeIs(page: Page, id: string): Promise<void> {
  const want = await cardOf(page, id).getAttribute('id')

  expect(want, `the card ${id} has an id`).toBeTruthy()
  await expect(listboxOf(page)).toHaveAttribute('aria-activedescendant', want!)
}

/** A click on the card's id text, with the modifiers given. */
async function clickCard(page: Page, id: string, modifiers: ('Shift' | 'Control')[] = []): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ modifiers })
}

async function rightClick(page: Page, id: string): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ button: 'right' })
}

/** Exactly these cards are options chosen (`aria-selected="true"`), and every other card is not. */
async function chosenAre(page: Page, ids: string[]): Promise<void> {
  for (const id of ['start', 'answer', 'route', 'declined', 'answered']) {
    await expect(cardOf(page, id), `${id} ${ids.includes(id) ? 'chosen' : 'not chosen'}`).toHaveAttribute('aria-selected', ids.includes(id) ? 'true' : 'false')
  }

  await expect(listboxOf(page).locator('[aria-selected="true"]')).toHaveCount(ids.length)
}

test.describe('a Shift-click on a card', () => {
  // Fails without (each tried by hand): `event.shiftKey || event.ctrlKey || event.metaKey` as the click's `add` in select() of
  // GraphCanvas.vue (forced false: `route chosen`); the plain branch of pick() in Canvas.vue (every select toggling: `Nothing
  // chosen.` after the first click); the choice asked in optionOf() of GraphCanvas.vue, now `chosenNow.has(id)` (tried by hand
  // as `props.chosen.includes(node.id)`, the first chosen alone: `answer` not selected); `chosen.includes(node.id)` for the
  // row's `aria-pressed` in NodeList.vue (the first alone: 1 row of 3). A row's mark is a toggle button's state, pressed, and
  // not `aria-current`, which marks one element of a set (ARIA 1.2): axe over the list is its check.
  test('adds it to the choice: 3 nodes chosen, three options selected, and three rows marked in the list', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)

    await clickCard(page, 'start')
    await expect(saidOf(page)).toHaveText('start chosen')
    await clickCard(page, 'route', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['start', 'route', 'answer'])
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'answer')
    await scan(page)

    await toListButton(page).click()
    await expect(rowOf(page, 'start')).toBeVisible()
    await expect(markedRows(page)).toHaveCount(3)

    for (const id of ['start', 'answer', 'route']) {
      await expect(rowOf(page, id)).toHaveAttribute('aria-pressed', 'true')
    }

    await expect(rowOf(page, 'declined')).toHaveAttribute('aria-pressed', 'false')
    await expect(page.locator('[data-row][aria-current]')).toHaveCount(0)
    await scan(page)
  })

  // Fails without: `toggled(...)` in pick() of Canvas.vue (tried by hand with `[...edits.chosen.value, id]`: `4 nodes chosen`).
  test('on a chosen card takes it out, and a plain click chooses one alone', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'route', ['Shift'])
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    await clickCard(page, 'route', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await chosenAre(page, ['start', 'answer'])

    // Fails without: the plain branch of pick() (`edits.choose([id])`), were every select toggled: `answer` would go out (tried by
    // hand: the test then fails earlier, the first plain click taking `start` out).
    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await chosenAre(page, ['answer'])
    await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  })
})

// Fails without: `event.ctrlKey` in the click's `add` in select() of GraphCanvas.vue (tried by hand: `route chosen`). A Meta-click
// (a Mac's) is not tried here.
test('a Ctrl-click adds a card to the choice and takes it out, as a Shift-click does', async ({ page }) => {
  await layoutsOf(page)
  await opened(page)
  await clickCard(page, 'start')

  await clickCard(page, 'route', ['Control'])
  await expect(saidOf(page)).toHaveText('2 nodes chosen')
  await chosenAre(page, ['start', 'route'])

  await clickCard(page, 'route', ['Control'])
  await expect(saidOf(page)).toHaveText('start chosen')
  await chosenAre(page, ['start'])
})

test.describe('on the drawing by keyboard', () => {
  // Fails without (each tried by hand): `event.shiftKey || event.ctrlKey` as Space's `add` in walk() of GraphCanvas.vue (forced
  // false: Shift+Space says `answer chosen`); Space's exception to the early return for Ctrl in walk() (`if (event.ctrlKey)`
  // alone: Ctrl+Space does nothing, `2 nodes chosen` stays).
  test('Space chooses, Shift+Space adds the active card, and Ctrl+Space takes it out', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await listboxOf(page).focus()
    await activeIs(page, 'start')

    await page.keyboard.press('Space')
    await expect(saidOf(page)).toHaveText('start chosen')
    await page.keyboard.press('ArrowRight')
    await activeIs(page, 'answer')

    await page.keyboard.press('Shift+Space')
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await chosenAre(page, ['start', 'answer'])
    await expect(listboxOf(page)).toBeFocused()
    await scan(page)

    await page.keyboard.press('Control+Space')
    await expect(saidOf(page)).toHaveText('start chosen')
    await chosenAre(page, ['start'])
    await activeIs(page, 'answer')

    // Space alone, on a choice of several, chooses the active card alone.
    await page.keyboard.press('Shift+Space')
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await page.keyboard.press('Space')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await chosenAre(page, ['answer'])
  })

  // A pin: Enter has emitted `open` since slice 1, and the page's `choose` chooses one; here it is held with several chosen.
  test('Enter on a choice of several is Open settings: it chooses the active card alone and puts the focus on the panel', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await listboxOf(page).focus()
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('Shift+Space')
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await page.keyboard.press('Enter')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await chosenAre(page, ['answer'])
    await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeFocused()
  })
})

// Fails without (each tried by hand): the `add` branch of chooseRow() in Canvas.vue (`route chosen`, the focus sent to the panel);
// `$event.shiftKey || $event.ctrlKey || $event.metaKey` as the row's `add` in NodeList.vue (forced false: `route chosen`).
test('in the list at 375 px a Shift-click on a row adds its node, and the focus stays on the row', async ({ page }) => {
  await layoutsOf(page)
  await page.setViewportSize({ width: 375, height: 800 })
  await opened(page)

  await rowOf(page, 'start').click()
  await expect(saidOf(page)).toHaveText('start chosen')
  await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeFocused()

  await rowOf(page, 'route').click({ modifiers: ['Shift'] })
  await expect(saidOf(page)).toHaveText('2 nodes chosen')
  await expect(rowOf(page, 'route')).toBeFocused()
  await expect(markedRows(page)).toHaveCount(2)
  await expect(rowOf(page, 'start')).toHaveAttribute('aria-pressed', 'true')
  await expect(rowOf(page, 'route')).toHaveAttribute('aria-pressed', 'true')
  // A pin: the Shift-click selects no text between the rows.
  expect(await page.evaluate(() => document.getSelection()?.toString() ?? ''), 'no text selected by the Shift-click').toBe('')
  await scan(page)

  // Fails without: `toggled(...)` for the row's `add` in chooseRow() of Canvas.vue (tried by hand with an append: `3 nodes chosen`).
  await rowOf(page, 'start').click({ modifiers: ['Shift'] })
  await expect(saidOf(page)).toHaveText('route chosen')
  await expect(rowOf(page, 'start')).toBeFocused()
  await expect(markedRows(page)).toHaveCount(1)
})

// Fails without: `$event.shiftKey || $event.ctrlKey || $event.metaKey` as the row's `add` in NodeList.vue (tried by hand forced
// false: `route chosen`, the focus sent to the panel). Shift+Enter on a button is a click that carries Shift. Below 768 px, and at
// a browser zoom of 400% (WCAG 1.4.10), the list is the keyboard's only way to choose several.
test('in the list at 375 px Shift+Enter on a row adds its node, and the focus stays on the row', async ({ page }) => {
  await layoutsOf(page)
  await page.setViewportSize({ width: 375, height: 800 })
  await opened(page)
  await rowOf(page, 'start').click()
  await expect(saidOf(page)).toHaveText('start chosen')

  await rowOf(page, 'route').press('Shift+Enter')
  await expect(saidOf(page)).toHaveText('2 nodes chosen')
  await expect(rowOf(page, 'route')).toBeFocused()
  await expect(markedRows(page)).toHaveCount(2)

  await rowOf(page, 'start').press('Shift+Enter')
  await expect(saidOf(page)).toHaveText('route chosen')
  await expect(rowOf(page, 'start')).toBeFocused()
})

test.describe('a right-click', () => {
  // Fails without: `edits.choose(ids)` for a card outside the choice in openMenu() of Canvas.vue (tried by hand: `3 nodes chosen`
  // stays).
  test('on a card outside the choice chooses that card alone and opens its own menu', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'route', ['Shift'])
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    await rightClick(page, 'declined')
    await expect(menuOf(page, 'Node declined')).toBeVisible()
    await expect(saidOf(page)).toHaveText('declined chosen')
    await chosenAre(page, ['declined'])
  })

  // Fails without: Copy of the several branch of nodeMenu() for one who may only arrange, as the editor is read while the
  // registry is out (reasoned: without it the card's own menu opens, the choice kept by `!(several && readerPending.value)` in
  // menuIds() of Canvas.vue, as slice 3 had it; with Copy that guard is not reached).
  test('on a chosen card of three while the registry is read keeps the choice; once it has come, the menu is 3 nodes', async ({ page }) => {
    await layoutsOf(page)
    // The registry held until the test lets it go, as a demo serving a whole suite may hold it.
    let release: () => void = () => {}
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    await page.route('**/plexus/api/registry', async (route) => {
      await held
      await route.continue()
    })

    await shown(page)
    await expect(typesUnread(page)).toHaveCount(1)
    await clickCard(page, 'start')
    await clickCard(page, 'route', ['Shift'])
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    // Read as one who may only arrange for now: the arranger's menu of the three, Copy 3 nodes alone, the choice kept.
    await rightClick(page, 'route')
    await expect(menuOf(page, '3 nodes')).toBeVisible()
    await expect(menuOf(page, '3 nodes').getByRole('menuitem')).toHaveText([/^Copy 3 nodes\s*Ctrl\+C$/])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['start', 'route', 'answer'])

    // The registry comes: the reader turns to one who may edit, the menu closes, and the choice is still the three.
    release()
    await expect(typesUnread(page)).toHaveCount(0)
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['start', 'route', 'answer'])

    await rightClick(page, 'route')
    await expect(menuOf(page, '3 nodes')).toBeVisible()
  })
})

test("while the node types are read an editor's Delete, F2, Ctrl+V and Ctrl+D say so, and Delete acts once they are read", async ({ page }) => {
  // Fails without: the last branch of onKey()'s refusal in Canvas.vue.
  await layoutsOf(page)
  let release: () => void = () => {}
  const held = new Promise<void>((resolve) => {
    release = resolve
  })
  await page.route('**/plexus/api/registry', async (route) => {
    await held
    await route.continue()
  })

  await shown(page)
  await expect(typesUnread(page)).toHaveCount(1)
  const said = saidOf(page)

  for (const [i, key] of ['Delete', 'F2', 'Control+v', 'Control+d'].entries()) {
    // A card is clicked first, so that the line says a choice and the sentence is this key's own.
    const id = i % 2 === 0 ? 'answer' : 'declined'
    await clickCard(page, id)
    await expect(said).toHaveText(new RegExp(id))
    await page.keyboard.press(key)
    await expect(said).toHaveText('The node types are still being read: try again in a moment.')
  }

  // Ctrl+D is taken from the browser, which would open its bookmark dialog.
  expect(
    await page.evaluate(() => {
      const event = new KeyboardEvent('keydown', { key: 'd', code: 'KeyD', ctrlKey: true, bubbles: true, cancelable: true })
      document.activeElement!.dispatchEvent(event)

      return event.defaultPrevented
    }),
  ).toBe(true)
  await expect(cardOf(page, 'answer')).toBeVisible()

  release()
  await expect(typesUnread(page)).toHaveCount(0)
  await clickCard(page, 'answer')
  await page.keyboard.press('Delete')
  await expect(said).toContainText('Deleted answer')
})

test("an editor's Delete where the node types could not be read says that nothing can be edited", async ({ page }) => {
  // Fails without: the `REFUSED.unread` half of the last branch of onKey()'s refusal.
  await layoutsOf(page)
  await page.route('**/plexus/api/registry', (route) => route.fulfill({ status: 500, json: { message: 'Broken.' } }))
  await shown(page)
  await clickCard(page, 'answer')
  await expect(saidOf(page)).toHaveText(/answer/)
  await page.keyboard.press('Delete')
  await expect(saidOf(page)).toHaveText('The node types could not be read, so nothing can be edited here.')
})

type Point = { x: number; y: number }

/**
 * The corners of a box, in the window, around the cards `wholly` (with a margin of 12 px) and the top half of the card
 * `half`, if given. Measured once the page has said its last thing (the check's answer and the status line), so the view
 * is still. Each corner is bare ground (the pane, no card, inside the drawing), and no other card lies wholly inside.
 */
async function boxAround(page: Page, wholly: string[], half?: string): Promise<{ topLeft: Point; bottomRight: Point }> {
  // The drawing opens at 100% from the flow's start, its last cards at its right edge: fitted, every card has bare ground around it.
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
  await checkAnswered(page)
  await expect(saidOf(page)).toHaveText(/chosen\.?$/)
  const found = await page.evaluate(
    ({ wholly, half }) => {
      const rectOf = (id: string) => document.querySelector(`.vue-flow__node[data-id="${CSS.escape(id)}"]`)!.getBoundingClientRect()
      const parts = wholly.map((id) => {
        const r = rectOf(id)

        return { left: r.left - 12, top: r.top - 12, right: r.right + 12, bottom: r.bottom + 12 }
      })

      if (half !== null) {
        const r = rectOf(half)
        parts.push({ left: r.left, top: r.top, right: r.right, bottom: r.top + r.height / 2 })
      }

      const box = {
        left: Math.min(...parts.map((part) => part.left)),
        top: Math.min(...parts.map((part) => part.top)),
        right: Math.max(...parts.map((part) => part.right)),
        bottom: Math.max(...parts.map((part) => part.bottom)),
      }
      const frame = document.querySelector('.vue-flow')!.getBoundingClientRect()
      const bare = (x: number, y: number) => {
        const there = document.elementFromPoint(x, y)

        return x > frame.left && x < frame.right && y > frame.top && y < frame.bottom && there !== null && there.closest('.vue-flow__pane') !== null && there.closest('.vue-flow__node') === null
      }
      const within = [...document.querySelectorAll('.vue-flow__node[role="option"]')]
        .filter((card) => {
          const r = card.getBoundingClientRect()

          return r.left >= box.left && r.top >= box.top && r.right <= box.right && r.bottom <= box.bottom
        })
        .map((card) => card.getAttribute('data-id')!)

      const cards = [...document.querySelectorAll('.vue-flow__node')].map((card) => {
        const r = card.getBoundingClientRect()

        return `${card.getAttribute('data-id')} ${Math.round(r.left)},${Math.round(r.top)} ${Math.round(r.width)}x${Math.round(r.height)}`
      })
      const at = (x: number, y: number) => document.elementFromPoint(x, y)?.className ?? 'nothing'
      const said = `box ${JSON.stringify(box)}, frame ${Math.round(frame.left)},${Math.round(frame.top)} to ${Math.round(frame.right)},${Math.round(frame.bottom)}; at its corners ${at(box.left, box.top)} and ${at(box.right, box.bottom)}; cards ${cards.join('; ')}`

      return { box, within, bare: bare(box.left, box.top) && bare(box.right, box.bottom), said }
    },
    { wholly, half: half ?? null },
  )

  expect(found.bare, `both corners of the box on bare ground: ${found.said}`).toBe(true)
  expect(found.within.sort(), `the cards wholly inside the box: ${found.said}`).toEqual([...wholly].sort())

  return { topLeft: { x: found.box.left, y: found.box.top }, bottomRight: { x: found.box.right, y: found.box.bottom } }
}

/** A press at `from` and a move to `to` in steps, with Shift held (or not); let go unless `hold`. */
async function dragOver(page: Page, from: Point, to: Point, { shift = true, hold = false } = {}): Promise<void> {
  if (shift) {
    await page.keyboard.down('Shift')
  }

  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + (to.x - from.x) / 3, from.y + (to.y - from.y) / 3, { steps: 6 })
  await page.mouse.move(to.x, to.y, { steps: 12 })

  if (!hold) {
    await page.mouse.up()

    if (shift) {
      await page.keyboard.up('Shift')
    }
  }
}

/** The box the page draws stands between the two corners in the window, within a pixel, whichever way it was dragged. */
async function boxShownBetween(page: Page, from: Point, to: Point): Promise<void> {
  const shown = (await choiceBoxOf(page).boundingBox())!
  const want = { x: Math.min(from.x, to.x), y: Math.min(from.y, to.y), width: Math.abs(to.x - from.x), height: Math.abs(to.y - from.y) }

  for (const key of ['x', 'y', 'width', 'height'] as const) {
    expect(Math.abs(shown[key] - want[key]), `the box's ${key}: ${JSON.stringify(shown)}, the corners' ${JSON.stringify(want)}`).toBeLessThanOrEqual(1)
  }
}

// A press with Shift on a card is a Shift-click, not a box: the tests of a Shift-click above fail without the `.vue-flow__node` test
// of boxPress() in GraphCanvas.vue (tried by hand: the box takes the pointer, the card's click never comes, `start chosen` stays).
test.describe('a box', () => {
  // Fails without (each tried by hand): the `emit('box', …)` of boxEnd() in GraphCanvas.vue (`route chosen` stays); the ids already
  // chosen left out in boxed() of Canvas.vue (route twice: `4 nodes chosen`); the `stopPropagation()` of boxMouse() in GraphCanvas.vue
  // (d3-zoom pans the view with the pointer, which so stands on one point of the drawing, and the box holds nothing: `route
  // chosen` stays). No text selected is a pin: the press's default selects none, tried by hand with it prevented and not.
  test('@drag Shift and a drag in steps over route and both outputs chooses them: 3 nodes chosen, and the view does not pan', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['route', 'declined', 'answered'])
    const before = await transformOf(page)

    await dragOver(page, topLeft, bottomRight)
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['route', 'declined', 'answered'])
    // Added after what was chosen, in route order: `answered` came last, and is the active card.
    await activeIs(page, 'answered')
    await expect(listboxOf(page)).toBeFocused()
    await expect(choiceBoxOf(page)).toHaveCount(0)
    expect(await transformOf(page)).toBe(before)
    expect(await page.evaluate(() => document.getSelection()?.toString() ?? ''), 'no text selected by the drag').toBe('')
  })

  // A pin of the keyboard twin: Shift+Space is Task 2's, and chooses the same three.
  test('the keyboard twin: Shift+Space over route and both outputs chooses the same three', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await listboxOf(page).focus()
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('ArrowRight')
    await activeIs(page, 'route')
    await page.keyboard.press('Space')
    await expect(saidOf(page)).toHaveText('route chosen')

    for (const id of ['declined', 'answered']) {
      await page.keyboard.press('ArrowRight')
      await activeIs(page, id)
      await page.keyboard.press('Shift+Space')
    }

    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['route', 'declined', 'answered'])
  })

  // Fails without: the cards' heights in the boxes boxEnd() gives inside() in GraphCanvas.vue (tried by hand with a height of 0:
  // `answered` is taken, `3 nodes chosen`).
  test('@drag over half a card does not take it', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await expect(saidOf(page)).toHaveText('start chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['declined'], 'answered')

    await dragOver(page, topLeft, bottomRight)
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await chosenAre(page, ['start', 'declined'])
  })

  // Fails without (each tried by hand): the box made upright in inside() of graph/choice.ts (with `box.x`, `box.y` and the box's
  // own width and height: nothing is taken, `route chosen` stays); `Math.min(props.from.x, props.to.x)` and its `y` in
  // ChoiceBox.vue (with `props.from.x` and `props.from.y`: the box is drawn right of and under the pointer).
  test('@drag dragged up and to the left is drawn between the corners and takes the same cards', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['route', 'declined', 'answered'])

    await dragOver(page, bottomRight, topLeft, { hold: true })
    await boxShownBetween(page, bottomRight, topLeft)
    await page.mouse.up()
    await page.keyboard.up('Shift')
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['route', 'declined', 'answered'])
  })

  // Fails without: `event.shiftKey` in the test of boxPress() in GraphCanvas.vue (tried by hand: every press on bare ground draws a
  // box, the view does not move).
  test('@drag without Shift a drag on bare ground pans, and the choice does not change', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await expect(saidOf(page)).toHaveText('start chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['route', 'declined', 'answered'])
    const before = await transformOf(page)

    await dragOver(page, topLeft, bottomRight, { shift: false })
    await expect.poll(() => transformOf(page)).not.toBe(before)
    await expect(saidOf(page)).toHaveText('start chosen')
    await chosenAre(page, ['start'])
  })

  // Fails without (each tried by hand): the Escape branch of walk() in GraphCanvas.vue (the box is still drawn after Escape); the
  // zoom and the view's place in `boxShown` of GraphCanvas.vue (with the drawing's own coordinates as the pane's pixels: the box
  // stands away from the corners).
  test('@drag a box is drawn between its corners, and Escape in the middle of it ends it, and the release chooses nothing', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await expect(saidOf(page)).toHaveText('start chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['route', 'declined', 'answered'])

    await dragOver(page, topLeft, bottomRight, { hold: true })
    await expect(choiceBoxOf(page)).toHaveCount(1)
    await boxShownBetween(page, topLeft, bottomRight)
    await page.keyboard.press('Escape')
    await expect(choiceBoxOf(page)).toHaveCount(0)
    await page.mouse.up()
    await page.keyboard.up('Shift')

    await expect(saidOf(page)).toHaveText('start chosen')
    await chosenAre(page, ['start'])
  })

  // A pin: the box is `aria-hidden` and holds nothing, so the drawing's listbox is read as it was.
  test('@drag axe finds nothing while the box is drawn', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    const { topLeft, bottomRight } = await boxAround(page, ['route', 'declined', 'answered'])

    await dragOver(page, topLeft, bottomRight, { hold: true })
    await expect(choiceBoxOf(page)).toHaveCount(1)
    await scan(page)
    await page.mouse.up()
    await page.keyboard.up('Shift')
    await expect(saidOf(page)).toHaveText('4 nodes chosen')
  })
})

/** Where the seeded cards of `editable` stand (DemoSeeder.php), as canvas-history.spec.ts has them. */
const SEEDED: Positions = {
  start: { x: 0, y: 80 },
  answer: { x: 320, y: 40 },
  route: { x: 640, y: 40 },
  declined: { x: 960, y: 0 },
  answered: { x: 960, y: 220 },
}

const barOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
const undoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Undo', exact: true })

/** Waits until the element has stopped moving (copied from canvas-history.spec.ts). */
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

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree (copied from canvas-history.spec.ts). */
async function settled<T>(sent: T[]): Promise<T[]> {
  let before = -1
  await expect
    .poll(
      async () => {
        const same = sent.length === before
        before = sent.length

        return same
      },
      { intervals: [300] },
    )
    .toBe(true)

  return sent
}

/**
 * Takes a card by its head and drops it `by` further, in steps. The view is fitted first, so every card is drawn whole, and
 * the card is measured once the page has said its last thing (the check's answer and the status line) and stands still.
 * With `shift`, Shift is held from the press to the release; with `hold`, the card is not let go.
 */
async function dragCard(page: Page, id: string, by: Point, { shift = false, hold = false } = {}): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
  await checkAnswered(page)
  await expect(saidOf(page)).toHaveText(/chosen\.?$/)
  await still(cardOf(page, id))
  const box = (await cardOf(page, id).boundingBox())!
  const from = { x: box.x + box.width / 2, y: box.y + 14 }

  if (shift) {
    await page.keyboard.down('Shift')
  }

  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + by.x / 2, from.y + by.y / 2, { steps: 5 })
  await page.mouse.move(from.x + by.x, from.y + by.y, { steps: 5 })

  if (hold) {
    return
  }

  await page.mouse.up()

  if (shift) {
    await page.keyboard.up('Shift')
  }
}

/**
 * A press on a card's head with Shift held, a slip of 2 px in two steps, and the release: a hand's Shift-click. The view is
 * fitted first, so the zoom is the one a graph opens at, and the card is measured once the page has said its last thing.
 */
async function shiftSlip(page: Page, id: string): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
  await checkAnswered(page)
  await expect(saidOf(page)).toHaveText(/chosen\.?$/)
  await still(cardOf(page, id))
  const box = (await cardOf(page, id).boundingBox())!
  const from = { x: box.x + box.width / 2, y: box.y + 14 }

  await page.keyboard.down('Shift')
  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + 2, from.y, { steps: 2 })
  await page.mouse.up()
  await page.keyboard.up('Shift')
}

/**
 * The move recorded, as Undo's tooltip says it: the drag is known by it, never by a card's box. The check's answer is waited
 * for first: an edit of the graph is checked 400 ms after it (graph/check.ts), and an answer with problems adds a line above
 * the drawing that pushes this bar down about 42 px. A hover before it lands on Undo, shows the tooltip, and the answer then
 * takes Undo from under the pointer, so the tooltip goes (seen in the traces of 6 failures in 50 at a CI runner's size).
 * The wait is sound through the 400 ms: the state line says "Checking…" in the same step as the edit, so the caller has only
 * to know the edit has landed (a drag's release, or what the page said of it).
 */
async function undoSays(page: Page, words: string): Promise<void> {
  await checkAnswered(page)
  await undoOf(page).hover()
  await expect(barOf(page).getByRole('tooltip')).toContainText(words)
  await page.mouse.move(0, 0)
}

/** A point of bare ground in the window: the pane, inside the drawing, away from every card, the toolbars and the small map. */
async function bareGround(page: Page): Promise<Point> {
  const found = await page.evaluate(() => {
    const frame = document.querySelector('.vue-flow')!.getBoundingClientRect()

    for (let y = frame.top + 40; y < frame.bottom - 40; y += 20) {
      for (let x = frame.left + 40; x < frame.right - 40; x += 20) {
        const there = document.elementFromPoint(x, y)

        if (there !== null && there.classList.contains('vue-flow__pane')) {
          return { x, y }
        }
      }
    }

    return null
  })

  expect(found, 'a point of bare ground').not.toBeNull()

  return found!
}

/** The shift of each card of a layout sent from where it was seeded. */
const shifts = (sent: Positions, ids: string[]) => ids.map((id) => ({ x: sent[id]!.x - SEEDED[id]!.x, y: sent[id]!.y - SEEDED[id]!.y }))

/** Chooses route, declined and answered by a click and two Shift-clicks. */
async function chooseThree(page: Page): Promise<void> {
  await clickCard(page, 'route')
  await clickCard(page, 'declined', ['Shift'])
  await clickCard(page, 'answered', ['Shift'])
  await expect(saidOf(page)).toHaveText('3 nodes chosen')
}

test.describe('a group dragged', () => {
  // Fails without: `watch([fed, cardNodes], feedBack, …)` in GraphCanvas.vue, which feeds Vue Flow's `selected` (tried by hand: the
  // card under the pointer moves with only the card chosen when the page opened, `Undo: move 2 nodes`; this and the next three
  // tests fail so).
  test('@drag three chosen, one dragged in steps, move as one entry: one layout of the stored ids, and Undo puts all three back with one more', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await dragCard(page, 'route', { x: 60, y: 90 })
    await undoSays(page, 'Undo: move 3 nodes')
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    expect(await settled(layouts)).toHaveLength(1)
    const sent = layouts[0]!

    expect(Object.keys(sent).sort()).toEqual(Object.keys(SEEDED).sort())
    const [first, ...rest] = shifts(sent, ['route', 'declined', 'answered'])

    expect(Math.abs(first!.x) + Math.abs(first!.y), 'route moved').toBeGreaterThan(20)
    expect(rest, 'declined and answered moved as far as route').toEqual([first, first])
    expect(sent.start).toEqual(SEEDED.start)
    expect(sent.answer).toEqual(SEEDED.answer)
    await scan(page)

    await undoOf(page).click()
    await expect(saidOf(page)).toHaveText('Undone: move 3 nodes.')
    expect(await settled(layouts)).toHaveLength(2)
    expect(layouts[1]).toEqual(SEEDED)
  })

  // Fails without (each tried by hand): `pressedAlone` in what fed() gives in GraphCanvas.vue (the chosen three move with it: `Undo:
  // move 4 nodes`); the `emit('select', …)` of dragStarted() there (the choice stays: `3 nodes chosen`).
  test('@drag a card outside the choice is chosen alone and moves alone', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await dragCard(page, 'answer', { x: 40, y: 120 })
    await undoSays(page, 'Undo: move answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await chosenAre(page, ['answer'])
    // The card dragged is the active one, so Shift+F10 opens its menu. Fails without: `active.value = came` in the drawing's watch
    // of `props.chosen` in GraphCanvas.vue, which the drag's choice reaches (tried by hand: `answered`, the last of the three, stays
    // active).
    await activeIs(page, 'answer')
    expect(await settled(layouts)).toHaveLength(1)
    const sent = layouts[0]!

    for (const id of ['start', 'route', 'declined', 'answered']) {
      expect(sent[id], id).toEqual(SEEDED[id])
    }

    expect(sent.answer).not.toEqual(SEEDED.answer)
  })

  // Fails without: `new Set([pressedAlone.value])` in `fed` of GraphCanvas.vue (tried by hand with an empty set, as before: while
  // it is dragged no card carries Vue Flow's `selected`, so none is raised, 0 not 1). Its keyboard twin is the list's
  // Shift-click and Tidy up, below.
  test('@drag a card outside the choice dragged alone carries Vue Flow\'s selected while it moves, so it is raised as a group is', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await dragCard(page, 'answer', { x: 40, y: 120 }, { hold: true })
    await expect(fedCards(page)).toHaveCount(1)
    await expect(cardOf(page, 'answer')).toHaveClass(/\bselected\b/)
    await page.mouse.up()
    await undoSays(page, 'Undo: move answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await expect(fedCards(page)).toHaveCount(1)
  })

  // Fails without (each tried by hand): `!adds` in cardPress() of GraphCanvas.vue (the card is pressed alone and moves alone:
  // `Undo: move answer`); `event.shiftKey || event.ctrlKey || event.metaKey` as the add of dragStarted() there (forced false:
  // `answer chosen`). Its keyboard twin is the list's Shift-click and Tidy up, below.
  test('@drag a Shift-drag of a card outside the choice adds it, and the choice moves with it as one entry', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await dragCard(page, 'answer', { x: 40, y: 120 }, { shift: true })
    await undoSays(page, 'Undo: move 4 nodes')
    await expect(saidOf(page)).toHaveText('4 nodes chosen')
    await chosenAre(page, ['route', 'declined', 'answered', 'answer'])
    expect(await settled(layouts)).toHaveLength(1)
    const [first, ...rest] = shifts(layouts[0]!, ['answer', 'route', 'declined', 'answered'])

    expect(Math.abs(first!.x) + Math.abs(first!.y), 'answer moved').toBeGreaterThan(20)
    expect(rest, 'the three chosen moved as far as answer').toEqual([first, first, first])
    expect(layouts[0]!.start).toEqual(SEEDED.start)
  })

  // Fails without: the end of a drag read from Vue Flow's changes, dragChanged() of GraphCanvas.vue (watched failing before it
  // was written: the card pressed has left the graph and says no `node-drag-stop`, so no layout is sent, and "Tidy up" no
  // longer moves the other card on the drawing).
  test('@drag two dragged by a card that an undo takes away meanwhile: the other lands where it is let go, and is drawn where the page has it from then on', async ({ page }) => {
    const layouts = await layoutsOf(page)
    const drawn = () =>
      cardOf(page, 'answered').evaluate((card) => {
        const { e: x, f: y } = new DOMMatrix(getComputedStyle(card).transform)

        return { x, y }
      })
    await opened(page)
    await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'Output', exact: true }).click()
    await expect(stateOf(page)).toHaveText('1 problem')
    await clickCard(page, 'answered', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await dragCard(page, 'output', { x: -40, y: -60 }, { hold: true })
    const held = await drawn()
    await page.keyboard.press('Control+z')
    await expect(cardOf(page, 'output')).toHaveCount(0)
    await page.mouse.up()
    await expect.poll(() => layouts.length).toBe(1)
    expect(layouts[0]!.answered).toEqual({ x: Math.round(held.x), y: Math.round(held.y) })
    expect(layouts[0]!.answered).not.toEqual(SEEDED.answered)

    await page.getByRole('button', { name: 'Tidy up', exact: true }).click()
    await expect.poll(() => layouts.length).toBe(2)
    expect(await drawn()).toEqual(layouts[1]!.answered)
  })

  test.describe('by a finger', () => {
    test.use({ hasTouch: true })

    // Fails without: the finger's drag ended in GraphCanvas.vue before the card pressed leaves the graph (watched failing before it
    // was written: Vue Flow pans the view on for good, and carries the other card with it).
    test('@drag two dragged to the edge by a card that an undo takes away meanwhile: the view stands still, and the other card is where the page has it', async ({ page }) => {
      const layouts = await layoutsOf(page)
      const placeOf = (id: string) =>
        cardOf(page, id).evaluate((card) => {
          const { e: x, f: y } = new DOMMatrix(getComputedStyle(card).transform)

          return { x, y }
        })
      await opened(page)
      await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'Output', exact: true }).click()
      await expect(stateOf(page)).toHaveText('1 problem')
      await clickCard(page, 'answered', ['Shift'])
      await expect(saidOf(page)).toHaveText('2 nodes chosen')
      await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
      await still(cardOf(page, 'output'))

      const finger = await page.context().newCDPSession(page)
      const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', at?: Point) => finger.send('Input.dispatchTouchEvent', { type, touchPoints: at === undefined ? [] : [at] })
      const card = (await cardOf(page, 'output').boundingBox())!
      const frame = (await page.locator('.vue-flow').boundingBox())!
      const from = { x: card.x + card.width / 2, y: card.y + 14 }
      const edge = { x: frame.x + frame.width - 10, y: from.y }
      await touch('touchStart', from)
      for (let step = 1; step <= 10; step += 1) {
        await touch('touchMove', { x: from.x + ((edge.x - from.x) * step) / 10, y: edge.y })
      }
      const before = await transformOf(page)
      await expect.poll(() => transformOf(page)).not.toBe(before)
      expect(await placeOf('answered')).not.toEqual(SEEDED.answered)

      await page.keyboard.press('Control+z')
      await expect(cardOf(page, 'output')).toHaveCount(0)
      await expect.poll(() => placeOf('answered')).toEqual(SEEDED.answered)
      const after = await transformOf(page)
      await touch('touchEnd')
      await page.waitForTimeout(300)
      expect(await transformOf(page)).toBe(after)
      expect(await placeOf('answered')).toEqual(SEEDED.answered)
      expect(layouts).toEqual([])
    })
  })

  // Fails without: the feedBack() that selectionChanged() of GraphCanvas.vue calls (tried by hand: Vue Flow's pane click clears
  // every card's `selected`, and the second drag carries the card under the pointer alone, `Undo: move declined`).
  test('@drag after a group drag a click on bare ground leaves the choice, the next drag still moves all three, and a click on a card chooses it alone', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)
    await dragCard(page, 'route', { x: 60, y: 90 })
    await undoSays(page, 'Undo: move 3 nodes')

    const ground = await bareGround(page)
    await page.mouse.click(ground.x, ground.y)
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['route', 'declined', 'answered'])

    await dragCard(page, 'declined', { x: 50, y: -60 })
    await undoSays(page, 'Undo: move 3 nodes')
    await undoSays(page, '2 edits can be undone')

    await clickCard(page, 'start')
    await expect(saidOf(page)).toHaveText('start chosen')
    await chosenAre(page, ['start'])
  })

  // The carry from Task 3's review: whether the click a box's release ends in reaches Vue Flow's pane. It does not here: the
  // drawing holds the pointer until the release, so the click is the listbox's (tried by hand: this test passes without the
  // feedBack() of selectionChanged() in GraphCanvas.vue, a pin of it). Fails without: `watch([fed, cardNodes], feedBack, …)` there
  // (tried by hand: `Undo: move 2 nodes`).
  test('@drag after a box is let go, a drag of a boxed card moves every boxed card as one entry', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['route', 'declined', 'answered'])

    await dragOver(page, topLeft, bottomRight)
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    await dragCard(page, 'declined', { x: 60, y: 90 })
    await undoSays(page, 'Undo: move 3 nodes')
    expect(await settled(layouts)).toHaveLength(1)
    const [first, ...rest] = shifts(layouts[0]!, ['route', 'declined', 'answered'])

    expect(rest).toEqual([first, first])
  })

  // The same carry for a box ended by Escape: Escape lets the pointer go, so the release's click is the pane's, and Vue Flow clears
  // every card's `selected`. Fails without: the feedBack() that selectionChanged() of GraphCanvas.vue calls (tried by hand: `Undo:
  // move route`).
  test('@drag after a box is ended by Escape, a drag of a chosen card moves both chosen as one entry', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['answer'])

    await dragOver(page, topLeft, bottomRight, { hold: true })
    await expect(choiceBoxOf(page)).toHaveCount(1)
    await page.keyboard.press('Escape')
    await page.mouse.up()
    await page.keyboard.up('Shift')
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await dragCard(page, 'route', { x: 60, y: 90 })
    await undoSays(page, 'Undo: move 2 nodes')
  })

  // Fails without: `pressedAlone.value = null` in connectOver() of GraphCanvas.vue (tried by hand: the press on the port of
  // `start`, a card not chosen, still holds the choice back from Vue Flow after the connection is made, and only `start`
  // carries `selected`: 1, not 2). Its keyboard twin is the port's select in the panel (slice 2's, shape.spec.ts).
  test('@drag after a port of a card outside the choice is dragged to a card, the chosen cards carry Vue Flow\'s selected again', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await expect(fedCards(page)).toHaveCount(2)

    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    await checkAnswered(page)
    await still(cardOf(page, 'declined'))
    const port = (await cardOf(page, 'start').locator('.vue-flow__handle.source[data-handleid="p0"]').boundingBox())!
    const card = (await cardOf(page, 'declined').boundingBox())!

    await page.mouse.move(port.x + port.width / 2, port.y + port.height / 2)
    await page.mouse.down()
    await page.mouse.move(card.x + card.width / 2, card.y + card.height / 2, { steps: 20 })
    await page.mouse.up()
    // The connection leaves answer, route and answered beyond the trigger's reach: the check says so, and its line of problems
    // moves the bar Undo is on. So the answer is waited for before Undo is hovered (undoSays).
    await expect(stateOf(page)).toHaveText('3 problems')
    await undoSays(page, 'Undo: connect out to declined')
    await expect(saidOf(page)).toHaveText('out now leads to declined, not answer.')
    await expect(fedCards(page)).toHaveCount(2)
    await expect(cardOf(page, 'route')).toHaveClass(/\bselected\b/)
    await expect(cardOf(page, 'declined')).toHaveClass(/\bselected\b/)
  })

  // A pin of the keyboard twin: the list's Shift-click is Task 2's and "Tidy up" slice 1's; all the cards move as one entry.
  test('the keyboard twin: the list Shift-clicks the same three, and Tidy up moves every card as one entry, the three still chosen', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await toListButton(page).click()
    await rowOf(page, 'route').click()
    await rowOf(page, 'declined').click({ modifiers: ['Shift'] })
    await rowOf(page, 'answered').click({ modifiers: ['Shift'] })
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await page.getByRole('button', { name: 'Show as a drawing' }).click()

    await page.getByRole('button', { name: 'Tidy up', exact: true }).click()
    await undoSays(page, 'Undo: tidy up')
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    expect(await settled(layouts)).toHaveLength(1)

    await undoOf(page).click()
    await expect(saidOf(page)).toHaveText('Undone: tidy up.')
    expect(await settled(layouts)).toHaveLength(2)
    expect(layouts[1]).toEqual(SEEDED)
  })
})

test.describe('a slip of the hand', () => {
  // Fails without: `:node-drag-threshold="DRAG_SLOP / viewport.zoom"` in GraphCanvas.vue (tried by hand: with Vue Flow's own
  // threshold, one unit of the drawing, the slip is a drag, and the three move: `Undo: move 3 nodes`). Its keyboard twin is
  // Shift+Space, above ('Space chooses, Shift+Space adds the active card…').
  test('@drag a Shift-click that slips 2 px on a card outside the choice adds it, and moves nothing', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await shiftSlip(page, 'answered')
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['route', 'declined', 'answered'])
    await undoSays(page, 'Nothing to undo.')
    expect(await settled(layouts)).toEqual([])
  })
})

test.describe('as one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // A pin of who reads: nothing of the box asks it (the same lines as the editor's box).
  test('@drag a box chooses several too', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await expect(saidOf(page)).toHaveText('start chosen')
    const { topLeft, bottomRight } = await boxAround(page, ['declined', 'answered'])

    await dragOver(page, topLeft, bottomRight)
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await chosenAre(page, ['start', 'declined', 'answered'])
  })

  // Fails without: the same lines as the editor's Shift-click, since nothing of choosing several asks who reads (tried by hand: the
  // click's `add` forced false gives `route chosen`; `optionOf()` with the first chosen alone leaves `route` not selected).
  test('a Shift-click chooses several too', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await expect(saidOf(page)).toHaveText('start chosen')
    await clickCard(page, 'route', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await chosenAre(page, ['start', 'route'])
    await scan(page)
  })

  // Fails without: Copy of the several branch of nodeMenu() for one who may only view (slice 4; tried by hand on this test's twin
  // in canvas-clipboard.spec.ts: the menu of several is empty, so the card is chosen alone and its own menu opens, as slice 3 had it).
  test('a right-click on a chosen card of several keeps the choice and opens 2 nodes, Copy 2 nodes', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'route', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await rightClick(page, 'route')
    await expect(menuOf(page, '2 nodes')).toBeVisible()
    await expect(menuOf(page, '2 nodes').getByRole('menuitem')).toHaveText([/^Copy 2 nodes\s*Ctrl\+C$/])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await chosenAre(page, ['start', 'route'])
    await page.keyboard.press('Escape')
    await expect(anyMenu(page)).toHaveCount(0)
  })

  // Fails without: Copy of the several branch of nodeMenu() for one who may only view, which openListMenu() asks through
  // menuIds() (reasoned: the same line as the right-click's).
  test('in the list at 375 px the ⋯ of a chosen row of several keeps the choice and opens 2 nodes, Copy 2 nodes', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await opened(page)
    await rowOf(page, 'start').click()
    await rowOf(page, 'route').click({ modifiers: ['Shift'] })
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await dotsOf(page, 'route').click()
    await expect(menuOf(page, '2 nodes')).toBeVisible()
    await expect(menuOf(page, '2 nodes').getByRole('menuitem')).toHaveText([/^Copy 2 nodes(\s*Ctrl\+C)?$/])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
    await expect(markedRows(page)).toHaveCount(2)
  })
})

test.describe('as one who may only arrange', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  // Fails without: Copy of the several branch of nodeMenu() for one who may only arrange, which openMenu() asks for Shift+F10 as
  // for a right-click (reasoned: the same line as the viewer's right-click).
  test('Shift+F10 on a chosen card of several keeps the choice and opens 2 nodes, Copy 2 nodes', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await listboxOf(page).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('Shift+Space')
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await page.keyboard.press('Shift+F10')
    await expect(menuOf(page, '2 nodes')).toBeVisible()
    await expect(menuOf(page, '2 nodes').getByRole('menuitem')).toHaveText([/^Copy 2 nodes\s*Ctrl\+C$/])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')
  })
})

const barButton = (page: Page, name: string) => barOf(page).getByRole('button', { name, exact: true })
const itemsOf = (page: Page, name: string) =>
  menuOf(page, name)
    .locator('[role="menuitem"], [role="separator"]')
    .evaluateAll((all) => all.map((one) => (one.getAttribute('role') === 'separator' ? '—' : (one.querySelector('[data-words]')?.textContent ?? '').trim())))
const itemOf = (page: Page, menu: string, words: string) => menuOf(page, menu).getByRole('menuitem', { name: words, exact: true })
/** The ids of the options chosen on the drawing, in the drawing's order. */
const chosenOptions = (page: Page) => listboxOf(page).locator('[aria-selected="true"]').evaluateAll((all) => all.map((one) => one.getAttribute('data-id')!).sort())

/** Axe's check that each name starts with the words its control shows (WCAG 2.5.3), run on its own: it is experimental, and off in `scan`. */
async function scanNames(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withRules(['label-content-name-mismatch']).analyze()

  expect(found.violations.map((violation) => violation.nodes.map((node) => node.target.join(' ')).join(', '))).toEqual([])
  expect(found.passes.map((pass) => pass.id), 'the check ran on a control named by aria-label').toContain('label-content-name-mismatch')
}

/** The first row of the list (or card of the drawing) that is left after the first of `lost`, else the last left before it. */
function afterFirstLost(before: string[], lost: string[]): string {
  const at = Math.min(...lost.map((id) => before.indexOf(id)))
  const left = (id: string) => !lost.includes(id)

  return before.slice(at + 1).find(left) ?? before.slice(0, at).reverse().find(left)!
}

test.describe('with three chosen', () => {
  // Fails without (each tried by hand): the `aria-label` of `nameOf('Delete')` in EditBar.vue (no button named `Delete 3 nodes`);
  // the count's `span` after Delete there (it shows ` Delete `); the several branch of `deleteSaid` in Canvas.vue (the tooltip
  // says `Choose a node first.`). `:count` given to EditBar by Canvas.vue is a required prop: taken out, `make ui-build` stops at
  // the type check. axe's name check (scanNames) is a pin: it ran on both buttons and passed.
  test('the bar\'s Delete and Duplicate are named Delete 3 nodes and Duplicate 3 nodes, show 3, and their tooltips say so; one chosen, Delete and Duplicate again', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    const remove = barButton(page, 'Delete 3 nodes')
    const copy = barButton(page, 'Duplicate 3 nodes')
    await expect(remove).toHaveText('Delete 3')
    await expect(copy).toHaveText('Duplicate 3')
    await expect(remove).not.toHaveAttribute('aria-disabled', 'true')
    await expect(copy).not.toHaveAttribute('aria-disabled', 'true')
    await expect(remove).toHaveAccessibleDescription(/^Delete 3 nodes/)
    await expect(copy).toHaveAccessibleDescription(/^Duplicate 3 nodes/)
    await scan(page)
    await scanNames(page)

    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Delete', 'Duplicate', 'Copy', 'Paste'])
    await expect(barButton(page, 'Delete')).toHaveAccessibleDescription(/^Delete route/)
  })

  // Fails without: `edits.chosen.value` as the ids deleteChosen() of Canvas.vue deletes (tried by hand with `selected` alone, as
  // before: nothing is deleted, `3 nodes chosen` stays). The focus kept on the button is the bar's rule for one node, a pin.
  test('Delete 3 nodes on the bar takes all three, and the focus stays on the button', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await barButton(page, 'Delete 3 nodes').click()
    await expect(saidOf(page)).toHaveText('Deleted 3 nodes and their 3 connections. Ctrl+Z brings them back.')
    await expect(cards(page)).toHaveCount(2)
    await expect(barButton(page, 'Delete')).toBeFocused()
    await expect(barButton(page, 'Delete')).toHaveAttribute('aria-disabled', 'true')
  })

  // Fails without (each tried by hand): `edits.chosen.value.length === 0` for onKey()'s `delete` in Canvas.vue (with `selected`
  // as before: `Choose a node first.`); the readers readersOfAll() of Canvas.vue gives (with none: `Deleted 3 nodes and their 3
  // connections. Ctrl+Z brings them back.`); `lost` given to afterLosses() in the drawing's watch of its order in GraphCanvas.vue
  // (with the active card alone, `declined`, as before: another card is active).
  test('Delete takes all three, said with who reads them; the drawing keeps the focus with the next card active; Undo brings them back chosen', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'answer', ['Shift'])
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'declined')

    await page.keyboard.press('Delete')
    await expect(saidOf(page)).toHaveText('Deleted 3 nodes and their 3 connections. The nodes answered and route read them. Ctrl+Z brings them back.')
    await expect(cards(page)).toHaveCount(2)
    await expect(listboxOf(page)).toBeFocused()
    // The first card left after the first lost along the route (start): route, not answered, which followed the active card.
    await activeIs(page, 'route')
    await scan(page)

    await page.keyboard.press('Control+z')
    await expect(saidOf(page)).toHaveText('Undone: delete 3 nodes.')
    await chosenAre(page, ['start', 'answer', 'declined'])
  })

  // Fails without (each tried by hand): `edits.chosen.value.length === 0` in duplicateChosen() of Canvas.vue (with `selected` as
  // before: `Choose a node first.`); the chosen group's box as placeAdded()'s `chosen` in groupPlace() of Canvas.vue (with null,
  // the group goes to the middle of the view, clear of the cards but left of the group: `route-2` at 416 px, not past 1320).
  test('Ctrl+D duplicates them right of the group, clear of every card: said, the copies chosen, Undo takes them out, and no layout is sent', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await page.keyboard.press('Control+d')
    await expect(saidOf(page)).toHaveText('Duplicated 3 nodes as route-2, declined-2 and answered-2.')
    await expect(cards(page)).toHaveCount(8)
    expect(await chosenOptions(page)).toEqual(['answered-2', 'declined-2', 'route-2'])
    await expect(listboxOf(page)).toBeFocused()
    await checkAnswered(page)
    await still(cardOf(page, 'answered-2'))

    const boxes = await page.evaluate(() =>
      Object.fromEntries(
        [...document.querySelectorAll('.vue-flow__node[role="option"]')].map((card) => {
          const r = card.getBoundingClientRect()

          return [card.getAttribute('data-id')!, { left: r.left, top: r.top, right: r.right, bottom: r.bottom }]
        }),
      ),
    )
    const copies = ['route-2', 'declined-2', 'answered-2']
    const groupRight = Math.max(...['route', 'declined', 'answered'].map((id) => boxes[id]!.right))

    for (const copy of copies) {
      expect(boxes[copy]!.left, `${copy} right of the group`).toBeGreaterThan(groupRight)

      for (const [id, other] of Object.entries(boxes)) {
        const mine = boxes[copy]!
        const apart = id === copy || mine.right <= other.left || other.right <= mine.left || mine.bottom <= other.top || other.bottom <= mine.top

        expect(apart, `${copy} clear of ${id}`).toBe(true)
      }
    }

    await page.keyboard.press('Control+z')
    await expect(saidOf(page)).toHaveText('Undone: duplicate 3 nodes.')
    await expect(cards(page)).toHaveCount(5)
    await chosenAre(page, ['route', 'declined', 'answered'])
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without: `revealGroup(copies)` in duplicateNodes() of Canvas.vue (tried by hand with `reveal(copy)`, the last copy alone, as
  // before: the drawing, 452 px wide, centres `answered-2`, and `route-2`, 320 px left of it, stands past the drawing's left edge).
  test('at 1024 px Ctrl+D of a group wider than the drawing brings every copy wholly into view', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 1024, height: 800 })
    await opened(page)
    // By keyboard: at 100% the drawing shows the flow's start, and route and both outputs lie beyond its right edge.
    await listboxOf(page).focus()
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('ArrowRight')
    await activeIs(page, 'route')
    await page.keyboard.press('Space')

    for (const id of ['declined', 'answered']) {
      await page.keyboard.press('ArrowRight')
      await activeIs(page, id)
      await page.keyboard.press('Shift+Space')
    }

    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await page.keyboard.press('Control+d')
    await expect(saidOf(page)).toHaveText('Duplicated 3 nodes as route-2, declined-2 and answered-2.')
    await checkAnswered(page)
    await still(cardOf(page, 'route-2'))

    const frame = (await page.locator('.vue-flow').boundingBox())!

    for (const copy of ['route-2', 'declined-2', 'answered-2']) {
      const box = (await cardOf(page, copy).boundingBox())!

      expect(box.x, `${copy}'s left inside the drawing`).toBeGreaterThanOrEqual(frame.x - 1)
      expect(box.x + box.width, `${copy}'s right inside the drawing`).toBeLessThanOrEqual(frame.x + frame.width + 1)
      expect(box.y, `${copy}'s top inside the drawing`).toBeGreaterThanOrEqual(frame.y - 1)
      expect(box.y + box.height, `${copy}'s bottom inside the drawing`).toBeLessThanOrEqual(frame.y + frame.height + 1)
    }
  })

  // Fails without: the RENAME_ONE branch of renameChosen() in Canvas.vue (tried by hand with CHOOSE_FIRST alone: `Choose a node
  // first.`).
  test('F2 says Rename one node at a time, and the choice and the focus stay', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await page.keyboard.press('F2')
    await expect(saidOf(page)).toHaveText('Rename one node at a time.')
    await expect(listboxOf(page)).toBeFocused()
    await chosenAre(page, ['route', 'declined', 'answered'])
  })

  // Fails without: `edits.disconnectAll(was.ids)` in nodeAction() of Canvas.vue (tried by hand with `[was.id]`: `Disconnected
  // declined: 1 connection.`); the kept choice in menuIds() of Canvas.vue (the card's id alone as `ids`: no menu `3 nodes`);
  // `menuName({ nodes: menu.ids.length })` for a menu of several (named `Node declined`: no menu `3 nodes`).
  test('a right-click on one opens 3 nodes with its five items, axe passes, and Disconnect all takes their connections as one edit', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await rightClick(page, 'declined')
    await expect(menuOf(page, '3 nodes')).toBeVisible()
    expect(await itemsOf(page, '3 nodes')).toEqual(['Copy 3 nodes', 'Paste', 'Duplicate 3 nodes', '—', 'Disconnect all 3 nodes', 'Delete 3 nodes'])
    await expect(itemOf(page, '3 nodes', 'Copy 3 nodes')).toBeFocused()
    await scan(page)

    await itemOf(page, '3 nodes', 'Disconnect all 3 nodes').click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Disconnected 3 nodes: 3 connections.')
    await expect(listboxOf(page)).toBeFocused()
    await chosenAre(page, ['route', 'declined', 'answered'])
    await expect(page.locator('.vue-flow__edge')).toHaveCount(1)
    await undoSays(page, 'Undo: disconnect all of 3 nodes')
  })

  // Fails without (each tried by hand): `was.ids` given to deleteChosen() by nodeAction() of Canvas.vue (with `[was.id]`: `Deleted
  // declined and its connection.`); `lost` given to afterLosses() in the drawing's watch of its order in GraphCanvas.vue (with the
  // right-clicked card alone: another card is active).
  test('the menu\'s Delete 3 nodes takes all three, and the drawing has the focus with the card after the first lost active', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'answer', ['Shift'])
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    await rightClick(page, 'declined')
    await itemOf(page, '3 nodes', 'Delete 3 nodes').click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText(/^Deleted 3 nodes and their 3 connections\./)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'route')
  })

  // Fails without: `duplicateNodes(was.ids, 'menu')` in nodeAction() of Canvas.vue (tried by hand with `[was.id]`: `Duplicated route
  // as route-2.`). The trigger left out and its sentence are Task 1's duplicatedGroup() and duplicatedWords().
  test('the menu\'s Duplicate 3 nodes on a group with start duplicates the other two, chosen, and says start was not duplicated', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'answer', ['Shift'])
    await clickCard(page, 'route', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await expect(barButton(page, 'Duplicate 3 nodes')).not.toHaveAttribute('aria-disabled', 'true')

    await rightClick(page, 'route')
    await itemOf(page, '3 nodes', 'Duplicate 3 nodes').click()
    await expect(saidOf(page)).toHaveText('Duplicated 2 nodes as answer-2 and route-2. start was not duplicated: a graph has one trigger.')
    await expect(cards(page)).toHaveCount(7)
    expect(await chosenOptions(page)).toEqual(['answer-2', 'route-2'])
    await expect(listboxOf(page)).toBeFocused()
    expect(await settled(layouts)).toEqual([])
  })

  // A pin of Task 2's request: Shift+F10 asks the same openMenu() as a right-click, which keeps a choice of several (Task 2's
  // right-click test holds the line that fails).
  test('Shift+F10 on a chosen card opens 3 nodes, and Escape gives the focus back with the choice kept', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)
    await activeIs(page, 'answered')

    await page.keyboard.press('Shift+F10')
    await expect(menuOf(page, '3 nodes')).toBeVisible()
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await page.keyboard.press('Escape')
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(listboxOf(page)).toBeFocused()
    await chosenAre(page, ['route', 'declined', 'answered'])
  })

  // Fails without (each tried by hand): `menuIds(id)` in openListMenu() of Canvas.vue (with the row chosen alone, as before: no
  // menu `3 nodes`); `was.ids` given to deleteChosen() by nodeAction() (with `[was.id]`: `Deleted declined and its connection.`);
  // `lost` given to afterLosses() for the row in deleteChosen() of Canvas.vue (with the last of them alone, `declined`: the row
  // `answer` is not focused).
  test('in the list at 375 px the ⋯ of a chosen row opens 3 nodes, axe passes, and its Delete puts the focus on the row after the first lost', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await opened(page)
    await rowOf(page, 'start').click()
    await rowOf(page, 'route').click({ modifiers: ['Shift'] })
    await rowOf(page, 'declined').click({ modifiers: ['Shift'] })
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    const before = await page.locator('[data-row]').evaluateAll((rows) => rows.map((row) => (row as HTMLElement).dataset.row!))

    await dotsOf(page, 'declined').evaluate((element) => element.scrollIntoView({ block: 'start' }))
    await dotsOf(page, 'declined').click()
    await expect(menuOf(page, '3 nodes')).toBeVisible()
    await expect(dotsOf(page, 'declined')).toHaveAttribute('aria-expanded', 'true')
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await expect(markedRows(page)).toHaveCount(3)
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0)
    await scan(page)

    await itemOf(page, '3 nodes', 'Delete 3 nodes').click()
    await expect(saidOf(page)).toHaveText(/^Deleted 3 nodes and their 4 connections\./)
    await expect(page.locator('[data-row]')).toHaveCount(2)
    await expect(page.locator(`[data-row="${afterFirstLost(before, ['start', 'route', 'declined'])}"]`)).toBeFocused()
  })
})

/** The panel for several (E4): the aside the page draws while two or more nodes are chosen. */
const severalOf = (page: Page) => page.getByRole('complementary', { name: 'Chosen nodes', exact: true })
const severalLines = (page: Page) => severalOf(page).getByRole('list').getByRole('button')
const HINT = 'Shift-click a node to add it or take it out.'
const SETTINGS = 'Settings show when one node is chosen.'

test.describe('the panel for several', () => {
  // Fails without (each tried by hand): the `v-else-if="chosenNodes.length > 1"` branch in Canvas.vue (the panel is `Nothing
  // chosen`: no aside named Chosen nodes); `chosenNodes` in the choice's order (with the drawing's order, `answered` comes before
  // `declined`); `spareWords(count)` and the two buttons of `reader === 'edit'` in ChosenNodes.vue (the hint or the buttons are
  // gone). axe over the panel is a pin.
  test('three chosen: its heading, three lines in the choice\'s order, Duplicate 3 nodes, Copy 3 nodes, the hint, the settings line and Delete 3 nodes', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    const panel = severalOf(page)
    await expect(panel).toBeVisible()
    await expect(panel.getByRole('heading', { name: '3 nodes chosen', level: 2 })).toBeVisible()
    await expect(severalLines(page)).toHaveText([/^route\s/, /^declined\s/, /^answered\s/])
    await expect(panel.getByRole('button')).toHaveText([/^route\s/, /^declined\s/, /^answered\s/, 'Duplicate 3 nodes', 'Copy 3 nodes', 'Delete 3 nodes'])
    await expect(panel.getByText(`Drag any of the three to move them together. ${HINT}`, { exact: true })).toBeVisible()
    await expect(panel.getByText(SETTINGS, { exact: true })).toBeVisible()
    await scan(page)
  })

  // Fails without: `emit('choose', node.id)` on a line in ChosenNodes.vue, and `@choose="choose"` in Canvas.vue (tried by hand with
  // the handler taken out: the panel stays the panel for three).
  test('a line chooses that node alone, shows its panel, and the focus goes to its heading', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await severalLines(page).nth(1).click()
    await expect(saidOf(page)).toHaveText('declined chosen')
    await chosenAre(page, ['declined'])
    await expect(severalOf(page)).toHaveCount(0)
    await expect(panelOf(page).getByRole('heading', { name: 'declined', level: 2 })).toBeFocused()
  })

  // Fails without: `@delete="deleteChosen('panel')"` in Canvas.vue (tried by hand with the handler taken out: the three stay).
  test('its Delete 3 nodes takes all three and the drawing has the focus, the card after the first lost active', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'answer', ['Shift'])
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    await severalOf(page).getByRole('button', { name: 'Delete 3 nodes', exact: true }).click()
    await expect(saidOf(page)).toHaveText(/^Deleted 3 nodes and their 3 connections\./)
    await expect(cards(page)).toHaveCount(2)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'route')
    await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen' })).toBeVisible()
  })

  // Fails without: `@duplicate="duplicateNodes(edits.chosen.value, 'bar')"` in Canvas.vue (tried by hand with the handler taken
  // out: still five cards).
  test('its Duplicate 3 nodes copies all three and chooses the copies, and Undo takes them out', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await severalOf(page).getByRole('button', { name: 'Duplicate 3 nodes', exact: true }).click()
    await expect(saidOf(page)).toHaveText(/^Duplicated 3 nodes as /)
    await expect(cards(page)).toHaveCount(8)
    expect(await chosenOptions(page)).toHaveLength(3)
    await expect(severalOf(page).getByRole('heading', { name: '3 nodes chosen' })).toBeVisible()
    expect(await settled(layouts)).toEqual([])

    await barButton(page, 'Undo').click()
    await expect(cards(page)).toHaveCount(5)
  })

  // Fails without: `panel.value?.focus()` in duplicateFromPanel() of Canvas.vue (tried by hand with it taken out: the button that
  // had the focus is gone with the panel for several, and the focus is on the page's body).
  test('its Duplicate with the trigger among the chosen leaves one copy chosen, and the focus is on that node\'s panel heading', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('2 nodes chosen')

    await severalOf(page).getByRole('button', { name: 'Duplicate 2 nodes', exact: true }).click()
    await expect(saidOf(page)).toHaveText(/start was not duplicated/)
    await expect(severalOf(page)).toHaveCount(0)
    await expect(panelOf(page).getByRole('heading', { name: 'answer-2', level: 2 })).toBeFocused()
  })

  // A pin of the panel's fit: `min-w-0` on the aside and `break-all` on an id in ChosenNodes.vue would keep a long id from
  // pushing it sideways, but `editable` has none long, so no line is taken out for this one.
  test('at 375 px it fits with nothing sideways, and axe passes', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await opened(page)
    await rowOf(page, 'start').click()
    await rowOf(page, 'route').click({ modifiers: ['Shift'] })
    await rowOf(page, 'declined').click({ modifiers: ['Shift'] })
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    await expect(severalOf(page)).toBeVisible()
    await expect(severalOf(page).getByRole('button', { name: 'Delete 3 nodes', exact: true })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('the panel for several, as one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: `v-if="reader === 'edit'"` on Duplicate and Delete in ChosenNodes.vue (a viewer would have both), and `v-if="drags"`
  // on the drag sentence (a viewer would be told to drag).
  test('it has the lines and the hint without the drag sentence, and no other button than Copy 3 nodes', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'route', ['Shift'])
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    const panel = severalOf(page)
    await expect(panel.getByRole('heading', { name: '3 nodes chosen', level: 2 })).toBeVisible()
    await expect(panel.getByRole('button')).toHaveText([/^start\s/, /^route\s/, /^answer\s/, 'Copy 3 nodes'])
    await expect(panel.getByText(HINT, { exact: true })).toBeVisible()
    await expect(panel.getByText(/Drag any of/)).toHaveCount(0)
    await expect(panel.getByText(SETTINGS, { exact: true })).toBeVisible()
    await scan(page)
  })
})

test.describe('the panel for several, as one who may only arrange', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  // Fails without: `props.reader !== 'view'` for the drag sentence in ChosenNodes.vue (tried by hand with `=== 'edit'`: an
  // arranger has no drag sentence).
  test('it has the drag sentence and the lines, and no other button than Copy 3 nodes', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await clickCard(page, 'route', ['Shift'])
    await clickCard(page, 'answer', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')

    const panel = severalOf(page)
    await expect(panel.getByRole('button')).toHaveText([/^start\s/, /^route\s/, /^answer\s/, 'Copy 3 nodes'])
    await expect(panel.getByText(`Drag any of the three to move them together. ${HINT}`, { exact: true })).toBeVisible()
    await scan(page)
  })
})
