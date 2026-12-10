import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// A node's menu on the drawing (a right-click, Shift+F10 and the Menu key), its five actions, Duplicate on the edit bar
// and the keys F2 and Ctrl+D, against the demo's seeded flow `editable` (workbench/database/seeders/DemoSeeder.php):
// `start` leads to `answer`, which leads to `route`, whose `declined` port leads to `declined` and whose `else` port to
// `answered`. The design's examples name a node `decide`; `editable` has none, so `route` (a condition with two ports
// and three connections) stands in for it, and `answer` for a card walked to by the keyboard. Then the canvas's menu, from
// a right-click on bare ground or on a connection, with its search "Add a node here", and the panel with nothing chosen.
//
// Nothing here stores anything: no version is saved, and every `PUT …/layout` is fulfilled with a made answer and its
// body kept (`layoutsOf`, copied from canvas-history.spec.ts).
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PATH = '/plexus/flows/editable/versions/1'

test.use({ viewport: { width: 1920, height: 1080 } })

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const graphOf = (page: Page) => page.getByRole('region', { name: 'The graph' })
const barOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
const saidOf = (page: Page) => graphOf(page).getByRole('status', { name: 'Edits', exact: true })
const undoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Undo', exact: true })
const redoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Redo', exact: true })
const deleteOf = (page: Page) => barOf(page).getByRole('button', { name: 'Delete', exact: true })
const duplicateOf = (page: Page) => barOf(page).getByRole('button', { name: 'Duplicate', exact: true })
const panelOf = (page: Page) => page.getByRole('complementary')
const cards = (page: Page) => page.locator('.vue-flow__node[role="option"]')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const idField = (page: Page) => panelOf(page).getByLabel('Id', { exact: true })
const instructions = (page: Page) => panelOf(page).getByLabel('Instructions', { exact: true })
const leadsTo = (page: Page, port: string) => panelOf(page).getByLabel(`${port} leads to`, { exact: true })
const listboxOf = (page: Page) => page.getByRole('listbox', { name: 'The drawing' })
const menuOf = (page: Page, name: string) => page.getByRole('menu', { name, exact: true })
const anyMenu = (page: Page) => page.getByRole('menu')
const itemOf = (page: Page, menu: string, words: string) => menuOf(page, menu).getByRole('menuitem', { name: words, exact: true })
const headingOf = (page: Page, id: string) => panelOf(page).getByRole('heading', { name: id, level: 2 })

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

const stateOf = (page: Page) => graphOf(page).getByRole('status', { name: "The graph's state", exact: true })

/**
 * The check has answered the last edit (copied from canvas-several.spec.ts): its line says something, and not "Checking…".
 * An edit and "Checking…" are one step (graph/check.ts), so once the page has said the edit, this waits for the answer,
 * which can grow what lies above the bar and move Undo from under a pointer at rest. Undo is hovered after it.
 */
async function checkAnswered(page: Page): Promise<void> {
  await expect(stateOf(page)).toHaveText(/\S/)
  await expect(stateOf(page)).not.toHaveText(/Checking/)
}

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree. */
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
 * The page opened, and it knows who reads it. Until the registry has come, Canvas.vue's `editing` is false and one who may
 * edit is read as one who may only arrange: a node's menu opened then is an arranger's, without Duplicate, and closes when
 * the registry comes (the flake of 'Duplicate copies route as route-2' under load). So for one who may edit this waits
 * until the list of node types holds its types; one who may not edit has no list, and waits for nothing.
 */
async function opened(page: Page, path = PATH): Promise<void> {
  await page.goto(path)
  await expect(cards(page).first().or(page.getByRole('button', { name: /^start /, exact: false }))).toBeVisible()
  await expect(saidOf(page)).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)
}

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

/** The listbox names the card as its active option: its `aria-activedescendant` is the id the card's wrapper has. */
async function activeIs(page: Page, id: string): Promise<void> {
  const want = await cardOf(page, id).getAttribute('id')

  expect(want, `the card ${id} has an id`).toBeTruthy()
  await expect(listboxOf(page)).toHaveAttribute('aria-activedescendant', want!)
}

/** A right-click on the card's id text. */
async function rightClick(page: Page, id: string): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ button: 'right' })
}

/**
 * Whether the last `contextmenu` the window heard had its default prevented: a listener of the test's own on `window`,
 * in the bubble phase, after every listener of the page. Null before one is heard.
 */
async function watchContextMenu(page: Page): Promise<() => Promise<boolean | null>> {
  await page.evaluate(() => {
    const seen = window as unknown as { contextPrevented: boolean | null }
    seen.contextPrevented = null
    window.addEventListener('contextmenu', (event) => {
      seen.contextPrevented = event.defaultPrevented
    })
  })

  return () => page.evaluate(() => (window as unknown as { contextPrevented: boolean | null }).contextPrevented)
}

/** The box of the element lies wholly inside the viewport. */
async function insideViewport(page: Page, element: Locator): Promise<void> {
  const box = (await element.boundingBox())!
  const view = page.viewportSize()!

  expect(box.x).toBeGreaterThanOrEqual(0)
  expect(box.y).toBeGreaterThanOrEqual(0)
  expect(box.x + box.width).toBeLessThanOrEqual(view.width)
  expect(box.y + box.height).toBeLessThanOrEqual(view.height)
}

/** The words of the option a port's select shows. */
const shownChoice = (select: Locator) => select.evaluate((element) => (element as HTMLSelectElement).selectedOptions[0]?.textContent?.trim() ?? '')

