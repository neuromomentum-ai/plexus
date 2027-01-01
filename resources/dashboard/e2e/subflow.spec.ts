import { expect, test, type APIRequestContext, type Page } from '@playwright/test'
import { runNow, write } from './api'
import { added, choose, chooseShown, drawnAndKnown, fieldOf, leadsTo, openConnections, problemsOf, saveOf, typeOf } from './canvas'
import { NAME, VIEWER } from './demo'
import { ALL_WIDTHS, atEveryWidth, button, dialogNamed, panelGroupOf, panelOf, personBox, PLAYED, regionOf, saveCase, versionCardOf } from './page'
import { fits } from './tables'

// Flows that call flows, over the flows of `called` in workbench/database/seeders/DemoSeeder.php, on a demo of its own
// (`demo-subflow`, playwright.config.ts). The tests stand in the order the demo is used up: those that only read, then
// the drafts of `paid-order-thanks`, then version 6 of `customer-note`, which leaves every caller behind, then the runs
// that wait, then the case. The file plays once on a demo.

const CALLER = 'paid-order-thanks'
const CALLED = 'customer-note'

test.describe.configure({ mode: 'serial' })
test.use({ viewport: { width: 1920, height: 1080 }, extraHTTPHeaders: NAME })

interface RunSaid {
  id: number
  status: string
  failure: string | null
  input: { fields: { id: number | string } }
  steps: { node_id: string; port: string | null; called?: { id: number } | null }[]
}

/** The id of the run that the step `note` of a run called, or undefined. */
const calledOf = (run: RunSaid) => run.steps.find((step) => step.node_id === 'note')?.called?.id

/** The run of the caller for this order, and the run it called. */
async function pairOf(api: APIRequestContext, order: number | string): Promise<{ caller: number; called: number }> {
  const { runs } = (await (await api.get(`/plexus/api/runs?flow=${CALLER}&triggered_by=record`)).json()) as { runs: { id: number }[] }

  for (const { id } of runs) {
    const run = await runNow<RunSaid>(api, id)
    const called = calledOf(run)

    if (run.input.fields.id === order && called) {
      return { caller: id, called }
    }
  }

  throw new Error(`No run of ${CALLER} for the order ${order} called a flow.`)
}

const stepsOf = (page: Page) => regionOf(page, 'Steps of this run')
const stepOf = (page: Page, sequence: number, node: string) => regionOf(page, `Step ${sequence}, ${node}`)

/** The page of the caller's run with the step that called chosen. */
async function openCall(page: Page, id: number): Promise<void> {
  await page.goto(`/plexus/runs/${id}`)
  await stepsOf(page).getByRole('button', { name: 'note', exact: true }).click()
  await expect(stepOf(page, 2, 'note')).toBeVisible()
}

// Fails without: the called run under the step's node, its cost told apart from the caller's, or the way to its page.
test('a run that called a flow says which run it called, what that cost and how it ended, and leads to it', async ({ page, request }) => {
  const { caller, called } = await pairOf(request, 1042)
  await openCall(page, caller)

  const row = stepsOf(page).getByRole('row').filter({ hasText: 'subflow' })
  await expect(row.getByRole('cell').last()).toHaveText(`in run ${called}`)
  await expect(stepOf(page, 2, 'note')).toContainText(
    `It called Run ${called} of Customer note, version 4, which ended done after 2.31 s and cost 0.00310 USD. That cost is the called run's own: it is not in this run's 0.00270 USD. The chain's box adds them.`,
  )
  await atEveryWidth(page, 'a run that called a flow', { widths: ALL_WIDTHS })

  await row.getByRole('link', { name: `Run ${called} of Customer note`, exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`/plexus/runs/${called}$`))
  await expect(page.getByText(`Started by Run ${caller}, which began its chain.`)).toBeVisible()
})

