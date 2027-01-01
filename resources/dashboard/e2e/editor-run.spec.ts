import { expect, test, type Page } from '@playwright/test'
import { cardOf, chooseByRowOrFitted } from './canvas'
import { ARRANGER, VIEWER } from './demo'
import { askedFromTheEditor, atWork, begun, done, fakedDraftRun, RUN, runLine, runOf, windowOfTheDraft } from './draft-run'
import { describedBy, dialogNamed, standStill } from './page'
import { typeInto } from './values'

// A run of a version asked for from the editor and watched there, over the demo's seeded flow `held-skills`: version 1,
// a chat trigger, an agent and an output, is active; version 2 is a draft with one run from the editor. No request to
// ask for a run reaches the demo, so this file writes nothing.
test.use({ viewport: { width: 1280, height: 900 } })

// A read of the run may still be on its way when a test ends: it is let go of, so that it throws into no other test.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const CALLS = ' It calls a model, and the call is paid for.'

async function versionOpened(page: Page, number: number): Promise<void> {
  await page.goto(`/plexus/flows/held-skills/versions/${number}`)
  await expect(runOf(page, number)).toBeVisible()
}

const replyText = (page: Page) => page.getByRole('complementary').getByLabel('Text', { exact: true })

test('"Run version N" stands before Evaluate, and while an edit is not saved it is inert and says why', async ({ page }) => {
  // Fails without: the button of VersionActions.vue, its place in the group, and its part in editsReason().
  await versionOpened(page, 2)
  const evaluate = page.getByRole('button', { name: 'Evaluate', exact: true })
  const before = await runOf(page, 2).evaluate(
    (run, other) => (run.compareDocumentPosition(other as Node) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
    await evaluate.elementHandle(),
  )
  expect(before).toBe(true)
  await expect(runOf(page, 2)).not.toHaveAttribute('aria-disabled', 'true')

  await chooseByRowOrFitted(page, 'reply')
  await typeInto(replyText(page), 'Another reply.')
  await expect(runOf(page, 2)).toHaveAttribute('aria-disabled', 'true')
  expect(await describedBy(runOf(page, 2), page)).toEqual(['Save or discard your edits to run, evaluate or activate.'])
  await runOf(page, 2).click({ force: true })
  await expect(page.getByRole('dialog')).toHaveCount(0)
})

test("the window of a draft's run names the version and says it passed no evaluation; the press stays in the editor", async ({ page }) => {
  // Fails without: the words of a version that is not active (runNow.ts), the version sent with the press, and the line.
  const run = await fakedDraftRun(page, begun)
  await versionOpened(page, 2)
  const dialog = await windowOfTheDraft(page)
  await expect(dialog.getByText(`Version 2, a draft, is run once on the queue. It has passed no evaluation.${CALLS}`, { exact: true })).toBeVisible()
  await dialog.getByRole('button', { name: 'Run now', exact: true }).click()

  await expect(dialog).toHaveCount(0)
  await expect(runLine(page)).toBeVisible()
  expect(run.sent.map((request) => request.postDataJSON())).toEqual([{ input: { text: 'What do you build?' }, version: 2 }])
  await expect(page).toHaveURL(/\/plexus\/flows\/held-skills\/versions\/2$/)
  await expect(runOf(page, 2)).toBeFocused()
})

test('on the active version the button opens the window of "Run now" as the flow\'s page has it', async ({ page }) => {
  // Fails without: askToRun() opening the window with no version named for the active one.
  await versionOpened(page, 1)
  await runOf(page, 1).click()

  const dialog = dialogNamed(page, 'Run held-skills now')
  await expect(dialog.getByText(`Version 1, the active one, is run once on the queue.${CALLS}`, { exact: true })).toBeVisible()
})

/** The box of a card of the drawing, whose ring says what a run did there. */
const ringOf = (page: Page, id: string) => cardOf(page, id).locator('> div').first()
const PLAYED = /var\(--color-accent\)/
const NOT_PLAYED = /var\(--shadow-card\)/

test('the cards take the marks of the run one after another', async ({ page }) => {
  // Fails without: useEditorRun() reading through useWatchedRun() (the reading is shown whole), and `mark` of NodeCard.vue.
  await page.clock.install()
  let grown = false
  const run = await fakedDraftRun(page, () => (grown ? done() : begun()))
  await askedFromTheEditor(page)
  await expect(runLine(page)).toBeVisible()
  await run.settled()
  await standStill(page)
  await run.settled()
  await expect(ringOf(page, 'answer')).toHaveAttribute('style', NOT_PLAYED)

  grown = true
  await run.runFor(1_000)
  await run.settled()
  await expect(ringOf(page, 'answer')).toHaveAttribute('style', PLAYED)
  await expect(ringOf(page, 'reply')).toHaveAttribute('style', NOT_PLAYED)
  await run.runFor(333)
  await expect(ringOf(page, 'reply')).toHaveAttribute('style', PLAYED)
})

test('the line says what the run does now, the card at work has its chip, and the chosen step says its part', async ({ page }) => {
  // Fails without: EditorRunLine.vue, the chip and halo of NodeCard.vue, and StepInRun.vue in the panel.
  await page.clock.install()
  let ended = false
  const run = await fakedDraftRun(page, () => (ended ? done() : atWork()))
  await askedFromTheEditor(page)
  await expect(runLine(page)).toBeVisible()
  await run.settled()
  await standStill(page)
  await run.settled()
  // A reading made with the clock standing still, so that the seconds said are the reading's own.
  await run.runFor(1_000)
  await run.settled()

  await expect(runLine(page)).toHaveText(`Run ${RUN} of version 2. Now running: step 2, answer, for 4 s.`)
  await expect(cardOf(page, 'answer')).toContainText('running 4 s')
  await expect(cardOf(page, 'answer').locator('[data-halo]')).toHaveCount(1)
  await cardOf(page, 'answer').click()
  const part = page.getByRole('region', { name: `In run ${RUN}` })
  await expect(part).toContainText('Step 2, running for 4 s')

  ended = true
  await run.runFor(1_000)
  await run.settled()
  await expect(part).toContainText('Step 2, left by out after 12 ms')
  await expect(part).toContainText('We build agent flows.')
  await expect(page.locator('[data-halo]')).toHaveCount(0)
  await chooseByRowOrFitted(page, 'reply')
  await expect(part).toContainText('Step 3, ends the run after 0 ms')
})

test('"Open the run" leads to the run\'s page', async ({ page }) => {
  // Fails without: the link of EditorRunLine.vue.
  await fakedDraftRun(page, done)
  await askedFromTheEditor(page)
  await page.getByRole('link', { name: 'Open the run', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`/plexus/runs/${RUN}$`))
})

const taken: [string, (page: Page) => Promise<void>][] = [
  ['"Clear the marks"', (page) => page.getByRole('button', { name: 'Clear the marks', exact: true }).click()],
  ['an edit', async (page) => {
    await chooseByRowOrFitted(page, 'reply')
    await typeInto(replyText(page), 'Another reply.')
  }],
  ['another version', async (page) => {
    await page.getByRole('combobox', { name: 'Version', exact: true }).selectOption('1')
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    await expect(runOf(page, 1)).toBeVisible()
  }],
]

for (const [what, takeAway] of taken) {
  test(`${what} takes away the line and the marks`, async ({ page }) => {
    // Fails without: clear() of useEditorRun(), at the button, at the first edit and at another version.
    await fakedDraftRun(page, done)
    await askedFromTheEditor(page)
    await expect(runLine(page)).toBeVisible()
    await expect(ringOf(page, 'answer')).toHaveAttribute('style', PLAYED)

    await takeAway(page)

    await expect(runLine(page)).toHaveCount(0)
    await expect(ringOf(page, 'answer')).not.toHaveAttribute('style', PLAYED)
  })
}

test.describe('in a window of 375 px', () => {
  test.use({ viewport: { width: 375, height: 800 } })

  test('the rows of the list say what the run did and does', async ({ page }) => {
    // Fails without: `marks` given to NodeList.vue.
    await fakedDraftRun(page, atWork)
    await askedFromTheEditor(page)

    await expect(page.locator('[data-row="start"] [data-run-word]')).toHaveText('played')
    await expect(page.locator('[data-row="answer"] [data-run-word]')).toHaveText(/^running \d+ s$/)
    await expect(page.locator('[data-row="reply"] [data-run-word]')).toHaveCount(0)
  })
})

test.describe('one who may run and not edit', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  test('sees "Run version N" without Evaluate', async ({ page }) => {
    // Fails without: mayRun of VersionActions.vue reading the ability to run alone.
    await versionOpened(page, 2)
    await expect(page.getByRole('button', { name: 'Evaluate', exact: true })).toHaveCount(0)
  })
})

test.describe('one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('sees no button to run the version', async ({ page }) => {
    // Fails without: the ability to run asked of the version before the button is drawn.
    await page.goto('/plexus/flows/held-skills/versions/2')
    await expect(cardOf(page, 'reply')).toBeVisible()
    await expect(page.getByRole('button', { name: /^Run version \d+$/ })).toHaveCount(0)
  })
})