test.describe('a right-click on route', () => {
  test('opens the menu Node route and it works as a menu does: its items, its focus, its keys, what it opens and what closes it', async ({ page }) => {
    await opened(page)

    // Fails without: `@node-context-menu` of GraphCanvas.vue, its preventDefault, or the ContextMenu of Canvas.vue (tried: with the
    // emit taken out of the handler, the menu is not found).
    await test.step('opens the menu Node route: its items in order, the focus on Open settings, route chosen, inside the viewport, the browser\'s menu not shown', async () => {
      const prevented = await watchContextMenu(page)

      await rightClick(page, 'route')
      const menu = menuOf(page, 'Node route')
      await expect(menu).toBeVisible()
      await expect(menu).toHaveAttribute('aria-orientation', 'vertical')
      const parts = await menu.locator('[role="menuitem"], [role="separator"]').evaluateAll((all) =>
        all.map((one) => (one.getAttribute('role') === 'separator' ? '—' : (one.querySelector('[data-words]')?.textContent ?? '').trim())),
      )
      expect(parts).toEqual(['Open settings', 'Rename', '—', 'Copy', 'Paste', 'Duplicate', '—', 'Disconnect all', 'Delete'])
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()
      await expect(saidOf(page)).toHaveText('route chosen')
      await expect(headingOf(page, 'route')).toBeVisible()
      await insideViewport(page, menu)
      expect(await prevented()).toBe(true)

      // The key beside an item is for the eye, said by aria-keyshortcuts and not in its name.
      await expect(itemOf(page, 'Node route', 'Rename')).toHaveAttribute('aria-keyshortcuts', 'F2')
      await expect(itemOf(page, 'Node route', 'Duplicate')).toHaveAttribute('aria-keyshortcuts', 'Control+D')
      await expect(itemOf(page, 'Node route', 'Delete')).toHaveAttribute('aria-keyshortcuts', 'Delete')
      await scan(page)
    })

    // Fails without: the item's `focus:outline-2` in ContextMenu.vue (the item focused after a right-click is not :focus-visible, so it
    // was drawn by its tint alone, the hovered item's look).
    await test.step('the focused item is ringed, and an item under the pointer only tinted', async () => {
      await rightClick(page, 'route')
      const focused = itemOf(page, 'Node route', 'Open settings')
      const hovered = itemOf(page, 'Node route', 'Rename')
      await expect(focused).toBeFocused()

      await hovered.hover()
      const look = (item: Locator) => item.evaluate((element) => ({ outline: getComputedStyle(element).outlineStyle, tint: getComputedStyle(element).backgroundColor }))
      const [ringed, tinted] = [await look(focused), await look(hovered)]

      expect(ringed.outline).toBe('solid')
      expect(tinted.outline).toBe('none')
      expect(tinted.tint).not.toBe(ringed.tint)
      await expect(focused).toBeFocused()
    })

    // Fails without: keepFocus() on the box's mousedown in ContextMenu.vue (the press drops the focus to the body, and the menu then
    // hears no key).
    await test.step('a press on a separator or on the menu\'s padding keeps the focus in the menu, which still hears its keys', async () => {
      await rightClick(page, 'route')
      const menu = menuOf(page, 'Node route')
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()

      await menu.getByRole('separator').first().click()
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()
      const box = (await menu.locator('xpath=..').boundingBox())!
      await page.mouse.click(box.x + box.width / 2, box.y + 2)
      await expect(menu).toBeVisible()
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()

      await page.keyboard.press('ArrowDown')
      await expect(itemOf(page, 'Node route', 'Rename')).toBeFocused()
      await page.keyboard.press('Escape')
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
    })

    // A pin of where the menu stands: it is teleported to the body, outside the graph's column, whose keys are never heard there
    // (the menu does not take Delete itself, and `keyTargetOf`'s `[role="menu"]` is a second fence).
    await test.step('Delete pressed inside the menu deletes nothing', async () => {
      await rightClick(page, 'route')
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()

      await page.keyboard.press('Delete')
      await expect(cards(page)).toHaveCount(5)
      await expect(saidOf(page)).toHaveText('route chosen')
    })

    // Fails without: `choose(id)` for the action `open` in Canvas.vue (reasoned, not tried by hand).
    await test.step('Open settings puts the focus on the panel\'s heading', async () => {
      await rightClick(page, 'route')
      await itemOf(page, 'Node route', 'Open settings').click()

      await expect(anyMenu(page)).toHaveCount(0)
      await expect(headingOf(page, 'route')).toBeFocused()
    })

    // Fails without: the `select()` of the id field after `panel.focusId()` in Canvas.vue (tried: the field is focused with nothing selected).
    await test.step('Rename puts the focus in the field Id with its whole text selected', async () => {
      await rightClick(page, 'route')
      await itemOf(page, 'Node route', 'Rename').click()

      await expect(anyMenu(page)).toHaveCount(0)
      await expect(idField(page)).toBeFocused()
      await expect(idField(page)).toHaveValue('route')
      expect(await idField(page).evaluate((field) => [(field as HTMLInputElement).selectionStart, (field as HTMLInputElement).selectionEnd])).toEqual([0, 'route'.length])
    })

    // Fails without: the `wheel` listener of ContextMenu.vue (the menu stays where it was placed while the cards zoom away from it).
    await test.step('a wheel over the drawing, which zooms it, closes the menu and gives the focus back to the drawing with route active', async () => {
      await rightClick(page, 'route')
      await expect(menuOf(page, 'Node route')).toBeVisible()
      const point = await emptyPoint(page, 16)

      await page.mouse.move(point.x, point.y)
      await page.mouse.wheel(0, -200)
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
      await activeIs(page, 'route')
    })

    // Fails without: the `pointerdown` outside listener of ContextMenu.vue (reasoned, not tried by hand).
    await test.step('a press outside closes it and leaves the focus where the press put it', async () => {
      await rightClick(page, 'route')
      await expect(menuOf(page, 'Node route')).toBeVisible()

      await page.getByLabel('Version', { exact: true }).click()
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(page.getByLabel('Version', { exact: true })).toBeFocused()
    })

    // Fails without: the `resize` listener of ContextMenu.vue.
    await test.step('a resize of the window closes the menu and gives the focus back to the drawing', async () => {
      await rightClick(page, 'route')
      await expect(menuOf(page, 'Node route')).toBeVisible()

      await page.setViewportSize({ width: 1600, height: 900 })
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
    })
  })

  // Fails without: `focusDrawing()` after a duplicate from the menu in duplicateNode() of Canvas.vue (tried by hand: the listbox is not
  // focused once the menu has gone), or `edits.duplicate` there (reasoned, not tried by hand).
  test('Duplicate copies route as route-2: said, chosen and active on the drawing, undone and redone, and no layout sent', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await rightClick(page, 'route')
    await itemOf(page, 'Node route', 'Duplicate').click()

    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Duplicated route as route-2.')
    await expect(cardOf(page, 'route-2')).toBeVisible()
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'route-2')
    await expect(headingOf(page, 'route-2')).toBeVisible()

    await checkAnswered(page)
    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText('Undo: duplicate route')
    await undoOf(page).click()
    await expect(cardOf(page, 'route-2')).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Undone: duplicate route.')
    await redoOf(page).click()
    await expect(cardOf(page, 'route-2')).toBeVisible()
    await expect(saidOf(page)).toHaveText('Redone: duplicate route.')

    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()
    await expect(page.locator('button[data-row="route-2"]')).toBeVisible()
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without: `edits.disconnectAll` for the action `disconnect` in Canvas.vue (reasoned, not tried by hand).
  test('Disconnect all takes its three connections, every choice says nowhere, and Undo brings them back', async ({ page }) => {
    await opened(page)
    await rightClick(page, 'route')
    await itemOf(page, 'Node route', 'Disconnect all').click()

    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Disconnected route: 3 connections.')
    expect(await shownChoice(leadsTo(page, 'declined'))).toBe('nowhere')
    expect(await shownChoice(leadsTo(page, 'else'))).toBe('nowhere')

    await undoOf(page).click()
    await expect(saidOf(page)).toHaveText('Undone: disconnect all of route.')
    await expect(leadsTo(page, 'declined')).toHaveValue('declined')
    await expect(leadsTo(page, 'else')).toHaveValue('answered')
  })

  // Fails without: `deleteChosen('menu')` taking the focus as `'panel'` does in Canvas.vue (tried by hand with `'bar'`: the focus is lost).
  test('Delete takes route, and the drawing has the focus with the next card active', async ({ page }) => {
    await opened(page)
    await rightClick(page, 'route')
    await itemOf(page, 'Node route', 'Delete').click()

    await expect(anyMenu(page)).toHaveCount(0)
    await expect(cardOf(page, 'route')).toHaveCount(0)
    // Fails without: the no-readers clause of deletedWords() in editWords.ts (tried by hand with a clause said for no readers: the sentence has a part more).
    await expect(saidOf(page)).toHaveText('Deleted route and its 3 connections. Ctrl+Z brings it back.')
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'declined')
  })

  // Fails without: the watch of the version's id in Canvas.vue that closes the menu (the page stays the same Canvas.vue, and a node
  // whose id the other version also has keeps its menu).
  test('a menu open when another version is opened, going back, is closed', async ({ page }) => {
    // `revised` is opened read-only for the store: it is imported unplaced, so the page asks to save its layout, and every such
    // `PUT …/layout` is answered here by a made answer, never stored (arranger.spec.ts relies on its version 2 never placed).
    await layoutsOf(page)
    const ids =() => cards(page).evaluateAll((all) => all.map((card) => (card as HTMLElement).dataset.id!))
    const heading = page.getByRole('heading', { level: 1 })

    await opened(page, '/plexus/flows/revised/versions/2')
    const later = await ids()
    await page.getByLabel('Version', { exact: true }).selectOption('1')
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    await expect(heading).toContainText('version 1')
    await expect(saidOf(page)).toHaveText(/ chosen$/)
    const shared = (await ids()).find((id) => later.includes(id))
    expect(shared, 'a node both versions have').toBeDefined()

    await rightClick(page, shared!)
    await expect(menuOf(page, `Node ${shared}`)).toBeVisible()
    await page.goBack()
    await expect(heading).toContainText('version 2')
    await expect(cardOf(page, shared!)).toBeVisible()
    await expect(anyMenu(page)).toHaveCount(0)
  })
})

