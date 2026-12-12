import { expect, test, type APIRequestContext, type Page, type Request } from '@playwright/test'

// Against the demo's seeded database (workbench/database/seeders/DemoSeeder.php), which is new for every run of
// `make ui-e2e`: the flow `decide` (five nodes, four connections, one run by hand and the runs of one evaluation),
// the flow `sketch` (two small versions), the flow `revised` (three, which changes.spec.ts compares), and the flow
// `stored`, which this application cannot run.
//
// The demo has no login: it allows `changePlexus` unless a request carries the header below (workbench/app/Providers),
// so a test that sends it is one who may only view.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

type Positions = Record<string, { x: number; y: number }>

// The tests of this file share one database and run in the order written: `decide`'s version 1 has no saved
// arrangement until the first test opens it (as one who may change; a viewer stores nothing), and a later test reads what an earlier one stored. Nothing else of the
// suite opens that canvas as one who may change (accessibility.spec.ts scans `sketch`), so the order is the only
// coupling. The picker and the stored flow are tests of their own flows.
test.describe.configure({ mode: 'serial' })

const canvasPath = (slug: string, number: number) => `/plexus/flows/${slug}/versions/${number}`
const cards = (page: Page) => page.locator('.vue-flow__node')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${JSON.stringify(id).slice(1, -1)}"]`)
/** The selected node's panel, the page's one complementary region; it is named by its heading, the node's id. */
const panelOf = (page: Page) => page.getByRole('complementary')
/** The layout's own status line, under the graph, found by its name: the graph's own sentence is a status of the region too. */
const statusOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })
const toolbarOf = (page: Page) => page.getByRole('toolbar', { name: 'View' })
const isLayout = (request: Request) => request.method() === 'PUT' && /\/api\/versions\/\d+\/layout$/.test(request.url())

async function version(request: APIRequestContext, slug: string, number: number): Promise<{ id: number; graph: { nodes: { id: string; ports: string[] }[]; edges: unknown[] }; positions: Positions }> {
  const versions = (await (await request.get(`/plexus/api/flows/${slug}/versions`)).json()) as { versions: { id: number; number: number }[] }
  const id = versions.versions.find((one) => one.number === number)!.id
  const read = (await (await request.get(`/plexus/api/versions/${id}`)).json()) as { version: { graph: { nodes: { id: string; ports: string[] }[]; edges: unknown[] }; positions: Positions } }

  return { id, ...read.version }
}

/** Where every drawn card sits, in the drawing's own units: read from the cards' transforms, so zoom and panning do not matter. */
async function placed(page: Page): Promise<Positions> {
  return cards(page).evaluateAll((all) =>
    Object.fromEntries(
      all.map((card) => {
        const matrix = new DOMMatrix((card as HTMLElement).style.transform)

        return [card.getAttribute('data-id')!, { x: matrix.m41, y: matrix.m42 }]
      }),
    ),
  )
}

function expectSame(found: Positions, wanted: Positions, tolerance = 1.5): void {
  expect(Object.keys(found).sort()).toEqual(Object.keys(wanted).sort())

  for (const [id, at] of Object.entries(wanted)) {
    expect(Math.abs(found[id]!.x - at.x), `${id}.x`).toBeLessThanOrEqual(tolerance)
    expect(Math.abs(found[id]!.y - at.y), `${id}.y`).toBeLessThanOrEqual(tolerance)
  }
}

/** The page has drawn what it read: every card is there, with its connections. */
async function drawn(page: Page, nodes: number, edges: number): Promise<void> {
  await expect(cards(page)).toHaveCount(nodes)
  await expect(page.locator('.vue-flow__edge-path')).toHaveCount(edges)
}

/**
 * Waits, for real, and then the test asserts that nothing was sent: a request that is delayed or debounced still has
 * this long to show itself. (`networkidle` is no wait here: a page that has already been idle resolves at once.)
 */
async function quiet(page: Page, ms = 600): Promise<void> {
  await page.waitForTimeout(ms)
}

/**
 * A request of the page that no route matches, awaited to its answer: the demo answers one request at a time, so when it
 * is back any request the page made before it has been sent (and the page has had its answer). For a test that waits twice
 * to see nothing sent: it is the proof of the first window, the `quiet` of the second stays; no timer of the page sits
 * in either window (a layout is sent at once, a check only for an edit).
 */
const applied = (page: Page): Promise<void> =>
  page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })

/** Whether the card lies whole inside the drawing's box. */
async function shown(page: Page, id: string): Promise<boolean> {
  const frame = (await page.locator('.vue-flow').boundingBox())!
  const box = (await cardOf(page, id).boundingBox())!

  return box.x >= frame.x && box.y >= frame.y && box.x + box.width <= frame.x + frame.width && box.y + box.height <= frame.y + frame.height
}

