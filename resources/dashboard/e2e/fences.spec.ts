import { expect, test, type Page, type Request } from '@playwright/test'
import { VIEWER } from './demo'
import { changed, field, regionOf, type Row, recordsDialogs, scan, sideways } from './page'
import { DISCARD, pressLine, servedAs } from './kept'

// A flow's fences: the box "Its fences" on the flow's page, the form behind
// "Edit the fences", a save it refuses and the changes of the flow's settings. They read the demo's flow
// `fenced` (workbench/database/seeders/DemoSeeder.php), which no other test on this demo writes to: three limits, a budget of 1.00 EUR a
// day and 10.00 a month, of which a run of its chat started at seeding spent 0.46, a breaker, a time limit of 30 seconds,
// three refused words and a time switched off, and the three changes that led there. The states the demo has no row for
// (resting, no fences, settings that no longer validate, a stale save, the application's refusal, a session ended, a
// second page of changes) are the real answer changed, or a made answer of a PUT, never the HTML. A save a field refuses
// reaches the demo, which writes nothing; the saves the demo stores, the day's budget made 1.50 and a chain's budget set and
// taken away, are this file's last two tests, so that no test before them reads what they changed. The tests of a file run
// in order, in one worker. What was spent today and this month is read from the flow's answer, never written here: a run
// that crosses midnight (UTC) after seeding reads 0.00 today.

const PAGE = '/plexus/flows/fenced/versions'
const FORM = '/plexus/flows/fenced/fences'
const HISTORY = '/plexus/flows/fenced/settings-changes'
const FLOW = /\/plexus\/api\/flows\/fenced$/
const PUT = /\/plexus\/api\/flows\/fenced\/fences$/
const CHANGES = /\/plexus\/api\/flows\/fenced\/settings-changes(\?.*)?$/

const NO_FENCES = 'This flow has no fences: every run asked for is played, and nothing it spends is counted against a budget.'
const STALE = 'The fences of this flow have been changed since the page read them: read them again.'
const APPLICATION = 'Fenced needs a limit that counts runs tagged question, or it stops answering questions.'
const CHAIN_BUDGET = 'A chain it begins may spend, in US dollars'

/** The flow's answer with its fences changed as `change` says. */
async function fencesSaid(page: Page, change: (fences: Row) => void): Promise<void> {
  await page.route(FLOW, (route) => changed<{ fences: Row }>(route, (body) => change(body.fences)))
}