test.describe('by keyboard', () => {
  /** Tab from the first stop of the graph's column until the drawing has the focus. */
  async function tabIn(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Show the nodes as a list' }).focus()

    for (let step = 0; step < 8 && !(await listboxOf(page).evaluate((list) => list === document.activeElement)); step++) {
      await page.keyboard.press('Tab')
    }

    await expect(listboxOf(page)).toBeFocused()
  }

  // Fails without: the Shift+F10 and ContextMenu branch of walk() in GraphCanvas.vue (tried: no menu opens).
  test('Shift+F10 opens the active card\'s menu under it; the arrows walk; Escape gives the focus back to the drawing with the same card active', async ({ page }) => {
    await opened(page)
    await tabIn(page)
    await page.keyboard.press('ArrowRight')
    await activeIs(page, 'answer')

    await page.keyboard.press('Shift+F10')
    const menu = menuOf(page, 'Node answer')
    await expect(menu).toBeVisible()
    await expect(itemOf(page, 'Node answer', 'Open settings')).toBeFocused()
    // Under the card: the menu's top is at or below the card's bottom, unless moved up to stay inside the window.
    const card = (await cardOf(page, 'answer').boundingBox())!
    const box = (await menu.boundingBox())!
    expect(box.y).toBeGreaterThanOrEqual(card.y + card.height - 1)
    await scan(page)

    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('ArrowDown')
    await expect(itemOf(page, 'Node answer', 'Copy')).toBeFocused()
    await page.keyboard.press('End')
    await expect(itemOf(page, 'Node answer', 'Delete')).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(itemOf(page, 'Node answer', 'Open settings')).toBeFocused()

    // Fails without: giveBack() in closeMenu() of Canvas.vue (tried: the listbox is not focused once the menu has gone).
    await page.keyboard.press('Escape')
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'answer')
    await expect(cards(page)).toHaveCount(5)
  })

  // Fails without: `reveal(id)` before the card is measured in walk() of GraphCanvas.vue (the card's corner lies outside the drawing,
  // and the menu stands clamped at the window's edge, away from the card).
  test('Shift+F10 on an active card the view was zoomed away from brings it into view and opens its menu under it', async ({ page }) => {
    await opened(page)
    await tabIn(page)
    await page.keyboard.press('ArrowRight')
    await activeIs(page, 'answer')
    const frame = (await page.locator('.vue-flow').boundingBox())!
    const shown = async () => {
      const card = (await cardOf(page, 'answer').boundingBox())!

      return card.x >= frame.x && card.y >= frame.y && card.x + card.width <= frame.x + frame.width && card.y + card.height <= frame.y + frame.height
    }

    // Zoomed in at the drawing's far right, the card leaves the view; the focus stays on the drawing.
    await page.mouse.move(frame.x + frame.width - 40, frame.y + frame.height / 2)

    for (let step = 0; step < 10 && (await shown()); step++) {
      await page.mouse.wheel(0, -400)
      await expect(zoomShown(page)).toBeVisible()
    }

    expect(await shown(), 'the card has left the view').toBe(false)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'answer')

    await page.keyboard.press('Shift+F10')
    const menu = menuOf(page, 'Node answer')
    await expect(menu).toBeVisible()
    expect(await shown(), 'the card is in view').toBe(true)
    const card = (await cardOf(page, 'answer').boundingBox())!
    const box = (await menu.boundingBox())!
    expect(box.y).toBeGreaterThanOrEqual(card.y + card.height - 1)
    expect(box.y).toBeLessThanOrEqual(card.y + card.height + 8)
    expect(Math.abs(box.x - card.x)).toBeLessThanOrEqual(8)
  })

  // Fails without: giveBack() in closeMenu() of Canvas.vue (tried: the listbox is not focused), or the `tab` close of ContextMenu.vue
  // with its preventDefault (reasoned, not tried by hand).
  test('Tab closes the menu and gives the focus back to the drawing', async ({ page }) => {
    await opened(page)
    await tabIn(page)
    await page.keyboard.press('Shift+F10')
    await expect(menuOf(page, 'Node start')).toBeVisible()

    await page.keyboard.press('Tab')
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(listboxOf(page)).toBeFocused()
  })

  // Fails without: the letter search of ContextMenu.vue's keydown (tried, with every letter left alone: `d` leaves the focus on Open
  // settings), or its guard of Ctrl, Meta and Alt (reasoned: Ctrl+R would move to Rename).
  test('the Menu key opens it too; d goes to Duplicate and Enter duplicates', async ({ page }) => {
    await opened(page)
    await tabIn(page)
    await page.keyboard.press('ArrowRight')
    await activeIs(page, 'answer')

    await page.keyboard.press('ContextMenu')
    await expect(menuOf(page, 'Node answer')).toBeVisible()
    await page.keyboard.press('d')
    await expect(itemOf(page, 'Node answer', 'Duplicate')).toBeFocused()
    // The letter search is not run with Ctrl held.
    await page.keyboard.press('Control+r')
    await expect(itemOf(page, 'Node answer', 'Duplicate')).toBeFocused()

    await page.keyboard.press('Enter')
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Duplicated answer as answer-2.')
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'answer-2')
  })
})

test.describe('the keys', () => {
  // Fails without: the `rename` branch of onKey() in Canvas.vue (tried: F2 leaves the focus on the drawing).
  test('F2 on the drawing with route chosen puts the focus in the field Id, its text selected; with nothing chosen it says Choose a node first', async ({ page }) => {
    await opened(page)
    await cardOf(page, 'route').click()
    await expect(listboxOf(page)).toBeFocused()

    await page.keyboard.press('F2')
    await expect(idField(page)).toBeFocused()
    expect(await idField(page).evaluate((field) => [(field as HTMLInputElement).selectionStart, (field as HTMLInputElement).selectionEnd])).toEqual([0, 'route'.length])

    await deleteOf(page).click()
    await expect(headingOf(page, 'Nothing chosen')).toBeVisible()
    await listboxOf(page).focus()
    await page.keyboard.press('F2')
    await expect(saidOf(page)).toHaveText('Choose a node first.')
  })

  // Fails without: event.preventDefault() in onKey() of Canvas.vue for Ctrl+D (tried: the key reached the document unprevented), or its
  // `duplicate` branch (reasoned, not tried by hand).
  test('Ctrl+D duplicates the chosen node and the browser keeps no default for it', async ({ page }) => {
    await opened(page)
    await cardOf(page, 'route').click()
    await expect(listboxOf(page)).toBeFocused()
    await page.evaluate(() => {
      const seen = window as unknown as { dPrevented: boolean | null }
      seen.dPrevented = null
      document.addEventListener('keydown', (event) => {
        if (event.key === 'd' && event.ctrlKey) {
          seen.dPrevented = event.defaultPrevented
        }
      })
    })

    await page.keyboard.press('Control+d')
    await expect(saidOf(page)).toHaveText('Duplicated route as route-2.')
    expect(await page.evaluate(() => (window as unknown as { dPrevented: boolean | null }).dPrevented)).toBe(true)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'route-2')
  })

  // A pin: the id field and the instructions lie in the panel, outside the graph's column, where its keys are not heard at all.
  // keys.test.ts holds the guard for a field inside the column.
  test('F2, Ctrl+D and Delete typed in the field Id and in the instructions change nothing of the graph', async ({ page }) => {
    await opened(page)
    await cardOf(page, 'answer').click()
    await expect(headingOf(page, 'answer')).toBeVisible()

    for (const field of [idField(page), instructions(page)]) {
      for (const key of ['F2', 'Control+d', 'Delete']) {
        await field.focus()
        await page.keyboard.press(key)
        await expect(cards(page)).toHaveCount(5)
        await expect(saidOf(page)).toHaveText('answer chosen')
      }
    }
  })
})

