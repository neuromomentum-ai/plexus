import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'

// Copy and Paste (slice 4 of the canvas editor): Ctrl+C, the edit bar, a node's menu, the list's ⋯ and the panel for several
// copy; Ctrl+V, the edit bar, a node's menu, the list's ⋯ and the canvas's menu paste into the version copied from. Against
// the demo's seeded flow `editable` (workbench/database/seeders/DemoSeeder.php): `start` leads to `answer`, which leads to
// `route`, whose `declined` port leads to `declined` and whose `else` port to `answered`. A copy is kept in the tab's
// `sessionStorage` under `plexus:clipboard` and is never sent.
//
// Nothing here stores anything: no version is saved, and every `PUT …/layout` is fulfilled with a made answer and its body
// kept (`layoutsOf`, copied from canvas-several.spec.ts), opened first in every test.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PATH = '/plexus/flows/editable/versions/1'
/** The demo's flow `sketch`: version 1 holds start and reply; version 2 start, check, shout and reply. */
const SKETCH_2 = '/plexus/flows/sketch/versions/2'
/** The demo's flow `shapable`, whose agent `answer` names no knowledge base, and whose version holds none. */
const SHAPABLE = '/plexus/flows/shapable/versions/1'
const CLIP_KEY = 'plexus:clipboard'

test.use({ viewport: { width: 1920, height: 1080 } })

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const graphOf = (page: Page) => page.getByRole('region', { name: 'The graph' })
const saidOf = (page: Page) => graphOf(page).getByRole('status', { name: 'Edits', exact: true })
const stateOf = (page: Page) => graphOf(page).getByRole('status', { name: "The graph's state", exact: true })
const barOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
const barButton = (page: Page, name: string) => barOf(page).getByRole('button', { name, exact: true })
const panelOf = (page: Page) => page.getByRole('complementary')
const severalOf = (page: Page) => page.getByRole('complementary', { name: 'Chosen nodes', exact: true })
const idField = (page: Page) => panelOf(page).getByLabel('Id', { exact: true })
const cards = (page: Page) => page.locator('.vue-flow__node[role="option"]')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const listboxOf = (page: Page) => page.getByRole('listbox', { name: 'The drawing' })
const menuOf = (page: Page, name: string) => page.getByRole('menu', { name, exact: true })
const anyMenu = (page: Page) => page.getByRole('menu')
const itemOf = (page: Page, menu: string, words: string) => menuOf(page, menu).getByRole('menuitem', { name: words, exact: true })
const itemsOf = (page: Page, name: string) =>
  menuOf(page, name)
    .locator('[role="menuitem"], [role="separator"]')
    .evaluateAll((all) => all.map((one) => (one.getAttribute('role') === 'separator' ? '—' : (one.querySelector('[data-words]')?.textContent ?? '').trim())))
const dotsOf = (page: Page, id: string) => page.getByRole('button', { name: `Actions for ${id}`, exact: true })

type Positions = Record<string, { x: number; y: number }>

/** Every layout the page asks to save, answered at once by a made `200`, and what was sent (copied from canvas-several.spec.ts). */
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

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree (copied from canvas-several.spec.ts). */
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
 * The page opened, and it knows who reads it (copied from canvas-several.spec.ts). Until the registry has come one who may
 * edit is read as one who may only arrange, so this waits until the list of node types holds its types: attached, since it
 * is folded under a button below 1024 px. One who may not edit has no list, and waits for nothing.
 */
async function opened(page: Page, path = PATH): Promise<void> {
  await page.goto(path)
  await ready(page)
}

/** What opened() waits for, also after the page has gone to another version by the picker or been read again. */
async function ready(page: Page): Promise<void> {
  await expect(cards(page).first().or(page.getByRole('button', { name: /^start /, exact: false }))).toBeVisible()
  await expect(saidOf(page)).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)
}

/** The check has answered (copied from canvas-several.spec.ts): its line says something, and not "Checking…". */
async function checkAnswered(page: Page): Promise<void> {
  await expect(stateOf(page)).toHaveText(/\S/)
  await expect(stateOf(page)).not.toHaveText(/Checking/)
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** Axe's check that each name starts with the words its control shows (WCAG 2.5.3), run on its own (copied from canvas-several.spec.ts). */
async function scanNames(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withRules(['label-content-name-mismatch']).analyze()

  expect(found.violations.map((violation) => violation.nodes.map((node) => node.target.join(' ')).join(', '))).toEqual([])
  expect(found.passes.map((pass) => pass.id), 'the check ran on a control named by aria-label').toContain('label-content-name-mismatch')
}

async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

/** A click on the card's id text, with the modifiers given. */
async function clickCard(page: Page, id: string, modifiers: ('Shift' | 'Control')[] = []): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ modifiers })
}

async function rightClick(page: Page, id: string): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ button: 'right' })
}

/** Chooses route, declined and answered by a click and two Shift-clicks (copied from canvas-several.spec.ts). */
async function chooseThree(page: Page): Promise<void> {
  await clickCard(page, 'route')
  await clickCard(page, 'declined', ['Shift'])
  await clickCard(page, 'answered', ['Shift'])
  await expect(saidOf(page)).toHaveText('3 nodes chosen')
}

/** The ids of the nodes the tab's clipboard holds, in its order; null for nothing stored. */
async function clipped(page: Page): Promise<string[] | null> {
  return page.evaluate((key) => {
    const text = window.sessionStorage.getItem(key)

    return text === null ? null : (JSON.parse(text) as { nodes: { id: string }[] }).nodes.map((node) => node.id)
  }, CLIP_KEY)
}

/** Every request the page sends from now on, by method and address. */
function requestsOf(page: Page): string[] {
  const sent: string[] = []

  page.on('request', (request) => sent.push(`${request.method()} ${request.url()}`))

  return sent
}

/** Whether the last Ctrl+C the document heard had its default prevented: a listener of the test's own; null before one is heard. */
async function watchCopyKey(page: Page): Promise<() => Promise<boolean | null>> {
  await page.evaluate(() => {
    const seen = window as unknown as { cPrevented: boolean | null }
    seen.cPrevented = null
    document.addEventListener('keydown', (event) => {
      if (event.key.toLowerCase() === 'c' && event.ctrlKey) {
        seen.cPrevented = event.defaultPrevented
      }
    })
  })

  return () => page.evaluate(() => (window as unknown as { cPrevented: boolean | null }).cPrevented)
}

/** Whether the last Ctrl+V the document heard had its default prevented, as watchCopyKey() for Ctrl+C. */
async function watchPasteKey(page: Page): Promise<() => Promise<boolean | null>> {
  await page.evaluate(() => {
    const seen = window as unknown as { vPrevented: boolean | null }
    seen.vPrevented = null
    document.addEventListener('keydown', (event) => {
      if (event.key.toLowerCase() === 'v' && event.ctrlKey) {
        seen.vPrevented = event.defaultPrevented
      }
    })
  })

  return () => page.evaluate(() => (window as unknown as { vPrevented: boolean | null }).vPrevented)
}

const undoOf = (page: Page) => barButton(page, 'Undo')
const redoOf = (page: Page) => barButton(page, 'Redo')
const pasteOf = (page: Page) => barButton(page, 'Paste')
const toListOf = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' })
/** The list's row of a node: by its `data-row`, since the panel for several has a line button of the same name. */
const rowOf = (page: Page, id: string) => page.locator(`button[data-row="${id}"]`)
/** The lines under a row of the list: where each port of the node leads. */
const linesOf = (page: Page, id: string) => page.locator('li', { has: rowOf(page, id) }).locator('ul li')
/** The ids of the cards chosen, sorted (copied from canvas-several.spec.ts). */
const chosenOptions = (page: Page) => listboxOf(page).locator('[aria-selected="true"]').evaluateAll((all) => all.map((one) => one.getAttribute('data-id')!).sort())

/** The listbox names the card as its active option (copied from canvas-several.spec.ts). */
async function activeIs(page: Page, id: string): Promise<void> {
  const want = await cardOf(page, id).getAttribute('id')

  expect(want, `the card ${id} has an id`).toBeTruthy()
  await expect(listboxOf(page)).toHaveAttribute('aria-activedescendant', want!)
}

/** Waits until the element has stopped moving (copied from canvas-several.spec.ts). */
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