/** Every PUT of the fences, as it is sent; answered by the next of `answers` (the last stands), no request reaching the demo. */
function answered(page: Page, ...answers: { status: number; body: unknown }[]): Request[] {
  const sent: Request[] = []

  void page.route(PUT, async (route) => {
    sent.push(route.request())
    const answer = answers.length > 1 ? answers.shift()! : answers[0]!

    return route.fulfill({ status: answer.status, json: answer.body })
  })

  return sent
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const fencesBox = (page: Page) => regionOf(page, 'Its fences')
const editOf = (page: Page) => page.getByRole('link', { name: 'Edit the fences', exact: true })
const limitOf = (page: Page, number: number) => page.getByRole('group', { name: `Limit ${number}`, exact: true })
const saveFencesOf = (page: Page) => page.getByRole('button', { name: 'Save the fences', exact: true })
const refusedOf = (page: Page) => page.getByRole('alert').filter({ has: page.getByRole('heading', { name: 'The fences were not saved' }) })
const changesOf = (page: Page) => fencesBox(page).getByRole('list', { name: 'Its last changes' }).getByRole('listitem')

/** What the flow has spent today and this month, as its answer says now, in its budget's currency, with two decimals. */
async function spent(page: Page): Promise<{ day: string; month: string; dayShare: number; monthShare: number }> {
  const answer = (await (await page.request.get('/plexus/api/flows/fenced')).json()) as { fences: { spend: { day: number; month: number }; settings: { budget: { day: number; month: number } } } }
  const { spend, settings } = answer.fences

  return {
    day: spend.day.toFixed(2),
    month: spend.month.toFixed(2),
    dayShare: Math.min(100, Math.round((spend.day / settings.budget.day) * 100)),
    monthShare: Math.min(100, Math.round((spend.month / settings.budget.month) * 100)),
  }
}

async function form(page: Page): Promise<void> {
  await page.goto(FORM)
  await expect(page.getByRole('heading', { name: 'The fences of Fenced', level: 1 })).toBeVisible()
  await expect(field(page, 'A day')).toHaveValue('1')
}

test.describe('the box on the flow\'s page', () => {
  test('reads the fences as F1 draws them, for one who may change them, after how the flow is started', async ({ page }) => {
    const spend = await spent(page)
    await page.goto(PAGE)
    const fences = fencesBox(page)
    await expect(fences).toBeVisible()

    await expect(fences.getByText(/^What stands before each run of this flow/)).toHaveText(
      'What stands before each run of this flow: how many may be asked for, what may be spent, when it rests. A change here holds at once, for every run asked for after it, with no new version.',
    )
    await expect(editOf(page)).toHaveAttribute('href', FORM)

    const rows = fences.getByRole('table', { name: 'Limits' }).getByRole('row')
    await expect(rows).toHaveCount(4)
    await expect(rows.nth(1).getByRole('cell')).toHaveText(['questions per caller', 'caller', 'tagged question', '20 in 24 h'])
    await expect(rows.nth(2).getByRole('cell')).toHaveText(['drafts per conversation', 'thread', 'tagged draft', '3 in 24 h'])
    await expect(rows.nth(3).getByRole('cell')).toHaveText(['drafts per caller', 'caller', 'tagged draft', '5 in 24 h'])

    await expect(fences.getByText('1.00 EUR a day and 10.00 EUR a month, by the UTC calendar, at 0.92 EUR to the dollar.', { exact: true })).toBeVisible()
    await expect(fences.getByText(`${spend.day} of 1.00 EUR`, { exact: true })).toBeVisible()
    await expect(fences.getByRole('img', { name: `${spend.dayShare} percent of the day's budget spent` })).toBeVisible()
    await expect(fences.getByText(`${spend.month} of 10.00 EUR`, { exact: true })).toBeVisible()
    await expect(fences.getByRole('img', { name: `${spend.monthShare} percent of the month's budget spent` })).toBeVisible()
    await expect(fences.getByText('What was priced, so at least what the provider billed.', { exact: true })).toBeVisible()

    await expect(fences.getByText('5 failures of the provider within 5 minutes rest it for 10 minutes.', { exact: true })).toBeVisible()
    await expect(fences.getByText('Not resting', { exact: true })).toBeVisible()
    await expect(fences.getByText('A run on a thread may take 30 seconds.', { exact: true })).toBeVisible()

    const words = fences.getByRole('definition')
    await expect(fences.getByRole('term')).toHaveText(['rate', 'budget', 'resting', 'unpriced'])
    await expect(words).toHaveText([
      'You have asked a lot today. Please try again tomorrow.',
      "We have reached today's limit. Please come back tomorrow.",
      'We are having trouble right now. Please try again in a few minutes.',
      'No words: the run answers with an empty text.',
    ])

    await expect(changesOf(page)).toHaveText([
      "5 Dec 2026, 14:02, ada@example.com: the day's budget, 0.50 → 1.00 EUR.",
      '4 Dec 2026, 09:15, the console: added the limit drafts per caller; set the breaker.',
      '3 Dec 2026, 18:40, ben@example.com: the times, monday-morning switched off.',
    ])
    await expect(fences.getByRole('link', { name: 'All changes of its settings' })).toHaveAttribute('href', HISTORY)

    // After "How this flow is started", and before the flow's runs.
    const started = (await page.getByRole('region', { name: /^How this flow is started/ }).boundingBox())!
    const own = (await fences.boundingBox())!
    expect(own.y).toBeGreaterThan(started.y + started.height)
    await scan(page)
  })

  test('for one who may not change them: no button, and the lead names the console', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto(PAGE)
    const fences = fencesBox(page)

    await expect(fences.getByText(/^What stands before each run of this flow/)).toHaveText(/with no new version\. They are changed with php artisan plexus:settings\.$/)
    await expect(editOf(page)).toHaveCount(0)
    await expect(fences.getByText(/ of 1\.00 EUR$/)).toBeVisible()
    await expect(changesOf(page)).toHaveCount(3)
    await scan(page)
  })

  test('says a breaker that rests until when, in the warning ink', async ({ page }) => {
    const until = new Date(Date.now() + 10 * 60_000)
    await fencesSaid(page, (fences) => {
      fences.resting_until = `${until.toISOString().slice(0, 19)}Z`
    })
    await page.goto(PAGE)

    const mark = fencesBox(page).getByText(/^Resting until .* UTC$/)
    await expect(mark).toBeVisible()
    await expect(fencesBox(page).getByText('Not resting')).toHaveCount(0)
    await expect(mark).toHaveCSS('color', 'rgb(146, 64, 14)')
    await scan(page)
  })

  test('says a flow with no fences has none, and that no change is recorded', async ({ page }) => {
    await fencesSaid(page, (fences) => {
      fences.settings = {}
      fences.spend = null
      fences.changes = []
    })
    await page.goto(PAGE)

    await expect(fencesBox(page).getByText(NO_FENCES, { exact: true })).toBeVisible()
    await expect(fencesBox(page).getByRole('table')).toHaveCount(0)
    await expect(fencesBox(page).getByRole('heading', { name: 'Budget' })).toHaveCount(0)
    await expect(editOf(page)).toBeVisible()
    await expect(fencesBox(page).getByText('No change of its settings is recorded.', { exact: true })).toBeVisible()
    await scan(page)
  })

  test('says a limit whose tag is stored empty as tagged "", never as every run', async ({ page }) => {
    await fencesSaid(page, (fences) => {
      const settings = fences.settings as { limits: Row[] }
      settings.limits = [{ name: 'empty tag', by: 'caller', tag: '', max: 2, per_hours: 1 }, { name: 'no tag', by: 'thread', max: 3, per_hours: 1 }]
    })
    await page.goto(PAGE)

    const rows = fencesBox(page).getByRole('table', { name: 'Limits' }).getByRole('row')
    await expect(rows.nth(1).getByRole('cell')).toHaveText(['empty tag', 'caller', 'tagged ""', '2 in 1 h'])
    await expect(rows.nth(2).getByRole('cell')).toHaveText(['no tag', 'thread', 'every run', '3 in 1 h'])
  })

  test('says its fences could not be read in their place when the flow cannot be read', async ({ page }) => {
    await page.route(FLOW, (route) => route.fulfill({ status: 500, json: { message: 'Server Error' } }))
    await page.goto(PAGE)

    await expect(page.getByText('Its fences could not be read.', { exact: true })).toBeVisible()
    await expect(fencesBox(page)).toHaveCount(0)
    await scan(page)
  })

  test('says each fault of settings that no longer validate, and where to set them right', async ({ page }) => {
    await fencesSaid(page, (fences) => {
      fences.problems = ['settings.limits.0.max must be an integer of at least 1', 'settings.budget.currency must be a non-empty string']
    })
    await page.goto(PAGE)

    await expect(fencesBox(page).getByText('settings.limits.0.max must be an integer of at least 1', { exact: true })).toBeVisible()
    await expect(fencesBox(page).getByText('settings.budget.currency must be a non-empty string', { exact: true })).toBeVisible()
    await expect(fencesBox(page).getByText('Set them right in the form, or with php artisan plexus:settings.', { exact: true })).toBeVisible()
    await scan(page)
  })
})