// Fails without: `reason: node.trigger ? …` in menus.ts and the inert pick of ContextMenu.vue (tried by hand: with the pick's
// guard taken out, a choice of the item closes the menu).
test('Duplicate on start, a trigger, is inert with its reason, and choosing it does nothing', async ({ page }) => {
  await opened(page)
  await rightClick(page, 'start')
  const item = itemOf(page, 'Node start', 'Duplicate')
  await expect(item).toHaveAttribute('aria-disabled', 'true')
  await expect(item).toHaveAccessibleDescription('start was not duplicated: a graph has one trigger.')
  await scan(page)

  // Inert, it is no enabled element for Playwright: the click is forced.
  await item.click({ force: true })
  await expect(menuOf(page, 'Node start')).toBeVisible()
  await item.focus()
  await page.keyboard.press('Enter')
  await expect(menuOf(page, 'Node start')).toBeVisible()
  await expect(cards(page)).toHaveCount(5)
  await expect(saidOf(page)).toHaveText('start chosen')

  // On the bar too.
  await page.keyboard.press('Escape')
  await expect(duplicateOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(duplicateOf(page)).toHaveAccessibleDescription('start was not duplicated: a graph has one trigger.')
})

for (const [who, headers] of [
  ['view', VIEWER],
  ['arrange', ARRANGER],
] as const) {
  test.describe(`as one who may only ${who}`, () => {
    test.use({ extraHTTPHeaders: headers })

    // Fails without: the reader passed to nodeMenu() from Canvas.vue (tried: with `'edit'` given, every item is drawn).
    test('the menu holds Open settings and Copy, and Open settings opens the panel', async ({ page }) => {
      await opened(page)
      await rightClick(page, 'route')
      const menu = menuOf(page, 'Node route')
      await expect(menu).toBeVisible()
      await expect(menu.getByRole('menuitem')).toHaveText(['Open settings', /^Copy\s*Ctrl\+C$/])
      await expect(menu.getByRole('separator')).toHaveCount(1)
      await scan(page)

      await page.keyboard.press('Enter')
      await expect(headingOf(page, 'route')).toBeFocused()
    })
  })
}

// Fails without: the `canvas` guard or `byId.has` of the node's handler in GraphCanvas.vue (reasoned: this right-click lands on
// no card of the drawing, so this is a pin that nothing outside the drawing is taken).
test('a right-click on the panel or on the bar opens no menu of ours and leaves the browser\'s', async ({ page }) => {
  await opened(page)
  const prevented = await watchContextMenu(page)

  await headingOf(page, 'start').click({ button: 'right' })
  expect(await prevented()).toBe(false)
  await expect(anyMenu(page)).toHaveCount(0)

  // Undo is inert with nothing done: the click is forced.
  await undoOf(page).click({ button: 'right', force: true })
  expect(await prevented()).toBe(false)
  await expect(anyMenu(page)).toHaveCount(0)
})

test.describe('Duplicate on the bar', () => {
  // Fails without: `@duplicate` of EditBar in Canvas.vue (reasoned, not tried by hand).
  test('with route chosen it duplicates, the focus kept on the button; with nothing chosen it is inert and says Choose a node first', async ({ page }) => {
    await opened(page)
    await cardOf(page, 'route').click()
    await expect(duplicateOf(page)).toHaveAttribute('aria-keyshortcuts', 'Control+D')
    await expect(duplicateOf(page)).toHaveAccessibleDescription(/^Duplicate route/)

    await duplicateOf(page).click()
    await expect(saidOf(page)).toHaveText('Duplicated route as route-2.')
    await expect(cardOf(page, 'route-2')).toBeVisible()
    await expect(duplicateOf(page)).toBeFocused()
    await scan(page)

    await deleteOf(page).click()
    await expect(headingOf(page, 'Nothing chosen')).toBeVisible()
    await expect(duplicateOf(page)).toHaveAttribute('aria-disabled', 'true')
    await expect(duplicateOf(page)).toHaveAccessibleDescription('Choose a node first.')
    await duplicateOf(page).click({ force: true })
    await expect(cards(page)).toHaveCount(5)
  })

  // Fails without: the `duplicates` flag of EditBar.vue given `editing` (reasoned, not tried by hand).
  test.describe('as one who may only arrange', () => {
    test.use({ extraHTTPHeaders: ARRANGER })

    test('there is no Duplicate', async ({ page }) => {
      await opened(page)
      await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Copy'])
    })
  })
})

for (const width of [375, 1280]) {
  // Fails without, at 375 px: menuPlace() in ContextMenu.vue (tried: the menu stands at the pointer and runs past the window's
  // right). At 1280 px a pin: the card nearest the bottom right leaves the menu room at the pointer.
  test(`at ${width} px a right-click on the card nearest the drawing's bottom right puts the menu inside the viewport, and nothing scrolls sideways`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 })
    await opened(page)
    const toDrawing = page.getByRole('button', { name: 'Show as a drawing' })

    if (await toDrawing.isVisible()) {
      await toDrawing.click()
    }

    await expect(cards(page)).toHaveCount(5)
    const frame = (await page.locator('.vue-flow').boundingBox())!
    const view = page.viewportSize()!
    // The drawing's bottom right as the window shows it, and the id text of each card wholly inside both.
    const right = Math.min(frame.x + frame.width, view.width)
    const bottom = Math.min(frame.y + frame.height, view.height)
    let nearest: { id: string; x: number; y: number } | null = null

    for (const id of ['start', 'answer', 'route', 'declined', 'answered']) {
      const text = (await cardOf(page, id).getByText(id, { exact: true }).boundingBox())!

      if (text.x >= frame.x && text.y >= frame.y && text.x + text.width <= right && text.y + text.height <= bottom) {
        const at = { id, x: text.x + text.width / 2, y: text.y + text.height / 2 }

        if (nearest === null || right - at.x + (bottom - at.y) < right - nearest.x + (bottom - nearest.y)) {
          nearest = at
        }
      }
    }

    expect(nearest, 'a card whose id is shown').not.toBeNull()
    await page.mouse.click(nearest!.x, nearest!.y, { button: 'right' })
    const menu = menuOf(page, `Node ${nearest!.id}`)
    await expect(menu).toBeVisible()
    await insideViewport(page, menu)
    const box = (await menu.boundingBox())!
    expect(box.x).toBeGreaterThanOrEqual(8)
    expect(box.x + box.width).toBeLessThanOrEqual(view.width - 8)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
}

// A pin: Vue Flow's own pan filter takes no right button (`buttonAllowed` with `panOnDrag` true), and no line of ours is needed.
test('@drag a right-click held and moved on the bare ground starts no pan', async ({ page }) => {
  await opened(page)
  const viewport = page.locator('.vue-flow__viewport')
  const frame = (await page.locator('.vue-flow').boundingBox())!
  const before = await viewport.getAttribute('style')
  const at = { x: frame.x + 12, y: frame.y + frame.height - 130 }

  await page.mouse.move(at.x, at.y)
  await page.mouse.down({ button: 'right' })
  await page.mouse.move(at.x + 120, at.y - 60, { steps: 6 })
  await page.mouse.up({ button: 'right' })

  expect(await viewport.getAttribute('style')).toBe(before)
  await expect(menuOf(page, 'Node start')).toHaveCount(0)
})

// Fails without: the `canvas` guard of nodeMenu() in GraphCanvas.vue (tried: the map's right-click is default-prevented).
test('the map of the versions page, right-clicked, shows no menu of ours and keeps the browser\'s', async ({ page }) => {
  await page.goto('/plexus/flows/sketch/versions')
  const node = page.locator('.plexus-map .vue-flow__node').first()
  await expect(node).toBeVisible()
  const prevented = await watchContextMenu(page)

  await node.click({ button: 'right', force: true })
  expect(await prevented()).toBe(false)
  await expect(anyMenu(page)).toHaveCount(0)
})

/** The list of nodes: shown at once on a narrow screen, by the button "Show as a list" on a wide one. */
async function listShown(page: Page): Promise<void> {
  const toList = page.getByRole('button', { name: 'Show as a list' })

  if (await toList.isVisible()) {
    await toList.click()
  }

  await expect(page.getByRole('button', { name: 'Show as a drawing' })).toBeVisible()
}

const dots = (page: Page, id: string) => page.getByRole('button', { name: `Actions for ${id}`, exact: true })
const rowOf = (page: Page, id: string) => page.locator(`button[data-row="${id}"]`)