/**
 * Takes a card by its header and drops it elsewhere. A canvas opens at 100% from the flow's start, so a card further
 * along may be out of view: the reader presses "Fit to view" first, and so does this.
 */
async function drag(page: Page, id: string, by: { x: number; y: number }): Promise<void> {
  if (!(await shown(page, id))) {
    await toolbarOf(page).getByRole('button', { name: 'Fit to view' }).click()
    await expect.poll(() => shown(page, id)).toBe(true)
  }

  const box = (await cardOf(page, id).boundingBox())!
  // The header, away from the ports: where a card is taken.
  const from = { x: box.x + box.width / 2, y: box.y + 14 }

  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + by.x / 2, from.y + by.y / 2, { steps: 5 })
  await page.mouse.move(from.x + by.x, from.y + by.y, { steps: 5 })
  await page.mouse.up()
}

/** Every card lies whole inside the drawing's box: the view was fitted to them. */
async function everyCardShown(page: Page): Promise<void> {
  await expect
    .poll(async () => {
      const frame = (await page.locator('.vue-flow').boundingBox())!
      const boxes = await cards(page).evaluateAll((all) => all.map((card) => card.getBoundingClientRect().toJSON() as DOMRect))

      return boxes.filter((box) => box.left < frame.x - 0.5 || box.top < frame.y - 0.5 || box.right > frame.x + frame.width + 0.5 || box.bottom > frame.y + frame.height + 0.5).length
    })
    .toBe(0)
}

async function noScrollOfThePage(page: Page): Promise<void> {
  const [scrolls, shown] = await page.evaluate(() => [
    document.documentElement.scrollWidth - document.documentElement.clientWidth,
    document.documentElement.clientWidth,
  ])

  expect(shown).toBe(375)
  expect(scrolls).toBeLessThanOrEqual(0)
}

test.describe('as one who may only view, before any arrangement is stored', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('a flow without a stored arrangement is placed for the eyes and nothing is saved', async ({ page }) => {
    const sent: Request[] = []
    page.on('request', (request) => request.method() !== 'GET' && sent.push(request))
    // Nobody has stored an arrangement of this version yet (the picker's test, below, is the first to open it as one
    // who may change): one who may change would save it now, one who may only view sends nothing.
    await page.goto(canvasPath('sketch', 2))
    await drawn(page, 4, 3)
    await expect(statusOf(page)).toHaveText('')
    await quiet(page)

    expect(sent).toEqual([])
  })
})

// What the first test finds, for the ones after it.
let first: Positions = {}

