import { expect, test, type Locator, type Page } from '@playwright/test'
import { sideways } from './page'

// A word in a table's cell (a node's id, the node a run ended at, a case's id) is never broken inside: at any width the
// cell is as wide as its longest word, and a table wider than its box scrolls in it or is shown as rows, as the runs list is.

/** How many lines the text of an element is laid out on. */
async function lines(cell: Locator): Promise<number> {
  return cell.evaluate((element) => {
    const range = document.createRange()
    range.selectNodeContents(element)
    const tops = new Set([...range.getClientRects()].filter((rect) => rect.width > 0).map((rect) => Math.round(rect.top)))

    return tops.size
  })
}

/** The id of the first run listed that has steps. */
async function aRunWithSteps(page: Page): Promise<number> {
  const body = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number; ended_at: string | null }[] }

  return body.runs.find((run) => run.ended_at !== null)!.id
}

for (const width of [375, 1280]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test("a run's steps name each node on one line", async ({ page }) => {
      await page.goto(`/plexus/runs/${await aRunWithSteps(page)}`)
      const table = page.getByRole('table').filter({ has: page.getByRole('columnheader', { name: 'Node' }) })
      const ids = table.getByRole('row').getByRole('button').locator('span:not(.sr-only)')
      await expect(ids.first()).toBeVisible()

      for (const id of await ids.all()) {
        expect(await lines(id), await id.innerText()).toBe(1)
      }
      expect(await sideways(page)).toBeLessThanOrEqual(0)
    })

    test('the runs list says the node a run ended at and names each run on one line, and so does a flow\'s latest runs', async ({ page }) => {
      await page.goto('/plexus/runs')
      const region = page.getByRole('region', { name: 'The runs' })
      const listed = region.getByRole('link', { name: /^Run \d+$/ })
      // The columns are counted at once, so the list has to be there.
      await expect(listed.first()).toBeVisible()

      await test.step('the runs list says the node a run ended at on one line', async () => {
        // The table's cells of the column "Ended at" alone: a cost's cell is in the same face, and says more than it shows.
        const column = await region.locator('thead tr > *').evaluateAll((heads) => heads.findIndex((head) => head.textContent!.trim() === 'Ended at') + 1)
        const ended = region.locator(`td:nth-child(${column})`).or(region.getByText(/^ended at /).locator('.font-mono')).filter({ hasText: /\w/, visible: true })
        await expect(ended.first()).toBeVisible()

        for (const cell of (await ended.all()).slice(0, 10)) {
          expect(await lines(cell), await cell.innerText()).toBe(1)
        }
        expect(await sideways(page)).toBeLessThanOrEqual(0)
      })

      await test.step('the runs list and a flow\'s latest runs name each run on one line', async () => {
        for (const link of (await listed.all()).slice(0, 10)) {
          expect(await lines(link), await link.innerText()).toBe(1)
        }

        await page.goto('/plexus/flows/decide/versions')
        const latest = page.getByRole('link', { name: /^Run \d+$/ })
        await expect(latest.first()).toBeVisible()

        for (const link of await latest.all()) {
          expect(await lines(link), await link.innerText()).toBe(1)
        }
      })
    })

    test("an evaluation's cases name each case on one line", async ({ page }) => {
      const body = (await (await page.request.get('/plexus/api/evaluations')).json()) as { evaluations: { id: number }[] }
      await page.goto(`/plexus/evaluations/${body.evaluations[0]!.id}`)
      // The evaluation listed first missed no case: its cases are shown once they are asked for.
      await page.getByRole('button', { name: /^Show all \d+ cases$/ }).click()
      await expect(page.getByRole('region', { name: 'Cases with a miss' }).getByRole('rowheader').first()).toBeVisible()

      for (const cell of await page.getByRole('table').getByRole('rowheader').all()) {
        expect(await lines(cell), await cell.innerText()).toBe(1)
      }
      expect(await sideways(page)).toBeLessThanOrEqual(0)
    })
  })
}