// The ⋯ of each row of the list (E6): the menu stands under its row, roomy, at every width. `route` stands for the design's `decide`.
test.describe('the list\'s ⋯', () => {
  test.describe('at 375 px', () => {
    test.use({ viewport: { width: 375, height: 800 } })

    // Fails without: the button of NodeList.vue named `Actions for <id>`, 44 px square (`h-11 w-11` of its class); and `:roomy` of the menu in Canvas.vue for the items' height and the missing keys (tried).
    test('every row has Actions for <id>, 44 px or more; pressing it on route opens Node route under the row, roomy, inside the viewport, and axe passes', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)

      for (const id of ['start', 'answer', 'route', 'declined', 'answered']) {
        const box = (await dots(page, id).boundingBox())!

        expect(box.width, `${id} wide`).toBeGreaterThanOrEqual(44)
        expect(box.height, `${id} high`).toBeGreaterThanOrEqual(44)
      }

      await expect(dots(page, 'route')).toHaveAttribute('aria-expanded', 'false')
      // The row at the top of the window, so there is room below it: near the bottom edge menuPlace lifts the menu over the row.
      await dots(page, 'route').evaluate((element) => element.scrollIntoView({ block: 'start' }))
      await dots(page, 'route').click()
      const menu = menuOf(page, 'Node route')
      await expect(menu).toBeVisible()
      await expect(dots(page, 'route')).toHaveAttribute('aria-expanded', 'true')
      await expect(rowOf(page, 'route')).toHaveAttribute('aria-pressed', 'true')
      await insideViewport(page, menu)
      const under = (await menu.boundingBox())!
      const button = (await dots(page, 'route').boundingBox())!
      expect(under.y).toBeGreaterThanOrEqual(button.y + button.height - 1)
      expect(await sideways(page)).toBeLessThanOrEqual(0)

      for (const item of await menu.getByRole('menuitem').all()) {
        expect((await item.boundingBox())!.height).toBeGreaterThanOrEqual(44)
      }

      await expect(page.locator('kbd:visible')).toHaveCount(0)
      await scan(page)
    })

    // Fails without: `from.opener?.focus()` in Canvas.vue's giveBack().
    test('Escape brings the focus back to Actions for route, closed again', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      await dots(page, 'route').click()
      await expect(menuOf(page, 'Node route')).toBeVisible()
      await page.keyboard.press('Escape')
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(dots(page, 'route')).toBeFocused()
      await expect(dots(page, 'route')).toHaveAttribute('aria-expanded', 'false')
    })

    // Fails without: `from.opener?.focus()` in Canvas.vue's giveBack() (tried: the focus falls to the body), or the `tab` close of
    // ContextMenu.vue with its preventDefault (reasoned, not tried by hand: Tab would walk on from the menu's item).
    test('Tab closes the menu and gives the focus back to Actions for route', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      await dots(page, 'route').click()
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()

      await page.keyboard.press('Tab')
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(dots(page, 'route')).toBeFocused()
      await expect(dots(page, 'route')).toHaveAttribute('aria-expanded', 'false')
    })

    // Fails without: the `toggle` of the ⋯ in ContextMenu.vue's outside() (the press closes the menu and the click opens it again), or
    // the branch of openListMenu() in Canvas.vue that closes the menu its own ⋯ opened (the click opens it anew).
    test('a second press on Actions for route closes its menu, the focus on the button', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      await dots(page, 'route').click()
      await expect(menuOf(page, 'Node route')).toBeVisible()

      await dots(page, 'route').click()
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(dots(page, 'route')).toHaveAttribute('aria-expanded', 'false')
      await expect(dots(page, 'route')).toBeFocused()

      // Another row's ⋯ is outside: its press closes this menu and its click opens its own.
      await dots(page, 'route').click()
      await dots(page, 'answer').click()
      await expect(menuOf(page, 'Node answer')).toBeVisible()
      await expect(menuOf(page, 'Node route')).toHaveCount(0)
    })

    // Fails without: the PageUp and PageDown branch of boxKeydown() in ContextMenu.vue (the page scrolls under the menu, which stays).
    test('PageDown typed in the menu closes it, gives the focus back to Actions for route, and scrolls the page', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      await dots(page, 'route').evaluate((element) => element.scrollIntoView({ block: 'start' }))
      await dots(page, 'route').click()
      await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()
      const before = await page.evaluate(() => window.scrollY)

      await page.keyboard.press('PageDown')
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(dots(page, 'route')).toBeFocused()
      await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(before)
    })

    // Fails without: `duplicateNode(was.id, 'menu')` in nodeAction() of Canvas.vue; and for the focus, `rows.value?.focusRow(copy)`
    // in duplicateNode() of Canvas.vue (the focus would fall to the body when the menu goes).
    test('Duplicate from the ⋯ puts route-2 in the list, and the focus on its row', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      await dots(page, 'route').click()
      await itemOf(page, 'Node route', 'Duplicate').click()
      await expect(rowOf(page, 'route-2')).toBeVisible()
      await expect(rowOf(page, 'route-2')).toBeFocused()
      // The column's keys act from there: Ctrl+Z takes the copy back.
      await page.keyboard.press('Control+z')
      await expect(rowOf(page, 'route-2')).toHaveCount(0)
    })

    // Fails without: `rows.value.focusRow(afterLoss(before, id, now))` in deleteChosen() of Canvas.vue.
    test('Delete from the ⋯ puts the focus on the row that followed', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      const order = await page.locator('[data-row]').evaluateAll((rows) => rows.map((row) => (row as HTMLElement).dataset.row!))
      const next = order[order.indexOf('route') + 1]!
      await dots(page, 'route').click()
      await itemOf(page, 'Node route', 'Delete').click()
      await expect(rowOf(page, 'route')).toHaveCount(0)
      await expect(rowOf(page, next)).toBeFocused()
    })

    // Fails without: `rows.value.focusRow(afterLoss(before, id, now))` in deleteChosen() of Canvas.vue (the focus would sit on the list, not on a row).
    test('Delete of the last row from its ⋯ puts the focus on the row before it', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      await listShown(page)
      const order = await page.locator('[data-row]').evaluateAll((rows) => rows.map((row) => (row as HTMLElement).dataset.row!))
      const last = order[order.length - 1]!
      const before = order[order.length - 2]!
      // The last row at the top of the window, so there is room below it for its menu, as for route's above (near the bottom edge
      // menuPlace lifts the menu over the row).
      await dots(page, last).evaluate((element) => element.scrollIntoView({ block: 'start' }))
      await dots(page, last).click()
      await itemOf(page, `Node ${last}`, 'Delete').click()
      await expect(rowOf(page, last)).toHaveCount(0)
      await expect(rowOf(page, before)).toBeFocused()
    })
  })

  // Fails without: `menus` given to NodeList in Canvas.vue (then no row has a ⋯).
  test('at 1280 px with Show as a list the ⋯ is there too', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 })
    await layoutsOf(page)
    await opened(page)
    await listShown(page)
    await dots(page, 'route').click()
    await expect(menuOf(page, 'Node route')).toBeVisible()
    await expect(dots(page, 'route')).toHaveAttribute('aria-expanded', 'true')
    await scan(page)
  })

  test.describe('as the viewer', () => {
    test.use({ extraHTTPHeaders: VIEWER, viewport: { width: 375, height: 800 } })

    // Fails without: `menus` given to NodeList in Canvas.vue (tried). The items themselves are nodeMenu's for `view`, covered there; this is a pin for the list.
    test('the ⋯ opens Open settings and Copy, and axe passes', async ({ page }) => {
      await opened(page)
      await listShown(page)
      await dots(page, 'route').click()
      await expect(menuOf(page, 'Node route').getByRole('menuitem')).toHaveText(['Open settings', /^Copy(\s*Ctrl\+C)?$/])
      await scan(page)
    })
  })
})

// The canvas's menu (E2): a right-click on bare ground or on a connection. For one who may edit it holds the search "Add a
// node here", a combobox controlling the listbox of the types it finds, then the menu Canvas with Fit to view and Tidy up.
const searchOf = (page: Page) => page.getByRole('combobox', { name: 'Add a node here', exact: true })
const foundOf = (page: Page) => page.getByRole('listbox', { name: 'Node types found', exact: true })
const viewToolOf = (page: Page, name: string) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name, exact: true })
const zoomShown = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: /%, zoom to 100%$/ })
const zoomWords = async (page: Page) => (await zoomShown(page).getAttribute('aria-label')) ?? ''

/**
 * A point of the drawing, in the window, where a right-click lands on bare ground: inside the drawing's box, on nothing
 * but the pane itself (no card, toolbar or button), and so far from every card's box (0.65 of the widest card drawn
 * sideways, the tallest card's height up and down) that a card added with its middle at the point is clear of the others
 * by the gap placeAdded keeps (half a card's width and 32 px sideways), and is not moved; and so far from the drawing's
 * edges that such a card is wholly shown, so the view is not moved to reveal it. Read once the view is still: after the
 * status line says the choice the version opened with. `near`: one smaller margin, in pixels, for a right-click that adds
 * nothing.
 */
async function emptyPoint(page: Page, near?: number): Promise<{ x: number; y: number }> {
  await expect(saidOf(page)).toHaveText(/ chosen$/)
  const point = await page.evaluate((given) => {
    const frame = document.querySelector('.vue-flow')!.getBoundingClientRect()
    const boxes = [...document.querySelectorAll('.vue-flow__node')].map((card) => card.getBoundingClientRect())
    const wide = given ?? 0.65 * Math.max(...boxes.map((box) => box.width))
    const tall = given ?? Math.max(...boxes.map((box) => box.height))

    for (let y = frame.top + tall; y < frame.bottom - tall; y += 8) {
      for (let x = frame.left + wide; x < frame.right - wide; x += 8) {
        if (boxes.some((box) => x > box.left - wide && x < box.right + wide && y > box.top - tall && y < box.bottom + tall)) {
          continue
        }

        const there = document.elementFromPoint(x, y)

        if (there !== null && there.closest('.vue-flow') !== null && there.closest('.vue-flow__node, .vue-flow__edge, [role="toolbar"], button') === null) {
          return { x, y }
        }
      }
    }

    return null
  }, near ?? null)

  expect(point, 'an empty point of the drawing').not.toBeNull()

  return point!
}

/** The middle of the line drawn for the connection from `from` to `to`, in the window, where a right-click lands on it. */
async function connectionPoint(page: Page, from: string, to: string): Promise<{ x: number; y: number }> {
  const point = await page.evaluate((label) => {
    const path = document.querySelector<SVGPathElement>(`.vue-flow__edge[aria-label="${label}"] path.vue-flow__edge-path`)

    if (path === null) {
      return null
    }

    const middle = path.getPointAtLength(path.getTotalLength() / 2)
    const matrix = path.getScreenCTM()!

    return { x: middle.x * matrix.a + middle.y * matrix.c + matrix.e, y: middle.x * matrix.b + middle.y * matrix.d + matrix.f }
  }, `Edge from ${from} to ${to}`)

  expect(point, `the connection from ${from} to ${to}`).not.toBeNull()

  return point!
}

