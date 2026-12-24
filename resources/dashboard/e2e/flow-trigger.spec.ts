import { expect, test, type Page } from '@playwright/test'
import { setMode } from './api'
import { added, cardOf, choose, chooseShown, dashedOf, drawnAndKnown, fieldOf, leadsTo, problemsOf, saveOf, typeOf, undoOf } from './canvas'
import { ALL_WIDTHS, atEveryWidth, box as boxAt, panelGroupOf, panelOf, recordedOf, regionOf, said, scan, sidewaysOfPanel, triggerPartOf } from './page'

// The trigger that starts a flow at the end of another flow's run: its box and its form, over the flows of `chained` in
// workbench/database/seeders/DemoSeeder.php. It saves versions of `audit-trail`, which stay and are never activated, and
// has `paid-thanks-digest` watch again after each test, which then counts from that moment.

const BOX = "How this flow is started: by the end of a flow's run"
const DIGEST = 'paid-thanks-digest'
const NEEDS = 'a flow trigger needs a flow and at least one ending'
const NOT_AMONG = /"category" is not among the fields that may go/

test.use({ viewport: { width: 1920, height: 1080 } })

test.afterEach(async ({ page, request }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await setMode(request, DIGEST, 'trial')
})

const fieldsOf = (page: Page) => panelGroupOf(page, 'Fields of its output that may go')
const tick = (page: Page, name: string) => panelOf(page).getByRole('checkbox', { name, exact: true })
const rowOf = (page: Page, path: string) => fieldsOf(page).locator('[data-returned]').filter({ hasText: path })
const conditionField = (page: Page) => panelGroupOf(page, 'Conditions').getByRole('combobox', { name: 'Field', exact: true })

/** Opens a version on its canvas and chooses its trigger, once the form is drawn. */
async function openTrigger(page: Page, slug: string): Promise<void> {
  await page.goto(`/plexus/flows/${slug}/versions/1`)
  await drawnAndKnown(page)
  await choose(page, 'start')
  await expect(fieldOf(page, 'Flow')).toBeVisible()
}

// The first of the file: it alone reads the count and the runs as seeded.
// Fails without: the words of a flow trigger in the box, its kept runs that ended, or the question of its "Turn on".
test("the flow's page says which flow's end starts it and what it would have started, and turns it on after the question", async ({ page }) => {
  // The question counts the days from the browser's clock.
  await page.clock.setFixedTime(new Date('2026-12-17T12:30:00Z'))
  await page.goto(`/plexus/flows/${DIGEST}/versions`)
  const box = regionOf(page, BOX)
  const part = triggerPartOf(box)

  await expect(box.getByText("A run starts when a run of Paid order, thanks ends done or failed and meets the conditions, however that run was started. Each run is queued and meets this flow's fences.", { exact: true })).toBeVisible()
  await expect(box.getByRole('link', { name: 'Paid order, thanks', exact: true })).toHaveAttribute('href', '/plexus/flows/paid-order-thanks/versions')
  await expect(box.getByRole('term')).toHaveText(['Flow', 'When its run ends', 'Fields that may go', 'Only when'])
  await expect(box.getByRole('definition')).toHaveText(['paid-order-thanks', 'done, failed', 'order_id, summary, category', 'category is "complaint"'])
  await expect(part.getByText('Watching only', { exact: true })).toBeVisible()
  await expect(part.getByText('It starts nothing. It records what it would have started: 4 runs since 13 Dec 2026, 12:00 UTC.', { exact: true })).toBeVisible()

  const kept = recordedOf(box).getByRole('listitem')
  await expect(kept).toHaveCount(4)
  await expect(kept.first()).toHaveText(/^Run \d+\s*ended done\s*\d{1,2} [A-Z][a-z]{2} \d{4}, \d\d:\d\d:\d\d UTC\s*\{.*"category": "complaint".*\}$/)
  for (const row of await kept.all()) {
    const link = row.getByRole('link', { name: /^Run \d+$/ })
    const run = (await link.innerText()).replace('Run ', '')
    await expect(link).toHaveAttribute('href', `/plexus/runs/${run}`)
    await expect(row).toHaveText(new RegExp(`^Run ${run}\\D`))
  }
  await atEveryWidth(page, 'the box of a flow trigger', { widths: ALL_WIDTHS })

  await part.getByRole('button', { name: 'Turn on the trigger', exact: true }).click()
  const question = page.getByRole('dialog', { name: 'Turn the trigger on?', exact: true })
  await expect(question).toContainText('From now on each run of Paid order, thanks that ends done or failed and meets the conditions starts a run of this flow, and a run may spend. While it watched, it would have started 4 runs in 4 days.')
  await question.getByRole('button', { name: 'Turn on', exact: true }).click()

  await expect(said(page, 'The trigger is on.')).toBeVisible()
  await expect(part.getByText('On', { exact: true })).toBeVisible()
  await expect(kept).toHaveCount(0)
})