test.describe('the form', () => {
  test("Edit the fences opens it as F2 draws it, with the fences as stored, titled by the flow's name, with its save in the accent", async ({ page }) => {
    const spend = await spent(page)
    await page.goto(PAGE)

    await test.step('Edit the fences opens it as F2 draws it, with the fences as stored', async () => {
      await editOf(page).click()
      await expect(page).toHaveURL(new RegExp(`${FORM}$`))
      await expect(page.getByRole('heading', { name: 'The fences of Fenced', level: 1 })).toBeVisible()
      await expect(page.getByRole('link', { name: 'Fenced', exact: true })).toHaveAttribute('href', PAGE)

      await expect(page.getByRole('group', { name: /^Limit \d$/ })).toHaveCount(3)
      const second = limitOf(page, 2)
      await expect(second.getByRole('textbox', { name: 'Name' })).toHaveValue('drafts per conversation')
      await expect(second.getByRole('combobox', { name: 'Counts by' })).toHaveValue('thread')
      await expect(second.getByRole('textbox', { name: 'Of runs tagged' })).toHaveValue('draft')
      await expect(second.getByRole('textbox', { name: 'At most' })).toHaveValue('3')
      await expect(second.getByRole('textbox', { name: 'In hours' })).toHaveValue('24')
      await expect(page.getByRole('button', { name: 'Remove the limit drafts per conversation' })).toBeVisible()

      await expect(page.getByRole('checkbox', { name: /^This flow has a budget/ })).toBeChecked()
      await expect(field(page, 'A day')).toHaveValue('1')
      await expect(field(page, 'A month')).toHaveValue('10')
      await expect(field(page, 'In the currency')).toHaveValue('EUR')
      await expect(field(page, 'One dollar buys')).toHaveValue('0.92')
      await expect(page.getByText(`Spent so far: ${spend.day} EUR today, ${spend.month} EUR this month.`, { exact: false })).toBeVisible()

      await expect(page.getByRole('checkbox', { name: 'Rest the flow when its provider keeps failing' })).toBeChecked()
      await expect(field(page, 'Failures')).toHaveValue('5')
      await expect(field(page, 'Within minutes')).toHaveValue('5')
      await expect(field(page, 'Rest for minutes')).toHaveValue('10')
      await expect(field(page, 'A run may take, seconds')).toHaveValue('30')

      await expect(field(page, 'When a limit is reached')).toHaveValue('You have asked a lot today. Please try again tomorrow.')
      await expect(field(page, 'When a model has no price')).toHaveValue('')
      await expect(page.getByText('Leaving with changes unsaved asks first.', { exact: true })).toHaveCount(0)
      await scan(page)
    })

    await test.step("is titled by the flow's name, as its heading, and its save is in the accent, as F2 draws it", async () => {
      await expect(page).toHaveTitle('The fences of Fenced · Plexus')
      await expect(saveFencesOf(page)).toHaveClass(/\bbg-accent\b/)
    })
  })

  test('a save sends the fences as the form says them with the stamp read: Remove and Add a limit change only the rows', async ({ page }) => {
    const read = page.waitForResponse(FLOW)
    await form(page)
    const shown = (await (await read).json()) as { fences: { settings: Row; stamp: string } }
    const sent = answered(page, { status: 200, body: { saved: true, stamp: 'b'.repeat(64) } })

    await page.getByRole('button', { name: 'Remove the limit drafts per conversation' }).click()
    await expect(page.getByRole('group', { name: /^Limit \d$/ })).toHaveCount(2)
    await page.getByRole('button', { name: 'Add a limit', exact: true }).click()
    const added = limitOf(page, 3)
    await expect(added.getByRole('textbox', { name: 'Name' })).toBeFocused()
    await added.getByRole('textbox', { name: 'Name' }).fill('questions per thread')
    await added.getByRole('combobox', { name: 'Counts by' }).selectOption('thread')
    await added.getByRole('textbox', { name: 'At most' }).fill('4')
    await added.getByRole('textbox', { name: 'In hours' }).fill('1')

    await saveFencesOf(page).click()
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`))
    expect(sent).toHaveLength(1)
    const body = sent[0]!.postDataJSON() as { fences: Row; stamp: string }
    const stored = shown.fences.settings as { limits: Row[] }
    expect(body.stamp).toBe(shown.fences.stamp)
    expect(body.fences).toEqual({
      ...stored,
      limits: [stored.limits[0], stored.limits[2], { name: 'questions per thread', by: 'thread', max: 4, per_hours: 1 }],
    })
  })

  test('a save a field refuses says F3 above the form, and the sentence under its field, which is marked and reached by its link', async ({ page }) => {
    await form(page)
    const most = limitOf(page, 2).getByRole('textbox', { name: 'At most' })
    await most.fill('0')
    await saveFencesOf(page).click()

    const refused = refusedOf(page)
    await expect(refused).toBeVisible()
    await expect(refused).toBeFocused()
    await expect(refused.getByText('Nothing was changed. Set these right and save again:', { exact: true })).toBeVisible()
    await expect(refused.getByRole('listitem')).toHaveText(['Limit 2, at most: must be an integer of at least 1.'])
    await expect(most).toHaveAttribute('aria-invalid', 'true')
    await expect(most).toHaveAccessibleDescription(/Must be an integer of at least 1\./)
    await expect(limitOf(page, 2).getByText('Must be an integer of at least 1.', { exact: true })).toBeVisible()
    // Above the form: before its first part.
    const top = (await refused.boundingBox())!
    const limits = (await page.getByRole('region', { name: 'Limits', exact: true }).boundingBox())!
    expect(top.y + top.height).toBeLessThanOrEqual(limits.y)
    await scan(page)

    await refused.getByRole('link', { name: 'Limit 2, at most' }).click()
    await expect(most).toBeFocused()

    // Typed in again, the field loses what was said of it.
    await most.fill('3')
    await expect(most).not.toHaveAttribute('aria-invalid', 'true')
    // The last field said typed in again: the alert does not say anew that the fences have problems.
    await expect(refused.getByText('The fences have problems.', { exact: true })).toHaveCount(0)
  })

  // Fails without: the chain's budget in the form, or its fault under its own field.
  test("a chain's budget that is no number above 0 is said under its field, and the day's budget stays as it was", async ({ page }) => {
    await form(page)
    const chain = field(page, CHAIN_BUDGET)
    await expect(chain).toHaveValue('')
    await expect(chain).toHaveAccessibleDescription("What a run of this flow and every run it starts, directly or through other runs, may spend together, the first run included. In US dollars, as a run's cost is kept: the flows of one chain may have budgets in different currencies. Once it is spent, a start that would join the chain is refused. Empty: no chain budget.")
    await chain.fill('half')
    await saveFencesOf(page).click()

    await expect(refusedOf(page).getByRole('listitem')).toHaveText([`${CHAIN_BUDGET}: must be a number above 0.`])
    await expect(chain).toHaveAttribute('aria-invalid', 'true')
    await expect(chain).toHaveAccessibleDescription(/Must be a number above 0\./)
    await expect(field(page, 'A day')).toHaveValue('1')
    await scan(page)
  })

  test("a fault of a limit as a whole marks its name, which F3's link leads to", async ({ page }) => {
    await form(page)
    answered(page, { status: 422, body: { message: 'The fences have problems.', problems: { limits: { 1: { entry: ['settings.limits.1 must be an object'] } } } } })
    await saveFencesOf(page).click()

    const refused = refusedOf(page)
    await expect(refused.getByRole('listitem')).toHaveText(['Limit 2: must be an object.'])
    const name = limitOf(page, 2).getByRole('textbox', { name: 'Name', exact: true })
    await expect(name).toHaveAttribute('aria-invalid', 'true')
    await expect(name).toHaveAccessibleDescription('Must be an object.')
    await scan(page)

    await refused.getByRole('link', { name: 'Limit 2', exact: true }).click()
    await expect(name).toBeFocused()
  })

  test("the application's refusal is said in F3's list after its words", async ({ page }) => {
    await form(page)
    answered(page, { status: 422, body: { message: 'The application refused these fences.', problems: { application: [APPLICATION] } } })
    await page.getByRole('button', { name: 'Remove the limit questions per caller' }).click()
    await saveFencesOf(page).click()

    const refused = refusedOf(page)
    await expect(refused).toBeFocused()
    await expect(refused.getByRole('listitem')).toHaveText([`The application says: ${APPLICATION}`])
    await expect(page).toHaveURL(new RegExp(`${FORM}$`))
    await scan(page)
  })

  // Fails without: the edits offered again once their page has been read anew.
  test('a stale save says so with Read them again, which reads the fences anew and offers what was typed', async ({ page }) => {
    await form(page)
    answered(page, { status: 409, body: { message: STALE } })
    await field(page, 'A day').fill('2')
    await saveFencesOf(page).click()

    const refused = refusedOf(page)
    await expect(refused.getByText(STALE, { exact: true })).toBeVisible()
    const again = refused.getByRole('button', { name: 'Read them again', exact: true })
    await expect(again).toBeVisible()
    await scan(page)

    await again.click()
    await expect(field(page, 'A day')).toHaveValue('1')
    await expect(field(page, 'A day')).toBeDisabled()
    await expect(saveFencesOf(page)).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Cancel', exact: true })).toBeEnabled()
    await expect(refusedOf(page)).toHaveCount(0)

    await pressLine(page, 'Continue')
    await expect(field(page, 'A day')).toHaveValue('2')
  })

  test('after Read them again, the next save is sent with the stamp read anew', async ({ page }) => {
    const anew = 'a'.repeat(64)
    await form(page)
    const sent = answered(
      page,
      { status: 409, body: { message: STALE } },
      { status: 422, body: { message: 'The fences have problems.', problems: { time_limit: ['settings.time_limit must be an integer from 1 to 600'] } } },
    )
    await field(page, 'A day').fill('2')
    await saveFencesOf(page).click()
    await expect(refusedOf(page).getByText(STALE, { exact: true })).toBeVisible()
    const first = (sent[0]!.postDataJSON() as { stamp: string }).stamp
    expect(first).not.toBe(anew)

    await fencesSaid(page, (fences) => {
      fences.stamp = anew
    })
    await refusedOf(page).getByRole('button', { name: 'Read them again', exact: true }).click()
    await expect(field(page, 'A day')).toHaveValue('1')
    await pressLine(page, 'Continue')
    await saveFencesOf(page).click()

    await expect.poll(() => sent.length).toBe(2)
    expect((sent[1]!.postDataJSON() as { stamp: string }).stamp).toBe(anew)
  })

  test('a read again that fails says so, and keeps the form and Read them again', async ({ page }) => {
    await form(page)
    const sent = answered(page, { status: 409, body: { message: STALE } })
    await field(page, 'A day').fill('2')
    await saveFencesOf(page).click()
    await expect(refusedOf(page).getByText(STALE, { exact: true })).toBeVisible()

    await page.route(FLOW, (route) => route.fulfill({ status: 500, json: { message: 'Server Error' } }))
    await refusedOf(page).getByRole('button', { name: 'Read them again', exact: true }).click()

    const refused = refusedOf(page)
    await expect(refused.getByText('The fences could not be read again: try once more, or reload the page.', { exact: true })).toBeVisible()
    await expect(refused.getByRole('button', { name: 'Read them again', exact: true })).toBeVisible()
    await expect(field(page, 'A day')).toHaveValue('2')
    await scan(page)

    // The save that follows is sent from the stamp the page read, which no failed read replaced.
    await saveFencesOf(page).click()
    await expect.poll(() => sent.length).toBe(2)
    expect((sent[1]!.postDataJSON() as { stamp: string }).stamp).toBe((sent[0]!.postDataJSON() as { stamp: string }).stamp)
  })

  test('a session that has ended says how to save', async ({ page }) => {
    await form(page)
    answered(page, { status: 419, body: { message: 'CSRF token mismatch.' } })
    await field(page, 'A day').fill('2')
    await saveFencesOf(page).click()

    await expect(refusedOf(page).getByText('Your session has ended: reload the page to save the fences.', { exact: true })).toBeVisible()
    await expect(field(page, 'A day')).toHaveValue('2')
  })

  test('one the gate refuses is not drawn the form: the address says why', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto(FORM)

    await expect(page.getByText('You may not change the fences of a flow.', { exact: true })).toBeVisible()
    await expect(saveFencesOf(page)).toHaveCount(0)
    await expect(page.getByRole('group', { name: /^Limit \d$/ })).toHaveCount(0)
    await scan(page)
  })

  // Fails without: the question "Cancel" asks over edits, and the form as typed on a no.
  test('Cancel with changes unsaved asks first, and dismissed keeps the form as typed', async ({ page }) => {
    await form(page)
    const { asked, answerWith } = recordsDialogs(page)

    await field(page, 'Failures').fill('7')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect.poll(() => asked).toEqual([DISCARD])
    await expect(page).toHaveURL(new RegExp(`${FORM}$`))
    await expect(field(page, 'Failures')).toHaveValue('7')

    answerWith('accept')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`))
    expect(asked).toEqual([DISCARD, DISCARD])
  })
})