test.describe('as one who may change', () => {
  test('on the first opening the layout is saved, once, and no card lies on another', async ({ page }) => {
    const puts: Request[] = []
    page.on('request', (request) => isLayout(request) && puts.push(request))
    const answered = page.waitForResponse((response) => isLayout(response.request()))

    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    await expect(statusOf(page)).toHaveText('Layout saved.')
    await quiet(page)

    expect(puts).toHaveLength(1)
    expect(puts[0]!.headers()['x-xsrf-token'] ?? '').not.toBe('')
    expect((await answered).status()).toBe(200)

    const boxes = await cards(page).evaluateAll((all) =>
      all.map((card) => {
        const box = card.getBoundingClientRect()

        return { id: card.getAttribute('data-id')!, left: box.left, top: box.top, right: box.right, bottom: box.bottom }
      }),
    )
    expect(boxes).toHaveLength(5)

    for (const [i, a] of boxes.entries()) {
      for (const b of boxes.slice(i + 1)) {
        const apart = a.right <= b.left + 0.5 || b.right <= a.left + 0.5 || a.bottom <= b.top + 0.5 || b.bottom <= a.top + 0.5
        expect(apart, `${a.id} and ${b.id} do not meet`).toBe(true)
      }
    }

    first = await placed(page)
    // What was sent is what is stored: the API gives it back.
    expectSame((await version(page.request, 'decide', 1)).positions, first)
  })

  test('the canvas of the flow shows each node as a card with its ports, and says what it holds', async ({ page }) => {
    const read = await version(page.request, 'decide', 1)
    await page.goto(canvasPath('decide', 1))

    await expect(page.getByRole('heading', { name: 'Decide, then act, version 1', level: 1 })).toBeVisible()
    await drawn(page, 5, 4)
    expect(read.graph.nodes).toHaveLength(5)
    expect(read.graph.edges).toHaveLength(4)

    for (const node of read.graph.nodes) {
      const text = (await cardOf(page, node.id).innerText()).split('\n').map((line) => line.trim())
      expect(text, node.id).toContain(node.id)

      for (const port of node.ports) {
        expect(text, `${node.id}.${port}`).toContain(port)
      }
    }

    await expect(page.getByText('The graph is valid: 5 nodes, 4 connections, 1 node calls a model.')).toBeVisible()
    // The trigger is chosen when the page opens; the panel holds what the version stores for it.
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
  })

  test('a plain click on a card selects it, shows its settings in a form and saves nothing', async ({ page }) => {
    const sent: Request[] = []
    page.on('request', (request) => request.method() !== 'GET' && sent.push(request))
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)

    await cardOf(page, 'decide').click()
    await expect(panelOf(page).getByRole('heading', { name: 'decide', level: 2 })).toBeVisible()
    // Named by its heading, and a tab stop: on a screen this wide it scrolls on its own.
    await expect(page.getByRole('complementary', { name: 'decide' })).toHaveAttribute('tabindex', '0')
    // One who may change sees the settings as a form: the instructions are the value of a field, not a line of text.
    await expect(panelOf(page).getByLabel('Instructions', { exact: true })).toHaveValue('Decide whether to answer, using only the documents.')
    await expect(panelOf(page).getByText('Settings, as stored')).toHaveCount(0)
    await expect(panelOf(page).getByText('Calls a model', { exact: true })).toHaveCount(0)
    await quiet(page)

    expect(sent).toEqual([])
    expectSame(await placed(page), first)
  })

  test('a card dropped somewhere else stays there after a reload', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    const before = await placed(page)

    const saved = page.waitForResponse((response) => isLayout(response.request()))
    await drag(page, 'answered', { x: 90, y: 70 })
    expect((await saved).status()).toBe(200)
    await expect(statusOf(page)).toHaveText('Layout saved.')

    const after = await placed(page)
    expect(Math.abs(after.answered!.x - before.answered!.x) + Math.abs(after.answered!.y - before.answered!.y)).toBeGreaterThan(20)
    for (const id of ['start', 'decide', 'route', 'declined']) {
      expectSame({ [id]: after[id]! }, { [id]: before[id]! })
    }

    await page.reload()
    await drawn(page, 5, 4)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    expectSame(await placed(page), after)
    expectSame((await version(page.request, 'decide', 1)).positions, after)
  })

  test('"Tidy up" puts the cards back as they were placed, saves that, and it survives a reload', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    // The previous test left a card elsewhere.
    expect(Math.abs((await placed(page)).answered!.x - first.answered!.x) + Math.abs((await placed(page)).answered!.y - first.answered!.y)).toBeGreaterThan(20)

    const saved = page.waitForResponse((response) => isLayout(response.request()))
    await page.getByRole('button', { name: 'Tidy up' }).click()
    expect((await saved).status()).toBe(200)
    await expect(statusOf(page)).toHaveText('Layout saved.')
    expectSame(await placed(page), first)

    await page.reload()
    await drawn(page, 5, 4)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    expectSame(await placed(page), first)
    expectSame((await version(page.request, 'decide', 1)).positions, first)
  })

  test('Undo and Redo on the edit bar put back a drag and a tidy, save each, and fit the view after a tidy\'s', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    const bar = page.getByRole('toolbar', { name: 'Edit the drawing' })
    const undo = bar.getByRole('button', { name: 'Undo', exact: true })
    const redo = bar.getByRole('button', { name: 'Redo', exact: true })
    const said = page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Edits', exact: true })
    const tidyUp = page.getByRole('button', { name: 'Tidy up' })
    const zoomIn = async () => {
      // Far in, so that a view left as it was would show only part of the cards.
      for (let i = 0; i < 6; i++) {
        await toolbarOf(page).getByRole('button', { name: 'Zoom in' }).click()
      }
    }
    const stored = async (action: () => Promise<void>) => {
      const saved = page.waitForResponse((response) => isLayout(response.request()))
      await action()
      expect((await saved).status()).toBe(200)
      await expect(statusOf(page)).toHaveText('Layout saved.')
    }
    await expect(undo).toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByRole('button', { name: 'Undo tidy up' })).toHaveCount(0)

    await stored(() => drag(page, 'answered', { x: 90, y: 70 }))
    const arranged = await placed(page)
    expect(Math.abs(arranged.answered!.x - first.answered!.x) + Math.abs(arranged.answered!.y - first.answered!.y)).toBeGreaterThan(20)

    await zoomIn()
    await stored(() => tidyUp.click())
    expectSame(await placed(page), first)
    await everyCardShown(page)

    await zoomIn()
    await stored(() => undo.click())
    await expect(said).toHaveText('Undone: tidy up.')
    expectSame(await placed(page), arranged)
    await everyCardShown(page)

    await stored(() => undo.click())
    await expect(said).toHaveText('Undone: move answered.')
    expectSame(await placed(page), first)

    await stored(() => redo.click())
    await expect(said).toHaveText('Redone: move answered.')
    expectSame(await placed(page), arranged)

    await zoomIn()
    await stored(() => redo.click())
    await expect(said).toHaveText('Redone: tidy up.')
    expectSame(await placed(page), first)
    await everyCardShown(page)
    expectSame((await version(page.request, 'decide', 1)).positions, first)

    // The history lives in the page: a reload shows what was stored and nothing to undo.
    await page.reload()
    await drawn(page, 5, 4)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    await expect(page.getByRole('toolbar', { name: 'Edit the drawing' }).getByRole('button', { name: 'Undo', exact: true })).toHaveAttribute('aria-disabled', 'true')
    expectSame(await placed(page), first)
    expectSame((await version(page.request, 'decide', 1)).positions, first)
  })

  test('a save without the token is refused', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    const { id } = await version(page.request, 'decide', 1)

    const bare = await page.request.put(`/plexus/api/versions/${id}/layout`, { data: { positions: {} }, headers: { Accept: 'application/json' } })
    expect(bare.status()).toBe(419)

    const fetched = await page.evaluate(
      async (address) =>
        (await fetch(address, { method: 'PUT', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{"positions":{}}' })).status,
      `/plexus/api/versions/${id}/layout`,
    )
    expect(fetched).toBe(419)
    // Nothing was stored by either.
    expectSame((await version(page.request, 'decide', 1)).positions, first)
  })

  test('tabbing through the page stops once in the drawing, on the list of options The drawing, and never inside it', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    await quiet(page)

    const stops: { list: boolean; inside: boolean; name: string }[] = []

    const tab = async () => {
      await page.keyboard.press('Tab')
      stops.push(
        await page.evaluate(() => {
          const here = document.activeElement
          const label = (here?.getAttribute('aria-label') || here?.textContent || here?.tagName || '').trim().replace(/\s+/g, ' ').slice(0, 40)
          const list = here?.getAttribute('role') === 'listbox' && here.getAttribute('aria-label') === 'The drawing'

          return { list, inside: here !== null && !list && here.closest('[aria-hidden="true"], .vue-flow, [role="listbox"]') !== null, name: label }
        }),
      )
    }

    // On to Show as a list, whatever the number of stops before it, and to the stop after it; a limit keeps a lost stop from running on.
    for (let i = 0; i < 80 && stops.at(-1)?.name !== 'Show as a list'; i++) {
      await tab()
    }
    await tab()

    expect(stops.filter((stop) => stop.inside)).toEqual([])
    expect(stops.filter((stop) => stop.list)).toHaveLength(1)
    const names = stops.map((stop) => stop.name)
    // The cycle did pass the drawing's own buttons, the bar's and the panel on its way.
    for (const wanted of ['Undo', 'Zoom out', 'Fit to view', 'Tidy up', 'Show as a list', 'Open']) {
      expect(names, `${wanted} was reached`).toContain(wanted)
    }
  })

  test('the picker opens a version only when "Open" is pressed, and not the one shown', async ({ page }) => {
    await page.goto(canvasPath('sketch', 1))
    await drawn(page, 2, 1)
    const picker = page.getByLabel('Version')
    await expect(picker).toHaveValue('1')

    await picker.selectOption('2')
    await expect(picker).toHaveValue('2')
    await expect(page).toHaveURL(/\/flows\/sketch\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Sketch, version 1', level: 1 })).toBeVisible()

    await page.getByRole('button', { name: 'Open', exact: true }).click()
    await expect(page).toHaveURL(/\/flows\/sketch\/versions\/2$/)
    await expect(page.getByRole('heading', { name: 'Sketch, version 2', level: 1 })).toBeVisible()
    await drawn(page, 4, 3)

    // Open on the version already shown does nothing: no navigation, no request but the head's own for its count.
    const requests: string[] = []
    page.on('request', (request) => !request.url().includes('/api/waits') && requests.push(request.url()))
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    await quiet(page)
    await expect(page).toHaveURL(/\/flows\/sketch\/versions\/2$/)
    expect(requests).toEqual([])
  })

  test('the list holds every node and where each port leads, and the drawing comes back', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)

    await toolbarOf(page).getByRole('button', { name: 'Show as a list' }).click()
    await expect(page.getByRole('button', { name: 'Show as a drawing' })).toBeFocused()
    await expect(cards(page)).toHaveCount(0)

    const node = (id: string) => page.locator(`xpath=//ol/li[.//button[@data-row="${id}"]]`)
    await expect(node('start')).toContainText('out leads to decide')
    await expect(node('decide')).toContainText('out leads to route')
    await expect(node('route')).toContainText('declined leads to declined')
    await expect(node('route')).toContainText('else leads to answered')
    await expect(node('answered')).toContainText('Output')
    await expect(node('decide')).toContainText('calls a model')
    await expect(page.locator('ol > li')).toHaveCount(5)
    // Along the route: the trigger, then each node as the connections reach it, a condition's ports in their order.
    await expect(page.locator('ol > li [data-row] > span:first-child')).toHaveText(['start', 'decide', 'route', 'declined', 'answered'])

    // Choosing a node shows the panel the drawing shows, and takes focus to its heading.
    await node('route').getByRole('button', { name: 'route Condition' }).click()
    const heading = panelOf(page).getByRole('heading', { name: 'route', level: 2 })
    await expect(heading).toBeVisible()
    await expect(heading).toBeFocused()
    // The condition's form: its one field holds the cases.
    await expect(panelOf(page).getByLabel('Cases', { exact: true })).toBeVisible()

    // For one who may change, each port is a choice of where it leads (shape.spec.ts owns what it does), and a button goes to its target.
    await expect(panelOf(page).getByLabel('else leads to', { exact: true })).toHaveValue('answered')
    await panelOf(page).getByRole('button', { name: 'Go to answered', exact: true }).click()
    await expect(panelOf(page).getByRole('heading', { name: 'answered', level: 2 })).toBeFocused()

    await page.getByRole('button', { name: 'Show as a drawing' }).click()
    await drawn(page, 5, 4)
    await expect(toolbarOf(page).getByRole('button', { name: 'Show as a list' })).toBeFocused()
  })

  test('the keyboard reaches a control above the drawing that shows the nodes as a list, and it does', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    // The sentence is seen only while its button has focus, and the button has a name of its own, not the toolbar's.
    const way = page.getByRole('button', { name: 'Show the nodes as a list', exact: true })
    await expect(way).toHaveCount(1)
    await expect(page.getByRole('button', { name: 'Show as a list', exact: true })).toHaveCount(1)

    // From the top of the page, Tab by Tab, until it has the focus.
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur())
    let reached = false
    for (let stops = 0; stops < 60 && !reached; stops++) {
      await page.keyboard.press('Tab')
      reached = await way.evaluate((element) => element === document.activeElement)
    }
    expect(reached, 'Tab reaches the control').toBe(true)
    await expect(page.getByText('This drawing is also a list of nodes:')).toBeVisible()

    await page.keyboard.press('Enter')
    await expect(page.getByRole('button', { name: 'Show as a drawing' })).toBeFocused()
    await expect(cards(page)).toHaveCount(0)
    await expect(page.locator('ol > li')).toHaveCount(5)
    await expect(page.locator('ol > li [data-row] > span:first-child')).toHaveText(['start', 'decide', 'route', 'declined', 'answered'])
  })

  test('the flow this application cannot run opens, with its node as stored, and its layout is saved', async ({ page }) => {
    const puts: Request[] = []
    page.on('request', (request) => isLayout(request) && puts.push(request))

    await page.goto(canvasPath('stored', 1))
    await expect(page.getByRole('heading', { name: 'Kept as stored, version 1', level: 1 })).toBeVisible()
    await drawn(page, 2, 1)
    await expect(page.getByText('Shown as stored: 2 nodes, 1 connection.')).toBeVisible()
    await expect(cardOf(page, 'reply')).toContainText('not registered here')
    await expect(cardOf(page, 'reply')).toContainText('host.reply')
    await cardOf(page, 'reply').click()
    await expect(panelOf(page).getByRole('heading', { name: 'reply', level: 2 })).toBeVisible()
    await expect(panelOf(page).getByText('host.reply, not registered here')).toBeVisible()
    await expect(panelOf(page).getByText('warm')).toBeVisible()
    // An empty setting is two quotes, not a blank line; a long one is a named group a keyboard can scroll.
    await expect(panelOf(page).getByText('""', { exact: true })).toBeVisible()
    await expect(panelOf(page).getByText('""', { exact: true })).toHaveCSS('font-family', /mono/i)
    await expect(panelOf(page).getByRole('group', { name: 'script' })).toHaveAttribute('tabindex', '0')
    await expect(page.getByText('This application cannot run this version: it is shown as stored.')).toBeVisible()

    await expect(statusOf(page)).toHaveText('Layout saved.')
    await quiet(page)
    expect(puts).toHaveLength(1)
    expect(Object.keys((await version(page.request, 'stored', 1)).positions).sort()).toEqual(['reply', 'start'])
  })
})

