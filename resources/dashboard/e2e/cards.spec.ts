import { expect, test, type Page } from '@playwright/test'
import { newestRun, tokenOfPage } from './api'
import { cardOf, layoutLine, nodesOf, pullCard } from './canvas'
import { VIEWER } from './demo'
import { layoutsOf } from './editable'
import { box, changed, routeMapOf } from './page'

// A card's lines and its height, and cards shown apart from each other, over the demo's seeded flows `held-skills`,
// `decide`, `rated` and `request-sorter`. The one test that stores a layout is of `request-sorter`, which no other spec
// opens as a drawing, and it puts the stored places back.
test.use({ viewport: { width: 1280, height: 900 } })

type Places = Record<string, { x: number; y: number }>
interface Read {
  version: { graph: { nodes: { id: string; config?: Record<string, unknown> }[] }; positions: Places }
}
type Drawn = Record<string, { x: number; y: number; height: number }>

/** Where the drawing shows each of these nodes, in the drawing's own units, and how high it draws it. */
const drawnAt = (page: Page, ids: string[]): Promise<Drawn> =>
  nodesOf(page).evaluateAll(
    (all, wanted) =>
      Object.fromEntries(
        (all as HTMLElement[])
          .filter((node) => wanted.includes(node.dataset.id!))
          .map((node) => {
            const at = new DOMMatrix(getComputedStyle(node).transform)

            return [node.dataset.id!, { x: at.m41, y: at.m42, height: node.offsetHeight }]
          }),
      ),
    ids,
  )

/** Answers each read of a version with its first two nodes stored 20 px under each other, and the others far to the right. */
async function standing(page: Page): Promise<{ ids: () => string[] }> {
  let ids: string[] = []
  await page.route('**/plexus/api/versions/*', (route) =>
    changed<Read>(route, ({ version }) => {
      ids = version.graph.nodes.map((node) => node.id)
      version.positions = Object.fromEntries(ids.map((id, at) => [id, at < 2 ? { x: 0, y: at * 20 } : { x: at * 320, y: 0 }]))
    }),
  )

  return { ids: () => ids }
}

test.describe('one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test("an agent's card shows three lines, each on one row and cut", async ({ page }) => {
    // Fails without: the three lines of `agent` in graph/said.ts, or their row in NodeCard.vue (a line that wraps is higher).
    await page.route('**/plexus/api/versions/*', (route) =>
      changed<Read>(route, ({ version }) => {
        version.graph.nodes.find((node) => node.id === 'answer')!.config!.instructions = 'Answer the reader in one short paragraph. '.repeat(10)
      }),
    )
    await page.goto('/plexus/flows/held-skills/versions/2')

    const lines = cardOf(page, 'answer').locator('[data-card-line]')
    await expect(lines).toHaveCount(3)
    await expect(lines.nth(0)).toContainText('Answer the reader in one short paragraph.')
    await expect(lines.nth(1)).toContainText('demo-model')
    await expect(lines.nth(2)).toHaveText('Can use: draft-message, old-pricing')
    const rows = await lines.evaluateAll((all) =>
      (all as HTMLElement[]).map((line) => ({ height: line.offsetHeight, width: line.offsetWidth, ends: getComputedStyle(line).textOverflow })),
    )
    expect(rows.map((row) => row.height)).toEqual([24, 24, 24])
    expect(rows.map((row) => row.ends)).toEqual(['ellipsis', 'ellipsis', 'ellipsis'])
    expect(Math.max(...rows.map((row) => row.width))).toBeLessThanOrEqual(240)
    expect(await lines.nth(0).evaluate((line) => line.scrollWidth > line.clientWidth)).toBe(true)
  })

  test("two cards stored closer than 16 px are shown 32 px apart, in the editor and on a run's map", async ({ page }) => {
    // Fails without: shown() of graph/place.ts, read by GraphCanvas.vue in both its modes.
    const read = await standing(page)
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(nodesOf(page).first()).toBeVisible()
    const [upper, lower] = read.ids() as [string, string]

    const apart = (drawn: Drawn) => drawn[lower]!.y - (drawn[upper]!.y + drawn[upper]!.height)
    await expect.poll(async () => apart(await drawnAt(page, [upper, lower]))).toBe(32)
    const edited = await drawnAt(page, read.ids())

    await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=decide&triggered_by=manual')}`)
    await expect(routeMapOf(page).locator('.vue-flow__node').first()).toBeVisible()
    // A dot of the map stands in the middle of its card's height, at the place the card is shown.
    const dots = Object.fromEntries(read.ids().map((id) => [id, { x: edited[id]!.x, y: edited[id]!.y + (edited[id]!.height - 56) / 2, height: 56 }]))
    await expect.poll(() => drawnAt(page, read.ids())).toEqual(dots)
  })
})

/** The stored places of version 1 of `request-sorter`, and a way to store others. */
async function storedOf(page: Page): Promise<{ read: () => Promise<Places>; store: (positions: Places) => Promise<void> }> {
  const list = (await (await page.request.get('/plexus/api/flows/request-sorter/versions')).json()) as { versions: { id: number }[] }
  const address = `/plexus/api/versions/${list.versions[0]!.id}`

  return {
    read: async () => ((await (await page.request.get(address)).json()) as Read).version.positions,
    store: async (positions) => {
      const answer = await page.request.put(`${address}/layout`, { data: { positions }, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await tokenOfPage(page) } })
      expect(answer.status(), await answer.text()).toBe(200)
    },
  }
}

test('dragging the upper of two cards leaves the stored place of the one shown pushed as it was', async ({ page }) => {
  // Fails without: dropped() of GraphCanvas.vue sending the dragged cards alone (it would store the lower card where it is shown).
  await page.goto('/plexus/flows/request-sorter/versions/1')
  await expect(cardOf(page, 'done')).toBeVisible()
  const stored = await storedOf(page)
  const before = await stored.read()

  try {
    await stored.store({ start: { x: 0, y: 0 }, done: { x: 0, y: 20 } })
    await page.reload()
    await expect.poll(async () => (await drawnAt(page, ['done'])).done?.y).toBeGreaterThan(20)
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()

    const saved = page.waitForResponse((response) => response.request().method() === 'PUT' && /\/api\/versions\/\d+\/layout$/.test(response.url()))
    await pullCard(page, await box(cardOf(page, 'start')), { x: 360, y: 0 })
    await page.mouse.up()
    expect((await saved).status()).toBe(200)
    await expect(layoutLine(page)).toHaveText('Layout saved.')

    await page.reload()
    await expect(cardOf(page, 'done')).toBeVisible()
    const after = await stored.read()
    expect(after.start!.x).toBeGreaterThan(0)
    expect(after.done).toEqual({ x: 0, y: 20 })
  } finally {
    await stored.store(before)
  }
})

test('after "Tidy up" every card is shown where it is stored', async ({ page }) => {
  // Fails without: the card's height counted with its lines where tidy() of graph/place.ts lays the cards out (a card
  // laid out too low is pushed, and is shown elsewhere than stored).
  const sent = await layoutsOf(page)
  await page.goto('/plexus/flows/rated/versions/1')
  await expect(cardOf(page, 'reply')).toBeVisible()

  await page.getByRole('button', { name: 'Tidy up', exact: true }).click()
  await expect.poll(() => sent.length).toBe(1)
  const ids = Object.keys(sent[0]!)
  await expect
    .poll(async () => Object.fromEntries(Object.entries(await drawnAt(page, ids)).map(([id, { x, y }]) => [id, { x, y }])))
    .toEqual(sent[0])
})