/** A point of bare ground in the window, away from every card, the toolbars and the small map (copied from canvas-several.spec.ts). */
async function bareGround(page: Page): Promise<{ x: number; y: number }> {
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

/** A point of the window in the drawing's own coordinates (those of the cards' places), by the drawing's transform now. */
async function inDrawing(page: Page, point: { x: number; y: number }): Promise<{ x: number; y: number }> {
  return page.evaluate((at) => {
    const frame = document.querySelector('.vue-flow')!.getBoundingClientRect()
    const view = new DOMMatrix(getComputedStyle(document.querySelector('.vue-flow__transformationpane')!).transform)

    return { x: (at.x - frame.left - view.e) / view.a, y: (at.y - frame.top - view.f) / view.d }
  }, point)
}

/** The box of the cards of these nodes, in the drawing's own coordinates: each card's place and its size before the zoom. */
async function drawnBox(page: Page, ids: string[]): Promise<{ left: number; top: number; right: number; bottom: number }> {
  return page.evaluate((wanted) => {
    const cards = wanted.map((id) => {
      const card = document.querySelector<HTMLElement>(`.vue-flow__node[data-id="${id}"]`)!
      const place = new DOMMatrix(getComputedStyle(card).transform)

      return { x: place.e, y: place.f, width: card.offsetWidth, height: card.offsetHeight }
    })

    return {
      left: Math.min(...cards.map((card) => card.x)),
      top: Math.min(...cards.map((card) => card.y)),
      right: Math.max(...cards.map((card) => card.x + card.width)),
      bottom: Math.max(...cards.map((card) => card.y + card.height)),
    }
  }, ids)
}

/** Chooses route and declined and copies them by Ctrl+C. */
async function copyRouteAndDeclined(page: Page): Promise<void> {
  await clickCard(page, 'route')
  await clickCard(page, 'declined', ['Shift'])
  await expect(saidOf(page)).toHaveText('2 nodes chosen')
  await page.keyboard.press('Control+c')
  await expect(saidOf(page)).toHaveText('2 nodes copied from version 1.')
  expect(await clipped(page)).toEqual(['route', 'declined'])
}

test.describe('Ctrl+C', () => {
  // Fails without (each tried by hand): the `copy` branch of onKey() in Canvas.vue (the line still says `answer chosen`);
  // `clipboard.copy(clip)` in copyNodes() (said, but nothing stored). event.preventDefault() in onKey() is reasoned, not tried:
  // the copy key is taken by the same line as Ctrl+D.
  test('on a chosen card says answer copied., stores answer in the tab, takes the key and sends nothing', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await expect(listboxOf(page)).toBeFocused()
    const prevented = await watchCopyKey(page)
    const sent = requestsOf(page)

    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('answer copied.')
    expect(await clipped(page)).toEqual(['answer'])
    expect(await prevented()).toBe(true)
    await expect(listboxOf(page)).toBeFocused()
    expect(await settled(sent)).toEqual([])
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without: the `from === 'key'` sentence of copyNodes() in Canvas.vue (tried by hand: the line still says `Nothing
  // chosen.`).
  test('with nothing chosen says Choose a node first., and stores nothing', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start', ['Control'])
    await expect(saidOf(page)).toHaveText('Nothing chosen.')
    await expect(listboxOf(page)).toBeFocused()

    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('Choose a node first.')
    expect(await clipped(page)).toBeNull()
  })

  // Fails without: `selection` given to keyCommand() by onKey() in Canvas.vue (tried by hand with `false`: the line says `route
  // copied.` and the key is taken).
  test('with text of the check\'s line selected says nothing, leaves the stored copy, and leaves the key to the browser', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('answer copied.')

    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    await expect(listboxOf(page)).toBeFocused()
    await page.evaluate(() => {
      const line = document.querySelector('[role="status"][aria-label="The graph\'s state"]')!

      window.getSelection()!.selectAllChildren(line)
    })
    expect(await page.evaluate(() => window.getSelection()!.toString())).not.toBe('')
    await expect(listboxOf(page)).toBeFocused()
    const prevented = await watchCopyKey(page)

    await page.keyboard.press('Control+c')
    expect(await prevented()).toBe(false)
    await expect(saidOf(page)).toHaveText('route chosen')
    expect(await clipped(page)).toEqual(['answer'])
  })

  // A pin: the panel's id field lies outside the graph's column, whose keys are not heard there at all; keys.test.ts holds the
  // guard of a field.
  test('in the panel\'s id field is the field\'s', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await idField(page).focus()
    await idField(page).selectText()
    const prevented = await watchCopyKey(page)

    await page.keyboard.press('Control+c')
    expect(await prevented()).toBe(false)
    await expect(saidOf(page)).toHaveText('answer chosen')
    expect(await clipped(page)).toBeNull()
  })
})

test.describe('Copy on the bar', () => {
  // Fails without: the Copy of EditBar.vue (tried before it was written: the bar's buttons end at Duplicate); `@copy` of the
  // EditBar in Canvas.vue (reasoned: nothing is said).
  test('with answer chosen it stands last, in a group of its own, copies answer, and the focus stays on it; axe passes with its tooltip shown', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Delete', 'Duplicate', 'Copy', 'Paste'])
    const copy = barButton(page, 'Copy')
    await expect(copy).toHaveAttribute('aria-keyshortcuts', 'Control+C')
    await expect(copy).toHaveAccessibleDescription(/^Copy answer/)
    await expect(copy).not.toHaveAttribute('aria-disabled', 'true')

    await checkAnswered(page)
    await copy.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText(/^Copy answer\s*Ctrl\+C$/)
    await scan(page)

    await copy.click()
    await expect(saidOf(page)).toHaveText('answer copied.')
    expect(await clipped(page)).toEqual(['answer'])
    await expect(copy).toBeFocused()
  })

  // Fails without (each tried by hand): the several branch of `copySaid` in Canvas.vue (the description is `Choose a node
  // first.`); `nameOf('Copy')` as Copy's aria-label in EditBar.vue (no button named `Copy 3 nodes`).
  test('with three chosen it shows 3, is named Copy 3 nodes, says so, and copies the three from version 1', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    const copy = barButton(page, 'Copy 3 nodes')
    await expect(copy).toHaveText('Copy 3')
    await expect(copy).toHaveAccessibleDescription(/^Copy 3 nodes/)
    await copy.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText(/^Copy 3 nodes\s*Ctrl\+C$/)
    await scan(page)
    await scanNames(page)

    await copy.click()
    await expect(saidOf(page)).toHaveText('3 nodes copied from version 1.')
    expect(await clipped(page)).toEqual(['route', 'declined', 'answered'])
    await expect(copy).toBeFocused()
  })

  // Fails without: `copy: props.count > 0` of `enabled` in EditBar.vue (tried by hand with `true`: the button is not
  // aria-disabled).
  test('with nothing chosen it is inert, says Choose a node first., and copies nothing', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start', ['Control'])
    await expect(saidOf(page)).toHaveText('Nothing chosen.')

    const copy = barButton(page, 'Copy')
    await expect(copy).toHaveAttribute('aria-disabled', 'true')
    await expect(copy).not.toHaveAttribute('disabled')
    await expect(copy).toHaveAccessibleDescription('Choose a node first.')
    await copy.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText('Choose a node first.')
    await scan(page)

    // Inert, it is no enabled element for Playwright: the click is forced.
    await copy.click({ force: true })
    await expect(saidOf(page)).toHaveText('Nothing chosen.')
    expect(await clipped(page)).toBeNull()
  })
})

test.describe('Copy in a node\'s menu', () => {
  // Fails without: giveBack() after the copy in nodeAction() of Canvas.vue (tried by hand: the drawing has not the focus); the
  // `copy` branch there (reasoned: the menu closes and nothing is said).
  test('Node answer holds Copy with its key, after Rename and before Duplicate; it copies and the drawing has the focus back', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await rightClick(page, 'answer')
    await expect(menuOf(page, 'Node answer')).toBeVisible()
    expect(await itemsOf(page, 'Node answer')).toEqual(['Open settings', 'Rename', '—', 'Copy', 'Paste', 'Duplicate', '—', 'Disconnect all', 'Delete'])
    const item = itemOf(page, 'Node answer', 'Copy')
    await expect(item).toHaveAttribute('aria-keyshortcuts', 'Control+C')
    await expect(item.locator('kbd')).toHaveText('Ctrl+C')
    await scan(page)

    await item.click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('answer copied.')
    expect(await clipped(page)).toEqual(['answer'])
    await expect(listboxOf(page)).toBeFocused()
  })

  // Fails without: `was.ids` given to copyNodes() by nodeAction() in Canvas.vue (tried by hand with `[was.id]`: `declined copied.`).
  test('on a chosen card of three is 3 nodes with Copy 3 nodes first, which copies the three', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await rightClick(page, 'declined')
    expect(await itemsOf(page, '3 nodes')).toEqual(['Copy 3 nodes', 'Paste', 'Duplicate 3 nodes', '—', 'Disconnect all 3 nodes', 'Delete 3 nodes'])
    await itemOf(page, '3 nodes', 'Copy 3 nodes').click()
    await expect(saidOf(page)).toHaveText('3 nodes copied from version 1.')
    expect(await clipped(page)).toEqual(['route', 'declined', 'answered'])
    await expect(listboxOf(page)).toBeFocused()
  })

  // Fails without: giveBack() after the copy in nodeAction() of Canvas.vue (tried by hand: the ⋯ has not the focus).
  test('at 375 px the list\'s ⋯ of route holds Copy, which copies route, the focus back on the ⋯, and nothing scrolls sideways', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await opened(page)
    const toList = page.getByRole('button', { name: 'Show as a list' })

    if (await toList.isVisible()) {
      await toList.click()
    }

    await dotsOf(page, 'route').click()
    await expect(menuOf(page, 'Node route')).toBeVisible()
    await expect(itemOf(page, 'Node route', 'Copy')).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await itemOf(page, 'Node route', 'Copy').click()
    await expect(saidOf(page)).toHaveText('route copied.')
    expect(await clipped(page)).toEqual(['route'])
    await expect(dotsOf(page, 'route')).toBeFocused()
  })
})