test.describe('as one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('the same arrangement, no "Tidy up", cards that cannot be moved, and nothing but GET sent', async ({ page }) => {
    const sent: Request[] = []
    page.on('request', (request) => request.method() !== 'GET' && sent.push(request))

    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Show as a list', exact: true })).toBeAttached()
    await expect(page.getByRole('button', { name: 'Tidy up' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Undo tidy up' })).toHaveCount(0)

    // The arrangement the one who may change saw (and stored) is the one shown.
    expectSame(await placed(page), first)

    await drag(page, 'answered', { x: 90, y: 70 })
    await cardOf(page, 'route').click()
    await expect(panelOf(page).getByRole('heading', { name: 'route', level: 2 })).toBeVisible()
    expectSame(await placed(page), first)
    await expect(statusOf(page)).toHaveText('')
    await applied(page)

    await page.reload()
    await drawn(page, 5, 4)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    await quiet(page)

    expect(sent.map((request) => `${request.method()} ${request.url()}`)).toEqual([])
    expectSame(await placed(page), first)
  })

  // As one who may only view, so nothing is stored and no other test depends on this one.
  test('a port whose name holds a space is drawn by a handle of its own, and its name is no class', async ({ page }) => {
    await page.goto(canvasPath('sketch', 2))
    await drawn(page, 4, 3)
    await expect(cardOf(page, 'check')).toContainText('not hidden')

    // `sketch`'s condition lists the port "not hidden" first: its row's handle is the first of the card.
    const handle = cardOf(page, 'check').locator('.vue-flow__handle[data-handleid="p0"]')
    await expect(handle).toBeVisible()
    const box = (await handle.boundingBox())!
    const target = (await cardOf(page, 'shout').boundingBox())!

    const ends = await page.locator('.vue-flow__edge-path').evaluateAll((paths) =>
      paths.map((path) => {
        const shape = path as SVGPathElement
        const matrix = shape.getScreenCTM()!
        const screen = (point: DOMPoint) => ({ x: point.x * matrix.a + point.y * matrix.c + matrix.e, y: point.x * matrix.b + point.y * matrix.d + matrix.f })

        return { from: screen(shape.getPointAtLength(0)), to: screen(shape.getPointAtLength(shape.getTotalLength())) }
      }),
    )
    const leaving = ends.filter(({ from }) => Math.abs(from.x - (box.x + box.width)) <= 2 && Math.abs(from.y - (box.y + box.height / 2)) <= 2)
    expect(leaving).toHaveLength(1)
    expect(Math.abs(leaving[0]!.to.x - target.x)).toBeLessThanOrEqual(3)
    expect(leaving[0]!.to.y).toBeGreaterThan(target.y)
    expect(leaving[0]!.to.y).toBeLessThan(target.y + target.height)

    const classes = await page.locator('.vue-flow').evaluate((drawing) => [...drawing.querySelectorAll('*')].flatMap((element) => [...element.classList]))
    expect(classes.filter((name) => name === 'not' || name === 'hidden' || name.includes('not hidden') || name.startsWith('vue-flow__handle-not'))).toEqual([])
  })

  test('a save that carries the token is refused for one who may only view', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await drawn(page, 5, 4)
    const { id } = await version(page.request, 'decide', 1)
    const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)

    const answer = await page.request.put(`/plexus/api/versions/${id}/layout`, {
      data: { positions: {} },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    })
    expect(answer.status()).toBe(403)
    expectSame((await version(page.request, 'decide', 1)).positions, first)
  })
})