/** Opens the canvas's menu at an empty point of the drawing, and gives the point. */
async function groundMenu(page: Page, near?: number): Promise<{ x: number; y: number }> {
  const point = await emptyPoint(page, near)
  await page.mouse.click(point.x, point.y, { button: 'right' })
  await expect(menuOf(page, 'Canvas')).toBeVisible()

  return point
}

test.describe('the canvas\'s menu', () => {
  test('a right-click on bare ground opens the canvas\'s menu and it works as a menu does: its search, its keys, its wheel and its way out', async ({ page }) => {
    await opened(page)

    // Fails without: the `kind === 'canvas'` branch of openMenu() in Canvas.vue, or its CanvasMenu (tried: no menu Canvas is found).
    await test.step('a right-click on bare ground opens it: the field Add a node here focused, the types found, Fit to view and Tidy up, and axe passes', async () => {
      const prevented = await watchContextMenu(page)
      await groundMenu(page)
      expect(await prevented()).toBe(true)

      const search = searchOf(page)
      await expect(search).toBeFocused()
      await expect(search).toHaveAttribute('type', 'search')
      await expect(search).toHaveAttribute('placeholder', 'Search node types')
      await expect(search).toHaveAttribute('aria-expanded', 'true')
      await expect(search).toHaveAttribute('aria-autocomplete', 'list')
      await expect(search).toHaveAttribute('aria-controls', (await foundOf(page).getAttribute('id'))!)
      await expect(foundOf(page).getByRole('option').first()).toBeVisible()
      // The first type found is the active one.
      await expect(search).toHaveAttribute('aria-activedescendant', (await foundOf(page).getByRole('option').first().getAttribute('id'))!)
      await expect(foundOf(page).getByRole('option').first()).toHaveAttribute('aria-selected', 'true')

      // Paste stands first since slice 4, inert with nothing copied (canvas-clipboard.spec.ts tests it).
      await expect(menuOf(page, 'Canvas').getByRole('menuitem')).toHaveText([/^Paste\s*Nothing is copied yet\.\s*Ctrl\+V$/, 'Fit to view', 'Tidy up'])
      await insideViewport(page, menuOf(page, 'Canvas'))
      await scan(page)
    })

    // Fails without: the active option's ring (`outline-2 … outline-ink` while `searching`) in CanvasMenu.vue (the active type was drawn
    // by its tint alone, as the type under the pointer is); and `searching` (then Fit to view and the active type are both ringed).
    await test.step('the active type is ringed while the search has the focus, a type under the pointer only tinted; on Fit to view only it is ringed', async () => {
      await groundMenu(page)
      const options = foundOf(page).getByRole('option')
      const look = (element: Locator) => element.evaluate((one) => ({ outline: getComputedStyle(one).outlineStyle, tint: getComputedStyle(one).backgroundColor }))
      await expect(options.first()).toHaveAttribute('aria-selected', 'true')

      await options.nth(1).hover()
      const [active, under] = [await look(options.first()), await look(options.nth(1))]
      expect(active.outline).toBe('solid')
      expect(under.outline).toBe('none')
      expect(under.tint).not.toBe(active.tint)
      await expect(searchOf(page)).toBeFocused()

      await page.keyboard.press('Tab')
      await expect(itemOf(page, 'Canvas', 'Fit to view')).toBeFocused()
      expect((await look(itemOf(page, 'Canvas', 'Fit to view'))).outline).toBe('solid')
      expect((await look(options.first())).outline).toBe('none')
    })

    // Fails without: the field's exception in browserMenu() of ContextMenu.vue (then the search's right-click is default-prevented and
    // Paste is not offered). The menu's own right-click is still prevented.
    await test.step('a right-click on the search keeps the browser\'s menu, with Paste; on an item it is not shown', async () => {
      await groundMenu(page)
      const prevented = await watchContextMenu(page)

      await searchOf(page).click({ button: 'right' })
      expect(await prevented()).toBe(false)
      await expect(menuOf(page, 'Canvas')).toBeVisible()

      await itemOf(page, 'Canvas', 'Fit to view').click({ button: 'right' })
      expect(await prevented()).toBe(true)
      await expect(menuOf(page, 'Canvas')).toBeVisible()
    })

    // Fails without: the walk of the field's keydown in CanvasMenu.vue (tried: ArrowDown leaves the first type active); the Tab of a field
    // before the menu in ContextMenu.vue (tried: Fit to view is not focused); the Shift+Tab of its first item (tried: the menu closes).
    // The Escape is a pin of the `canvas` branch of giveBack() in Canvas.vue (tried: it still passes, since the right-click's press has
    // already put the focus on the drawing, which is the opener given back).
    await test.step('the arrows walk the types and wrap; Tab reaches Fit to view, Shift+Tab comes back; Escape gives the focus to the drawing', async () => {
      await groundMenu(page)
      const search = searchOf(page)
      const options = foundOf(page).getByRole('option')
      const count = await options.count()
      const idOf = async (index: number) => (await options.nth(index).getAttribute('id'))!

      expect(count).toBeGreaterThan(1)
      await expect(search).toHaveAttribute('aria-activedescendant', await idOf(0))
      await page.keyboard.press('ArrowDown')
      await expect(search).toHaveAttribute('aria-activedescendant', await idOf(1))
      await expect(options.nth(1)).toHaveAttribute('aria-selected', 'true')
      await expect(options.nth(0)).toHaveAttribute('aria-selected', 'false')
      await page.keyboard.press('ArrowUp')
      await page.keyboard.press('ArrowUp')
      await expect(search).toHaveAttribute('aria-activedescendant', await idOf(count - 1))
      await page.keyboard.press('ArrowDown')
      await expect(search).toHaveAttribute('aria-activedescendant', await idOf(0))
      await expect(search).toBeFocused()
      // The options are not in the Tab order.
      for (const tabindex of await options.evaluateAll((all) => all.map((one) => one.getAttribute('tabindex')))) {
        expect(tabindex === null || Number(tabindex) < 0).toBe(true)
      }

      await page.keyboard.press('Tab')
      await expect(itemOf(page, 'Canvas', 'Fit to view')).toBeFocused()
      await page.keyboard.press('Shift+Tab')
      await expect(search).toBeFocused()

      await page.keyboard.press('Escape')
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
      await expect(cards(page)).toHaveCount(5)
    })

    // A pin: the menu is teleported to the body, outside the graph's column, where its keys are not heard at all.
    await test.step('Delete, F2, Ctrl+D and Ctrl+Z typed in the search change nothing of the graph', async () => {
      await groundMenu(page)
      await expect(saidOf(page)).toHaveText('start chosen')

      for (const key of ['Delete', 'F2', 'Control+d', 'Control+z']) {
        await searchOf(page).focus()
        await page.keyboard.press(key)
        await expect(cards(page)).toHaveCount(5)
        await expect(saidOf(page)).toHaveText('start chosen')
        await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
      }
    })

    // Fails without: the status of CanvasMenu.vue (tried: no status says so).
    // The scan is a pin (it passed at once): an empty listbox under an expanded combobox, where axe judges `aria-required-children`.
    await test.step('with nothing found the list is empty and a status says No type is named so., and axe passes', async () => {
      await groundMenu(page)

      await searchOf(page).fill('nothing-is-named-so')
      await expect(foundOf(page).getByRole('option')).toHaveCount(0)
      await expect(menuOf(page, 'Canvas').locator('xpath=..').getByRole('status')).toHaveText('No type is named so.')
      await expect(searchOf(page)).not.toHaveAttribute('aria-activedescendant')
      await scan(page)
      await page.keyboard.press('Enter')
      await expect(cards(page)).toHaveCount(5)
      await expect(menuOf(page, 'Canvas')).toBeVisible()
    })

    // Fails without: the `beyond()` of moved() in ContextMenu.vue (then a wheel over the types' own list closes the menu too).
    await test.step('a wheel over the types found scrolls them and leaves the menu open; a wheel over the drawing closes it', async () => {
      const point = await groundMenu(page)
      const found = (await foundOf(page).boundingBox())!

      await page.mouse.move(found.x + found.width / 2, found.y + found.height / 2)
      await page.mouse.wheel(0, 120)
      await expect.poll(() => foundOf(page).evaluate((list) => list.scrollTop)).toBeGreaterThan(0)
      await expect(menuOf(page, 'Canvas')).toBeVisible()
      await expect(searchOf(page)).toBeFocused()

      await page.mouse.move(point.x, point.y)
      await page.mouse.wheel(0, -200)
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
    })

    // Fails without: the Shift+Tab of a field before the menu in ContextMenu.vue, which closes it (tried: the menu stays open).
    await test.step('Shift+Tab from the search closes the menu, as Tab from an item does, and the drawing has the focus', async () => {
      await groundMenu(page)
      await expect(searchOf(page)).toBeFocused()

      await page.keyboard.press('Shift+Tab')
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
    })
  })

  // Fails without: `edits.add(type, placeAdded(…, point))` of addAt() in Canvas.vue (tried: with the drawing's middle given for the
  // point, the card is not under it), or the field's Enter in CanvasMenu.vue (tried: nothing is added).
  test('typing agent shows Agent; ArrowDown and Enter add it where the canvas was right-clicked, chosen, said and undoable', async ({ page }) => {
    await opened(page)
    const point = await groundMenu(page)

    await searchOf(page).fill('agent')
    await expect(foundOf(page).getByRole('option', { name: 'Agent', exact: true })).toBeVisible()
    await expect(foundOf(page).getByRole('option', { name: 'Agent', exact: true })).toHaveAccessibleDescription('Answers a message')
    // Agent alone is found, so ArrowDown wraps back to it.
    await expect(foundOf(page).getByRole('option')).toHaveCount(1)
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')

    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText(/^agent\S* chosen$/)
    const id = ((await saidOf(page).textContent()) ?? '').replace(/ chosen$/, '')
    await expect(cardOf(page, id)).toBeVisible()
    await expect(headingOf(page, id)).toBeFocused()

    // The card's middle at the point, moved down until clear: the point was clear, so its box holds it, or lies below it
    // within one card's height.
    const box = (await cardOf(page, id).boundingBox())!
    const holds = point.x >= box.x && point.x <= box.x + box.width && point.y >= box.y && point.y <= box.y + box.height
    const below = point.x >= box.x && point.x <= box.x + box.width && box.y > point.y && box.y - point.y <= box.height
    expect(holds || below, `the card ${JSON.stringify(box)} lies under the point ${JSON.stringify(point)}`).toBe(true)
    // The point was clear, so the card's middle is at it sideways, within the rounding of its corner to whole pixels.
    expect(Math.abs(box.x + box.width / 2 - point.x), `the card's middle ${box.x + box.width / 2} at the point ${point.x}`).toBeLessThanOrEqual(2)

    await checkAnswered(page)
    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText(`Undo: add node ${id}`)
  })

  // Fails without: the option's `@click` in CanvasMenu.vue (tried: nothing is added).
  test('a click on a type found adds it', async ({ page }) => {
    await opened(page)
    await groundMenu(page)

    await searchOf(page).fill('agent')
    await foundOf(page).getByRole('option', { name: 'Agent', exact: true }).click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText(/^agent\S* chosen$/)
  })

  for (const height of [560, 480]) {
    // Fails without: the `max-h-[calc(100dvh-16px)]` of the box in ContextMenu.vue (tried: the menu, some 550 px tall, runs past the
    // window's bottom), or the `min-h-0` of the box's slot in ContextMenu.vue (the slot keeps its height and the box scrolls Fit to
    // view away).
    test(`in a window ${height} px tall the whole menu stands inside it, the types' list scrolling, and Fit to view and Tidy up can be pressed`, async ({ page }) => {
      await page.setViewportSize({ width: 1280, height })
      await opened(page)
      await groundMenu(page, 16)
      const view = page.viewportSize()!
      const box = (await menuOf(page, 'Canvas').locator('xpath=..').boundingBox())!

      expect(box.y).toBeGreaterThanOrEqual(8)
      expect(box.y + box.height).toBeLessThanOrEqual(view.height - 8)
      await expect(searchOf(page)).toBeFocused()
      await insideViewport(page, searchOf(page))
      await insideViewport(page, itemOf(page, 'Canvas', 'Fit to view'))
      await insideViewport(page, itemOf(page, 'Canvas', 'Tidy up'))
      // The list gave way: shorter than its eight types, it scrolls.
      expect(await foundOf(page).evaluate((list) => [list.clientHeight < 400, list.scrollHeight > list.clientHeight])).toEqual([true, true])
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await scan(page)

      await itemOf(page, 'Canvas', 'Fit to view').click()
      await expect(anyMenu(page)).toHaveCount(0)
      await expect(listboxOf(page)).toBeFocused()
    })
  }

  // Fails without: `drawing.value?.fit()` for the action `fit` in Canvas.vue (tried: the zoom stays where it was).
  test('Fit to view fits as the toolbar\'s button does, and the focus goes to the drawing', async ({ page }) => {
    await opened(page)
    await expect(saidOf(page)).toHaveText(/ chosen$/)
    const opening = await zoomWords(page)
    await viewToolOf(page, 'Zoom in').click()
    await expect(zoomShown(page)).not.toHaveAttribute('aria-label', opening)
    const once = await zoomWords(page)
    await viewToolOf(page, 'Zoom in').click()
    await expect(zoomShown(page)).not.toHaveAttribute('aria-label', once)
    const zoomed = await zoomWords(page)

    // Zoomed in, the cards fill most of the drawing: bare ground near them will do, since nothing is added.
    await groundMenu(page, 16)
    await itemOf(page, 'Canvas', 'Fit to view').click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(zoomShown(page)).not.toHaveAttribute('aria-label', zoomed)
    await expect(listboxOf(page)).toBeFocused()
    const fitted = await zoomWords(page)

    // The toolbar's Fit to view, from the same zoom, gives the same words.
    await viewToolOf(page, 'Zoom in').click()
    await viewToolOf(page, 'Zoom in').click()
    await expect(zoomShown(page)).not.toHaveAttribute('aria-label', fitted)
    await viewToolOf(page, 'Fit to view').click()
    await expect(zoomShown(page)).toHaveAttribute('aria-label', fitted)
  })

  // Fails without: `tidyUp()` for the action `tidy` in Canvas.vue (tried: Undo says nothing of a tidy).
  test('Tidy up tidies, and the focus goes to the drawing', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await groundMenu(page)
    await itemOf(page, 'Canvas', 'Tidy up').click()

    await expect(anyMenu(page)).toHaveCount(0)
    await expect(listboxOf(page)).toBeFocused()
    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText('Undo: tidy up')
  })

  // Fails without: `@pane-context-menu` of GraphCanvas.vue (tried: no menu Canvas is found). A connection is drawn inert to the pointer
  // (Vue Flow's `inactive`: not selectable, no click heard), so the right-click on its line reaches the pane beneath it.
  test('a right-click on a connection opens it too', async ({ page }) => {
    await opened(page)
    await expect(saidOf(page)).toHaveText(/ chosen$/)
    const prevented = await watchContextMenu(page)
    const point = await connectionPoint(page, 'answer', 'route')

    await page.mouse.click(point.x, point.y, { button: 'right' })
    await expect(menuOf(page, 'Canvas')).toBeVisible()
    await expect(searchOf(page)).toBeFocused()
    expect(await prevented()).toBe(true)
  })

  for (const [who, headers, items] of [
    ['view', VIEWER, ['Fit to view']],
    ['arrange', ARRANGER, ['Fit to view', 'Tidy up']],
  ] as const) {
    test.describe(`as one who may only ${who}`, () => {
      test.use({ extraHTTPHeaders: headers })

      // Fails without: the `reader === 'edit'` of the search in CanvasMenu.vue (tried: the field is drawn), or `mayArrange` given
      // `canChange` in Canvas.vue (tried, with `true`: the viewer is offered Tidy up).
      test(`it holds ${items.join(' and ')}, no field, the focus on Fit to view, and axe passes`, async ({ page }) => {
        await opened(page)
        await groundMenu(page)
        await expect(menuOf(page, 'Canvas').getByRole('menuitem')).toHaveText([...items])
        await expect(searchOf(page)).toHaveCount(0)
        await expect(foundOf(page)).toHaveCount(0)
        await expect(itemOf(page, 'Canvas', 'Fit to view')).toBeFocused()
        await scan(page)
      })
    })
  }
})