test.describe('the panel for several', () => {
  // Fails without: `@copy` of ChosenNodes in Canvas.vue (tried by hand: the line still says `3 nodes chosen`); the Copy button of
  // ChosenNodes.vue (tried before it was written: the panel's buttons have no `Copy 3 nodes`).
  test('its Copy 3 nodes stands after Duplicate 3 nodes, says 3 nodes copied from version 1., and the focus stays on it', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    const panel = severalOf(page)
    await expect(panel.getByRole('button')).toHaveText([/^route\s/, /^declined\s/, /^answered\s/, 'Duplicate 3 nodes', 'Copy 3 nodes', 'Delete 3 nodes'])
    await scan(page)

    const copy = panel.getByRole('button', { name: 'Copy 3 nodes', exact: true })
    await copy.click()
    await expect(saidOf(page)).toHaveText('3 nodes copied from version 1.')
    expect(await clipped(page)).toEqual(['route', 'declined', 'answered'])
    await expect(copy).toBeFocused()
  })
})

test.describe('as one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: Open settings and Copy of nodeMenu() for one who may only view (menus.test.ts holds the line); `copies` given
  // `reader !== 'view'` in Canvas.vue (reasoned: given `true`, a toolbar with Copy alone is drawn).
  test('there is no bar, the status line stays, the menu holds Open settings and Copy, and Ctrl+C copies', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await expect(barOf(page)).toHaveCount(0)
    await expect(saidOf(page)).toBeVisible()

    await rightClick(page, 'route')
    expect(await itemsOf(page, 'Node route')).toEqual(['Open settings', '—', 'Copy'])
    await scan(page)
    await itemOf(page, 'Node route', 'Copy').click()
    await expect(saidOf(page)).toHaveText('route copied.')
    expect(await clipped(page)).toEqual(['route'])

    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('answer copied.')
    expect(await clipped(page)).toEqual(['answer'])
  })

  // Fails without: Copy 3 nodes of nodeMenu() for one who may only view (tried by hand in menus.ts: no menu `3 nodes`, the card
  // chosen alone, as slice 3 had it); `was.ids` given to copyNodes() by nodeAction() in Canvas.vue (tried by hand with `[was.id]`:
  // `declined copied.`).
  test('with three chosen a right-click opens 3 nodes holding Copy 3 nodes alone, and the choice stays', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await chooseThree(page)

    await rightClick(page, 'declined')
    await expect(menuOf(page, '3 nodes')).toBeVisible()
    expect(await itemsOf(page, '3 nodes')).toEqual(['Copy 3 nodes'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await scan(page)

    await itemOf(page, '3 nodes', 'Copy 3 nodes').click()
    await expect(saidOf(page)).toHaveText('3 nodes copied from version 1.')
    expect(await clipped(page)).toEqual(['route', 'declined', 'answered'])
    await expect(severalOf(page)).toBeVisible()
  })
})

test.describe('as one who may only arrange', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  // Fails without: `copies` given `reader !== 'view'` by Canvas.vue (tried by hand with `editing`: Undo and Redo alone).
  test('the bar holds Undo, Redo and Copy, and no Paste; Copy copies the chosen node', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Copy'])
    await expect(barOf(page).getByRole('button', { name: /Paste/ })).toHaveCount(0)
    await checkAnswered(page)
    await barButton(page, 'Copy').hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText(/^Copy start\s*Ctrl\+C$/)
    await scan(page)

    await barButton(page, 'Copy').click()
    await expect(saidOf(page)).toHaveText('start copied.')
    expect(await clipped(page)).toEqual(['start'])
    expect(await settled(layouts)).toEqual([])
  })
})

