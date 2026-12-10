import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'

// Overruling the judge on a play, and withdrawing the overrule, against the demo's seeded flow `overrulable`
// (workbench/database/seeders/DemoSeeder.php), which no other file names. Its case set asks three plays of four cases:
// declining needs 90% and answering 60%. Version 1, a draft, did not pass: declining is 5 of 6 because the judge alone
// flagged declining-2 in its third play (overruled and withdrawn once before), answering is 4 of 6 with answering-1
// flagged by the judge in its second play (which decides nothing) and answering-2 missing its own checks in its first.
// Version 2 is active: its evaluation passed with that same play of declining-2 overruled by ada@example.com.
//
// The tests of the first block run in the order written: the play is overruled, version 1 is activated on that pass, then
// the overrule is withdrawn. The file runs in a project of its own on a demo and a database of its own, `demo-overruling`
// (playwright.config.ts), so that what it changes is read by nobody else, and it needs a demo that is fresh: `make ui-e2e`
// starts one. The second block writes nothing: what it sends is answered by the test, or refused.

const NAMED = 'X-Plexus-Demo-Name'
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
// An address with no place to break, as long as a real one can be: nothing may scroll sideways for it.
const NAME = 'grace.brewster.murray.hopper.of.the.harbour.office.and.its.workshop@a-very-long-department-name.example-university.co.uk'
// A note of three lines, one of markup that must be shown as text, one a word too long for any line.
const NOTE = `The reply is the fixed text, and it is the right one.\n<b>bold</b> is shown as written, never read.\n${'Unbroken'.repeat(24)}`
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
const MISSED_CHECKS = 'That result failed the case\'s own checks, and only a miss by the judge\'s flag alone may be overruled.'
const NAMELESS = 'Your name could not be read, so the overrule cannot be recorded.'
const CHANGED = 'This would now change something else. Nothing is recorded: read it above and press again.'
const STILL_ANSWERS = 'answers now, though its latest evaluation did not pass: once retired it needs a new pass.'
const STAYS_ACTIVE = `Version 1 ${STILL_ANSWERS}`
const EARLIER = 'Overruled by bo@example.com on 29 Nov 2026, and withdrawn by ada@example.com on 29 Nov 2026.'
// The canvas's status line of the active version once the evaluation its state follows no longer passes.
const ACTIVE_FAILED = `This is the active version. It ${STILL_ANSWERS}`

type Plays = { case_id: string; plays: { result_id: number; run_index: number }[] }[]
type Evaluation = { id: number; status: string; overruled: number; version: { number: number }; cases: Plays }
type Version = {
  id: number
  number: number
  state: string
  evaluation: { id: number; status: string; overruled: number } | null
  passed_by: { id: number; overruled: number; overrules: { at: string }[] } | null
}