// Fails without: the reason of a call that did not end done in its step, as the engine stored it.
test('a call that failed, one the fences refused and one whose input did not fit each say why', async ({ page, request }) => {
  test.setTimeout(90_000)

  const ends: [number | string, (called: number) => string][] = [
    [1043, (called) => `It called Run ${called} of Customer note, version 4, which failed after 840 ms: the model's provider. It cost 0.00020 USD of its own. The node left by failed.`],
    [1044, (called) => `It asked for a run of Customer note, and that flow's fences refused it: its budget was spent. Run ${called} is stored as refused; nothing was played or paid. The node left by refused.`],
    ['A-1042', (called) => `The call was refused: its input did not fit version 4 of Customer note. order must be a whole number. Run ${called} keeps the input it would have had. The node left by refused.`],
  ]

  for (const [order, sentence] of ends) {
    const { caller, called } = await pairOf(request, order)
    await openCall(page, caller)
    await expect(stepOf(page, 2, 'note')).toContainText(sentence(called))
    await atEveryWidth(page, `the call of order ${order}`, { widths: ALL_WIDTHS })
  }
})

// Fails without: the filter's word for a run that a call started, or the run a listed run waits for.
test('the list of runs finds the called runs, and says which run a waiting caller waits for', async ({ page, request }) => {
  const { caller, called } = await pairOf(request, 1050)
  const listed = (id: number) => page.getByRole('link', { name: `Run ${id}`, exact: true }).filter({ visible: true })

  await page.goto('/plexus/runs')
  await page.getByLabel('Triggered by').selectOption('subflow')
  await button(page, 'Show').click()
  await expect(page).toHaveURL(/triggered_by=subflow/)
  await expect(listed(called)).toBeVisible()
  await expect(listed(caller)).toHaveCount(0)
  await atEveryWidth(page, 'the called runs', { widths: ALL_WIDTHS })

  await page.goto(`/plexus/runs?flow=${CALLER}&status=waiting`)
  await expect(page.getByText(`for run ${called}`, { exact: true }).filter({ visible: true })).toBeVisible()
  await atEveryWidth(page, 'the callers that wait', { widths: ALL_WIDTHS })
})

// Fails without: a card's line for a call, its warning where another version is active there, or the comparison's part of its own.
test('each version says which version it calls, and the comparison says which call changed', async ({ page }) => {
  await page.goto(`/plexus/flows/${CALLER}/versions`)

  await expect(versionCardOf(page, 4)).toContainText('It calls Customer note, version 5.')
  await expect(versionCardOf(page, 3)).toContainText('It calls version 4 of Customer note, and version 5 is active there now. It goes on calling version 4 until a new version of this flow is drafted and evaluated.')
  await expect(versionCardOf(page, 2)).toContainText(/It calls version 3 of Customer note, and version 5 is active there now\.(?! It goes on)/)
  await expect(versionCardOf(page, 4).getByRole('button', { name: /^Draft with the version active now/ })).toHaveCount(0)

  const changed = regionOf(page, 'What changed')
  await expect(changed.getByText('One flow it calls is called in another version.', { exact: true })).toBeVisible()
  await expect(changed.getByRole('heading', { name: 'Flows it calls', exact: true })).toBeVisible()
  await expect(changed.getByText('It calls customer-note, version 4, in version 3, and version 5 in version 4.', { exact: true })).toBeVisible()
  await atEveryWidth(page, 'the versions of a flow that calls', { widths: ALL_WIDTHS })
})

// Fails without: the called flow in the dialog that asks before an evaluation is paid for.
test('the dialog before an evaluation says that the called flow is played for real', async ({ page }) => {
  await page.goto(`/plexus/flows/${CALLER}/versions`)
  await button(page, 'Evaluate version 4').click()

  const dialog = dialogNamed(page, 'Evaluate version 4?')
  await expect(dialog.getByText("Each play that reaches the node note plays Customer note, version 5, for real and outside its fences, unless its case says how that call ends. What that costs is part of this evaluation's cost and of its limit.", { exact: true })).toBeVisible()
  await atEveryWidth(page, 'the dialog before an evaluation', { widths: ALL_WIDTHS, also: () => fits(page, dialog) })
})