test.describe('Ctrl+V', () => {
  // Fails without (each tried by hand): the `paste` branch of onKey() in Canvas.vue (the line still says `2 nodes copied from
  // version 1.`); the chosen group's box as placeAdded()'s `chosen` in pasteAt() (with null the group goes to the middle of the
  // view, not right of route and declined). event.preventDefault() in onKey() is reasoned: the paste key is taken by the line
  // that takes Ctrl+D and Ctrl+C.
  test('on route and declined copied pastes route-2 and declined-2 right of them, chosen, connected as copied, undone and redone, and no layout sent', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)
    const prevented = await watchPasteKey(page)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await checkAnswered(page)
    expect(await prevented()).toBe(true)
    await expect(cards(page)).toHaveCount(7)
    expect(await chosenOptions(page)).toEqual(['declined-2', 'route-2'])
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'declined-2')

    const copied = await drawnBox(page, ['route', 'declined'])
    const pasted = await drawnBox(page, ['route-2', 'declined-2'])
    expect(pasted.left, 'the pasted right of the chosen').toBeGreaterThan(copied.right)

    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText('Undo: paste 2 nodes')
    await scan(page)
    await undoOf(page).click()
    await expect(saidOf(page)).toHaveText('Undone: paste 2 nodes.')
    await expect(cards(page)).toHaveCount(5)
    await redoOf(page).click()
    await expect(saidOf(page)).toHaveText('Redone: paste 2 nodes.')
    await expect(cards(page)).toHaveCount(7)

    await toListOf(page).click()
    await expect(rowOf(page, 'route-2')).toHaveAttribute('aria-pressed', 'true')
    await expect(rowOf(page, 'declined-2')).toHaveAttribute('aria-pressed', 'true')
    await expect(linesOf(page, 'route-2')).toHaveText(['declined leads to declined-2', 'else leads nowhere'])
    // The copied route still leads where it led: a paste never takes a connection of the target.
    await expect(linesOf(page, 'route')).toHaveText(['declined leads to declined', 'else leads to answered'])
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without: drawing.value?.revealGroup(pasted) in pasteAt() of Canvas.vue (tried by hand: route-2 lies right of the
  // drawing; the view still moves then, to show the active card alone).
  test('pasted right of route where the view, zoomed in, does not reach, the pasted cards are brought into view', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)
    await checkAnswered(page)
    const zoomIn = page.getByRole('button', { name: 'Zoom in', exact: true })

    for (let step = 0; step < 4; step++) {
      await zoomIn.click()
    }

    await still(cardOf(page, 'route'))
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    const view = page.locator('.vue-flow__transformationpane')
    const transform = () => view.evaluate((pane) => getComputedStyle(pane).transform)
    const before = await transform()

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await checkAnswered(page)
    await expect.poll(transform, { message: 'the view moved' }).not.toBe(before)
    await still(cardOf(page, 'route-2'))
    const frame = (await page.locator('.vue-flow').boundingBox())!

    for (const id of ['route-2', 'declined-2']) {
      const card = (await cardOf(page, id).boundingBox())!

      expect(card.x, `${id} within the drawing on the left`).toBeGreaterThanOrEqual(frame.x - 1)
      expect(card.y, `${id} within the drawing at the top`).toBeGreaterThanOrEqual(frame.y - 1)
      expect(card.x + card.width, `${id} within the drawing on the right`).toBeLessThanOrEqual(frame.x + frame.width + 1)
      expect(card.y + card.height, `${id} within the drawing at the bottom`).toBeLessThanOrEqual(frame.y + frame.height + 1)
    }

    await scan(page)
  })

  // Fails without: the drawing's middle, `drawing.value?.centre()`, given to placeAdded() by pasteAt() in Canvas.vue (tried by
  // hand with the middle of the cards, `middleOf(boxes)`: the group's middle is not the view's).
  test('with nothing chosen pastes the group with its middle at the middle of what the drawing shows', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)
    await clickCard(page, 'route', ['Control'])
    await clickCard(page, 'declined', ['Control'])
    await expect(saidOf(page)).toHaveText('Nothing chosen.')
    await checkAnswered(page)

    // The view is moved by a drag of the ground, so that its middle is not the middle of the cards.
    const view = page.locator('.vue-flow__transformationpane')
    const transform = () => view.evaluate((pane) => getComputedStyle(pane).transform)
    const before = await transform()
    const from = await bareGround(page)
    await page.mouse.move(from.x, from.y)
    await page.mouse.down()
    await page.mouse.move(from.x + 300, from.y + 100, { steps: 10 })
    await page.mouse.up()
    await expect.poll(transform, { message: 'the view moved' }).not.toBe(before)
    await expect(saidOf(page)).toHaveText('Nothing chosen.')
    const frame = (await page.locator('.vue-flow').boundingBox())!
    const middle = await inDrawing(page, { x: frame.x + frame.width / 2, y: frame.y + frame.height / 2 })
    await listboxOf(page).focus()

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await checkAnswered(page)
    const pasted = await drawnBox(page, ['route-2', 'declined-2'])
    expect(Math.abs((pasted.left + pasted.right) / 2 - middle.x), `the group's middle ${(pasted.left + pasted.right) / 2} at the view's ${middle.x}`).toBeLessThanOrEqual(2)
    expect(pasted.top + 1, "the group at the view's middle or below it").toBeGreaterThanOrEqual(middle.y - (pasted.bottom - pasted.top) / 2)
    await scan(page)
  })

  // A pin of Task 1's pastedInto() and pastedWords(), here on the page: route reads `nodes.answer.structured.kind` (the API's
  // `reads` of a condition name `answer`), and the reading is not rewritten.
  test('on answer and route copied says route-2 still reads answer, not answer-2', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await clickCard(page, 'route', ['Shift'])
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('2 nodes copied from version 1.')

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as answer-2 and route-2. route-2 still reads answer, not answer-2.')
  })

  // A pin of Task 2's paste() in canvasEdits.ts, which says a trigger left out and records nothing for a trigger alone (its tests
  // hold those lines); here the page reaches it by the key, whose `paste` branch of onKey() the first test tried.
  test('on start alone copied says start was not pasted and records nothing; on start and answer pastes answer-2 and says so of start', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('start copied.')

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('start was not pasted: a graph has one trigger.')
    await expect(cards(page)).toHaveCount(5)
    await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
    await expect(undoOf(page)).toHaveAccessibleDescription('Nothing to undo.')

    await clickCard(page, 'answer', ['Shift'])
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('2 nodes copied from version 1.')
    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted answer as answer-2. start was not pasted: a graph has one trigger.')
    await expect(cards(page)).toHaveCount(6)
    expect(await chosenOptions(page)).toEqual(['answer-2'])
  })

  // Fails without: the `from === 'key'` sentence of pasteAt() in Canvas.vue (tried by hand: the line still says `route chosen`).
  test('with nothing copied says how to copy, and pastes nothing', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Nothing is copied yet: copy nodes with Ctrl+C or Copy first.')
    await expect(cards(page)).toHaveCount(5)
  })

  // Fails without: the clip's own `nodes` given to pastedInto() by pasteAt() in Canvas.vue (reasoned: a copy is read from the
  // clipboard, never from the graph, so a node deleted since still pastes).
  test('of a copy made stale, declined copied and then deleted, pastes declined again with nothing leading to it', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'declined')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('declined copied.')
    await page.keyboard.press('Delete')
    await expect(saidOf(page)).toHaveText(/^Deleted declined/)
    await expect(cards(page)).toHaveCount(4)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted declined.')
    await expect(cards(page)).toHaveCount(5)
    await toListOf(page).click()
    await expect(rowOf(page, 'declined')).toBeVisible()
    await expect(page.locator('li li').filter({ hasText: /leads to declined$/ })).toHaveCount(0)
  })

  // A pin of 6.7: Duplicate leaves the clipboard as it was (Task 3's duplicate never writes it).
  test('after route copied and answered duplicated pastes route-2', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')
    await clickCard(page, 'answered')
    await page.keyboard.press('Control+d')
    await expect(saidOf(page)).toHaveText('Duplicated answered as answered-2.')

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted route as route-2.')
    expect(await clipped(page)).toEqual(['route'])
  })

  // Fails without: `:key="times"` on the span of EditBar.vue's status line (the count of nodes added stays 0: the same words change nothing).
  test('a second copy of the same node is told again', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')

    await saidOf(page).evaluate((line) => {
      const told = { count: 0 }
      ;(window as unknown as { told: typeof told }).told = told
      new MutationObserver((records) => (told.count += records.filter((record) => record.addedNodes.length > 0).length)).observe(line, { childList: true, subtree: true })
    })
    await page.keyboard.press('Control+c')
    await expect.poll(() => page.evaluate(() => (window as unknown as { told: { count: number } }).told.count)).toBeGreaterThan(0)
    await expect(saidOf(page)).toHaveText('route copied.')
  })

  // Fails without: `settle(choiceWords(chosen.value))` in setConfig() of canvasEdits.ts (with `tell` each character typed counts a
  // saying, and the line's child is replaced at each).
  test('typing in a setting of the chosen node does not tell the choice again', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    const instructions = panelOf(page).getByLabel('Instructions', { exact: true })
    await instructions.click()
    await page.keyboard.press('End')

    await saidOf(page).evaluate((line) => {
      const told = { count: 0 }
      ;(window as unknown as { told: typeof told }).told = told
      new MutationObserver((records) => (told.count += records.filter((record) => record.addedNodes.length > 0).length)).observe(line, { childList: true, subtree: true })
    })
    await page.keyboard.type('abc')
    await expect(instructions).toHaveValue(/abc$/)
    await checkAnswered(page)
    expect(await page.evaluate(() => (window as unknown as { told: { count: number } }).told.count)).toBe(0)
    await expect(saidOf(page)).toHaveText('answer chosen')
  })

  // A pin of a second paste in a row (M7). Fails without the graph as shown, `shownGraph.value`, given to pastedInto() by pasteAt()
  // in Canvas.vue (tried by hand with the stored graph, `version.value!.graph`: the second paste is made as route-2 again, the
  // command refuses it, and the line still says `Pasted route as route-2.`). That route-3 does not lie on route-2 is reasoned: it
  // is placed right of the chosen route-2, and moved down while it would overlap any card drawn.
  test('route copied and pasted twice: the second paste names route-3, whose card does not overlap route-2\'s', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted route as route-2.')
    await checkAnswered(page)
    await scan(page)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted route as route-3.')
    await expect(cards(page)).toHaveCount(7)
    await checkAnswered(page)
    const second = await drawnBox(page, ['route-2'])
    const third = await drawnBox(page, ['route-3'])
    const apart = third.left >= second.right || third.right <= second.left || third.top >= second.bottom || third.bottom <= second.top
    expect(apart, `route-3 ${JSON.stringify(third)} apart from route-2 ${JSON.stringify(second)}`).toBe(true)
    await scan(page)
  })

  // A pin: the panel and the list of types lie outside the graph's column, whose keys are not heard there at all, and the canvas's
  // menu is drawn on the body, outside it too (keys.test.ts holds the guard of a field and of a menu).
  test('in the panel\'s id field, in the types\' search and in the canvas menu\'s search is the field\'s: nothing is pasted', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')

    for (const field of [idField(page), page.locator('section[aria-label="Node types"] input')]) {
      await field.focus()
      await page.keyboard.press('Control+v')
      await expect(saidOf(page)).toHaveText('route copied.')
      await expect(cards(page)).toHaveCount(5)
    }

    const point = await bareGround(page)
    await page.mouse.click(point.x, point.y, { button: 'right' })
    const search = page.getByRole('combobox', { name: 'Add a node here', exact: true })
    await expect(search).toBeFocused()
    await page.keyboard.press('Control+v')
    await expect(menuOf(page, 'Canvas')).toBeVisible()
    await expect(saidOf(page)).toHaveText('route copied.')
    await expect(cards(page)).toHaveCount(5)
  })
})