// The panel with nothing chosen (E2): one who may edit is told how a node is added; the viewer and the arranger are not, which
// canvas-history.spec.ts holds ("one who may only arrange sees the panel with nothing chosen", and "…only view…": their lines and
// their count of lines; seen failing with that paragraph drawn for every reader).
const ADD = 'To add a node, drag it in from Add a node, or right-click the canvas where it should go.'
const CHOOSE = 'Choose a node to see its id, its ports and its settings.'

// Fails without: the paragraph of `EMPTY_PANEL.add` in NothingChosen.vue (tried: the editor's panel has two lines).
test('the panel with nothing chosen, for one who may edit, says how a node is added', async ({ page }) => {
  await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
    const response = await route.fetch()
    const body = await response.json()
    body.version.graph.nodes = []
    body.version.graph.edges = []
    await route.fulfill({ response, json: body })
  })
  await page.goto(PATH)
  const panel = panelOf(page)
  await expect(panel.getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  await expect(panel.locator('p')).toHaveText([
    CHOOSE,
    ADD,
    'Undo and Redo reach every edit since the last save: adding, deleting, renaming, connecting, settings and moves. Saving starts the list again.',
  ])
})

// A type of Add a node dragged onto the drawing (6.6). `editable` already holds an `agent`, so the node added is told by the status
// line (`… chosen`), never assumed. The drag is made with `page.mouse` in steps from boxes measured after the drawing opened, and
// waits for what the page says; its keyboard twin is pressing the type.
const typeOf = (page: Page, words: string) => page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: words, exact: true })