// Fails without: the form of a flow trigger, the fields the chosen flow returns, or the paths its conditions choose among.
test('a flow trigger is set and saved by choices alone, but for the value its condition compares with', async ({ page }) => {
  await page.goto('/plexus/flows/audit-trail/versions/1')
  await drawnAndKnown(page)
  await choose(page, 'start')
  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'start')).toHaveCount(0)

  await test.step('a new one is not set, and says what it needs', async () => {
    await expect(typeOf(page, 'Flow trigger')).toHaveAccessibleDescription("The end of a flow's run starts a run")
    await added(page, 'Flow trigger', 'flow')
    await leadsTo(page, 'out').selectOption({ label: 'done' })

    await expect(problemsOf(page).getByRole('button')).toHaveText([`flow: ${NEEDS}`])
    await expect(panelOf(page).getByRole('region', { name: '1 problem', exact: true })).toContainText(NEEDS)
    await expect(cardOf(page, 'flow').getByText('Not set', { exact: true })).toBeVisible()
    await expect(fieldsOf(page).getByText('Choose a flow to see what it returns.', { exact: true })).toBeVisible()
  })

  await test.step('the flow itself may be chosen, and what that means is said', async () => {
    await fieldOf(page, 'Flow').selectOption('audit-trail')
    await expect(panelOf(page).getByText('This flow itself. Each of its runs starts the next, until the chain is as deep as it may be (plexus.chain.max_depth).', { exact: true })).toBeVisible()
  })

  await test.step('with a flow and an ending it is whole', async () => {
    await fieldOf(page, 'Flow').selectOption('paid-order-thanks')
    await tick(page, 'Done').check()
    await expect(problemsOf(page)).toHaveCount(0)
    await expect(cardOf(page, 'flow').getByText('paid-order-thanks: done', { exact: true })).toBeVisible()
    await expect(panelGroupOf(page, 'How the flow is started')).toContainText("paid-order-thanks: done. Asleep: the active version does not start at the end of a flow's run.")
  })

  await test.step('the fields are those the flow returns, ticked and unticked', async () => {
    await expect(fieldsOf(page).locator('[data-returned]')).toHaveText([/^text\s+Text$/, /^fixed\s+Yes or no$/, /^category\s+Text$/, /^order_id\s+Text$/, /^summary\s+Text$/])
    await expect(fieldsOf(page).getByText('The fields are those version 1 returns, the newest version of the flow.', { exact: true })).toBeVisible()
    await expect(fieldsOf(page).getByRole('textbox')).toHaveCount(0)

    await tick(page, 'category').check()
    await tick(page, 'summary').check()
    await tick(page, 'order_id').check()
    await tick(page, 'summary').uncheck()
  })

  await test.step('a condition chooses among the ticked fields', async () => {
    await panelGroupOf(page, 'Conditions').getByRole('button', { name: 'Add a condition', exact: true }).click()
    await expect(conditionField(page).locator('option:not([disabled]):not([value=""])')).toHaveText([/^(category|order_id) \(Text\)$/, /^(category|order_id) \(Text\)$/])
    await conditionField(page).selectOption({ label: 'category (Text)' })
    await panelGroupOf(page, 'Conditions').getByRole('textbox', { name: 'What it is compared with', exact: true }).fill('complaint')
  })

  await test.step('what is saved is read back', async () => {
    await saveOf(page).click()
    await expect(page).toHaveURL(/\/audit-trail\/versions\/(?!1$)\d+$/)
    await page.reload()
    await drawnAndKnown(page)
    await choose(page, 'flow')

    await expect(fieldOf(page, 'Flow')).toHaveValue('paid-order-thanks')
    const ticked = await panelOf(page).getByRole('checkbox', { checked: true }).evaluateAll((boxes) => boxes.map((one) => one.getAttribute('aria-label') ?? (one as HTMLInputElement).labels![0]!.textContent.trim()))
    expect(ticked).toEqual(['Done', 'category', 'order_id'])
    await expect(conditionField(page).locator('option:checked')).toHaveText('category (Text)')
    await expect(panelGroupOf(page, 'Conditions').getByRole('textbox', { name: 'What it is compared with', exact: true })).toHaveValue('complaint')
  })

  await test.step('a condition on a field that no longer goes says so in its row', async () => {
    const atTheRow = panelGroupOf(page, 'Conditions').getByText(NOT_AMONG)
    await tick(page, 'category').uncheck()
    await expect(atTheRow).toBeVisible()

    await tick(page, 'category').check()
    await expect(atTheRow).toHaveCount(0)
    await expect(problemsOf(page)).toHaveCount(0)
  })
})