test.describe('Paste on the bar', () => {
  // Fails without (each tried by hand): Paste's row in the table of EditBar.vue (tried before it was written: no button Paste);
  // `@paste` of the EditBar in Canvas.vue (the line still says `2 nodes copied from version 1.`); `pasteSaid` given as its tooltip
  // (with NOTHING_COPIED for it, the description is `Nothing is copied yet.`).
  test('stands right of Copy, says what it pastes, pastes route and declined, and the focus stays on it; axe passes with its tooltip shown', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Delete 2', 'Duplicate 2', 'Copy 2', 'Paste'])
    const paste = pasteOf(page)
    await expect(paste).toHaveAttribute('aria-keyshortcuts', 'Control+V')
    await expect(paste).not.toHaveAttribute('aria-disabled', 'true')
    await expect(paste).toHaveAccessibleDescription(/^Paste 2 nodes route and declined/)

    await paste.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText(/^Paste 2 nodes route and declined\s*Ctrl\+V$/)
    await scan(page)

    await paste.click()
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await expect(cards(page)).toHaveCount(7)
    expect(await chosenOptions(page)).toEqual(['declined-2', 'route-2'])
    await expect(paste).toBeFocused()
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without: `canPaste` given `clipboard.clip.value !== null` by Canvas.vue (tried by hand with `true`: the button is not
  // aria-disabled).
  test('with nothing copied it is inert, says Nothing is copied yet., and pastes nothing', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')

    const paste = pasteOf(page)
    await expect(paste).toHaveAttribute('aria-disabled', 'true')
    await expect(paste).not.toHaveAttribute('disabled')
    await expect(paste).toHaveAccessibleDescription('Nothing is copied yet.')
    await checkAnswered(page)
    await paste.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText('Nothing is copied yet.')
    await scan(page)

    await paste.click({ force: true })
    await expect(saidOf(page)).toHaveText('route chosen')
    await expect(cards(page)).toHaveCount(5)
  })

  // A pin, a measure for the report and a guard of the look: with Paste the bar never makes the page scroll sideways, and its
  // buttons stand on three rows at most (375 px may wrap onto a third). The rows and the bar's height are kept as the test's
  // annotations, not printed; its height whatever it says is layout.spec.ts's.
  for (const width of [375, 1024, 1280, 1920]) {
    test(`at ${width} px the bar with Paste has three rows of buttons at most, and nothing scrolls sideways`, async ({ page }) => {
      await layoutsOf(page)
      await page.setViewportSize({ width, height: 900 })
      await opened(page)
      await expect(pasteOf(page)).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)

      const rows = await barOf(page)
        .getByRole('button')
        .evaluateAll((all) => new Set(all.map((one) => Math.round(one.getBoundingClientRect().top))).size)
      const height = (await saidOf(page).locator('xpath=..').boundingBox())!.height
      test.info().annotations.push({ type: 'measure', description: `at ${width} px the bar's buttons stand on ${rows} rows, and the bar is ${height} px high` })
      expect(rows).toBeLessThanOrEqual(3)
    })
  }
})

/**
 * Whether the status line is what is drawn near the start and near the end of its sentence: 4 px inside the first and the
 * last box of its words, at their middle's height.
 */
async function lineSeen(page: Page): Promise<{ start: boolean; end: boolean }> {
  return saidOf(page).evaluate((line) => {
    const words = document.createRange()
    words.selectNodeContents(line)
    const boxes = [...words.getClientRects()]
    const first = boxes[0]!
    const last = boxes[boxes.length - 1]!
    const seen = (x: number, box: DOMRect) => line.contains(document.elementFromPoint(x, box.top + box.height / 2))

    return { start: seen(first.left + 4, first), end: seen(last.right - 4, last) }
  })
}

// A press of a bar button that acts puts its tooltip away: at 1280 px for one who may edit the status line has a row of its own
// under the buttons, and a tooltip left standing would cover the sentence the press has just said. It stays away while the
// pointer rests on the button and the focus stays on it; it comes back when the pointer enters again or the focus comes back.
// A press of a button that cannot act shows its tooltip, the reason, and brings it back if a press had put it away.
test.describe('a tooltip of the bar after a press', () => {
  test.use({ viewport: { width: 1280, height: 900 } })

  const tipOf = (page: Page) => barOf(page).getByRole('tooltip')

  // Fails without (each tried by hand): `pressed.value = way` in press() of EditBar.vue, by which a press puts the tooltip away
  // (after the click the tooltip `Paste 3 nodes …` still stands, and the end of the sentence is the tooltip's); the clearing of
  // `pressed` in enter(), by which the tooltip comes back when the pointer enters again (hovered again, no tooltip).
  test('Paste clicked puts its tooltip away while the pointer rests on it, the sentence is seen whole, and it comes back when the pointer enters again', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    // The whole graph shown, so that no card lies under the panel.
    await page.getByRole('button', { name: 'Fit to view', exact: true }).click()
    await clickCard(page, 'answer')
    await clickCard(page, 'route', ['Shift'])
    await clickCard(page, 'declined', ['Shift'])
    await expect(saidOf(page)).toHaveText('3 nodes chosen')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('3 nodes copied from version 1.')
    await checkAnswered(page)

    const paste = pasteOf(page)
    await paste.hover()
    await expect(tipOf(page)).toHaveText(/^Paste 3 nodes answer, route and declined\s*Ctrl\+V$/)

    await paste.click()
    await expect(saidOf(page)).toHaveText(/^Pasted 3 nodes as answer-2, route-2 and declined-2\. /)
    await checkAnswered(page)
    await expect(tipOf(page)).toHaveCount(0)
    await expect(paste).toBeFocused()
    expect(await lineSeen(page)).toEqual({ start: true, end: true })
    await scan(page)

    // The pointer leaves while the focus stays on Paste: still away. It enters again: back.
    await page.mouse.move(5, 895)
    await expect(tipOf(page)).toHaveCount(0)
    await paste.hover()
    await expect(tipOf(page)).toHaveText(/^Paste 3 nodes answer, route and declined\s*Ctrl\+V$/)
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without (each tried by hand): `pressed.value = way` in press() of EditBar.vue (Undo's tooltip still stands over the
  // start of the status line); the line of press() that clears `pressed` when the button cannot act (pressed again, now inert,
  // Undo shows no tooltip).
  test('Undo clicked after a paste puts its tooltip away and the start of the sentence is seen; pressed again, inert, it shows its reason', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await page.keyboard.press('Control+c')
    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted answer as answer-2.')
    await checkAnswered(page)

    await undoOf(page).hover()
    await expect(tipOf(page)).toContainText('Undo: paste answer-2')
    await undoOf(page).click()
    await expect(saidOf(page)).toHaveText('Undone: paste answer-2.')
    await checkAnswered(page)
    await expect(tipOf(page)).toHaveCount(0)
    expect((await lineSeen(page)).start, 'the start of the status line is seen').toBe(true)
    await scan(page)

    // The only edit is undone: Undo cannot act now, and its tooltip is still away. Pressed again where the pointer rests (the
    // click is forced, since an inert button is no enabled element for Playwright), it does nothing and shows why.
    await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
    await undoOf(page).click({ force: true })
    await expect(tipOf(page)).toHaveText('Nothing to undo.')
    await expect(saidOf(page)).toHaveText('Undone: paste answer-2.')
    await scan(page)
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without (each tried by hand): `pressed.value = way` in press() of EditBar.vue (after Enter the tooltip `Copy answer`
  // stands by the focus); the clearing of `pressed` in focusOn(), by which the tooltip comes back when the focus does (after
  // Shift+Tab and Tab Copy has the focus and no tooltip).
  test('by the keyboard: Copy reached by Tab shows its tooltip, Enter puts it away with the focus kept, and Shift+Tab then Tab bring it back', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await checkAnswered(page)
    await page.mouse.move(5, 895)

    await barButton(page, 'Duplicate').focus()
    await page.keyboard.press('Tab')
    const copy = barButton(page, 'Copy')
    await expect(copy).toBeFocused()
    await expect(tipOf(page)).toHaveText(/^Copy answer\s*Ctrl\+C$/)

    await page.keyboard.press('Enter')
    await expect(saidOf(page)).toHaveText('answer copied.')
    await expect(tipOf(page)).toHaveCount(0)
    await expect(copy).toBeFocused()
    await scan(page)

    await page.keyboard.press('Shift+Tab')
    await expect(barButton(page, 'Duplicate')).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(copy).toBeFocused()
    await expect(tipOf(page)).toHaveText(/^Copy answer\s*Ctrl\+C$/)
  })

  // Fails without: the focused button read in `shown` of EditBar.vue when the pointer's tooltip is the one a press put away
  // (tried by hand on the code found, `hovered ?? focused` alone: after Shift+Tab Copy has the focus and no tooltip).
  test('Paste clicked, then Shift+Tab with the pointer still on Paste: Copy, focused, shows its tooltip alone; Tab back to Paste shows Paste\'s', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('answer copied.')
    await checkAnswered(page)

    const paste = pasteOf(page)
    await paste.hover()
    await paste.click()
    await expect(saidOf(page)).toHaveText('Pasted answer as answer-2.')
    await checkAnswered(page)
    await expect(tipOf(page)).toHaveCount(0)

    await page.keyboard.press('Shift+Tab')
    const copy = barButton(page, 'Copy')
    await expect(copy).toBeFocused()
    await expect(tipOf(page)).toHaveText(/^Copy answer-2\s*Ctrl\+C$/)
    await expect(barOf(page).locator('[role="tooltip"]:visible')).toHaveCount(1)
    await scan(page)

    // The focus comes back to Paste: its tooltip comes back, the pointer's, and only it stands.
    await page.keyboard.press('Tab')
    await expect(paste).toBeFocused()
    await expect(tipOf(page)).toHaveText(/^Paste answer\s*Ctrl\+V$/)
    await expect(barOf(page).locator('[role="tooltip"]:visible')).toHaveCount(1)
    expect(await settled(layouts)).toEqual([])
  })

  // A pin: a press of a button that cannot act runs no command, and puts the reason away no more than its hover did.
  test('Paste with nothing copied, hovered and clicked, keeps its tooltip, the reason', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await checkAnswered(page)
    const paste = pasteOf(page)
    await paste.hover()
    await expect(tipOf(page)).toHaveText('Nothing is copied yet.')

    // Inert, it is no enabled element for Playwright: the click is forced.
    await paste.click({ force: true })
    await expect(saidOf(page)).toHaveText('answer chosen')
    await expect(tipOf(page)).toHaveText('Nothing is copied yet.')
    await scan(page)
  })
})

test.describe('a tooltip of the bar after a press, for one who may only arrange, at 1024 px', () => {
  test.use({ viewport: { width: 1024, height: 900 }, extraHTTPHeaders: ARRANGER })

  // Fails without: `pressed.value = way` in press() of EditBar.vue, by which a press puts the tooltip away (tried by hand:
  // `Copy start` still stands after the click).
  test('Copy clicked puts its tooltip away, the line on its own row under the buttons', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Copy'])
    await checkAnswered(page)
    const copy = barButton(page, 'Copy')
    await copy.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText(/^Copy start\s*Ctrl\+C$/)

    await copy.click()
    await expect(saidOf(page)).toHaveText('start copied.')
    await expect(barOf(page).getByRole('tooltip')).toHaveCount(0)
    expect(await lineSeen(page)).toEqual({ start: true, end: true })
    await scan(page)
    expect(await settled(layouts)).toEqual([])
  })
})