const inputOf = (page: Page) => panelGroupOf(page, 'Input')
const switchOf = (page: Page, name: string, side: string) => inputOf(page).getByRole('radiogroup', { name, exact: true }).getByRole('radio', { name: side, exact: true })
const listOfValues = (page: Page) => page.getByRole('dialog', { name: 'Choose a value', exact: true })

// Fails without: the called version's fields drawn in the node, the refusal of a required one left empty, a value of another type refused, or the entries kept as they were filled.
test('a sub-flow node is added, its input is filled from the run and by hand, and the version keeps it', async ({ page }) => {
  test.setTimeout(120_000)
  await page.goto(`/plexus/flows/${CALLER}/versions/4`)
  await drawnAndKnown(page)

  await test.step('the palette holds it, and a new one asks for a flow', async () => {
    await expect(typeOf(page, 'Sub-flow')).toHaveAccessibleDescription('Calls another flow')
    await added(page, 'Sub-flow', 'subflow')
    await choose(page, 'note')
    await openConnections(page)
    await leadsTo(page, 'refused').selectOption({ label: 'subflow' })
    await choose(page, 'subflow')
    await openConnections(page)
    await leadsTo(page, 'out').selectOption({ label: 'sorry' })
    await expect(panelOf(page).getByRole('region', { name: '1 problem', exact: true })).toContainText('a sub-flow needs a flow')
  })

  await test.step('a required field left empty refuses the save', async () => {
    await fieldOf(page, 'Flow').selectOption(CALLED)
    await expect(panelGroupOf(page, 'The version it calls')).toContainText(/Saved now, this version will call version 5 [0-9a-f]{8} of Customer note, the one active there\./)
    await expect(inputOf(page).getByText('order is required', { exact: true })).toBeVisible()
    await expect(problemsOf(page).getByRole('button')).toHaveText(['subflow: the input of customer-note needs order'])
    await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  })

  await test.step('a value of another type cannot be chosen', async () => {
    await switchOf(page, 'order', 'A value from the run').click()
    await inputOf(page).getByRole('button', { name: /Choose a value/ }).click()
    const text = listOfValues(page).getByRole('option', { name: /status/ })
    await expect(text).toHaveAttribute('aria-disabled', 'true')
    await text.click({ force: true })
    await expect(listOfValues(page)).toBeVisible()
    for (const width of ALL_WIDTHS) {
      await page.setViewportSize({ width, height: 1080 })
      await fits(page, listOfValues(page))
    }
    await page.setViewportSize({ width: 1920, height: 1080 })
    await listOfValues(page).getByRole('option', { name: /fields › id/ }).click()
    await expect(problemsOf(page)).toHaveCount(0)
  })

  await test.step('what is saved is read back', async () => {
    await inputOf(page).getByRole('combobox', { name: /^tone/ }).selectOption('plain')
    await saveOf(page).click()
    await expect(page).toHaveURL(new RegExp(`/${CALLER}/versions/5$`))
    await page.reload()
    await drawnAndKnown(page)
    await choose(page, 'subflow')
    await expect(fieldOf(page, 'Flow')).toHaveValue(CALLED)
    await expect(switchOf(page, 'order', 'A value from the run')).toBeChecked()
    await expect(inputOf(page).locator('[data-path="input.fields.id"]')).toBeVisible()
    await expect(switchOf(page, 'tone', 'A fixed value')).toBeChecked()
    await expect(inputOf(page).getByRole('combobox', { name: /^tone/ }).locator('option:checked')).toHaveText('plain')
  })
})

