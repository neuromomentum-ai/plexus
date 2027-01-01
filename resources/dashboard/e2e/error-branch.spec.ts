import { expect, test } from '@playwright/test'
import { newestRun } from './api'
import { cardOf, checkAnswered, chooseByRowOrFitted, drawnAndKnown, handleOfPort, middleOf, problemsOf, rowOf, saveButton, stateOf } from './canvas'
import { ALL_WIDTHS, atEveryWidth, openGroup, panelGroupOf, panelOf, scan, sidewaysOfPanel, still } from './page'

// An error branch over the demo's seeded flow `morning-news` (workbench/database/seeders/DemoSeeder.php, `branched`):
// `summarize` is tried again twice and then left by `error`, in version 1 to `give_up`, which ends the run as failed, and
// in version 2 to the tool `notify`. Each version has one run. The last test saves a version of the flow, which the
// tests before it do not read, so it needs a demo that is fresh: `make ui-e2e` starts one.
test.use({ viewport: { width: 1920, height: 1080 } })

const FLOW = '/plexus/flows/morning-news/versions'
const WENT_ON = 'The step summarize failed and the run went on by its port error.'
const NOWHERE = 'notify: the port error is on and leads nowhere'

// Fails without: the group of a failed step's settings kept inside the panel, under the list at a phone's width and beside the drawing on the wider ones.
test("a step's settings for a failure, at every width", async ({ page }) => {
  // A load of the page and a scan of its canvas at each width.
  test.slow()

  for (const width of ALL_WIDTHS) {
    await test.step(`${width} px`, async () => {
      await page.setViewportSize({ width, height: 900 })
      await page.goto(`${FLOW}/2`)
      await drawnAndKnown(page)
      if (width === 375) {
        await expect(rowOf(page, 'summarize')).toBeVisible()
      }
      await chooseByRowOrFitted(page, 'summarize')

      await openGroup(page, 'When this step fails')
      const group = panelGroupOf(page, 'When this step fails')
      await expect(group).toBeVisible()
      await expect(group.getByLabel('Try again', { exact: true })).toHaveValue('twice')
      await expect(group.getByLabel('Then', { exact: true })).toHaveValue('error')
      expect(await sidewaysOfPanel(page), `the panel at ${width} px`).toEqual({ panel: 0, page: 0 })
      await scan(page)
    })
  }
})

// Fails without: the sentence of a step the run went on from, and the rows of its tries, kept inside a narrow window.
test('a run that went on by the port error, at every width', async ({ page }) => {
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=morning-news&status=done')}`)
  const sentence = page.getByText(WENT_ON, { exact: true })
  await expect(sentence).toBeVisible()

  await atEveryWidth(page, 'the run that went on', { widths: ALL_WIDTHS, also: async () => expect(sentence).toBeVisible() })
})

// Fails without: the band of a run a step ended, with its message and the step's name, kept inside a narrow window.
test('a run that a step ended as failed, at every width', async ({ page }) => {
  await page.goto(`/plexus/runs/${await newestRun(page.request, 'flow=morning-news&status=failed')}`)
  const heading = page.getByRole('heading', { name: 'Failed: a step of the flow ended it (ended)', exact: true })
  await expect(heading).toBeVisible()

  await atEveryWidth(page, 'the run that was ended', {
    widths: ALL_WIDTHS,
    also: async () => {
      await expect(heading).toBeVisible()
      await expect(page.getByText('Ended by the step give_up.', { exact: true })).toBeVisible()
      await expect(page.getByText(WENT_ON, { exact: true })).toHaveCount(0)
    },
  })
})

// Fails without: the port drawn once "Then" says to leave by it, its check, and a connection from it that the save keeps.
test('a step is set to leave by the port error, the port is connected, and the version saved', async ({ page }) => {
  await page.goto(`${FLOW}/2`)
  await drawnAndKnown(page)
  await chooseByRowOrFitted(page, 'notify')
  const port = handleOfPort(page, 'notify', 'p1')
  await expect(port).toHaveCount(0)

  await openGroup(page, 'When this step fails')
  await panelOf(page).getByLabel('Then', { exact: true }).selectOption({ label: 'Leave by the port error' })
  const problem = problemsOf(page).getByRole('button', { name: NOWHERE, exact: true })
  await expect(problem).toBeVisible()
  await expect(cardOf(page, 'notify').getByText('error', { exact: true })).toBeVisible()

  // The list of problems has made the drawing shorter: it is fitted before the drag is measured.
  await checkAnswered(page)
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
  await still(cardOf(page, 'publish'))
  const from = (await port.boundingBox())!
  const to = await middleOf(cardOf(page, 'publish'))
  await page.mouse.move(from.x + from.width - 1.5, from.y + from.height / 2)
  await page.mouse.down()
  await page.mouse.move(to.x, to.y, { steps: 20 })
  await page.mouse.up()

  await expect(problem).toHaveCount(0)
  await expect(stateOf(page)).toHaveText(/^The graph is valid/)
  await saveButton(page, 3).click()
  await expect(page).toHaveURL(new RegExp(`${FLOW}/3$`))
})
