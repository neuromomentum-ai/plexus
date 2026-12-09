import { expect, test, type Page, type Request } from '@playwright/test'

// One who may arrange a version and not edit it: the page of the one real host's user on the day it installs the
// dashboard, when `changePlexus` is defined and `editPlexus` is not. The demo refuses `editPlexus` and nothing else to a
// request that carries the header below (workbench/app/Providers/DemoServiceProvider.php).
//
// It arranges the flow `revised`, version 2, which no other spec opens as a canvas: `decide` version 1 belongs to
// graph.spec.ts, `editable` to editing.spec.ts, `sketch` to the specs that scan or tidy it. Only a layout is saved here.
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PATH = '/plexus/flows/revised/versions/2'

test.use({ extraHTTPHeaders: ARRANGER })

const cards = (page: Page) => page.locator('.vue-flow__node')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const panelOf = (page: Page) => page.getByRole('complementary')
const layoutLine = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: 'Layout', exact: true })

async function positionsOf(page: Page): Promise<{ id: number; positions: Record<string, { x: number; y: number }> }> {
  const list = (await (await page.request.get('/plexus/api/flows/revised/versions')).json()) as { versions: { id: number; number: number }[] }
  const id = list.versions.find((one) => one.number === 2)!.id
  const read = (await (await page.request.get(`/plexus/api/versions/${id}`)).json()) as { version: { positions: Record<string, { x: number; y: number }> } }

  return { id, positions: read.version.positions }
}

test('one who may arrange and not edit sees the settings as stored, nothing to save, and still arranges', async ({ page }) => {
  const sent: Request[] = []
  const requests: string[] = []
  page.on('request', (request) => {
    requests.push(`${request.method()} ${new URL(request.url()).pathname}`)
    request.method() !== 'GET' && sent.push(request)
  })
  await page.goto(PATH)
  await expect(cards(page)).toHaveCount(5)
  await cardOf(page, 'loud').click()
  const panel = panelOf(page)

  // The read-only panel, with nothing of editing.
  await expect(panel.getByRole('heading', { name: 'loud', level: 2 })).toBeVisible()
  await expect(panel.getByText('Settings, as stored', { exact: true })).toBeVisible()
  await expect(panel.getByRole('textbox')).toHaveCount(0)
  await expect(page.getByRole('button', { name: /^Save as version/ })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Discard edits' })).toHaveCount(0)
  await expect(page.getByText('Nothing is edited.')).toHaveCount(0)
  await expect(page.getByText('Saving makes version')).toHaveCount(0)
  await expect(page.getByText('Edited, not saved.')).toHaveCount(0)

  // It may arrange: opening a version nobody has placed stores the placing, and that is a layout, as a drag is.
  await expect(layoutLine(page)).toHaveText('Layout saved.')
  const before = await positionsOf(page)

  const box = (await cardOf(page, 'quiet').boundingBox())!
  const from = { x: box.x + box.width / 2, y: box.y + 14 }
  const saved = page.waitForResponse((response) => response.request().method() === 'PUT' && /\/api\/versions\/\d+\/layout$/.test(response.url()))
  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + 40, from.y + 40, { steps: 5 })
  await page.mouse.move(from.x + 90, from.y + 70, { steps: 5 })
  await page.mouse.up()
  expect((await saved).status()).toBe(200)
  await expect(layoutLine(page)).toHaveText('Layout saved.')

  const after = await positionsOf(page)
  expect(after.positions.quiet).not.toEqual(before.positions.quiet)
  expect(after.positions.loud).toEqual(before.positions.loud)

  // Of everything sent, only layouts; nothing asked for the form's registry.
  expect(sent.length).toBeGreaterThan(0)
  for (const request of sent) {
    expect(`${request.method()} ${new URL(request.url()).pathname}`).toMatch(/^PUT \/plexus\/api\/versions\/\d+\/layout$/)
  }
  expect(requests.filter((one) => one.includes('/registry'))).toEqual([])
  expect(requests.filter((one) => one.startsWith('POST '))).toEqual([])
})