test.describe('Paste in the menus', () => {
  // Fails without (each tried by hand): Paste of nodeMenu() for one who may edit (tried before it was written: no item Paste); the
  // `paste` branch of nodeAction() in Canvas.vue (the action falls to the last branch, Delete: `Deleted answered …`). The menu's
  // nodes given to pasteAt() as `beside` is reasoned: the menu on answered has chosen answered alone, so the choice is the same.
  test('Node answered holds Paste after Copy with its key; it pastes right of answered, and the drawing has the focus', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)

    await rightClick(page, 'answered')
    await expect(menuOf(page, 'Node answered')).toBeVisible()
    expect(await itemsOf(page, 'Node answered')).toEqual(['Open settings', 'Rename', '—', 'Copy', 'Paste', 'Duplicate', '—', 'Disconnect all', 'Delete'])
    const item = itemOf(page, 'Node answered', 'Paste')
    await expect(item).toHaveAttribute('aria-keyshortcuts', 'Control+V')
    await expect(item.locator('kbd')).toHaveText('Ctrl+V')
    await expect(item).not.toHaveAttribute('aria-disabled', 'true')
    await scan(page)

    await item.click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await checkAnswered(page)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'declined-2')
    const beside = await drawnBox(page, ['answered'])
    const pasted = await drawnBox(page, ['route-2', 'declined-2'])
    expect(pasted.left, 'the pasted right of answered').toBeGreaterThan(beside.right)
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without (each tried by hand): Paste of canvasMenu() (no item `Paste 2 nodes route and declined`); the menu's `point`
  // given to pasteAt() by canvasAction() in Canvas.vue (with the drawing's middle for it, the group's middle is not at the point).
  test('the canvas\'s menu holds Paste 2 nodes route and declined first; it pastes with the group\'s middle where it was right-clicked', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)
    await checkAnswered(page)

    const point = await bareGround(page)
    const at = await inDrawing(page, point)
    await page.mouse.click(point.x, point.y, { button: 'right' })
    await expect(menuOf(page, 'Canvas')).toBeVisible()
    await expect(menuOf(page, 'Canvas').getByRole('menuitem')).toHaveText([/^Paste 2 nodes route and declined\s*Ctrl\+V$/, 'Fit to view', 'Tidy up'])
    const item = itemOf(page, 'Canvas', 'Paste 2 nodes route and declined')
    await expect(item).toHaveAttribute('aria-keyshortcuts', 'Control+V')
    await scan(page)

    await item.click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await checkAnswered(page)
    expect(await chosenOptions(page)).toEqual(['declined-2', 'route-2'])
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'declined-2')

    // The group's middle at the point, moved down until clear: sideways it is at the point, within the rounding of its corner.
    const pasted = await drawnBox(page, ['route-2', 'declined-2'])
    expect(Math.abs((pasted.left + pasted.right) / 2 - at.x), `the group's middle ${(pasted.left + pasted.right) / 2} at the point ${at.x}`).toBeLessThanOrEqual(2)
    expect(pasted.top + 1, 'the group at the point or below it').toBeGreaterThanOrEqual(at.y - (pasted.bottom - pasted.top) / 2)
    expect(await settled(layouts)).toEqual([])
  })

  // Fails without: the `reason` of the canvas's Paste given by `canvasPaste` in Canvas.vue (tried by hand with null: the item is
  // not aria-disabled). The `copied` reason of nodeMenu()'s Paste is reasoned here (menus.test.ts holds and watched the line).
  test('with nothing copied the node\'s and the canvas\'s Paste are inert, saying Nothing is copied yet., and axe passes', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)

    await rightClick(page, 'route')
    const item = itemOf(page, 'Node route', 'Paste')
    await expect(item).toHaveAttribute('aria-disabled', 'true')
    await expect(item).toHaveAccessibleDescription('Nothing is copied yet.')
    await expect(itemOf(page, 'Node route', 'Open settings')).toBeFocused()
    await scan(page)
    // Inert, it is no enabled element for Playwright: the click is forced.
    await item.click({ force: true })
    await expect(menuOf(page, 'Node route')).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(anyMenu(page)).toHaveCount(0)

    const point = await bareGround(page)
    await page.mouse.click(point.x, point.y, { button: 'right' })
    const ground = itemOf(page, 'Canvas', 'Paste')
    await expect(ground).toHaveAttribute('aria-disabled', 'true')
    await expect(ground).toHaveAccessibleDescription('Nothing is copied yet.')
    await expect(ground).toHaveAttribute('aria-keyshortcuts', 'Control+V')
    await scan(page)
    await ground.click({ force: true })
    await expect(menuOf(page, 'Canvas')).toBeVisible()
    await expect(cards(page)).toHaveCount(5)
  })

  // Fails without: rows.focusRow() of the last pasted in pasteAt() of Canvas.vue (tried by hand: the focus is not on route-2's row).
  test('at 375 px the list\'s ⋯ of route holds Paste, which pastes route-2, the focus on its row, and nothing scrolls sideways', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await opened(page)
    const toList = page.getByRole('button', { name: 'Show as a list' })

    if (await toList.isVisible()) {
      await toList.click()
    }

    await dotsOf(page, 'route').click()
    await itemOf(page, 'Node route', 'Copy').click()
    await expect(saidOf(page)).toHaveText('route copied.')

    await dotsOf(page, 'route').click()
    await expect(itemOf(page, 'Node route', 'Paste')).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await itemOf(page, 'Node route', 'Paste').click()
    await expect(saidOf(page)).toHaveText('Pasted route as route-2.')
    await expect(rowOf(page, 'route-2')).toBeFocused()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })

  // Fails without: giveBack(was) in the `paste` branch of nodeAction() in Canvas.vue when pasteAt() pastes nothing (tried by hand:
  // the focus falls to the body). The bar's Paste and Ctrl+V, which paste nothing here too, keep the focus where it was: a pin.
  test('with start alone copied, Node answer\'s Paste says start was not pasted and gives the focus back to the drawing; the bar and Ctrl+V keep theirs', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'start')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('start copied.')

    await rightClick(page, 'answer')
    await expect(itemOf(page, 'Node answer', 'Paste')).not.toHaveAttribute('aria-disabled', 'true')
    await scan(page)
    await itemOf(page, 'Node answer', 'Paste').click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('start was not pasted: a graph has one trigger.')
    await expect(cards(page)).toHaveCount(5)
    await expect(listboxOf(page)).toBeFocused()
    await activeIs(page, 'answer')
    await scan(page)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('start was not pasted: a graph has one trigger.')
    await expect(listboxOf(page)).toBeFocused()

    await pasteOf(page).click()
    await expect(cards(page)).toHaveCount(5)
    await expect(pasteOf(page)).toBeFocused()
  })

  // Fails without: the same giveBack(was) of nodeAction() (tried by hand: the ⋯ has not the focus); giveBack() gives the ⋯ back
  // here by the line the drawing's test tries.
  test('at 375 px with start alone copied, the ⋯ of answer\'s Paste says start was not pasted and gives the focus back to the ⋯', async ({ page }) => {
    await layoutsOf(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await opened(page)
    const toList = page.getByRole('button', { name: 'Show as a list' })

    if (await toList.isVisible()) {
      await toList.click()
    }

    await dotsOf(page, 'start').click()
    await itemOf(page, 'Node start', 'Copy').click()
    await expect(saidOf(page)).toHaveText('start copied.')

    await dotsOf(page, 'answer').click()
    await expect(itemOf(page, 'Node answer', 'Paste')).toBeVisible()
    await scan(page)
    await itemOf(page, 'Node answer', 'Paste').click()
    await expect(anyMenu(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('start was not pasted: a graph has one trigger.')
    await expect(dotsOf(page, 'answer')).toBeFocused()
    await scan(page)
  })
})

test.describe('Paste, as one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: the `reader === 'edit'` of canvasMenu()'s Paste and nodeMenu()'s (menus.test.ts holds the lines); the
  // `refuse: 'paste'` of keyCommand() (keys.test.ts; reasoned here: the line would stay `answer chosen`). That no Paste stands
  // on a bar is a pin: one who may only view has no bar (reasoned: `v-if` of the EditBar in Canvas.vue, which the first test of
  // `as one who may only view` holds).
  test('no bar and no menu holds Paste with something copied, and Ctrl+V says You may not edit this version.', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')
    await expect(barOf(page)).toHaveCount(0)
    await expect(page.getByRole('button', { name: /Paste/ })).toHaveCount(0)

    await rightClick(page, 'route')
    expect(await itemsOf(page, 'Node route')).toEqual(['Open settings', '—', 'Copy'])
    await scan(page)
    await page.keyboard.press('Escape')
    const point = await bareGround(page)
    await page.mouse.click(point.x, point.y, { button: 'right' })
    await expect(menuOf(page, 'Canvas').getByRole('menuitem')).toHaveText(['Fit to view'])
    await scan(page)
    await page.keyboard.press('Escape')

    await clickCard(page, 'answer')
    await expect(saidOf(page)).toHaveText('answer chosen')
    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('You may not edit this version.')
    await expect(cards(page)).toHaveCount(5)
  })
})