// Fails without: the note of a flow that is gone, or its fields drawn as stored with a way to take each out.
test('a trigger whose flow is gone says so, starts nothing, and keeps its fields to be removed', async ({ page }) => {
  const gone = 'No flow is named refund-desk here any more, so nothing starts this flow.'
  await page.goto('/plexus/flows/refund-note/versions')
  const part = triggerPartOf(regionOf(page, BOX))
  await expect(part.getByText(gone, { exact: true })).toBeVisible()
  await expect(part.getByRole('button')).toHaveCount(0)

  await openTrigger(page, 'refund-note')
  await expect(dashedOf(page)).toHaveText(/^refund-desk: done\s*Watching only\.\s*Set on the flow's page$/)
  await expect(panelGroupOf(page, 'How the flow is started')).toContainText(gone)
  await expect(fieldOf(page, 'Flow').locator('option:checked')).toHaveText('refund-desk (no flow is named so here)')
  await expect(fieldsOf(page).getByText('Nothing says which fields this flow returns, so these are shown as stored.', { exact: true })).toBeVisible()
  await expect(fieldsOf(page).getByRole('checkbox')).toHaveCount(0)
  const remove = (path: string) => fieldsOf(page).getByRole('button', { name: `Remove ${path}`, exact: true })
  await expect(fieldsOf(page).getByRole('button')).toHaveText(['Remove', 'Remove'])
  await scan(page, 'aside')

  await remove('order_id').click()
  await expect(rowOf(page, 'order_id')).toHaveCount(0)
  await expect(remove('reason')).toBeFocused()
  await undoOf(page).click()
  await expect(remove('order_id')).toBeVisible()
})

// Fails without: the wraps of the form, or a field's type that goes under its name where the panel is narrow.
test('the panel fits at every width, a type beside its field and in a narrow one under it', async ({ page }) => {
  for (const width of ALL_WIDTHS) {
    await page.setViewportSize({ width, height: 1080 })
    await page.goto(`/plexus/flows/${DIGEST}/versions/1`)
    await chooseShown(page, 'start', 'Flow trigger')
    await expect(rowOf(page, 'category')).toBeVisible()
    expect(await sidewaysOfPanel(page), `at ${width} px`).toEqual({ panel: 0, page: 0 })
    await scan(page, 'aside')

    if (width === 375 || width === 1920) {
      const [name, type] = [await boxAt(rowOf(page, 'category').getByText('category', { exact: true })), await boxAt(rowOf(page, 'category').getByText('Text', { exact: true }))]
      expect(type.y >= name.y + name.height, `under at ${width} px`).toBe(width === 375)
      expect(type.x >= name.x + name.width, `beside at ${width} px`).toBe(width === 1920)
    }
  }
})