// Fails without: the line that leaving asks, and the question, where the host keeps no edits.
test('where the edits are not kept, the form says that leaving asks, and a link asks', async ({ page }) => {
  await servedAs(page, null)
  const { asked } = recordsDialogs(page)
  await form(page)
  await field(page, 'Failures').fill('7')
  await expect(page.getByText('Leaving with changes unsaved asks first.', { exact: true })).toBeVisible()
  await page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Flows', exact: true }).click()
  await expect.poll(() => asked).toEqual(['Leave without saving? Your changes to the fences are not stored.'])
  await expect(page).toHaveURL(new RegExp(`${FORM}$`))
})

test.describe('the changes of its settings', () => {
  test('are listed newest first, each by when, whom and through what, and what each setting was and became', async ({ page }) => {
    await page.goto(PAGE)
    await fencesBox(page).getByRole('link', { name: 'All changes of its settings' }).click()
    await expect(page).toHaveURL(new RegExp(`${HISTORY}$`))
    await expect(page.getByRole('heading', { name: 'Changes of the settings of Fenced', level: 1 })).toBeVisible()

    const changes = page.getByRole('main').getByRole('listitem')
    await expect(changes).toHaveCount(3)
    await expect(changes.nth(0)).toContainText('5 Dec 2026, 14:02 UTC')
    await expect(changes.nth(0)).toContainText('by ada@example.com, in the dashboard')
    await expect(changes.nth(1)).toContainText('by nobody named, from the console')
    await expect(changes.nth(2)).toContainText('by ben@example.com, in the dashboard')

    const cells = (at: number) => changes.nth(at).getByRole('row').filter({ has: page.getByRole('cell') })
    await expect(cells(0).getByRole('cell')).toHaveText(["The day's budget", '0.50 EUR', '1.00 EUR'])
    await expect(cells(1)).toHaveCount(2)
    await expect(cells(1).nth(0).getByRole('cell')).toHaveText(['Limit drafts per caller', 'none', 'by caller, tagged draft, 5 in 24 h'])
    await expect(cells(1).nth(1).getByRole('cell')).toHaveText(['The breaker', 'none', '5 failures in 5 min rest it 10 min'])
    await expect(cells(2).getByRole('cell')).toHaveText(['Time monday-morning', 'on', 'off'])
    await expect(changes.nth(0).getByRole('columnheader')).toHaveText(['Setting', 'Was', 'Became'])

    // Each change's table is named by its line of when and by whom, and the page by the flow's name.
    await expect(changes.nth(0).getByRole('table', { name: /^5 Dec 2026, 14:02 UTC\s*by ada@example\.com, in the dashboard$/ })).toBeVisible()
    await expect(page).toHaveTitle('Changes of the settings of Fenced · Plexus')
    await expect(page.getByRole('link', { name: 'Older changes' })).toHaveCount(0)
    await scan(page)
  })

  test('page by fifty: Older changes reads the next page, and Newer changes the one before', async ({ page }) => {
    const older = { id: 1, at: '2026-11-30T08:00:00Z', actor: null, via: 'code', changes: [{ key: 'time_limit', was: null, became: 30 }] }
    await page.route(CHANGES, async (route) => {
      if (new URL(route.request().url()).searchParams.get('page') === '2') {
        return route.fulfill({ json: { data: [older], next_page: null } })
      }

      return changed<{ next_page: number | null }>(route, (body) => {
        body.next_page = 2
      })
    })
    await page.goto(HISTORY)
    await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(3)

    await page.getByRole('link', { name: 'Older changes' }).click()
    await expect(page).toHaveURL(new RegExp(`${HISTORY}\\?page=2$`))
    const changes = page.getByRole('main').getByRole('listitem')
    await expect(changes).toHaveCount(1)
    await expect(changes).toContainText("by nobody named, from the application's code")
    await expect(changes.getByRole('row').filter({ has: page.getByRole('cell') }).getByRole('cell')).toHaveText(['The time a run may take', 'none', '30 s'])
    await expect(page.getByRole('link', { name: 'Older changes' })).toHaveCount(0)

    await page.getByRole('link', { name: 'Newer changes' }).click()
    await expect(page).toHaveURL(new RegExp(`${HISTORY}$`))
    await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(3)
  })

  test('a page past the last says it holds no change, and keeps Newer changes', async ({ page }) => {
    await page.route(CHANGES, (route) => route.fulfill({ json: { data: [], next_page: null } }))
    await page.goto(`${HISTORY}?page=9`)

    await expect(page.getByText('This page holds no change: the changes end on an earlier page.', { exact: true })).toBeVisible()
    await expect(page.getByText('No change of its settings is recorded.')).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Newer changes' })).toBeVisible()
    await expect(page).toHaveTitle('Changes of the settings of Fenced · Plexus')
  })
})

