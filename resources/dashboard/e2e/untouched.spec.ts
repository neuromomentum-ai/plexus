import { expect, test, type Dialog, type Page, type Request } from '@playwright/test'
import { nodesOf, typesUnread } from './canvas'
import { groupHeadOf, onlyRead, openGroup, panelOf } from './page'
import { typeInto } from './values'
import { isSaveOfShapable } from './editable'

// A panel opened and left changes nothing, on the `values` project's own demo (workbench/database/seeders/DemoSeeder.php),
// as one who may change. Every node's panel of the newest version of every seeded flow is opened and left: the page says
// nothing is edited, checks nothing, saves nothing and asks nothing on leaving. A save needs an edit, so the second test
// saves version 2 of `shapable` with one edit, opens every panel of it, types the edit back and saves: the flow already
// holds that graph, version 1, and the answer is version 1 itself. No other file of this project reads `shapable`.

const DECLINED = 'I cannot help with that.'
// The flows whose newest version this application cannot run, so that its panels show the settings as stored.
const STORED = ['stored']

const isDraft = (request: Request): boolean => request.method() === 'POST' && /\/plexus\/api\/(graphs\/check|flows\/[^/]+\/versions)$/.test(request.url())

test.use({ viewport: { width: 1600, height: 1000 } })

/** Opens a version's canvas once the page knows who reads it, and answers the ids of its cards. */
async function opened(page: Page, path: string): Promise<string[]> {
  await page.goto(path)
  await expect(nodesOf(page).first()).toBeVisible()
  await expect(typesUnread(page)).toHaveCount(0)

  // The drawing's own cards (a start's, a room's) have a colon in their id, which no node's id has.
  return (await nodesOf(page).evaluateAll((all) => all.map((card) => (card as HTMLElement).dataset.id!))).filter((id) => !id.includes(':'))
}

/**
 * Chooses each card in turn on the drawing fitted to the view, its panel shown, and answers whether the panels drew
 * the form: the field `Id` stands in a form, and where the version cannot be edited here the panel says it is only read.
 */
async function openEach(page: Page, ids: readonly string[]): Promise<boolean> {
  const forms: boolean[] = []

  for (const id of ids) {
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
    await page.locator(`.vue-flow__node[data-id="${id}"]`).getByText(id, { exact: true }).first().click()
    await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
    const connections = groupHeadOf(page, 'Name and connections')
    await expect(connections.or(onlyRead(page)).first()).toBeVisible()
    const form = !(await onlyRead(page).isVisible())

    if (form) {
      await openGroup(page, 'Name and connections')
      await expect(panelOf(page).getByLabel('Id', { exact: true })).toBeVisible()
    }

    forms.push(form)
  }

  expect(new Set(forms).size, ids.join(' ')).toBeLessThanOrEqual(1)

  return forms[0] ?? false
}

// Fails without: a panel that writes into the draft what it only shows (a default, a map made a list, a kind changed).
test("every node's panel of every seeded flow opened and left: nothing is edited, checked or saved, and leaving asks nothing", async ({ page }) => {
  test.setTimeout(10 * 60_000)
  const drafts: string[] = []
  const asked: string[] = []
  page.on('request', (request) => isDraft(request) && drafts.push(request.url()))
  page.on('dialog', (dialog: Dialog) => {
    asked.push(`${page.url()}: ${dialog.type()}`)
    void dialog.accept()
  })

  const read = (await (await page.request.get('/plexus/api/flows')).json()) as { flows: { slug: string; latest_version: { number: number } | null }[] }
  const flows = read.flows.filter((flow) => flow.latest_version !== null)
  expect(flows.length).toBeGreaterThan(20)

  const asStored: string[] = []
  for (const flow of flows) {
    const ids = await opened(page, `/plexus/flows/${flow.slug}/versions/${flow.latest_version!.number}`)
    if (!(await openEach(page, ids))) {
      asStored.push(flow.slug)
    }
    // Longer than the check's wait after an edit, so that a check an opening asked for is sent before the page is left.
    await page.waitForTimeout(600)
    await expect(page.getByText(/^Edited, not saved\./), flow.slug).toHaveCount(0)
    expect(drafts, flow.slug).toEqual([])
  }

  await page.goto('/plexus/flows')
  expect(asked).toEqual([])
  // Every other flow's panels drew the form.
  expect(asStored).toEqual(STORED)
})

// Fails without: the bytes of every setting kept by a panel opened and left, so that the graph saved is the one it came from.
test('a version whose every panel was opened, with its one edit typed back, is the version it came from', async ({ page }) => {
  const list = (await (await page.request.get('/plexus/api/flows/shapable/versions')).json()) as { versions: { id: number; number: number }[] }
  expect(list.versions.map((version) => version.number)).toEqual([1])
  const first = list.versions[0]!

  const saved = async (): Promise<{ created: boolean; version: { id: number; number: number; hash: string } }> => {
    const answer = page.waitForResponse((response) => isSaveOfShapable(response.request()))
    await page.getByRole('button', { name: /^Save as version \d+$/ }).click()

    return (await (await answer).json()) as { created: boolean; version: { id: number; number: number; hash: string } }
  }
  const textOf = () => panelOf(page).getByRole('textbox', { name: 'Text', exact: true })

  await opened(page, '/plexus/flows/shapable/versions/1')
  await openEach(page, ['declined'])
  await typeInto(textOf(), `${DECLINED} Ask again tomorrow.`)
  const second = await saved()
  expect([second.created, second.version.number]).toEqual([true, 2])

  const ids = await opened(page, '/plexus/flows/shapable/versions/2')
  await openEach(page, ids)
  await openEach(page, ['declined'])
  await typeInto(textOf(), DECLINED)
  const third = await saved()

  expect([third.created, third.version.id]).toEqual([false, first.id])
  expect(third.version.hash).not.toBe(second.version.hash)
  await expect(page.getByRole('status').filter({ hasText: 'Nothing differs from version 1: no version was made.' })).toBeVisible()
})