/** The runs of the seeded flows: `decide` has one by hand (answered) and the runs of an evaluation, `sketch` one by hand. */
async function runIds(request: APIRequestContext): Promise<{ answered: number; declined: number; sketched: number }> {
  const listed = (await (await request.get('/plexus/api/runs')).json()) as {
    runs: { id: number; flow: { slug: string }; triggered_by: string; ended_at: string | null }[]
  }
  const found = (slug: string, by: (run: { triggered_by: string; ended_at: string | null }) => boolean) =>
    listed.runs.find((run) => run.flow.slug === slug && by(run))!.id

  return {
    answered: found('decide', (run) => run.triggered_by === 'manual'),
    declined: found('decide', (run) => run.ended_at === 'declined'),
    sketched: found('sketch', (run) => run.triggered_by === 'manual'),
  }
}

async function lit(page: Page): Promise<string[]> {
  return page
    .locator('.vue-flow__node:has(.border-accent)')
    .evaluateAll((all) => all.map((node) => node.getAttribute('data-id')!).sort())
}

async function stepNodes(page: Page): Promise<string[]> {
  return page.getByRole('region', { name: 'Steps of this run' }).locator('tbody button span:not(.sr-only)').allInnerTexts()
}

test.describe('a run\'s page', () => {
  test('shows the route on the graph, selects a step by its node, and leads to the canvas', async ({ page }) => {
    const sent: Request[] = []
    page.on('request', (request) => request.method() !== 'GET' && sent.push(request))
    const { answered } = await runIds(page.request)
    await page.goto(`/plexus/runs/${answered}`)
    const route = page.getByRole('region', { name: 'The route on the graph' })
    await expect(route.getByRole('heading', { name: 'The route on the graph', level: 2 })).toBeVisible()
    await expect(cards(page)).toHaveCount(5)

    const distinct = new Set(await stepNodes(page))
    expect(distinct.size).toBeGreaterThan(0)
    await expect(route.getByText(`${distinct.size} of 5 nodes were visited.`, { exact: true })).toBeVisible()
    expect(await lit(page)).toEqual([...distinct].sort())

    // The node the map shows lit is chosen by a click, and the step table's panel follows.
    await cardOf(page, 'answered').click()
    const sequence = await page
      .getByRole('region', { name: 'Steps of this run' })
      .getByRole('row')
      .filter({ has: page.getByRole('button', { name: /^answered/ }) })
      .first()
      .getByRole('cell')
      .first()
      .innerText()
    const heading = page.getByRole('heading', { name: new RegExp(`^Step ${sequence}, answered$`), level: 2 })
    await expect(heading).toBeVisible()
    await expect(heading).toBeFocused()
    // One who may change sends nothing from a run's page: its map never saves.
    await quiet(page)
    expect(sent.map((request) => `${request.method()} ${request.url()}`)).toEqual([])

    await route.getByRole('link', { name: 'Open the canvas' }).click()
    await expect(page).toHaveURL(/\/plexus\/flows\/decide\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Decide, then act, version 1', level: 1 })).toBeVisible()
  })

  test('going from a run to a run of another flow leaves nothing of the first', async ({ page }) => {
    const { answered, sketched } = await runIds(page.request)
    await page.goto(`/plexus/runs/${answered}`)
    await expect(page.getByRole('heading', { name: `Run ${answered}`, level: 1 })).toBeVisible()
    await expect(cards(page)).toHaveCount(5)
    const answeredSteps = await stepNodes(page)
    await expect(page.getByText(`${new Set(answeredSteps).size} of 5 nodes were visited.`, { exact: true })).toBeVisible()
    expect(await lit(page)).toEqual([...new Set(answeredSteps)].sort())
    expect(answeredSteps).toContain('answered')

    // The router's own listener, so the page is the same one: only its run changes, and it is a run of another
    // flow, whose version has another graph (4 nodes, of which the route visits 3).
    // Every state the page passes through is written down, so a moment in which the second run is shown with the
    // first run's graph (and its sentence) cannot pass by between two assertions.
    await page.evaluate(() => {
      const seen: { heading: string; sentence: string }[] = []
      ;(window as unknown as { seen: typeof seen }).seen = seen
      new MutationObserver(() => {
        const sentence = [...document.querySelectorAll('p')].map((p) => p.textContent ?? '').find((text) => /nodes? w(as|ere) visited\./.test(text))
        seen.push({ heading: document.querySelector('main h1')?.textContent?.trim() ?? '', sentence: sentence ?? '' })
      }).observe(document.body, { subtree: true, childList: true, characterData: true })
    })
    await page.evaluate((id) => {
      history.pushState(null, '', `/plexus/runs/${id}`)
      dispatchEvent(new PopStateEvent('popstate'))
    }, sketched)
    await expect(page.getByRole('heading', { name: `Run ${sketched}`, level: 1 })).toBeVisible()
    await expect(cards(page)).toHaveCount(4)

    await expect.poll(() => stepNodes(page)).toContain('shout')
    const second = await stepNodes(page)
    expect(second).not.toContain('answered')
    expect(new Set(second).size).toBe(3)
    await expect(page.getByText('3 of 4 nodes were visited.', { exact: true })).toBeVisible()
    await expect(page.getByText(`${new Set(answeredSteps).size} of 5 nodes were visited.`, { exact: true })).toHaveCount(0)
    await expect(page.getByText('Yes: it is shown as text.')).toHaveCount(0)
    await expect.poll(() => lit(page)).toEqual([...new Set(second)].sort())
    expect((await lit(page)).length).toBe(new Set(second).size)

    const states = await page.evaluate(() => (window as unknown as { seen: { heading: string; sentence: string }[] }).seen)
    const ofSecond = states.filter((state) => state.heading === `Run ${sketched}` && state.sentence !== '')
    expect(ofSecond.length).toBeGreaterThan(0)
    expect(ofSecond.filter((state) => state.sentence !== '3 of 4 nodes were visited.')).toEqual([])
  })
})

test.describe('the versions\' page', () => {
  test('opens no card\'s graph on arrival beside a comparison, opens and closes one, and a node leads to the canvas', async ({ page }) => {
    const requests: string[] = []
    page.on('request', (request) => request.method() === 'GET' && /\/api\/versions\/\d+$/.test(request.url()) && requests.push(request.url()))
    const sent: Request[] = []
    page.on('request', (request) => request.method() !== 'GET' && sent.push(request))
    const older = await version(page.request, 'sketch', 1)
    const newest = await version(page.request, 'sketch', 2)

    await page.goto('/plexus/flows/sketch/versions')
    const list = page.getByRole('region', { name: 'Versions of Sketch' })
    const two = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 2', level: 2 }) })
    const one = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })

    // A flow of two versions shows what changed, with the newest version's map: every card's map is closed on arrival.
    await expect(page.getByRole('region', { name: 'What changed' }).locator('.vue-flow__node')).toHaveCount(4)
    await expect(two.getByRole('button', { name: 'Show its graph' })).toHaveAttribute('aria-expanded', 'false')
    await expect(one.getByRole('button', { name: 'Show its graph' })).toHaveAttribute('aria-expanded', 'false')
    await expect(list.locator('.vue-flow__node')).toHaveCount(0)
    await applied(page)
    // The newest is read once, for the map of what changed.
    expect(requests.filter((url) => url.endsWith(`/versions/${newest.id}`))).toHaveLength(1)
    expect(requests.filter((url) => url.endsWith(`/versions/${older.id}`))).toHaveLength(0)

    await two.getByRole('button', { name: 'Show its graph' }).click()
    await expect(two.getByRole('button', { name: 'Hide its graph' })).toHaveAttribute('aria-expanded', 'true')
    await expect(two.locator('.vue-flow__node')).toHaveCount(4)
    await two.getByRole('button', { name: 'Hide its graph' }).click()
    await expect(two.getByRole('button', { name: 'Show its graph' })).toHaveAttribute('aria-expanded', 'false')
    await expect(two.locator('.vue-flow__node')).toHaveCount(0)

    await one.getByRole('button', { name: 'Show its graph' }).click()
    await expect(one.getByRole('button', { name: 'Hide its graph' })).toHaveAttribute('aria-expanded', 'true')
    await expect(one.locator('.vue-flow__node')).toHaveCount(2)
    await quiet(page)
    expect(requests.filter((url) => url.endsWith(`/versions/${older.id}`))).toHaveLength(1)
    // One who may change sends nothing from the versions' page: its maps never save.
    expect(sent.map((request) => `${request.method()} ${request.url()}`)).toEqual([])

    await one.locator('.vue-flow__node').first().click()
    await expect(page).toHaveURL(/\/plexus\/flows\/sketch\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Sketch, version 1', level: 1 })).toBeVisible()
  })

  test('a flow of one version has its card\'s graph open on arrival', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions')
    const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
    await expect(card.getByRole('button', { name: 'Hide its graph' })).toHaveAttribute('aria-expanded', 'true')
    await expect(card.locator('.vue-flow__node')).toHaveCount(5)
    await expect(page.getByText('This flow has one version: there is nothing to compare it with.')).toBeVisible()
  })
})

test.describe('at the width of a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the canvas page opens as the list and does not scroll sideways', async ({ page }) => {
    await page.goto(canvasPath('decide', 1))
    await expect(page.getByRole('button', { name: 'Show as a drawing' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'route Condition' })).toBeVisible()
    await expect(cards(page)).toHaveCount(0)
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    // It does not scroll on its own here, so neither it nor a box around it is a tab stop.
    await expect(panelOf(page).locator('xpath=ancestor-or-self::*[@tabindex="0"]')).toHaveCount(0)
    await noScrollOfThePage(page)
  })

  test('a run\'s page with its map does not scroll sideways', async ({ page }) => {
    const { answered } = await runIds(page.request)
    await page.goto(`/plexus/runs/${answered}`)
    await expect(page.getByRole('region', { name: 'The route on the graph' }).getByText(/\d+ of 5 nodes were visited\./)).toBeVisible()
    await expect(cards(page)).toHaveCount(5)
    await noScrollOfThePage(page)
  })
})