// 1920 px is not run: it is 2560 px (the frame of a page stops at 1760 px, so both are one box).
for (const width of [375, 768, 1280, 2560]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('the box, the form, a refused save and the changes do not scroll sideways', async ({ page }) => {
      await page.goto(PAGE)
      await expect(fencesBox(page)).toBeVisible()
      expect(await sideways(page), 'the box').toBeLessThanOrEqual(0)

      await form(page)
      expect(await sideways(page), 'the form').toBeLessThanOrEqual(0)
      await limitOf(page, 2).getByRole('textbox', { name: 'At most' }).fill('0')
      await saveFencesOf(page).click()
      await expect(refusedOf(page)).toBeVisible()
      expect(await sideways(page), 'a refused save').toBeLessThanOrEqual(0)

      page.on('dialog', (question) => void question.accept())
      await page.goto(HISTORY)
      await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(3)
      expect(await sideways(page), 'the changes').toBeLessThanOrEqual(0)
    })
  })
}

test.describe('at 375 px, as F4 draws it', () => {
  test.use({ viewport: { width: 375, height: 900 } })

  test('the box is one column, its button full width, and the limits a list', async ({ page }) => {
    await page.goto(PAGE)
    const fences = fencesBox(page)
    const parts = await Promise.all(
      ['Limits', 'Budget', 'Breaker and time', 'What a refused run answers', 'Its last changes'].map(async (name) => (await fences.getByRole('heading', { name, exact: true, level: 3 }).boundingBox())!),
    )
    for (const part of parts) {
      expect(Math.abs(part.x - parts[0]!.x)).toBeLessThanOrEqual(1)
    }
    for (let at = 1; at < parts.length; at += 1) {
      expect(parts[at]!.y).toBeGreaterThan(parts[at - 1]!.y)
    }

    const own = (await fences.boundingBox())!
    const edit = (await editOf(page).boundingBox())!
    const heading = (await fences.getByRole('heading', { name: 'Its fences', level: 2 }).boundingBox())!
    expect(Math.abs(edit.x - heading.x)).toBeLessThanOrEqual(1)
    expect(edit.width).toBeGreaterThanOrEqual(own.width - 2 * (heading.x - own.x) - 1)

    await expect(fences.getByRole('table')).toBeHidden()
    const limits = fences.getByRole('list', { name: 'Limits' }).getByRole('listitem')
    await expect(limits).toHaveCount(3)
    await expect(limits.nth(0)).toContainText('questions per caller')
    await expect(limits.nth(0)).toContainText('by caller, tagged question: 20 in 24 h')
    await expect(limits.nth(1)).toContainText('by thread, tagged draft: 3 in 24 h')
    await expect(limits.nth(2)).toContainText('by caller, tagged draft: 5 in 24 h')
    await scan(page)
  })
})