// Fails without: the line of the pinned version and its form in a narrow panel, edited or read only.
test('the panel of a node that calls a flow that has moved on fits at every width', async ({ page, browser }) => {
  test.setTimeout(90_000)
  const reader = await browser.newContext({ extraHTTPHeaders: VIEWER })

  for (const one of [page, await reader.newPage()]) {
    await one.goto(`/plexus/flows/${CALLER}/versions/3`)
    await chooseShown(one, 'note', 'Sub-flow')
    await expect(panelGroupOf(one, 'The version it calls')).toContainText(/Version 4 [0-9a-f]{8}\. Version 5 of Customer note is active now\. This version goes on calling version 4; a new draft calls version 5\./)
    await atEveryWidth(one, 'the panel of a call', { widths: ALL_WIDTHS, also: async () => fits(one, panelOf(one)) })
  }

  await reader.close()
})

// Fails without: the button of a version that is behind, or the new version's call of the version active now.
test('a press drafts a version anew with the version active now', async ({ page }) => {
  await page.goto(`/plexus/flows/${CALLER}/versions`)
  await versionCardOf(page, 3).getByRole('button', { name: 'Draft with the version active now, version 3', exact: true }).click()

  await expect(page).toHaveURL(new RegExp(`/${CALLER}/versions/6$`))
  await expect(page.getByText('Version 6 is version 3 with the versions it calls as they are now.', { exact: true }).filter({ visible: true })).toBeVisible()
  await page.goto(`/plexus/flows/${CALLER}/versions`)
  await expect(versionCardOf(page, 6)).toContainText('It calls Customer note, version 5.')
})

// Fails without: the callers named before an activation, or counted after it.
test('activating a version of the called flow names its callers, then counts those left behind', async ({ page }) => {
  test.setTimeout(90_000)
  await page.goto(`/plexus/flows/${CALLED}/versions/5`)
  await drawnAndKnown(page)
  await choose(page, 'review')
  await fieldOf(page, 'Question').fill('Send this note now?')
  await saveOf(page).click()
  await expect(page).toHaveURL(new RegExp(`/${CALLED}/versions/6$`))

  await page.goto(`/plexus/flows/${CALLED}/versions`)
  await button(page, 'Activate version 6').click()
  const dialog = dialogNamed(page, 'Activate version 6?')
  await expect(dialog.getByText('4 versions of 3 other flows call a version of this flow:', { exact: true })).toBeVisible()
  await expect(dialog.getByRole('listitem')).toHaveText([
    /^\s*Order follow-up: its active version 6 calls version 4\s*$/,
    /^\s*Paid order, thanks: its active version 3 calls version 4\s*$/,
    /^\s*Restock.*: its active version 2 calls version 3\s*$/,
    /^\s*Order follow-up: its passed version 7 calls version 4\s*$/,
  ])
  await expect(
    dialog.getByText('An active version goes on calling the version it names: version 5 is retired here and still runs where it is called. A passed version that calls another version than 6 can no longer be activated. To call version 6, a flow whose version calls another one needs a new version, drafted and evaluated.', { exact: true }),
  ).toBeVisible()
  await atEveryWidth(page, 'the dialog that activates', { widths: ALL_WIDTHS, also: () => fits(page, dialog) })

  await dialog.getByRole('button', { name: 'Activate version 6', exact: true }).click()
  await expect(versionCardOf(page, 6)).toContainText('3 active versions of other flows go on calling an earlier version. 1 passed version can no longer be activated.')
})

const runBox = (page: Page) => regionOf(page, 'Waiting for a run')