test.describe('Paste, as one who may only arrange', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  // Fails without: `pastes` given `editing` by Canvas.vue (tried by hand with `true`: Paste on the arranger's bar).
  test('the bar and the menus hold no Paste with something copied, and Ctrl+V says You may not edit this version.', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Copy'])

    await rightClick(page, 'route')
    expect(await itemsOf(page, 'Node route')).toEqual(['Open settings', '—', 'Copy'])
    await scan(page)
    await page.keyboard.press('Escape')
    const point = await bareGround(page)
    await page.mouse.click(point.x, point.y, { button: 'right' })
    await expect(menuOf(page, 'Canvas').getByRole('menuitem')).toHaveText(['Fit to view', 'Tidy up'])
    await scan(page)
    await page.keyboard.press('Escape')

    await clickCard(page, 'answer')
    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('You may not edit this version.')
    await expect(cards(page)).toHaveCount(5)
    expect(await settled(layouts)).toEqual([])
  })
})

const problemsOf = (page: Page) => page.getByRole('list', { name: 'Problems of the graph' })

/** Chooses check and shout in sketch's version 2 and copies them by Ctrl+C. */
async function copyCheckAndShout(page: Page): Promise<void> {
  await clickCard(page, 'check')
  await clickCard(page, 'shout', ['Shift'])
  await expect(saidOf(page)).toHaveText('2 nodes chosen')
  await page.keyboard.press('Control+c')
  await expect(saidOf(page)).toHaveText('2 nodes copied from version 2.')
  expect(await clipped(page)).toEqual(['check', 'shout'])
}

test.describe('what is copied', () => {
  // A pin (Task 3's review): Fails without the flow's name given to clipOf() by copyNodes() in Canvas.vue (tried by hand with
  // `props.slug` for it: the stored name is `editable`).
  test('a copy stores where it comes from: the flow\'s slug and name, and the version\'s id and number', async ({ page }) => {
    await layoutsOf(page)
    const read = page.waitForResponse((response) => response.request().method() === 'GET' && /\/plexus\/api\/versions\/\d+$/.test(new URL(response.url()).pathname))
    await opened(page)
    const id = Number(/(\d+)$/.exec(new URL((await read).url()).pathname)![1])

    await clickCard(page, 'answer')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('answer copied.')
    const source = await page.evaluate((key) => (JSON.parse(window.sessionStorage.getItem(key)!) as { source: unknown }).source, CLIP_KEY)
    expect(source).toEqual({ flow: { slug: 'editable', name: 'Editable' }, version: { id, number: 1 } })
    await checkAnswered(page)
    await scan(page)
  })

  // A pin (Task 3's review): Fails without the graph as shown, `shownGraph.value`, given to clipOf() by copyNodes() in Canvas.vue
  // (tried by hand with the stored graph, `open.graph`: the copy of done says `Choose a node first.`).
  test('is the graph as shown: answered renamed done and not saved, the copy and the paste carry done', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answered')
    await idField(page).fill('done')
    await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(panelOf(page).getByRole('heading', { name: 'done', level: 2 })).toBeVisible()

    await clickCard(page, 'done')
    await expect(saidOf(page)).toHaveText('done chosen')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('done copied.')
    expect(await clipped(page)).toEqual(['done'])

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted done as done-2.')
    await expect(cardOf(page, 'done-2')).toBeVisible()
    await checkAnswered(page)
    await scan(page)
  })
})

test.describe('another version, another flow, a reload', () => {
  // A pin: Fails without sourceOf()'s answer in Canvas.vue (tried by hand with null: Paste's description names no version). That
  // the copy outlives the picker's opening is the clip's ref, kept by the page.
  test('check and shout copied in sketch\'s version 2 paste into version 1, opened by the picker, from version 2, as the bar says', async ({ page }) => {
    await layoutsOf(page)
    await opened(page, SKETCH_2)
    await copyCheckAndShout(page)

    await page.getByLabel('Version', { exact: true }).selectOption('1')
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Sketch, version 1')
    await ready(page)
    await expect(cards(page)).toHaveCount(2)
    await clickCard(page, 'reply')
    await expect(saidOf(page)).toHaveText('reply chosen')
    await checkAnswered(page)

    const paste = pasteOf(page)
    await expect(paste).not.toHaveAttribute('aria-disabled', 'true')
    await expect(paste).toHaveAccessibleDescription(/^Paste 2 nodes check and shout, from version 2/)
    await paste.hover()
    await expect(barOf(page).getByRole('tooltip')).toHaveText(/^Paste 2 nodes check and shout, from version 2\s*Ctrl\+V$/)
    await scan(page)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes from version 2.')
    await expect(cards(page)).toHaveCount(4)
    expect(await chosenOptions(page)).toEqual(['check', 'shout'])
    await checkAnswered(page)
    await scan(page)
  })

  // A pin: Fails without sourceOf()'s answer in Canvas.vue (tried by hand with null: Paste's description names no flow); the
  // stored clip read at setup, `stored(storage)` of useClipboard() in clipboard.ts (tried by hand with the memory alone: Paste is
  // inert, since the address reads the page again).
  test('the same copy pastes into editable\'s version 1, opened by the address, from Sketch, version 2', async ({ page }) => {
    await layoutsOf(page)
    await opened(page, SKETCH_2)
    await copyCheckAndShout(page)

    await opened(page)
    await clickCard(page, 'route')
    await expect(saidOf(page)).toHaveText('route chosen')
    await checkAnswered(page)
    await expect(pasteOf(page)).toHaveAccessibleDescription(/^Paste 2 nodes check and shout, from Sketch, version 2/)
    await scan(page)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes from Sketch, version 2.')
    await expect(cards(page)).toHaveCount(7)
    expect(await chosenOptions(page)).toEqual(['check', 'shout'])
    await checkAnswered(page)
    await scan(page)
  })

  // A pin: Fails without `stored(storage)` of useClipboard() in clipboard.ts (tried by hand with the memory alone: after the
  // reload Paste is inert).
  test('route and declined copied in editable, the page read again, paste as route-2 and declined-2', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await copyRouteAndDeclined(page)

    await page.reload()
    await ready(page)
    expect(await clipped(page)).toEqual(['route', 'declined'])
    await clickCard(page, 'answered')
    await expect(saidOf(page)).toHaveText('answered chosen')
    await checkAnswered(page)
    await expect(pasteOf(page)).not.toHaveAttribute('aria-disabled', 'true')
    await expect(pasteOf(page)).toHaveAccessibleDescription(/^Paste 2 nodes route and declined(?!,)/)
    await scan(page)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await expect(cards(page)).toHaveCount(7)
    await checkAnswered(page)
    await scan(page)
  })

  // A pin of 6.7's knowledge: the config is pasted as it is, and the check of the target answers for it. Fails without sourceOf()'s
  // answer in Canvas.vue (tried by hand with null: `Pasted answer as answer-2.`); `stored(storage)` of useClipboard() in
  // clipboard.ts (tried by hand with the memory alone: `Nothing is copied yet: …`). The save is read, never pressed.
  test('answer copied in editable pastes into shapable as answer-2, from Editable, version 1; the check names the knowledge base site as its problem, and the save waits', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'answer')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('answer copied.')

    await opened(page, SHAPABLE)
    await clickCard(page, 'answered')
    await expect(saidOf(page)).toHaveText('answered chosen')
    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted answer from Editable, version 1 as answer-2.')
    await checkAnswered(page)

    await expect(problemsOf(page).getByRole('button', { name: 'answer-2: knowledge "site" is not in this version.', exact: true })).toBeVisible()
    const save = page.getByRole('button', { name: /^Save as version \d+$/ })
    await expect(save).toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
    await scan(page)
  })
})