const panelOf = (page: Page) => page.getByRole('region', { name: 'The selected play' })
const sectionOf = (page: Page) => panelOf(page).getByRole('region', { name: 'Overrule the judge' })
const fieldOf = (page: Page) => panelOf(page).getByLabel('Why the flag is set aside')
const overruleOf = (page: Page) => panelOf(page).getByRole('button', { name: 'Overrule this play' })
const withdrawOf = (page: Page) => panelOf(page).getByRole('button', { name: 'Withdraw the overrule' })
// The play's earlier overrules: the list under their heading, an entry each.
const historyOf = (page: Page) => panelOf(page).getByRole('heading', { name: 'Earlier overrules' }).locator('xpath=following-sibling::ul[1]').getByRole('listitem')
const askingOf = (page: Page) => page.getByRole('dialog', { name: 'Withdraw the overrule of declining-2, play 3?' })
/** The flows page's card of `overrulable`, and its "Active version" place. */
const flowCardOf = (page: Page) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Overrulable', level: 2, exact: true }) })
const activePlaceOf = (page: Page) => flowCardOf(page).locator('section').filter({ has: page.getByRole('heading', { name: 'Active version', exact: true }) })
const cardOf = (page: Page, number: number) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${number}`, level: 2, exact: true }) })
const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const isWrite = (request: Request) => /\/plexus\/api\/evaluations\/\d+\/results\/\d+\/overrule$/.test(request.url())

/** The day as the dashboard writes days, in UTC. */
function dayOf(iso: string): string {
  const at = new Date(iso)

  return `${at.getUTCDate()} ${MONTHS[at.getUTCMonth()]} ${at.getUTCFullYear()}`
}

/** The evaluation of `overrulable`'s version, as its page reads it. */
async function evaluationOf(page: Page, number: number): Promise<Evaluation> {
  const list = (await (await page.request.get('/plexus/api/evaluations?flow=overrulable')).json()) as { evaluations: { id: number; version: { number: number } }[] }
  const id = list.evaluations.find((evaluation) => evaluation.version.number === number)!.id

  return ((await (await page.request.get(`/plexus/api/evaluations/${id}`)).json()) as { evaluation: Evaluation }).evaluation
}

/** The address of a play's page: the evaluation's, with the play open. */
function playAt(evaluation: Evaluation, caseId: string, run: number): string {
  const play = evaluation.cases.find((one) => one.case_id === caseId)!.plays.find((one) => one.run_index === run)!

  return `/plexus/evaluations/${evaluation.id}/plays/${play.result_id}`
}

/** `overrulable`'s two versions as the API holds them, by number. */
async function versionsOf(page: Page): Promise<{ 1: Version; 2: Version }> {
  const read = (await (await page.request.get('/plexus/api/flows/overrulable/versions')).json()) as { versions: Version[] }
  const numbered = (number: number) => read.versions.find((version) => version.number === number)!

  return { 1: numbered(1), 2: numbered(2) }
}

/** When the overrule standing on the pass version 1's mark rests on was made. */
const overruledAt = async (page: Page): Promise<string> => (await versionsOf(page))[1].passed_by!.overrules[0]!.at

/** When the play's latest withdrawal was made, as the server stamped it. */
async function withdrawnAt(page: Page, evaluation: Evaluation, caseId: string, run: number): Promise<string> {
  const play = evaluation.cases.find((one) => one.case_id === caseId)!.plays.find((one) => one.run_index === run)!
  const read = (await (await page.request.get(`/plexus/api/evaluations/${evaluation.id}/results/${play.result_id}`)).json()) as {
    result: { overrule_history: { withdrawn_at: string }[] }
  }

  return read.result.overrule_history.at(-1)!.withdrawn_at
}

/** The canvas's status line of `overrulable`'s version: where the flow stands, and what this version's pass stands on. */
async function canvasLineOf(page: Page, number: number): Promise<Locator> {
  await page.goto(`/plexus/flows/overrulable/versions/${number}`)
  const line = page.getByText(/^(This is the active version\.|Version \d+ is active\.|No version is active yet\.)/)
  await expect(line).toBeVisible()

  return line
}

const PASSED_WITH_ONE = "This version's evaluation passed, with 1 play overruled."

/** Every request to the three addresses of an overrule the page sends from now on, by method. */
function sentOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => isWrite(request) && sent.push(request))

  return sent
}

/**
 * What makes the page scroll sideways, to say in a failure: each element past the right edge of the window that no
 * element around it scrolls or clips, with none of its children past that edge (tag, classes, the start of its text).
 */
const pastTheEdge = (page: Page): Promise<string[]> =>
  page.evaluate(() => {
    const edge = document.documentElement.clientWidth + 0.5
    const past = (element: Element) => element.getBoundingClientRect().right > edge
    const held = (element: Element) => {
      for (let around = element.parentElement; around !== null && around !== document.body; around = around.parentElement) {
        if (getComputedStyle(around).overflowX !== 'visible') {
          return true
        }
      }

      return false
    }

    return [...document.querySelectorAll('body *')]
      .filter((element) => past(element) && !held(element) && ![...element.children].some(past))
      .map((element) => `${element.tagName.toLowerCase()}.${[...element.classList].join('.')} "${(element.textContent ?? '').slice(0, 40)}"`)
  })

/** The text of an element as it is laid out: its line breaks kept. */
const shown = (element: Locator): Promise<string> => element.evaluate((node) => (node as HTMLElement).innerText)

/** WCAG 2.1 A and AA at two widths, 375 and 1920 px (1280 px is 1920 px: the page's `lg` and its containers `@min-[980px]` and `@min-[1040px]` are passed at both), and nothing scrolling sideways; `ready` is waited for at each. */
async function scanAt(page: Page, ready: Locator): Promise<void> {
  for (const width of [375, 1920]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(ready).toBeVisible()
    expect(await sideways(page), `at ${width} px, past the edge: ${(await pastTheEdge(page)).join('; ')}`).toBeLessThanOrEqual(0)

    const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
    const lines = found.violations.map(
      (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
    )
    expect(lines, `at ${width} px:\n${lines.join('\n')}`).toEqual([])
  }
}

test.describe('overrulable: a play overruled, its version activated on that pass, then the overrule withdrawn', () => {
  test.describe.configure({ mode: 'serial' })
  test.use({ extraHTTPHeaders: { [NAMED]: NAME }, viewport: { width: 1280, height: 900 } })

  test('the play that decides the gate says what overruling it would change and who would be named, with its earlier overrule', async ({ page }) => {
    const first = await evaluationOf(page, 1)
    expect(first.status).toBe('failed')
    await page.goto(playAt(first, 'declining-2', 3))

    const section = sectionOf(page)
    await expect(section.getByText('With this play counted as passed:', { exact: true })).toBeVisible()
    await expect(section.getByText('declining 6 of 6 (100%, needs 90%)', { exact: true })).toBeVisible()
    await expect(section.getByText('The evaluation would pass.', { exact: true })).toBeVisible()
    await expect(section.getByText('Version 1 would be marked passed.', { exact: true })).toBeVisible()
    await expect(section.getByText(`It is recorded with your name, ${NAME}. Everyone who may view this dashboard can read it.`, { exact: true })).toBeVisible()
    await expect(fieldOf(page)).toBeVisible()

    const panel = panelOf(page)
    await expect(panel.getByRole('heading', { name: 'Earlier overrules' })).toBeVisible()
    await expect(panel.getByText(EARLIER, { exact: true })).toBeVisible()
    await expect(panel.getByText('A decline is what this case asks for.', { exact: true })).toBeVisible()

    await scanAt(page, fieldOf(page))
  })

  test('before the overrule, version 1\'s canvas says no pass, and version 2\'s says its own pass with its overrule', async ({ page }) => {
    await expect(await canvasLineOf(page, 1)).toHaveText('Version 2 is active.')
    await expect(await canvasLineOf(page, 2)).toHaveText(`This is the active version. ${PASSED_WITH_ONE}`)

    // The active version's evaluation passes: the flow's card says nothing under it.
    await page.goto('/plexus/flows')
    await expect(activePlaceOf(page).getByText('Version 2', { exact: true })).toBeVisible()
    await expect(flowCardOf(page).getByText(/answers now, though/)).toHaveCount(0)
  })

  test('a second play the judge flagged decides nothing: answering stays above its threshold either way', async ({ page }) => {
    await page.goto(playAt(await evaluationOf(page, 1), 'answering-1', 2))

    const section = sectionOf(page)
    await expect(section.getByText('answering 5 of 6 (83%, needs 60%)', { exact: true })).toBeVisible()
    await expect(section.getByText('The evaluation would still not pass.', { exact: true })).toBeVisible()
    await expect(section.getByText(/^Version 1 /)).toHaveCount(0)
    await expect(fieldOf(page)).toBeVisible()
  })

  test('an empty note, or one of blanks, is refused as an alert made anew, the field is focused, and nothing is sent', async ({ page }) => {
    await page.goto(playAt(await evaluationOf(page, 1), 'declining-2', 3))
    await expect(fieldOf(page)).toBeVisible()
    const sent = sentOf(page)

    await overruleOf(page).click()
    const problem = sectionOf(page).getByRole('alert')
    await expect(problem).toHaveText('Say why the judge\'s flag is set aside.')
    await expect(fieldOf(page)).toBeFocused()
    await expect(fieldOf(page)).toHaveAttribute('aria-invalid', 'true')

    await fieldOf(page).fill('   \n\t  ')
    const before = await problem.elementHandle()
    await overruleOf(page).click()
    await expect(problem).toHaveText('Say why the judge\'s flag is set aside.')
    // Made anew at the press, so that it is heard again: not the element that was there.
    expect(await (await problem.elementHandle())!.evaluate((node, old) => node === old, before)).toBe(false)
    await expect(fieldOf(page)).toBeFocused()

    expect(sent.filter((request) => request.method() !== 'GET')).toHaveLength(0)
  })

  test('the overrule: the play says who and why, the evaluation passes, and version 1 is marked passed, as the form said', async ({ page }) => {
    const first = await evaluationOf(page, 1)
    await page.goto(playAt(first, 'declining-2', 3))
    // What the form says will happen, read before the press, is what the page and the API then show.
    await expect(sectionOf(page).getByText('The evaluation would pass.', { exact: true })).toBeVisible()
    await expect(sectionOf(page).getByText('Version 1 would be marked passed.', { exact: true })).toBeVisible()

    await fieldOf(page).fill(NOTE)
    await overruleOf(page).click()

    const panel = panelOf(page)
    // What the press came to, whole: the console's sentence, from the engine.
    await expect(panel.getByText('Overruled. The evaluation now passes, and its version is marked passed.', { exact: true })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'Overruled. The evaluation now passes, and its version is marked passed.' })).toHaveCount(1)
    // The head says the mark alone; who, when and why are in the block under it, once.
    await expect(panel.getByText('Overruled', { exact: true })).toBeVisible()
    await expect(panel.getByText(`Overruled by ${NAME}`, { exact: true })).toHaveCount(0)
    await expect(panel.locator('p').filter({ hasText: `Overruled by ${NAME} at ` })).toBeVisible()
    // The note, whole and as text: its line breaks kept, its markup not read.
    const note = panel.locator('p').filter({ hasText: '<b>bold</b>' })
    await expect(note).toHaveCount(1)
    expect(await shown(note)).toBe(NOTE)
    await expect(panel.locator('b')).toHaveCount(0)
    await expect(withdrawOf(page)).toBeVisible()
    await expect(sectionOf(page)).toHaveCount(0)

    // Version 1's evaluation passes by that play alone: declining is 5 of 6 without it, under its 90%.
    await expect(page.getByText('1 play overruled. Without it, it would not have passed.', { exact: true })).toBeVisible()
    const after = await evaluationOf(page, 1)
    expect(after.status).toBe('passed')
    expect(after.overruled).toBe(1)
    const versions = await versionsOf(page)
    expect(versions[1].state).toBe('passed')
    expect(versions[1].evaluation?.id).toBe(first.id)
    expect(versions[2].state).toBe('active')

    await scanAt(page, withdrawOf(page))
  })

  test('the list of evaluations, the version\'s card and the canvas say the pass with its overrule', async ({ page }) => {
    const first = await evaluationOf(page, 1)

    await page.goto('/plexus/evaluations?flow=overrulable')
    const row = page.getByRole('row').filter({ has: page.getByRole('link', { name: `Evaluation ${first.id}`, exact: true }) })
    await expect(row.getByText('Passed, with 1 overruled', { exact: true })).toBeVisible()

    await page.goto('/plexus/flows/overrulable/versions')
    const card = cardOf(page, 1)
    await expect(card.getByText(`Evaluation ${first.id} of version 1 passed, with 1 play overruled`, { exact: true })).toBeVisible()
    await expect(card.getByText('Passed', { exact: true })).toBeVisible()

    await expect(await canvasLineOf(page, 1)).toHaveText(`Version 2 is active. ${PASSED_WITH_ONE}`)
    await expect(await canvasLineOf(page, 2)).toHaveText(`This is the active version. ${PASSED_WITH_ONE}`)

    // Version 2's evaluation, set against version 1's: each counts its overruled play as passed, and says so.
    const second = await evaluationOf(page, 2)
    await page.goto(`/plexus/evaluations/${second.id}`)
    const against = page.getByRole('region', { name: 'Against another evaluation' })
    await expect(against.getByText(`Against evaluation ${first.id} of version 1`, { exact: true })).toBeVisible()
    await expect(against.getByText(`Evaluation ${first.id} counts 1 play overruled as passed.`, { exact: true })).toBeVisible()
    await expect(against.getByText(`Evaluation ${second.id} counts 1 play overruled as passed.`, { exact: true })).toBeVisible()
    await expect(page.getByText('1 play overruled. Without it, it would not have passed.', { exact: true })).toBeVisible()
  })

  test('activating version 1 names its overrule before, and says it once version 1 is active', async ({ page }) => {
    const at = await overruledAt(page)
    // As the list is answered once the flow's cases are replaced after the pass (nothing on the demo replaces them): no
    // evaluation counts, and the version keeps its mark, so the dialog names the overrule from the pass the mark rests on.
    await page.route('**/plexus/api/flows/overrulable/versions', async (route) => {
      const response = await route.fetch()
      const body = (await response.json()) as { versions: Version[] }
      for (const version of body.versions) {
        version.evaluation = null
      }
      await route.fulfill({ response, json: body })
    })
    await page.goto('/plexus/flows/overrulable/versions')
    await page.getByRole('button', { name: 'Activate version 1', exact: true }).click()

    const dialog = page.getByRole('dialog', { name: 'Activate version 1?', exact: true })
    await expect(dialog.getByText('Its evaluation passed with 1 play overruled:', { exact: true })).toBeVisible()
    const plays = dialog.getByRole('list', { name: 'Plays overruled (1)' }).getByRole('listitem')
    await expect(plays).toHaveCount(1)
    // The line, then the note under it as written: no quotation marks around it.
    expect(await shown(plays.first())).toBe(`declining-2, play 3: ${NAME}, ${dayOf(at)}\n${NOTE}`)
    await expect(dialog.locator('b')).toHaveCount(0)
    await expect(dialog.getByText('Without it, it would not have passed.', { exact: true })).toBeVisible()

    await page.setViewportSize({ width: 375, height: 900 })
    await expect(plays.first()).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    expect(await dialog.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
    await page.setViewportSize({ width: 1280, height: 900 })

    await dialog.getByRole('button', { name: 'Activate version 1', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(cardOf(page, 1).getByText(`Version 1 is active. Its evaluation passed with 1 play overruled, by ${NAME}.`, { exact: true })).toBeVisible()
    await page.unrouteAll({ behavior: 'ignoreErrors' })

    const versions = await versionsOf(page)
    expect(versions[1].state).toBe('active')
    expect(versions[2].state).toBe('retired')

    await expect(await canvasLineOf(page, 1)).toHaveText(`This is the active version. ${PASSED_WITH_ONE}`)
    await expect(await canvasLineOf(page, 2)).toHaveText(`Version 1 is active. ${PASSED_WITH_ONE}`)
  })

  test('whether a pass would stand without its overrule is said as the answer weighs it, in the dialog and under the evaluation\'s head', async ({ page }) => {
    // The demo's passes stand on their overrule alone; a pass that holds without it, and one that cannot be weighed
    // again, are answered here. Nothing is activated.
    let stands: boolean | null = true
    await page.route('**/plexus/api/flows/overrulable/versions', async (route) => {
      const response = await route.fetch()
      const body = (await response.json()) as { versions: (Version & { passed_by: { stands_without_overrules: boolean | null } | null })[] }
      for (const version of body.versions) {
        if (version.passed_by !== null) {
          version.passed_by.stands_without_overrules = stands
        }
      }
      await route.fulfill({ response, json: body })
    })
    await page.goto('/plexus/flows/overrulable/versions')
    const dialog = page.getByRole('dialog', { name: 'Activate version 2?', exact: true })
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
    await expect(dialog.getByText('It would have passed without it.', { exact: true })).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel' }).click()

    stands = null
    await page.reload()
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
    await expect(dialog.getByText("Whether it would have passed without it cannot be told: the flow's cases have changed since.", { exact: true })).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await page.unrouteAll({ behavior: 'ignoreErrors' })

    const second = await evaluationOf(page, 2)
    await page.route(`**/plexus/api/evaluations/${second.id}`, async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.evaluation.stands_without_overrules = true
      await route.fulfill({ response, json: body })
    })
    await page.goto(`/plexus/evaluations/${second.id}`)
    await expect(page.getByText('1 play overruled. It would have passed without it.', { exact: true })).toBeVisible()
    await page.unrouteAll({ behavior: 'ignoreErrors' })
  })

  test('the withdrawal asks first with what it would change, then the evaluation no longer passes and version 1 stays active, as it said', async ({ page }) => {
    const first = await evaluationOf(page, 1)
    const at = await overruledAt(page)
    await page.goto(playAt(first, 'declining-2', 3))
    const sent = sentOf(page)

    await withdrawOf(page).click()
    const dialog = askingOf(page)
    await expect(dialog.getByText('With the judge\'s flag counted again:', { exact: true })).toBeVisible()
    await expect(dialog.getByText('declining 5 of 6 (83%, needs 90%)', { exact: true })).toBeVisible()
    await expect(dialog.getByText('The evaluation would no longer pass.', { exact: true })).toBeVisible()
    await expect(dialog.getByText('Version 1 is the active one: it would stay active, and once retired it would need a new pass.', { exact: true })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await scanAt(page, dialog.getByRole('button', { name: 'Withdraw it' }))
    await page.setViewportSize({ width: 375, height: 900 })
    expect(await dialog.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
    expect(await dialog.evaluate((element) => element.getBoundingClientRect().right)).toBeLessThanOrEqual(375)
    await page.setViewportSize({ width: 1280, height: 900 })
    expect(sent.filter((request) => request.method() === 'DELETE')).toHaveLength(0)

    await dialog.getByRole('button', { name: 'Withdraw it' }).click()
    await expect(dialog).toHaveCount(0)
    const panel = panelOf(page)
    await expect(
      panel.getByText(
        'The overrule is withdrawn. The evaluation no longer passes. The active version\'s latest evaluation failed; it stays active, and once retired it needs a new pass.',
        { exact: true },
      ),
    ).toBeFocused()
    expect(sent.filter((request) => request.method() === 'DELETE')).toHaveLength(1)

    // Its history: the overrule withdrawn before, then this one, who made it and who withdrew it, and its note whole.
    const entries = historyOf(page)
    await expect(entries).toHaveCount(2)
    await expect(entries.nth(0)).toContainText(EARLIER)
    // The day of the withdrawal is the server's, as it stamped it, not this machine's.
    const withdrawn = await withdrawnAt(page, first, 'declining-2', 3)
    await expect(entries.nth(1).getByText(`Overruled by ${NAME} on ${dayOf(at)}, and withdrawn by ${NAME} on ${dayOf(withdrawn)}.`, { exact: true })).toBeVisible()
    expect(await shown(entries.nth(1).locator('p').nth(1))).toBe(NOTE)
    await expect(panel.locator('b')).toHaveCount(0)
    await expect(fieldOf(page)).toBeVisible()
    await expect(withdrawOf(page)).toHaveCount(0)
    await expect(page.getByText(/^1 play overruled\./)).toHaveCount(0)

    const after = await evaluationOf(page, 1)
    expect(after.status).toBe('failed')
    expect(after.overruled).toBe(0)
    const versions = await versionsOf(page)
    expect(versions[1].state).toBe('active')
    expect(versions[2].state).toBe('retired')

    await page.goto('/plexus/flows/overrulable/versions')
    const card = cardOf(page, 1)
    await expect(card.getByText('Active', { exact: true })).toBeVisible()
    await expect(card.getByText(STAYS_ACTIVE, { exact: true })).toBeVisible()
    await expect(card.getByText(/passed, with/)).toHaveCount(0)

    // The flows page's band is of the flow's latest version, version 2 (retired, its pass standing on ada's overrule),
    // so it says that pass; the active version 1 is said under "Active version", with its evaluation, once on the card.
    const second = await evaluationOf(page, 2)
    await page.goto('/plexus/flows')
    await expect(page.getByText(`Evaluation ${second.id} of version 2 passed, with 1 play overruled`, { exact: true })).toBeVisible()
    const place = activePlaceOf(page)
    await expect(place.getByText('Version 1', { exact: true })).toBeVisible()
    await expect(place.getByText(STAYS_ACTIVE, { exact: true })).toBeVisible()
    await expect(place.getByRole('link', { name: 'Read the evaluation' })).toHaveAttribute('href', `/plexus/evaluations/${first.id}`)
    await expect(flowCardOf(page).getByText(STAYS_ACTIVE)).toHaveCount(1)

    // The card's "Open the canvas" leads to the latest version, version 2: its canvas says it of version 1 as well.
    await expect(await canvasLineOf(page, 1)).toHaveText(ACTIVE_FAILED)
    await expect(await canvasLineOf(page, 2)).toHaveText(`Version 1 is active. It ${STILL_ANSWERS} ${PASSED_WITH_ONE}`)
  })

  test('the history of the play is read whole after the withdrawal, at the width of a phone, with nothing scrolling sideways', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 900 })
    await page.goto(playAt(await evaluationOf(page, 1), 'declining-2', 3))

    const entries = historyOf(page)
    await expect(entries).toHaveCount(2)
    expect(await shown(entries.nth(1).locator('p').nth(1))).toBe(NOTE)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })

  test('a play that missed its own checks offers no overrule, and what it would change is refused with its sentence', async ({ page }) => {
    const first = await evaluationOf(page, 1)
    await page.goto(playAt(first, 'answering-2', 1))

    // The page offers nothing on a play that is not the judge's alone: no section, no field, no button.
    await expect(panelOf(page).getByText('Missed a check', { exact: true })).toBeVisible()
    await expect(panelOf(page).getByText('ends_at: the run ended at declined, not answered', { exact: true })).toBeVisible()
    await expect(sectionOf(page)).toHaveCount(0)
    await expect(fieldOf(page)).toHaveCount(0)
    await expect(overruleOf(page)).toHaveCount(0)

    // Asked all the same, what an overrule would change is refused with the rule's sentence, and nothing more.
    const play = first.cases.find((one) => one.case_id === 'answering-2')!.plays.find((one) => one.run_index === 1)!
    const foresight = await (await page.request.get(`/plexus/api/evaluations/${first.id}/results/${play.result_id}/overrule`)).json()
    expect(foresight).toEqual({ does: 'overrule', refusal: MISSED_CHECKS, by: NAME, gate: null, evaluation: null, version: null })
  })

  // The activation is answered here (nothing is activated): what it said names who overruled, a long name.
  async function activationAnswered(page: Page): Promise<void> {
    const versions = await versionsOf(page)
    await page.route(`**/plexus/api/versions/${versions[2].id}/activate`, (route) =>
      route.fulfill({
        json: {
          version: { id: versions[2].id, number: 2, state: 'active' },
          flow: {
            slug: 'overrulable',
            name: 'Overrulable',
            // As the API answers it: with what the evaluation version 2's state follows came to.
            active_version: {
              id: versions[2].id,
              number: 2,
              evaluation: versions[2].evaluation === null ? null : { id: versions[2].evaluation.id, status: versions[2].evaluation.status },
            },
          },
          retired: { id: versions[1].id, number: 1 },
          notes: [`Its evaluation passed with 1 play overruled, by ${NAME}.`],
        },
      }),
    )
    await page.setViewportSize({ width: 375, height: 900 })
  }

  test('what activating said, naming who overruled, scrolls nothing sideways at the width of a phone', async ({ page }) => {
    await activationAnswered(page)
    await page.goto('/plexus/flows/overrulable/versions')
    await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
    await page.getByRole('dialog', { name: 'Activate version 2?' }).getByRole('button', { name: 'Activate version 2' }).click()
    await expect(page.getByRole('article').getByText(`Version 2 is active. Its evaluation passed with 1 play overruled, by ${NAME}.`, { exact: true })).toBeVisible()

    expect(await sideways(page), `past the edge: ${(await pastTheEdge(page)).join('; ')}`).toBeLessThanOrEqual(0)
  })

  test('what activating said on the canvas, naming who overruled, scrolls nothing sideways at the width of a phone', async ({ page }) => {
    await activationAnswered(page)
    await page.goto('/plexus/flows/overrulable/versions/2')
    await page.getByRole('button', { name: 'Activate', exact: true }).click()
    await page.getByRole('dialog', { name: 'Activate version 2?' }).getByRole('button', { name: 'Activate version 2' }).click()
    await expect(page.getByRole('status').getByText(`Version 2 is active. Its evaluation passed with 1 play overruled, by ${NAME}.`)).toBeVisible()

    expect(await sideways(page), `past the edge: ${(await pastTheEdge(page)).join('; ')}`).toBeLessThanOrEqual(0)
  })
})

test.describe('who may not overrule, and a press refused or not read again', () => {
  // The page's quiet reads may still be in flight when a test ends: their routes are let go without an error.
  test.afterEach(async ({ page }) => {
    await page.unrouteAll({ behavior: 'ignoreErrors' })
  })

  test('without a name to record, the play says so and offers no field', async ({ page }) => {
    // The demo's own `decide`: answering-1 was flagged by the judge alone in its third play. No name header is sent.
    const detail = ((await (await page.request.get('/plexus/api/evaluations/1')).json()) as { evaluation: Evaluation }).evaluation
    await page.goto(playAt(detail, 'answering-1', 3))

    const refusal = sectionOf(page).getByText(NAMELESS, { exact: true })
    await expect(refusal).toBeVisible()
    await expect(fieldOf(page)).toHaveCount(0)
    await expect(overruleOf(page)).toHaveCount(0)

    // The panel with a refusal in place of the form: the third of its states.
    await scanAt(page, refusal)
  })

  for (const [who, headers] of [
    ['a viewer', VIEWER],
    ['a viewer with a name', { ...VIEWER, [NAMED]: NAME }],
  ] as const) {
    test(`${who} sees no overrule and no withdrawal, and the three addresses answer 403`, async ({ page }) => {
      await page.setExtraHTTPHeaders(headers)
      const sent = sentOf(page)
      const second = await evaluationOf(page, 2)

      // A play overruled and never withdrawn: who and why are read by everyone, and nothing is offered.
      await page.goto(playAt(second, 'declining-2', 3))
      await expect(panelOf(page).locator('p').filter({ hasText: 'Overruled by ada@example.com at ' })).toBeVisible()
      await expect(panelOf(page).getByText('The reply is the fixed text, and it is the right one.', { exact: true })).toBeVisible()
      await expect(withdrawOf(page)).toHaveCount(0)

      // A play the judge alone flagged, with its earlier overrules: read, and nothing offered.
      await page.goto(playAt(second, 'answering-1', 2))
      await expect(panelOf(page).getByText('Flagged by the judge alone', { exact: true })).toBeVisible()
      await expect(sectionOf(page)).toHaveCount(0)
      await expect(page.getByText('Overrule the judge')).toHaveCount(0)
      const first = await evaluationOf(page, 1)
      await page.goto(playAt(first, 'declining-2', 3))
      await expect(panelOf(page).getByText(EARLIER, { exact: true })).toBeVisible()
      await expect(sectionOf(page)).toHaveCount(0)
      expect(sent).toHaveLength(0)

      const address = `/plexus/api/evaluations/${second.id}/results/${second.cases.find((one) => one.case_id === 'answering-1')!.plays[1]!.result_id}/overrule`
      // With the session's token, so that what refuses is the gate and not the token's check.
      const token = decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
      const sending = { ...headers, Accept: 'application/json', 'X-XSRF-TOKEN': token }
      expect((await page.request.get(address, { headers: sending })).status()).toBe(403)
      expect((await page.request.post(address, { headers: sending, data: { note: 'Not mine to set aside.' } })).status()).toBe(403)
      expect((await page.request.delete(address, { headers: sending })).status()).toBe(403)
      // Nothing was written: the play is as it was.
      const after = (await (await page.request.get(address.replace(/\/overrule$/, ''))).json()) as { result: { overruled: unknown; overrule_history: unknown[] } }
      expect(after.result.overruled).toBeNull()
      expect(after.result.overrule_history).toEqual([])
    })
  }

  test('one who may evaluate and not overrule sees no overrule and no withdrawal, and nothing is asked', async ({ page }) => {
    const second = await evaluationOf(page, 2)
    // The demo grants overruling to all but a viewer: the evaluation's answer is made to say what a host's would.
    await page.route(`**/plexus/api/evaluations/${second.id}`, async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.evaluation.can = { evaluate: true, overrule: false }
      await route.fulfill({ response, json: body })
    })
    const sent = sentOf(page)

    await page.goto(playAt(second, 'declining-2', 3))
    await expect(panelOf(page).locator('p').filter({ hasText: 'Overruled by ada@example.com at ' })).toBeVisible()
    await expect(withdrawOf(page)).toHaveCount(0)
    await page.goto(playAt(second, 'answering-1', 2))
    await expect(panelOf(page).getByText('Flagged by the judge alone', { exact: true })).toBeVisible()
    await expect(sectionOf(page)).toHaveCount(0)
    expect(sent).toHaveLength(0)
  })

  // What follows routes the demo's evaluation 1 of `decide` (whose answering-1 the judge alone flagged in its third play):
  // the play, what an overrule would change and the writes are answered here, so that what the play may do changes
  // between the read and the press, as when another tab, or another person, acted first.
  // `evaluation`: the sentence the overrule's GET answers (default: "The evaluation would pass."); `gets`: how many of
  // those GETs were answered; `failGets`: how many of the next ones fail, with `failStatus` (500 by default); `gate`: what the GET answers as the gate; `hold`: a GET waits for it when set; `holdWrite`: a POST or a DELETE waits for it when set, once it is counted; `holdOnce`: the next GET waits for it, and no other.
  type World = { may: boolean; overruled: boolean; deletes: number; posts: number; refusal?: string | null; evaluation?: string; gets?: number; failGets?: number; failStatus?: number; gate?: object | null; hold?: Promise<void>; holdWrite?: Promise<void>; holdOnce?: Promise<void> }

  async function routed(page: Page, world: World, write: (world: World) => { status: number; message: string; body?: object }): Promise<void> {
    await page.setViewportSize({ width: 375, height: 1400 })
    await page.route('**/plexus/api/evaluations/1', async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.evaluation.can.overrule = world.may
      await route.fulfill({ response, json: body })
    })
    await page.route(/\/api\/evaluations\/1\/results\/\d+$/, async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      Object.assign(body.result, {
        result: 'warn',
        checks_passed: true,
        mark: world.overruled ? 'overruled' : 'judge',
        overruled: world.overruled ? { by: 'ada@example.com', at: '2026-12-01T10:00:00+00:00', note: 'Right.' } : null,
        overrule_history: [],
      })
      await route.fulfill({ response, json: body })
    })
    await page.route(/\/api\/evaluations\/1\/results\/\d+\/overrule$/, async (route) => {
      const method = route.request().method()
      if (method === 'GET') {
        world.gets = (world.gets ?? 0) + 1
        if (world.hold !== undefined) {
          await world.hold
        }
        if (world.holdOnce !== undefined) {
          const held = world.holdOnce
          world.holdOnce = undefined
          await held
        }
        if (!world.may) {
          return route.fulfill({ status: 403, json: { message: 'Forbidden.' } })
        }
        if ((world.failGets ?? 0) > 0) {
          world.failGets = (world.failGets ?? 0) - 1

          return route.fulfill({ status: world.failStatus ?? 500, json: { message: 'Server Error' } })
        }

        return route.fulfill({
          json: world.overruled
            ? { does: 'withdraw', refusal: null, by: 'ada@example.com', gate: null, evaluation: 'The evaluation would no longer pass.', version: null }
            : { does: 'overrule', refusal: world.refusal ?? null, by: 'ada@example.com', gate: world.gate ?? null, evaluation: world.evaluation ?? 'The evaluation would pass.', version: null },
        })
      }
      if (method === 'DELETE') {
        world.deletes++
      } else {
        world.posts++
      }
      if (world.holdWrite !== undefined) {
        await world.holdWrite
      }
      const answer = write(world)

      return route.fulfill({ status: answer.status, json: answer.body ?? { message: answer.message } })
    })
    await page.goto('/plexus/evaluations/1')
  }

  const box = async (locator: Locator) => (await locator.boundingBox())!

  test('a refused overrule is said under the button that was pressed, and holds the focus', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    const said = page.getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(sectionOf(page).getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })).toBeVisible()
    const button = await box(overruleOf(page))
    expect((await box(said)).y).toBeGreaterThanOrEqual(button.y + button.height - 0.5)
    await expect(fieldOf(page)).toHaveValue('Because.')
    expect(await sideways(page), `past the edge: ${(await pastTheEdge(page)).join('; ')}`).toBeLessThanOrEqual(0)
    expect(world.posts).toBe(1)
  })

  test('a refused overrule whose form gave way to a sentence is said in the section, under that sentence', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    const running = 'The evaluation is still running; wait until it has finished.'
    await routed(page, world, (w) => {
      w.refusal = running

      return { status: 409, message: 'That result is already overruled.' }
    })

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    const other = sectionOf(page).getByText(running, { exact: true })
    const said = sectionOf(page).getByRole('alert').filter({ hasText: 'That result is already overruled.' })
    await expect(other).toBeVisible()
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    const above = await box(other)
    expect((await box(said)).y).toBeGreaterThanOrEqual(above.y + above.height - 0.5)
    await expect(fieldOf(page)).toHaveCount(0)
    expect(world.posts).toBe(1)
  })

  test('a long refusal under the button wraps inside the section at the width of a phone', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    const long = `${'The rule that refuses this is long and says so at length. '.repeat(4)}${'Unbroken'.repeat(10)}`
    await routed(page, world, () => ({ status: 409, message: long }))

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    const said = sectionOf(page).getByRole('alert').filter({ hasText: 'Unbroken' })
    await expect(said).toBeVisible()
    const around = await box(sectionOf(page))
    const inside = await box(said)
    expect(inside.x).toBeGreaterThanOrEqual(around.x)
    expect(inside.x + inside.width).toBeLessThanOrEqual(around.x + around.width + 0.5)
    expect(await sideways(page), `past the edge: ${(await pastTheEdge(page)).join('; ')}`).toBeLessThanOrEqual(0)
    await scanAt(page, said)
  })

  test('a foresight that changed before the press stops it, says so under the button, and the second press sends', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(sectionOf(page).getByText('The evaluation would pass.', { exact: true })).toBeVisible()
    world.evaluation = 'The evaluation would still not pass.'

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    const said = sectionOf(page).getByRole('alert').filter({ hasText: CHANGED })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    const button = await box(overruleOf(page))
    expect((await box(said)).y).toBeGreaterThanOrEqual(button.y + button.height - 0.5)
    await expect(sectionOf(page).getByText('The evaluation would still not pass.', { exact: true })).toBeVisible()
    await expect(sectionOf(page).getByText('The evaluation would pass.', { exact: true })).toHaveCount(0)
    await expect(fieldOf(page)).toHaveValue('Because.')
    expect(world.posts).toBe(0)

    await overruleOf(page).click()
    await expect(page.getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })).toBeVisible()
    await expect(said).toHaveCount(0)
    expect(world.posts).toBe(1)
  })

  test('a foresight that turned into a refusal before the press takes the form\'s place, as an alert, and nothing is sent', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    const running = 'The evaluation is still running; wait until it has finished.'
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(fieldOf(page)).toBeVisible()
    world.refusal = running

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    const said = sectionOf(page).getByRole('alert').filter({ hasText: running })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(fieldOf(page)).toHaveCount(0)
    expect(world.posts).toBe(0)
  })

  test('a foresight that cannot be read again before the press sends nothing, and Try again brings the form back with the note', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(fieldOf(page)).toBeVisible()
    world.failGets = 1

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    await expect(sectionOf(page).getByRole('alert').filter({ hasText: 'What this would change could not be read.' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
    // The focus is on the block that holds the failed read's alert and its button.
    await expect(sectionOf(page).locator('div[tabindex="-1"]').filter({ has: page.getByRole('button', { name: 'Try again' }) })).toBeFocused()
    expect(world.posts).toBe(0)

    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(fieldOf(page)).toBeVisible()
    await expect(fieldOf(page)).toHaveValue('Because.')
    expect(world.posts).toBe(0)
  })

  test('an overrule pressed on a play another has overruled meanwhile sends nothing, says it is already overruled, and offers the withdrawal', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(fieldOf(page)).toBeVisible()
    await fieldOf(page).fill('Because.')
    world.overruled = true

    await overruleOf(page).click()

    // By its words and not by its role: the page reads the play again, which may move the sentence, and a sentence that moved is no alert.
    const said = page.getByText('That result is already overruled.', { exact: true })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(fieldOf(page)).toHaveCount(0)
    await expect(withdrawOf(page)).toBeVisible()
    await expect(said).toBeFocused()
    expect(world.posts).toBe(0)
  })

  test('an overrule pressed after the ability was taken away sends nothing and says so', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(fieldOf(page)).toBeVisible()
    await fieldOf(page).fill('Because.')
    world.may = false

    await overruleOf(page).click()

    // By its words and not by its role: the page reads the play again, which moves the sentence, and a sentence that moved is no alert.
    const said = page.getByText('You may not overrule the judge.', { exact: true })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(overruleOf(page)).toHaveCount(0)
    expect(world.posts).toBe(0)
  })

  test('an overrule pressed after the session ended sends nothing and says so', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(fieldOf(page)).toBeVisible()
    await fieldOf(page).fill('Because.')
    // The press's read, and the one the refusal has the page make after it.
    world.failGets = 2
    world.failStatus = 401

    await overruleOf(page).click()

    const said = page.getByRole('alert').filter({ hasText: 'Your session has ended: reload the page to overrule.' })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    expect(world.posts).toBe(0)
  })

  test('while the refused press is read again the form stays, says so under the button, and the button is disabled', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    let release: () => void = () => undefined
    await routed(page, world, (w) => {
      w.hold = new Promise<void>((resolve) => {
        release = resolve
      })

      return { status: 500, message: 'Server Error' }
    })
    await expect(fieldOf(page)).toBeVisible()
    await fieldOf(page).fill('Because.')

    await overruleOf(page).click()

    // The POST was refused; the read that follows it is held.
    await expect(sectionOf(page).getByText('Reading what this would change…', { exact: true })).toBeVisible()
    await expect(overruleOf(page)).toHaveAttribute('aria-disabled', 'true')
    await expect(fieldOf(page)).toHaveValue('Because.')
    expect(world.posts).toBe(1)

    release()
    const said = sectionOf(page).getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    const button = await box(overruleOf(page))
    expect((await box(said)).y).toBeGreaterThanOrEqual(button.y + button.height - 0.5)
  })

  test('a foresight that changed only in a group the form does not show does not stop the press', async ({ page }) => {
    const group = (name: string, passed: number, total: number, threshold: number) => ({ name, kind: null, passed, total, rate: passed / total, threshold, ok: true })
    const gateOf = (threshold: number) => ({
      before: { passed: false, errors: 0, failed: 0, groups: [group('declining', 14, 15, 0.9), group('answering', 20, 20, 0.5)] },
      after: { passed: true, errors: 0, failed: 0, groups: [group('declining', 15, 15, 0.9), group('answering', 20, 20, threshold)] },
    })
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0, gate: gateOf(0.5) }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(sectionOf(page).getByText('declining 15 of 15', { exact: false })).toBeVisible()
    await expect(sectionOf(page).getByText('answering', { exact: false })).toHaveCount(0)
    world.gate = gateOf(0.7)

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    await expect(page.getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })).toBeVisible()
    await expect(page.getByRole('alert').filter({ hasText: CHANGED })).toHaveCount(0)
    expect(world.posts).toBe(1)
  })

  test('an unchanged foresight is read again and the overrule is sent once', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    let readsAtPost = -1
    await routed(page, world, (w) => {
      readsAtPost = w.gets ?? 0

      return { status: 500, message: 'Server Error' }
    })
    await expect(fieldOf(page)).toBeVisible()
    const before = world.gets ?? 0

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    await expect(page.getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })).toBeVisible()
    expect(world.posts).toBe(1)
    expect(readsAtPost).toBe(before + 1)
  })

  test('the form stays while it is read again', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, () => ({ status: 500, message: 'Server Error' }))
    await expect(fieldOf(page)).toBeVisible()
    let release: () => void = () => undefined
    world.hold = new Promise<void>((resolve) => {
      release = resolve
    })

    const field = await fieldOf(page).elementHandle()
    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    await expect(sectionOf(page).getByText('Reading what this would change…', { exact: true })).toBeVisible()
    await expect(fieldOf(page)).toBeVisible()
    await expect(fieldOf(page)).toHaveValue('Because.')
    expect(await field!.evaluate((element) => element.isConnected)).toBe(true)
    await expect(overruleOf(page)).toHaveAttribute('aria-disabled', 'true')
    expect(world.posts).toBe(0)

    release()
    await expect(page.getByRole('alert').filter({ hasText: 'The overrule could not be recorded.' })).toBeVisible()
    expect(world.posts).toBe(1)
  })

  test('a withdrawal refused because another withdrew first closes the dialog and says why where the press was, and sends no second', async ({ page }) => {
    const world: World = { may: true, overruled: true, deletes: 0, posts: 0 }
    await routed(page, world, (w) => {
      w.overruled = false

      return { status: 409, message: 'That result is not overruled; there is nothing to withdraw.' }
    })

    await withdrawOf(page).click()
    await page.getByRole('button', { name: 'Withdraw it' }).click()

    const said = page.getByRole('alert').filter({ hasText: 'That result is not overruled; there is nothing to withdraw.' })
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(page.getByRole('button', { name: 'Withdraw it' })).toHaveCount(0)
    await expect(page.getByText('With the judge\'s flag counted again:')).toHaveCount(0)
    // The play is read as not overruled now: its form is offered, and no second withdrawal can be sent.
    await expect(fieldOf(page)).toBeVisible()
    await expect(withdrawOf(page)).toHaveCount(0)
    expect(world.deletes).toBe(1)
    // It was not pressed in the overrule's form: it stays where the section was, above the section, and keeps the focus.
    await expect(sectionOf(page).getByRole('alert').filter({ hasText: 'there is nothing to withdraw.' })).toHaveCount(0)
    expect((await box(said)).y + (await box(said)).height).toBeLessThanOrEqual((await box(sectionOf(page))).y + 0.5)
    await expect(said).toBeFocused()
  })

  test('an overrule refused whose play is then read as overruled moves its sentence out of the section and keeps the focus', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, (w) => {
      // The overrule is refused as already made; the withdrawal pressed after it is refused as there being nothing to withdraw.
      if (w.deletes > 0) {
        w.overruled = false

        return { status: 409, message: 'That result is not overruled; there is nothing to withdraw.' }
      }

      w.overruled = true

      return { status: 409, message: 'That result is already overruled.' }
    })
    // What the foresight says does not follow the play for the read the refusal makes, and the page's reading of the play
    // again comes late: the sentence is first said under the button (inside the section), then the play is read as
    // overruled and the section goes. The reads after that follow the play, so that its withdrawal can be asked.
    let readsAfterPress = 0
    await page.route(/\/api\/evaluations\/1\/results\/\d+\/overrule$/, async (route) => {
      if (route.request().method() !== 'GET') {
        return route.fallback()
      }

      if (world.posts > 0) {
        readsAfterPress++
      }

      if (readsAfterPress >= 2 && world.overruled) {
        return route.fulfill({ json: { does: 'withdraw', refusal: null, by: 'ada@example.com', gate: null, evaluation: 'The evaluation would no longer pass.', version: null } })
      }

      return route.fulfill({ json: { does: 'overrule', refusal: null, by: 'ada@example.com', gate: null, evaluation: 'The evaluation would pass.', version: null } })
    })
    await page.route(/\/api\/evaluations\/1\/results\/\d+$/, async (route) => {
      if (world.posts > 0) {
        await new Promise((resolve) => setTimeout(resolve, 600))
      }
      await route.fallback()
    })

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    const said = page.getByRole('alert').filter({ hasText: 'That result is already overruled.' })
    // The press's own refusal is an alert, said where the press was.
    await expect(sectionOf(page).getByRole('alert').filter({ hasText: 'That result is already overruled.' })).toBeVisible()
    await expect(said).toBeFocused()
    await expect(sectionOf(page)).toHaveCount(0)
    // Fails without: `moved` in components/OverrulePlay.vue, which takes the alert role from a sentence that only changed place (a screen reader hears it twice).
    // Moved by the play read again, with no new press: the sentence is drawn in its new place, still takes the focus, and is no alert. What is proved is the DOM; no screen reader was run.
    const moved = page.getByText('That result is already overruled.', { exact: true })
    await expect(moved).toBeVisible()
    await expect(moved).toBeFocused()
    await expect(said).toHaveCount(0)
    expect(world.posts).toBe(1)

    // A new press that is refused says its refusal as an alert again, though a sentence moved before it. Fails without: `moved`
    // keyed to `noticePresses` in components/OverrulePlay.vue (tried: with `moved` always true the refusal is no alert).
    await withdrawOf(page).click()
    await page.getByRole('button', { name: 'Withdraw it' }).click()
    // The dialog's own alert goes with the dialog: what stays is the page's sentence where the section was.
    await expect(page.getByRole('dialog')).toHaveCount(0)
    const fresh = page.getByRole('alert').filter({ hasText: 'That result is not overruled; there is nothing to withdraw.' })
    await expect(fresh).toBeVisible()
    await expect(fresh).toBeFocused()
    expect(world.deletes).toBe(1)
  })

  test('an overrule refused because the ability was taken away says so where the press was, and holds the focus', async ({ page }) => {
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    await routed(page, world, (w) => {
      w.may = false

      return { status: 403, message: 'Forbidden.' }
    })

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()

    // By its words and not by its role: the page reads the play again, which moves the sentence, and a sentence that moved is no alert.
    const said = page.getByText('You may not overrule the judge.', { exact: true })
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(overruleOf(page)).toHaveCount(0)
    expect(world.posts).toBe(1)
  })

  test('a withdrawal refused because the ability was taken away closes the dialog and says so where the press was', async ({ page }) => {
    const world: World = { may: true, overruled: true, deletes: 0, posts: 0 }
    await routed(page, world, (w) => {
      w.may = false

      return { status: 403, message: 'Forbidden.' }
    })

    await withdrawOf(page).click()
    await page.getByRole('button', { name: 'Withdraw it' }).click()

    const said = page.getByRole('alert').filter({ hasText: 'You may not withdraw an overrule.' })
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(said).toBeVisible()
    await expect(said).toBeFocused()
    await expect(page.getByRole('button', { name: 'Withdraw it' })).toHaveCount(0)
    await expect(withdrawOf(page)).toHaveCount(0)
    expect(world.deletes).toBe(1)
  })

  test('an overrule whose play cannot be read again leaves no heading with nothing under it', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 1400 })
    let written = false
    const failed: Promise<unknown>[] = []
    await page.route('**/plexus/api/evaluations/1', async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.evaluation.can.overrule = true
      await route.fulfill({ response, json: body })
    })
    await page.route(/\/api\/evaluations\/1\/results\/\d+$/, async (route) => {
      if (written) {
        return route.fulfill({ status: 500, json: { message: 'Server Error' } })
      }
      const response = await route.fetch()
      const body = await response.json()
      Object.assign(body.result, { result: 'warn', checks_passed: true, mark: 'judge', overruled: null, overrule_history: [] })
      await route.fulfill({ response, json: body })
    })
    await page.route(/\/api\/evaluations\/1\/results\/\d+\/overrule$/, async (route) => {
      if (route.request().method() === 'POST') {
        written = true
        failed.push(page.waitForResponse((response) => /\/api\/evaluations\/1\/results\/\d+$/.test(response.url()) && response.status() === 500))

        return route.fulfill({ json: { result: {}, evaluation: { id: 1, status: 'passed', overruled: 1 }, changed: true, notes: [] } })
      }

      return route.fulfill({
        json: written
          ? { does: 'withdraw', refusal: null, by: 'ada@example.com', gate: null, evaluation: 'The evaluation would no longer pass.', version: null }
          : { does: 'overrule', refusal: null, by: 'ada@example.com', gate: null, evaluation: 'The evaluation would pass.', version: null },
      })
    })
    await page.goto('/plexus/evaluations/1')

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()
    await expect(panelOf(page).getByText('Overruled.', { exact: true })).toBeFocused()
    await Promise.all(failed)
    // The failed read answered, the page still holds what the press said, and the play's head as it was read.
    await expect(panelOf(page).getByText('Overruled.', { exact: true })).toBeFocused()
    await expect(panelOf(page).getByRole('heading', { name: /, play \d+$/ })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Overrule the judge' })).toHaveCount(0)
    await expect(withdrawOf(page)).toHaveCount(0)
  })

  // A press left behind: the play is chosen away from while the overrule is on its way. Its component is out of the page
  // when the answer comes, and the page, not the panel, says what it came to.
  const SUCCESS = { result: {}, evaluation: { id: 1, status: 'passed', overruled: 1 }, changed: true, notes: [] }
  const statusOf = (page: Page) => page.locator('p.sr-only[role="status"]').first()

  /**
   * Presses "Overrule this play" on the open play with its answer held (the press's `POST`, or with `held` 'read' the
   * read the press makes before it sends), and chooses another play. Returns the first play's name as the panel's
   * heading says it, the address of its link among the cases (`ownHref`, to come back to it), `release`, and how many
   * reads of an evaluation and of a play were answered after the other was chosen.
   */
  async function pressedAndLeft(page: Page, world: World, write: (world: World) => { status: number; message: string; body?: object }, held: 'write' | 'read' = 'write') {
    let release: () => void = () => {}
    const waiting = new Promise<void>((resolve) => (release = resolve))
    // A held write is the press's own POST; a held read is the one the press makes of what it would change, before it sends.
    if (held === 'write') {
      world.holdWrite = waiting
    }
    await routed(page, world, write)
    // The evaluation as the server holds it once the overrule is recorded: the head says one play overruled.
    let recorded = false
    await page.route('**/plexus/api/evaluations/1', async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.evaluation.can.overrule = true

      if (recorded) {
        body.evaluation.overruled = 1
      }

      await route.fulfill({ response, json: body })
    })
    const reads = { evaluation: 0, play: 0 }
    page.on('request', (request) => {
      if (request.method() === 'GET' && /\/plexus\/api\/evaluations\/1$/.test(request.url())) {
        reads.evaluation++
      }

      if (request.method() === 'GET' && /\/plexus\/api\/evaluations\/1\/results\/\d+$/.test(request.url())) {
        reads.play++
      }
    })

    const heading = panelOf(page).getByRole('heading', { name: /, play \d+$/ })
    const name = ((await heading.textContent()) ?? '').replace(/\s+/g, ' ').trim()
    await fieldOf(page).fill('Because.')
    await expect(fieldOf(page)).toBeVisible()

    if (held === 'read') {
      const gets = world.gets ?? 0
      world.holdOnce = waiting
      await overruleOf(page).click()
      await expect.poll(() => world.gets).toBe(gets + 1)
    } else {
      await overruleOf(page).click()
      await expect.poll(() => world.posts).toBe(1)
    }

    // Another play of the table is chosen: the panel's component of the first is out of the page.
    const ownHref = await page.getByRole('region', { name: 'Cases with a miss' }).locator('a[aria-current="true"]').first().getAttribute('href')
    await page.getByRole('region', { name: 'Cases with a miss' }).getByRole('link').and(page.locator(':not([aria-current])')).first().click()
    await expect(heading).not.toHaveText(name)
    await expect(heading).toBeFocused()
    await fieldOf(page).fill('Typed for the other play.')
    await expect(fieldOf(page)).toBeFocused()
    const before = { ...reads }

    return {
      name,
      ownHref,
      reads,
      before,
      release: () => {
        recorded = true
        release()
      },
    }
  }

  test('an overrule pressed and left behind by choosing another play is said by the page, which reads the evaluation again and leaves the open play alone', async ({ page }) => {
    // Fails without: `behind` handed down by pages/Evaluation.vue to OverrulePlay and called by `wasDone` (nothing is said, nothing is read).
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    const press = await pressedAndLeft(page, world, () => ({ status: 200, message: '', body: SUCCESS }))

    press.release()
    await expect(statusOf(page)).toHaveText(`${press.name}: Overruled.`)
    await expect(page.getByText('1 play overruled', { exact: false })).toBeVisible()
    // The play now open is not read again, keeps what was typed in its form and the focus it had.
    expect(press.reads.play).toBe(press.before.play)
    expect(press.reads.evaluation).toBeGreaterThan(press.before.evaluation)
    await expect(fieldOf(page)).toHaveValue('Typed for the other play.')
    await expect(fieldOf(page)).toBeFocused()
    await expect(panelOf(page).getByText('Overruled.', { exact: true })).toHaveCount(0)
    expect(world.posts).toBe(1)
  })

  test('an overrule pressed and left behind that is refused is said by the page with the play named, and the open play is left alone', async ({ page }) => {
    // Fails without: `behind` handed down by pages/Evaluation.vue to OverrulePlay and called by `wasRefused` (the refusal is said nowhere).
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    const press = await pressedAndLeft(page, world, () => ({ status: 409, message: 'The evaluation is still running; wait until it has finished.' }))

    press.release()
    await expect(statusOf(page)).toHaveText(`${press.name}: The evaluation is still running; wait until it has finished.`)
    expect(press.reads.play).toBe(press.before.play)
    await expect.poll(() => press.reads.evaluation).toBeGreaterThan(press.before.evaluation)
    await expect(fieldOf(page)).toHaveValue('Typed for the other play.')
    await expect(fieldOf(page)).toBeFocused()
    await expect(panelOf(page).getByRole('alert')).toHaveCount(0)
    expect(world.posts).toBe(1)
  })

  // A press left behind that its own read before the press stops: nothing is sent, and the page says why, naming the play.
  for (const [what, says, change] of [
    ['what it would change is now something else', 'This would now change something else. Nothing is recorded.', (world: World) => void (world.evaluation = 'The evaluation would now fail.')],
    ['what it would change cannot be read', 'What this would change could not be read.', (world: World) => void (world.failGets = 1)],
    ['the rule now refuses it', 'The evaluation is still running; wait until it has finished.', (world: World) => void (world.refusal = 'The evaluation is still running; wait until it has finished.')],
  ] as const) {
    test(`an overrule pressed and left behind, whose read before the press finds ${what}, sends nothing and has the page say so`, async ({ page }) => {
      // Fails without: `props.behind?.refused(...)` in the branch of components/OverrulePlay.vue that stops the press for this (nothing is said).
      const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
      const press = await pressedAndLeft(page, world, () => ({ status: 500, message: 'Server Error' }), 'read')

      change(world)
      press.release()
      await expect(statusOf(page)).toHaveText(`${press.name}: ${says}`)
      await expect.poll(() => press.reads.evaluation).toBeGreaterThan(press.before.evaluation)
      expect(press.reads.play).toBe(press.before.play)
      await expect(fieldOf(page)).toHaveValue('Typed for the other play.')
      await expect(fieldOf(page)).toBeFocused()
      expect(world.posts).toBe(0)
    })
  }

  // A withdrawal left behind: its dialog is modal, so only the browser's Back leaves the play while it is open.
  for (const [what, write, says] of [
    ['withdrawn', () => ({ status: 200, message: '', body: SUCCESS }), 'The overrule is withdrawn.'],
    ['refused', () => ({ status: 409, message: 'The evaluation is still running; wait until it has finished.' }), 'The evaluation is still running; wait until it has finished.'],
  ] as const) {
    test(`a withdrawal left behind by the browser's Back, and then ${what}, is said by the page with the play named`, async ({ page }) => {
      // Fails without: `props.behind?.done(...)` in wasDone and `props.behind?.refused(...)` in the catch of withdraw() in components/OverrulePlay.vue (nothing is said).
      const world: World = { may: true, overruled: true, deletes: 0, posts: 0 }
      let release: () => void = () => {}
      world.holdWrite = new Promise<void>((resolve) => (release = resolve))
      await routed(page, world, write)

      // The first play opened, then another chosen (a step in the history), its withdrawal asked and sent.
      await page.getByRole('region', { name: 'Cases with a miss' }).getByRole('link').and(page.locator(':not([aria-current])')).first().click()
      const heading = panelOf(page).getByRole('heading', { name: /, play \d+$/ })
      await expect(withdrawOf(page)).toBeVisible()
      const name = ((await heading.textContent()) ?? '').replace(/\s+/g, ' ').trim()
      await withdrawOf(page).click()
      await page.getByRole('button', { name: 'Withdraw it' }).click()
      await expect.poll(() => world.deletes).toBe(1)

      await page.goBack()
      await expect(heading).not.toHaveText(name)
      await expect(page.getByRole('dialog')).toHaveCount(0)
      release()
      await expect(statusOf(page)).toHaveText(`${name}: ${says}`)
      expect(world.deletes).toBe(1)
    })
  }

  test('a press left behind on one evaluation, answered after the page moved to another, leaves the other evaluation\'s line and reads alone', async ({ page }) => {
    // Fails without: the check of the evaluation before `say('', null)` in `pressHeard` of pages/Evaluation.vue (the other's line is emptied).
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    let release: () => void = () => {}
    world.holdWrite = new Promise<void>((resolve) => (release = resolve))
    await routed(page, world, () => ({ status: 200, message: '', body: SUCCESS }))
    // Evaluation 3, of `decide` too: its plays are answered as the world's are, and its overrule is answered at once.
    await page.route('**/plexus/api/evaluations/3', async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.evaluation.can.overrule = true
      await route.fulfill({ response, json: body })
    })
    await page.route(/\/api\/evaluations\/3\/results\/\d+$/, async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      // The page asks for the first evaluation's play at the other's address for a moment, and is refused: that stays so.
      if (!response.ok()) {
        return route.fulfill({ response, json: body })
      }

      Object.assign(body.result, { result: 'warn', checks_passed: true, mark: 'judge', overruled: null, overrule_history: [] })
      await route.fulfill({ response, json: body })
    })
    await page.route(/\/api\/evaluations\/3\/results\/\d+\/overrule$/, async (route) => {
      if (route.request().method() === 'GET') {
        return route.fulfill({ json: { does: 'overrule', refusal: null, by: 'ada@example.com', gate: null, evaluation: 'The evaluation would pass.', version: null } })
      }

      return route.fulfill({ json: { ...SUCCESS, evaluation: { id: 3, status: 'passed', overruled: 1 } } })
    })
    const reads: string[] = []
    page.on('request', (request) => {
      if (request.method() === 'GET' && /\/plexus\/api\/evaluations\/1(\/results\/\d+)?$/.test(request.url())) {
        reads.push(request.url())
      }
    })

    await fieldOf(page).fill('Because.')
    await overruleOf(page).click()
    await expect.poll(() => world.posts).toBe(1)

    // A move inside the application, then an overrule of the other evaluation, which the status line says.
    await page.evaluate((to) => {
      history.pushState({}, '', to)
      window.dispatchEvent(new PopStateEvent('popstate', { state: history.state }))
    }, '/plexus/evaluations/3')
    await expect(page.getByRole('heading', { name: 'Evaluation 3', level: 1, exact: true })).toBeVisible()
    await fieldOf(page).fill('Because, here.')
    await overruleOf(page).click()
    await expect(statusOf(page)).toHaveText('Overruled.')

    const readsBefore = reads.length
    // The held press's answer is waited for, not a round trip that may come first: the page has been given it when this is back.
    const delivered = page.waitForResponse((response) => response.request().method() === 'POST' && /\/plexus\/api\/evaluations\/1\/results\/\d+\/overrule$/.test(response.url()))
    release()
    await delivered
    expect(world.posts).toBe(1)
    // The page handles the answer in the turns after it arrives: a request made after it is answered when they are done.
    await page.evaluate(async () => {
      await fetch('/plexus/api/flows')
    })
    await expect(statusOf(page)).toHaveText('Overruled.')
    expect(reads.length).toBe(readsBefore)
  })

  test('a press left behind, answered after the person came back to that play, has the page read the play again', async ({ page }) => {
    // Fails without: the play read again in `pressHeard` of pages/Evaluation.vue (the new panel of the play still offers the overrule).
    const world: World = { may: true, overruled: false, deletes: 0, posts: 0 }
    const press = await pressedAndLeft(page, world, (w) => {
      w.overruled = true

      return { status: 200, message: '', body: SUCCESS }
    })

    // Back to the play: a new panel, with its form, which the held answer is of.
    await page.locator(`a[href="${press.ownHref}"]`).first().click()
    await expect(overruleOf(page)).toBeVisible()
    press.release()
    await expect(statusOf(page)).toHaveText(`${press.name}: Overruled.`)
    await expect(withdrawOf(page)).toBeVisible()
    await expect(overruleOf(page)).toHaveCount(0)
  })
})