// Last with the one after it, since they are the saves the demo stores: what the tests before it read stays as seeded.
test("a save with a changed day's budget returns to the flow's page, which says it is saved, with the new value and a new first change", async ({ page }) => {
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Name': 'e2e@example.com' })
  await form(page)
  const spend = await spent(page)
  await field(page, 'A day').fill('1.5')
  await saveFencesOf(page).click()

  await expect(page).toHaveURL(new RegExp(`${PAGE}$`))
  await expect(page.getByRole('status').filter({ hasText: 'The fences are saved.' })).toBeVisible()
  const fences = fencesBox(page)
  await expect(fences.getByText('1.50 EUR a day and 10.00 EUR a month, by the UTC calendar, at 0.92 EUR to the dollar.', { exact: true })).toBeVisible()
  await expect(fences.getByText(`${spend.day} of 1.50 EUR`, { exact: true })).toBeVisible()
  await expect(changesOf(page)).toHaveCount(3)
  await expect(changesOf(page).first()).toHaveText(/^\d{1,2} [A-Z][a-z]{2} \d{4}, \d\d:\d\d, e2e@example\.com: the day's budget, 1\.00 → 1\.50 EUR\.$/)
  await expect(changesOf(page).nth(1)).toHaveText("5 Dec 2026, 14:02, ada@example.com: the day's budget, 0.50 → 1.00 EUR.")
})

// Fails without: the chain's budget sent by the save, null when its field is emptied, or its line in the box and in the changes.
test("a chain's budget is saved beside the day's and read back, and an emptied one is gone", async ({ page }) => {
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Name': 'e2e@example.com' })
  const fences = fencesBox(page)
  for (const [typed, line, change] of [
    ['0.5', 'A chain it begins may spend 0.50 USD.', 'set the chain budget'],
    ['', 'No chain budget: a chain it begins is bounded by its depth alone.', 'removed the chain budget'],
  ] as const) {
    await page.goto(FORM)
    await field(page, CHAIN_BUDGET).fill(typed)
    await saveFencesOf(page).click()

    await expect(page).toHaveURL(new RegExp(`${PAGE}$`))
    await expect(fences.getByText(line, { exact: true })).toBeVisible()
    await expect(fences.getByText(/^\d+\.\d\d EUR a day and 10\.00 EUR a month/)).toBeVisible()
    await expect(changesOf(page).first()).toHaveText(new RegExp(`, e2e@example\\.com: ${change}\\.$`))
    await editOf(page).click()
    await expect(field(page, CHAIN_BUDGET)).toHaveValue(typed)
  }
})