/** The id the status line says is chosen. */
async function chosenNow(page: Page): Promise<string> {
  await expect(saidOf(page)).toHaveText(/ chosen$/)

  return ((await saidOf(page).textContent()) ?? '').replace(/ chosen$/, '')
}

/** The id the status line says is chosen, once it says one that is not `was`. */
async function chosenAfter(page: Page, was: string): Promise<string> {
  await expect(saidOf(page)).toHaveText(/ chosen$/)
  await expect(saidOf(page)).not.toHaveText(`${was} chosen`)

  return chosenNow(page)
}

/** The list of nodes holds a row for the node; the drawing is shown again after. */
async function listHolds(page: Page, id: string): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.locator(`button[data-row="${id}"]`)).toBeVisible()
  await page.getByRole('button', { name: 'Show as a drawing' }).click()
  await expect(cards(page).first()).toBeVisible()
}

/** Presses on the middle of the box of `from`, and lets go at `to`, moving in steps, so Chromium's drag and drop runs. */
async function dragTo(page: Page, from: Locator, to: { x: number; y: number }): Promise<void> {
  await from.scrollIntoViewIfNeeded()
  const box = (await from.boundingBox())!

  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
  await page.mouse.down()
  await page.mouse.move(box.x + box.width / 2 + 12, box.y + box.height / 2 + 12, { steps: 4 })
  await page.mouse.move(to.x, to.y, { steps: 20 })
  await page.mouse.up()
}

test.describe('a type dragged in', () => {
  // Fails without: the `emit('dropType', …)` of drop() in GraphCanvas.vue (tried: nothing is added); `draggable="true"` of NodePalette.vue
  // (tried: the press starts no drag, nothing is added); `:droppable="editing"` of Canvas.vue (tried: the drop is refused).
  test('@drag Agent let go on an empty point is added there: chosen, said, the card under the point, the list holds it, Undo names it', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    const was = await chosenNow(page)
    const point = await emptyPoint(page)

    await dragTo(page, typeOf(page, 'Agent'), point)
    const id = await chosenAfter(page, was)
    expect(id).toMatch(/^agent/)
    await expect(cardOf(page, id)).toBeVisible()
    await expect(cards(page)).toHaveCount(6)
    await expect(headingOf(page, id)).toBeVisible()

    const box = (await cardOf(page, id).boundingBox())!
    const holds = point.x >= box.x && point.x <= box.x + box.width && point.y >= box.y && point.y <= box.y + box.height
    const below = point.x >= box.x && point.x <= box.x + box.width && box.y > point.y && box.y - point.y <= box.height
    expect(holds || below, `the card ${JSON.stringify(box)} lies under the point ${JSON.stringify(point)}`).toBe(true)
    expect(Math.abs(box.x + box.width / 2 - point.x), `the card's middle ${box.x + box.width / 2} at the point ${point.x}`).toBeLessThanOrEqual(2)

    await checkAnswered(page)
    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText(`Undo: add node ${id}`)
    await listHolds(page, id)
    expect(await settled(layouts)).toEqual([])
  })

  // A pin of today's add (the keyboard twin of the drag): pressing the type adds it.
  test('pressing Agent adds it, chosen, said, and Undo names it', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    const was = await chosenNow(page)

    await typeOf(page, 'Agent').click()
    const id = await chosenAfter(page, was)
    expect(id).toMatch(/^agent/)
    await expect(cardOf(page, id)).toBeVisible()
    await checkAnswered(page)
    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText(`Undo: add node ${id}`)
    await listHolds(page, id)
  })

  /**
   * A native drag of the test's own: a draggable element fixed in the window's bottom left corner, outside the drawing, carrying
   * `mime` (and text/plain) from its `dragstart`, dragged with `page.mouse` in steps onto `point`. A listener of the test's on the
   * window, in the bubble phase after every listener of the page, records each `dragover` over the drawing and each `drop` with
   * whether its default was prevented. The browser fires `drop` only after a `dragover` whose default was prevented.
   */
  async function foreignDrag(page: Page, mime: string, point: { x: number; y: number }): Promise<{ over: boolean[]; drop: boolean[] }> {
    await page.evaluate((type) => {
      const seen = window as unknown as { dragSeen: { over: boolean[]; drop: boolean[] } }
      seen.dragSeen = { over: [], drop: [] }
      const source = document.createElement('div')
      source.id = 'foreign-drag'
      source.textContent = 'dragged'
      source.draggable = true
      source.style.cssText = 'position:fixed;left:4px;bottom:4px;width:100px;height:30px;z-index:99999;background:#fc0;color:#000'
      source.addEventListener('dragstart', (event) => {
        event.dataTransfer!.setData(type, 'agent')
        event.dataTransfer!.setData('text/plain', 'agent')
        event.dataTransfer!.effectAllowed = 'copyMove'
      })
      document.body.append(source)
      window.addEventListener('dragover', (event) => {
        if ((event.target as Element).closest('.vue-flow') !== null) {
          seen.dragSeen.over.push(event.defaultPrevented)
        }
      })
      window.addEventListener('drop', (event) => {
        if ((event.target as Element).closest('.vue-flow') !== null) {
          seen.dragSeen.drop.push(event.defaultPrevented)
        }
      })
    }, mime)
    await dragTo(page, page.locator('#foreign-drag'), point)

    return page.evaluate(() => (window as unknown as { dragSeen: { over: boolean[]; drop: boolean[] } }).dragSeen)
  }

  // Fails without: the `types.includes(TYPE_DRAG)` check of carriesType() in GraphCanvas.vue (tried: the dragover is then
  // default-prevented and a drop follows).
  test('@drag a drag that carries only text is left alone over the drawing: its dragover is not prevented, no drop arrives, nothing is added', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chosenNow(page)
    const point = await emptyPoint(page)
    const seen = await foreignDrag(page, 'text/uri-list', point)

    expect(seen.over.length, 'the drag reached the drawing').toBeGreaterThan(0)
    expect(seen.over.every((prevented) => !prevented), 'no dragover over the drawing was taken').toBe(true)
    expect(seen.drop).toEqual([])
    await expect(cards(page)).toHaveCount(5)
    await expect(saidOf(page)).toHaveText('start chosen')
    await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  })

  test.describe('as one who may only view', () => {
    test.use({ extraHTTPHeaders: VIEWER })

    // Fails without: `:droppable="editing"` of Canvas.vue (tried with `true`: the dragover is prevented, a drop arrives and a node is
    // added); the absent list is `:registry="editing ? … : null"` there (reasoned, not tried by hand: the types would be listed).
    test('@drag there is no list of types, and a drag that carries the type is refused over the drawing: nothing is taken, nothing is added', async ({ page }) => {
      await layoutsOf(page)
      await opened(page)
      // The region is not drawn at all for the viewer (the editor's test above finds it by this name).
      await expect(page.getByRole('region', { name: 'Node types' })).toHaveCount(0)
      await expect(typeOf(page, 'Agent')).toHaveCount(0)
      await chosenNow(page)
      const point = await emptyPoint(page)
      const seen = await foreignDrag(page, 'application/x-plexus-type', point)

      expect(seen.over.length, 'the drag reached the drawing').toBeGreaterThan(0)
      expect(seen.over.every((prevented) => !prevented), 'no dragover over the drawing was taken').toBe(true)
      expect(seen.drop).toEqual([])
      await expect(cards(page)).toHaveCount(5)
      await expect(saidOf(page)).toHaveText('start chosen')
    })
  })
})