test.describe('a storage that cannot be trusted', () => {
  // A pin: Fails without the `catch` around the storage's setItem() in copy() of clipboard.ts (tried by hand: the refusal is
  // thrown out of copyNodes(), and the line never says `route copied.`).
  test('with a storage that refuses, a copy then a paste in the same page work, and nothing is said of the storage', async ({ page }) => {
    await layoutsOf(page)
    await page.addInitScript(() => {
      Storage.prototype.setItem = () => {
        throw new DOMException('The quota has been exceeded.', 'QuotaExceededError')
      }
    })
    await opened(page)
    await clickCard(page, 'route')

    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')
    expect(await clipped(page)).toBeNull()
    await expect(pasteOf(page)).not.toHaveAttribute('aria-disabled', 'true')

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted route as route-2.')
    await expect(cards(page)).toHaveCount(6)
    await checkAnswered(page)
    await expect(page.locator('body')).not.toContainText(/storage/i)
    await scan(page)
  })

  /** A clip as the storage would hold one: a condition gate whose else leads to an output note, copied from another flow. */
  const GOOD = {
    plexus: 'nodes',
    v: 1,
    source: { flow: { slug: 'greeter', name: 'Greeter' }, version: { id: 7, number: 3 } },
    nodes: [
      { id: 'gate', type: 'condition', known: true, trigger: false, calls_model: false, ports: ['yes', 'else'], config: { cases: [{ port: 'yes', path: 'input.text', equals: 'hi' }] }, at: { x: 0, y: 0 } },
      { id: 'note', type: 'output', known: true, trigger: false, calls_model: false, ports: [], config: { text: 'Hello.' }, at: { x: 320, y: 0 } },
    ],
    edges: [{ from: 'gate', port: 'else', to: 'note' }],
  }

  /** Writes the text under the clipboard's key, before the page is read again. */
  async function storedThenReloaded(page: Page, text: string): Promise<void> {
    await page.evaluate(([key, value]) => window.sessionStorage.setItem(key, value), [CLIP_KEY, text] as const)
    await page.reload()
    await ready(page)
  }

  // A pin of the stored value read back, so that the tests below fail by their one fault alone. Fails without `stored(storage)`
  // of useClipboard() in clipboard.ts (tried by hand with the memory alone: Paste is inert).
  test('a stored value that is a clip is read back: Paste names gate and note, and pastes them', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await storedThenReloaded(page, JSON.stringify(GOOD))
    await clickCard(page, 'route')
    await expect(pasteOf(page)).not.toHaveAttribute('aria-disabled', 'true')
    await expect(pasteOf(page)).toHaveAccessibleDescription(/^Paste 2 nodes gate and note, from Greeter, version 3/)

    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes from Greeter, version 3.')
    await expect(cards(page)).toHaveCount(7)
    await checkAnswered(page)
    await scan(page)
  })

  const BAD: { what: string; text: string; without: string }[] = [
    { what: 'not JSON', text: '{"plexus":"nodes",', without: 'the `try` around JSON.parse() in stored()' },
    { what: 'without the mark', text: JSON.stringify({ ...GOOD, plexus: undefined }), without: "`value.plexus !== 'nodes'` of clipFrom()" },
    {
      what: 'with an id a.b',
      text: JSON.stringify({ ...GOOD, nodes: [{ ...GOOD.nodes[0], id: 'a.b' }, GOOD.nodes[1]], edges: [{ from: 'a.b', port: 'else', to: 'note' }] }),
      without: '`!isId(id)` of nodeFrom()',
    },
    { what: 'with a config that is a list', text: JSON.stringify({ ...GOOD, nodes: [GOOD.nodes[0], { ...GOOD.nodes[1], config: ['Hello.'] }] }), without: '`!isRecord(config)` of nodeFrom()' },
    {
      what: 'with a connection to a node outside',
      text: JSON.stringify({ ...GOOD, edges: [...GOOD.edges, { from: 'gate', port: 'yes', to: 'route' }] }),
      without: '`!ids.has(one.from) || !ids.has(one.to)` of clipFrom()',
    },
  ]

  // Pins, one for each value: each Fails without its `without`, a line of clipboard.ts (each tried by hand: Paste is not inert;
  // not JSON, the page draws no card), kept as the test's annotation.
  for (const bad of BAD) {
    test(`a stored value ${bad.what} is nothing copied: Paste is inert, saying Nothing is copied yet., and Ctrl+V says how to copy`, async ({ page }) => {
      test.info().annotations.push({ type: 'Fails without', description: bad.without })
      await layoutsOf(page)
      await opened(page)
      await storedThenReloaded(page, bad.text)
      await clickCard(page, 'route')
      await expect(saidOf(page)).toHaveText('route chosen')

      await expect(pasteOf(page)).toHaveAttribute('aria-disabled', 'true')
      await expect(pasteOf(page)).toHaveAccessibleDescription('Nothing is copied yet.')
      await page.keyboard.press('Control+v')
      await expect(saidOf(page)).toHaveText('Nothing is copied yet: copy nodes with Ctrl+C or Copy first.')
      await expect(cards(page)).toHaveCount(5)
      await checkAnswered(page)
      await scan(page)
    })
  }

  // A pin of sessionStorage's own behaviour (Q5): a page of its own has a storage of its own. Fails without the tab's
  // sessionStorage as useClipboard()'s storage in clipboard.ts (tried by hand with `window.localStorage`: the other page's Paste
  // names route).
  test('another tab does not see the copy: a second page of the same browser has Paste inert, saying Nothing is copied yet.', async ({ page, context }) => {
    await layoutsOf(page)
    await opened(page)
    await clickCard(page, 'route')
    await page.keyboard.press('Control+c')
    await expect(saidOf(page)).toHaveText('route copied.')

    const other = await context.newPage()
    await layoutsOf(other)
    await opened(other)
    await clickCard(other, 'answer')
    await expect(saidOf(other)).toHaveText('answer chosen')
    expect(await clipped(other)).toBeNull()
    await expect(pasteOf(other)).toHaveAttribute('aria-disabled', 'true')
    await expect(pasteOf(other)).toHaveAccessibleDescription('Nothing is copied yet.')
    await checkAnswered(other)
    await scan(other)
    await other.unrouteAll({ behavior: 'ignoreErrors' })
    await other.close()
  })

  // A pin: no line of the page sends the clip, so none is taken out for it (reasoned). Fails without (each tried by hand): the
  // clip kept out of the check's body (with the stored clip added to it, the body holds `"plexus":"nodes"`); the tab's own
  // storage for the clip (with a copy written to `window.localStorage` too, the line of the local storage fails, the first one
  // read). The check's body is the graph being edited, which holds the pasted nodes: the graph, not the clip.
  test('no request carries the copy: over a copy and a paste the one request that is not a read is the graph\'s check', async ({ page }) => {
    await layoutsOf(page)
    await opened(page)
    await checkAnswered(page)
    const sent: Request[] = []
    page.on('request', (request) => sent.push(request))

    await copyRouteAndDeclined(page)
    await page.keyboard.press('Control+v')
    await expect(saidOf(page)).toHaveText('Pasted 2 nodes as route-2 and declined-2.')
    await checkAnswered(page)

    const local = await page.evaluate(() => Object.keys(window.localStorage).map((key) => `${key}=${window.localStorage.getItem(key)}`))
    expect(local.filter((entry) => entry.includes(CLIP_KEY) || entry.includes('"plexus":"nodes"')), 'the local storage holds no clip').toEqual([])

    const stored = (await page.evaluate((key) => window.sessionStorage.getItem(key), CLIP_KEY))!
    expect(stored).toContain('"plexus":"nodes"')
    const writes = sent.filter((request) => request.method() !== 'GET').map((request) => `${request.method()} ${new URL(request.url()).pathname}`)
    expect(writes.length, 'the check was sent').toBeGreaterThan(0)
    expect([...new Set(writes)]).toEqual(['POST /plexus/api/graphs/check'])

    for (const request of sent) {
      const said = `${request.url()} ${JSON.stringify(await request.allHeaders())}`
      expect(said).not.toContain(CLIP_KEY)
      expect(said).not.toContain(stored)
      expect(said).not.toContain(encodeURIComponent(stored))
      const body = request.postData() ?? ''
      expect(body, `the body of ${request.method()} ${request.url()}`).not.toContain('"plexus":"nodes"')
      expect(body, `the body of ${request.method()} ${request.url()}`).not.toContain(CLIP_KEY)
    }

    expect(new URL(page.url()).pathname).toBe(PATH)
  })
})