// Fails without: the caller's wait said with no question of its own, or its run taken on once the called run has ended.
test('a caller waits for the run it called, and a yes there ends both', async ({ page, request }) => {
  test.setTimeout(120_000)
  const { caller, called } = await pairOf(request, 1050)
  await page.goto(`/plexus/runs/${caller}`)
  await expect(runBox(page)).toContainText(`Run ${called} of Customer note waits for a person`)
  await expect(runBox(page)).toContainText('This run goes on when that run has ended.')
  await expect(runBox(page).getByRole('textbox')).toHaveCount(0)
  await expect(runBox(page).getByRole('button')).toHaveText(['Stop this run'])
  await atEveryWidth(page, 'a run that waits for a run', { widths: ALL_WIDTHS })

  await runBox(page).getByRole('link', { name: `Open run ${called}`, exact: true }).click()
  await expect(page.getByText(`Started by Run ${caller}, which began its chain and waits for this run.`)).toBeVisible()
  await expect(personBox(page)).toContainText(`When this run ends, run ${caller} goes on: by out when it ended done, by failed when it was stopped or failed.`)
  await atEveryWidth(page, 'the run that is waited for', { widths: ALL_WIDTHS })

  await personBox(page).getByRole('button', { name: 'Yes', exact: true }).click()
  await expect.poll(async () => (await runNow<RunSaid>(request, called)).status, PLAYED).toBe('done')
  await expect.poll(async () => (await runNow<RunSaid>(request, caller)).status, PLAYED).toBe('done')

  await page.goto(`/plexus/runs/${caller}`)
  await expect(stepsOf(page).getByRole('row').filter({ hasText: 'subflow' }).getByRole('cell').nth(3)).toHaveText('out')
})

// Fails without: the stop of a caller taken to the run it waits for, or that said before the press.
test('a stop of a caller that waits stops the run it called too', async ({ page, request }) => {
  test.setTimeout(90_000)
  const input = { record: 'orders', event: 'created', key: '1060', fields: { id: 1060, status: 'paid', total: 88 }, changed: [] }
  const asked = await write(request, `/plexus/api/flows/${CALLER}/runs`, { input })
  expect(asked.status(), await asked.text()).toBe(202)
  const caller = ((await asked.json()) as { run: number }).run
  await expect.poll(async () => (await runNow<RunSaid>(request, caller)).status, PLAYED).toBe('waiting')
  const called = calledOf(await runNow<RunSaid>(request, caller))!

  await page.goto(`/plexus/runs/${caller}`)
  await button(page, 'Stop this run').click()
  await expect(page.getByText(`Run ${called}, which it waits for, is stopped too.`, { exact: true })).toBeVisible()
  await atEveryWidth(page, 'the question before a stop', { widths: ALL_WIDTHS })
  await button(page, 'Stop the run').click()

  await expect(page.getByRole('heading', { name: 'Failed: stopped', exact: true })).toBeVisible()
  const ended = await runNow<RunSaid>(request, called)
  expect([ended.status, ended.failure]).toEqual(['failed', 'stopped'])
})

const answersOf = (page: Page) => regionOf(page, 'What a called flow answers')

// Fails without: the part of the form for the calls, its rows sent with the case, or the results in a case that is only read.
test('a case says how the calls end, and a result added is kept', async ({ page }) => {
  test.setTimeout(90_000)
  const at = `/plexus/flows/${CALLER}/cases/refund-refused`
  await page.goto(at)
  await expect(answersOf(page).getByText('Sub-flow, calls Customer note', { exact: true }).first()).toBeVisible()
  const note = answersOf(page).getByRole('group', { name: 'note', exact: true })
  await note.getByRole('button', { name: 'Add a result', exact: true }).click()
  await note.getByRole('combobox', { name: 'Result', exact: true }).nth(2).selectOption('failed')
  await atEveryWidth(page, 'a case of a flow that calls', { widths: ALL_WIDTHS })
  await saveCase(page).click()
  await expect(page.getByText('The case refund-refused is saved.', { exact: true })).toBeVisible()

  await page.goto(at)
  await expect(note.getByRole('combobox', { name: 'Result', exact: true }).nth(2)).toHaveValue('failed')

  await page.goto(`/plexus/flows/${CALLER}/case-changes`)
  await page.getByRole('link', { name: 'Show the case as it was', exact: true }).first().click()
  await page.locator('summary', { hasText: 'refund-refused' }).click()
  await expect(answersOf(page)).toContainText('note: 1. Refused, 2. Failed')
  await atEveryWidth(page, 'the case as it was', { widths: ALL_WIDTHS })
})
