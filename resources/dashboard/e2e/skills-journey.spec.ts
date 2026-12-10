import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type Locator, type Page, type Request } from '@playwright/test'

// A skill's whole journey in the dashboard, against the demo's seeded flow `skilled` (workbench/database/seeders/DemoSeeder.php):
// written in the form, ticked on the agent `answer` and saved into a version, edited in the library, and deleted, each
// step reading what the version says of it (the Versions card, the canvas's status line, the agent's panel, "What
// changed"). Nothing here is routed: every answer is the demo's own, so the journey is the one a person takes. (The parts
// are held apart by skills-writing.spec.ts and skills-reading.spec.ts, on routed or seeded data; a saved version cannot be
// removed, so no part of them could chain the steps.)
//
// The tests share one database and run in the order written: each reads what the one before made. The skill is named
// `e2e-journey-<time in base 36>`, so a second run on the same demo finds no skill of the first, and the number of the
// version it saves is read from the button that saves it (`Save as version N`), so it holds whatever versions `skilled`
// has by then. The skill is deleted through the API once the file has run, also when a test fails, so the library is left
// as it was seeded; the version it saved stays (no route deletes a version), and holds its copy. The file runs in a
// project of its own, on a demo and a database of its own, `demo-journey` (playwright.config.ts): saving adds a version
// to a flow, and a skill to the library, which the lists and counts other files read.
test.describe.configure({ mode: 'serial' })

const CANVAS = '/plexus/flows/skilled/versions'
const NAME_HEADER = { 'X-Plexus-Demo-Name': 'ada@example.com' }
const SKILL = `e2e-journey-${Date.now().toString(36)}`
const VALID = 'The graph is valid: 3 nodes, 2 connections, 1 node calls a model.'
const REACHES = 'What you save goes live only through a new version that is saved, evaluated and activated.'

/** The number of the version this file saves, read from the button in the first test and used by the rest. */
let saved = 0

const panelOf = (page: Page) => page.getByRole('complementary')
const skillsOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Skills', exact: true })
const sentenceOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })
const isSave = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/skilled\/versions$/.test(request.url())
const field = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true })
const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
/** A card of the Versions page, by its version's number. */
const cardOf = (page: Page, number: number) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${number}`, level: 2, exact: true }) })
/** The skill's row of "Versions that hold it". */
const holders = (page: Page) => page.getByRole('region', { name: 'Versions that hold it' })
/** The status line of a version's canvas, whichever of its three openings it begins with. */
const lineOf = (page: Page) => page.getByText(/^(This is the active version\.|Version \d+ is active\.|No version is active yet\.)/)

/** The token the demo set in its cookie, as a write sends it back. */
async function token(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

/** Deletes the skill this file wrote, if a test left it: a skill already deleted answers 404. */
test.afterAll(async ({ playwright }) => {
  const api = await playwright.request.newContext({ baseURL: test.info().project.use.baseURL })
  await api.get('/plexus/api/skills')
  const answer = await api.delete(`/plexus/api/skills/${SKILL}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...NAME_HEADER } })
  expect([200, 404]).toContain(answer.status())
  await api.dispose()
})

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders(NAME_HEADER)
})

/** Opens a version of `skilled` and chooses the agent, from the list a narrow window opens or from the drawing. */
async function opened(page: Page, number: number): Promise<void> {
  await page.goto(`${CANVAS}/${number}`)
  const list = page.getByRole('button', { name: 'answer Agent' })
  const card = page.locator('.vue-flow__node[data-id="answer"]')
  await expect(list.or(card)).toBeVisible()
  await ((await list.isVisible()) ? list : card).click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(skillsOf(page)).toBeVisible()
}

test('a skill written in the form is ticked on the agent and saved into a version, whose card, canvas, panel and the skill\'s page all hold it', async ({ page }) => {
  await page.goto('/plexus/skills/new')
  await expect(page.getByRole('heading', { name: 'New skill', level: 1 })).toBeVisible()
  await field(page, 'Name').fill(SKILL)
  await field(page, 'What it is for, and when to load it').fill('Written by the journey test.')
  await field(page, 'Instructions').fill('Say it plainly.')
  await page.getByRole('group', { name: 'Tools it brings', exact: true }).getByRole('checkbox', { name: 'send_message', exact: true }).check()
  await page.getByRole('button', { name: 'Save the skill', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`/plexus/skills/${SKILL}$`))
  await expect(page.getByRole('status').filter({ hasText: `${SKILL} is saved.` })).toHaveText(`${SKILL} is saved.`)
  await expect(holders(page).getByText('No version holds it yet.', { exact: true })).toBeVisible()

  // Given to the agent, which brings a tool and so needs three turns, and saved.
  await opened(page, 1)
  await skillsOf(page).getByRole('checkbox', { name: SKILL, exact: true }).check()
  await panelOf(page).getByLabel('Max steps', { exact: true }).fill('3')
  await expect(sentenceOf(page)).toHaveText(VALID)
  const button = page.getByRole('button', { name: /^Save as version \d+$/ })
  await expect(button).not.toHaveAttribute('aria-disabled', 'true')
  saved = Number((await button.textContent())!.replace(/\D/g, ''))
  expect(saved).toBeGreaterThan(1)
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: `Save as version ${saved}`, exact: true }).click()
  expect((await made).status()).toBe(201)
  await expect(page.getByRole('heading', { name: `Skilled, version ${saved}`, level: 1 })).toBeVisible()

  // The canvas's status line says it holds the skill, and nothing of a change: the copy is the library's.
  await expect(lineOf(page)).toContainText(`Holds 1 skill: ${SKILL}.`)
  await expect(lineOf(page)).not.toContainText('in the library')

  // The Versions page: the card says the same.
  await page.goto(CANVAS)
  await expect(cardOf(page, saved).getByText(`Holds 1 skill: ${SKILL}.`, { exact: true })).toBeVisible()
  await expect(cardOf(page, saved).getByText(/in the library/)).toHaveCount(0)

  // The panel shows it ticked, with what it brings.
  await opened(page, saved)
  const tick = skillsOf(page).getByRole('checkbox', { name: SKILL, exact: true })
  await expect(tick).toBeChecked()
  await expect(tick).toHaveAccessibleDescription('Brings send_message.')

  // The skill's page lists the version, as holding the library's copy.
  await page.goto(`/plexus/skills/${SKILL}`)
  const row = holders(page).getByRole('listitem').filter({ has: page.getByRole('link', { name: `Skilled, version ${saved}`, exact: true }) })
  await expect(row).toBeVisible()
  await expect(row.getByText('Draft', { exact: true })).toBeVisible()
  await expect(row.getByText('Holds it as the library has it.', { exact: true })).toBeVisible()
})

test('edited, the form\'s note counts the version that holds it as it was, and the version says the skill has changed in the library since', async ({ page }) => {
  expect(saved, 'the first test saves the version').toBeGreaterThan(1)
  await page.goto(`/plexus/skills/${SKILL}/edit`)
  await expect(page.getByRole('heading', { name: 'Edit the skill', level: 1 })).toBeVisible()
  await expect(field(page, 'What it is for, and when to load it')).toBeVisible()
  await expect(page.getByRole('note')).toHaveText(`Saving changes no version. 1 version holds it as it was, and keeps it. ${REACHES}`)

  await field(page, 'What it is for, and when to load it').fill('Edited by the journey test.')
  await page.getByRole('button', { name: 'Save the skill', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`/plexus/skills/${SKILL}$`))
  await expect(page.getByRole('status').filter({ hasText: `${SKILL} is saved.` })).toHaveText(`${SKILL} is saved.`)
  await expect(page.getByText('Edited by the journey test.', { exact: true })).toBeVisible()
  // The version keeps what it was saved with: the skill's page says its copy is another.
  await expect(holders(page).getByText("Holds another copy than the library's. A new version takes the library's when it is saved.", { exact: true })).toBeVisible()

  await page.goto(CANVAS)
  await expect(cardOf(page, saved).getByText(`Holds 1 skill: ${SKILL}.`, { exact: true })).toBeVisible()
  await expect(cardOf(page, saved).getByText(`${SKILL} has changed in the library since.`, { exact: true })).toBeVisible()
  await expect(cardOf(page, saved).getByText(/no longer in the library/)).toHaveCount(0)

  await opened(page, saved)
  await expect(lineOf(page)).toContainText(`Holds 1 skill: ${SKILL}. ${SKILL} has changed in the library since.`)
  const tick = skillsOf(page).getByRole('checkbox', { name: SKILL, exact: true })
  await expect(tick).toBeChecked()
  await expect(tick).toHaveAccessibleDescription(`Brings send_message. It has changed in the library since version ${saved} took it. Saving takes it as it is now.`)
})

test('deleted, the question counts the version that keeps its copy, and the version says the skill is no longer in the library', async ({ page }) => {
  expect(saved, 'the first test saves the version').toBeGreaterThan(1)
  await page.goto(`/plexus/skills/${SKILL}`)
  await page.getByRole('button', { name: 'Delete', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: `Delete ${SKILL}?` })
  await expect(dialog).toBeVisible()
  await expect(dialog).toContainText('1 version holds it and keeps its copy.')
  await expect(dialog).toContainText('No agent can be given it afterwards. This cannot be undone.')
  await dialog.getByRole('button', { name: 'Delete the skill' }).click()
  await expect(page).toHaveURL(/\/plexus\/skills$/)
  await expect(page.getByRole('status').filter({ hasText: `${SKILL} is deleted.` })).toBeVisible()
  await expect(page.getByRole('heading', { name: SKILL, level: 2 })).toHaveCount(0)

  // The version still holds the skill, and says the library lacks it: no longer one that has changed.
  await page.goto(CANVAS)
  await expect(cardOf(page, saved).getByText(`Holds 1 skill: ${SKILL}.`, { exact: true })).toBeVisible()
  await expect(cardOf(page, saved).getByText(`${SKILL} is no longer in the library.`, { exact: true })).toBeVisible()
  await expect(cardOf(page, saved).getByText(/has changed in the library since/)).toHaveCount(0)

  await opened(page, saved)
  await expect(lineOf(page)).toContainText(`Holds 1 skill: ${SKILL}. ${SKILL} is no longer in the library.`)
  const tick = skillsOf(page).getByRole('checkbox', { name: `${SKILL} (not in the library)`, exact: true })
  await expect(tick).toBeChecked()
  await expect(tick).toHaveAccessibleDescription(`Brings send_message. Version ${saved} holds its copy, and a save keeps it.`)
})

test('"What changed" between version 1 and the version saved names the skill as added, though the library no longer has it', async ({ page }) => {
  expect(saved, 'the first test saves the version').toBeGreaterThan(1)
  // From version 1, not `saved - 1`: skills.spec.ts saves versions of `skilled` that hold other skills, and a second run
  // finds the first run's version just before. Version 1 holds no skill, and the one saved here was saved from it.
  await page.goto(`${CANVAS}?from=1&to=${saved}`)
  const panel = page.getByRole('region', { name: 'What changed' })
  await expect(panel.getByText('One node changed and 1 skill changed.', { exact: true }).and(page.locator(':not([role="status"])'))).toBeVisible()
  await expect(panel.getByRole('heading', { name: 'Skills', level: 3, exact: true })).toBeVisible()
  await expect(panel.getByRole('list', { name: 'Skills' }).getByText(`${SKILL}: added`, { exact: true })).toBeVisible()
  await expect(panel.getByRole('list', { name: 'Skills' }).getByRole('listitem')).toHaveCount(1)
  // A skill added has no text to set against another.
  await expect(panel.getByRole('table', { name: `Instructions of ${SKILL}` })).toHaveCount(0)
})

// The states the journey left, at the widths the other skills files take: the card and the canvas of a version whose
// skill the library no longer has.
for (const width of [375, 2560]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: width === 375 ? 812 : 1440 } })

    test('the card and the canvas of the version that holds a skill the library lacks scroll nothing sideways', async ({ page }) => {
      expect(saved, 'the first test saves the version').toBeGreaterThan(1)
      await page.goto(CANVAS)
      await expect(cardOf(page, saved).getByText(`${SKILL} is no longer in the library.`, { exact: true })).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)

      await opened(page, saved)
      await expect(lineOf(page)).toContainText(`${SKILL} is no longer in the library.`)
      await skillsOf(page).scrollIntoViewIfNeeded()
      expect(await sideways(page)).toBeLessThanOrEqual(0)
    })
  })
}

// A skill's load, played. The demo's model `demo-agent` (workbench/app/DemoCaller.php) loads each skill its agent holds
// that an earlier turn has not loaded, calls each tool once through the registered tool, and answers, each a turn. This
// part gives it to a version that holds a skill the library has, plays a case of two turns on that version, and reads the
// two runs' steps: nothing is routed, so every word is the page's own over what the demo played (the tests of
// skills-reading.spec.ts that routed a load, the turns and a kept skill moved here, where a run can be played; that file
// reads `demo`, on which no play of this file is made (this file's plays are on `demo-journey`), so that no run is added
// to what its other files list). It has a skill of
// its own, `e2e-played-<time in base 36>`, and does not depend on the one the journey above deletes. A skill and a case
// are written for it, a version of `skilled` is saved holding both, and the evaluation of that version is played with a
// limit, as a person plays it. The skill is deleted through the API once the part has run; the case is deleted unless it
// is the set's last (a set is never left empty), so that a second run finds the case it wrote and writes none; the
// version saved stays, as in the journey above.
const PLAYED = `e2e-played-${Date.now().toString(36)}`
const CASE = 'played-journey'
const TURNS = ['What do you build?', 'And what else?']
const ANSWERED = 'We build agent flows for Laravel.'
/** The demo's caller answers every turn with this, and the case's check reads it. */
const PHRASE = 'agent flows'

/** The ids of the evaluation this part played, and of the two runs of its one play, the first turn's before the second's. */
const played = { version: 0, evaluation: 0, first: 0, second: 0 }

/** The request headers of a write, once the context has been given the demo's cookie. */
async function writing(api: APIRequestContext): Promise<Record<string, string>> {
  await api.get('/plexus/api/skills')

  return { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...NAME_HEADER }
}

/** The flow's case set as the API reads it: its stamp, and the ids of its cases. */
async function setOf(api: APIRequestContext): Promise<{ stamp: string | null; ids: string[] }> {
  const read = (await (await api.get('/plexus/api/flows/skilled/cases', { headers: NAME_HEADER })).json()) as { stamp: string | null; set: { cases: { id: string }[] } | null }

  return { stamp: read.stamp, ids: read.set === null ? [] : read.set.cases.map((one) => one.id) }
}

/** Fails with what an axe scan finds of the page against WCAG 2.1 A and AA. */
async function scanned(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map((violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`)
  expect(lines, lines.join('\n')).toEqual([])
}

test.describe('a version given demo-agent, played', () => {
  test.afterAll(async ({ playwright }) => {
    const api = await playwright.request.newContext({ baseURL: test.info().project.use.baseURL })
    const headers = await writing(api)
    const skill = await api.delete(`/plexus/api/skills/${PLAYED}`, { headers })
    expect([200, 404]).toContain(skill.status())
    // The case goes unless it is the last the set holds: a set is never left empty, and the next run finds this one.
    const read = await setOf(api)
    if (read.ids.includes(CASE) && read.ids.length > 1) {
      const gone = await api.delete(`/plexus/api/flows/skilled/cases/${CASE}`, { headers, data: { stamp: read.stamp } })
      expect(gone.status()).toBe(200)
    }
    await api.dispose()
  })

  test('J-6: the version that holds a skill and is given demo-agent loads it in a played run, and the step says so, with its model turns and the tool it called', async ({ page }) => {
    test.setTimeout(150_000)
    // The skill, written in the form as the journey above writes it; it brings the demo's tool.
    await page.goto('/plexus/skills/new')
    await expect(page.getByRole('heading', { name: 'New skill', level: 1 })).toBeVisible()
    await field(page, 'Name').fill(PLAYED)
    await field(page, 'What it is for, and when to load it').fill('Written by the played journey test.')
    await field(page, 'Instructions').fill('Say it plainly.')
    await page.getByRole('group', { name: 'Tools it brings', exact: true }).getByRole('checkbox', { name: 'send_message', exact: true }).check()
    await page.getByRole('button', { name: 'Save the skill', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`/plexus/skills/${PLAYED}$`))

    // Ticked on the agent, which is given the model that plays turns and three of them (load, tool, answer), and saved.
    await opened(page, 1)
    await skillsOf(page).getByRole('checkbox', { name: PLAYED, exact: true }).check()
    await panelOf(page).getByLabel('Max steps', { exact: true }).fill('3')
    await panelOf(page).getByLabel('Model', { exact: true }).fill('demo-agent')
    await expect(sentenceOf(page)).toHaveText(VALID)
    const button = page.getByRole('button', { name: /^Save as version \d+$/ })
    await expect(button).not.toHaveAttribute('aria-disabled', 'true')
    const number = Number((await button.textContent())!.replace(/\D/g, ''))
    const made = page.waitForResponse((response) => isSave(response.request()))
    await page.getByRole('button', { name: `Save as version ${number}`, exact: true }).click()
    expect((await made).status()).toBe(201)
    await expect(page.getByRole('heading', { name: `Skilled, version ${number}`, level: 1 })).toBeVisible()

    // The flow's case: two turns, whose check reads the answer the demo gives. A second run of the suite finds it.
    const headers = await writing(page.request)
    const read = await setOf(page.request)
    if (!read.ids.includes(CASE)) {
      const written = { id: CASE, group: 'played', turns: TURNS, checks: [{ use: 'contains_any', phrases: [PHRASE] }], good: [ANSWERED], bad: ['Nothing to say.'] }
      const answer =
        read.stamp === null
          ? await page.request.put('/plexus/api/flows/skilled/cases-set', { headers, data: { runs: 1, groups: { played: { kind: 'quality', threshold: 0.9 } }, judge: null, stamp: null, case: written } })
          : await page.request.post('/plexus/api/flows/skilled/cases', { headers, data: { stamp: read.stamp, case: written } })
      expect(answer.status(), await answer.text()).toBe(200)
    }

    // Played from Versions with a limit, and waited for: the gate is drawn once every play is in. From here the page's
    // clock is the test's: the ten seconds to the page's read are run, not waited for.
    await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') })
    await page.goto(CANVAS)
    await page.getByRole('button', { name: `Evaluate version ${number}`, exact: true }).click()
    const dialog = page.getByRole('dialog', { name: `Evaluate version ${number}?`, exact: true })
    await expect(dialog).toBeVisible()
    await expect(dialog.getByText('Reading the estimate…')).toHaveCount(0)
    await dialog.getByRole('textbox', { name: 'Spending limit, USD', exact: true }).fill('1.00')
    await dialog.getByRole('button', { name: 'Play the evaluation', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/evaluations\/\d+$/)
    played.evaluation = Number(new URL(page.url()).pathname.split('/').pop())
    played.version = number
    // The demo's worker plays for real: the clock is run only once the API says the evaluation is no longer being played,
    // and after a request of the page that no route matches is answered, so that a read the page's own tick started is applied.
    await expect
      .poll(async () => ((await (await page.request.get(`/plexus/api/evaluations/${played.evaluation}`)).json()) as { evaluation: { status: string } }).evaluation.status, { timeout: 90_000 })
      .not.toBe('running')
    await page.evaluate(async () => {
      await fetch('/plexus/api/flows')
    })
    await page.clock.runFor(10_000)
    await expect(page.getByRole('region', { name: 'The gate' })).toBeVisible()

    // The one play's two runs, the first turn's first.
    const runs = ((await (await page.request.get(`/plexus/api/runs?evaluation=${played.evaluation}`)).json()) as { runs: { id: number }[] }).runs.map((run) => run.id).sort((a, b) => a - b)
    expect(runs, 'one case, played once, of two turns').toHaveLength(2)
    ;[played.first, played.second] = runs as [number, number]

    // The API says what the page is about to: three turns of three, the skill loaded, and no turn lost to a tool.
    const step = ((await (await page.request.get(`/plexus/api/runs/${played.first}`)).json()) as { run: { steps: { node_id: string; turns: unknown; loaded_skills: string[]; kept_skills: string[] }[] } }).run.steps.find((one) => one.node_id === 'answer')!
    expect(step.turns).toEqual({ taken: 3, allowed: 3, at_limit: false })
    expect(step.loaded_skills).toEqual([PLAYED])

    await page.goto(`/plexus/runs/${played.first}`)
    const shown = page.getByRole('region', { name: /^Step \d+/ })
    const took = shown.getByText('Took 3 of the 3 model turns it is allowed.', { exact: true })
    const loaded = shown.getByText(`Loaded the skill ${PLAYED}.`, { exact: true })
    await expect(loaded).toBeVisible()
    await expect(took).toBeVisible()
    await expect(took).not.toHaveClass(/text-warn-ink/)
    // The first turn had nothing from an earlier one.
    await expect(page.getByText(/^Had the skill/)).toHaveCount(0)
    // The tool it called, with what the demo's tool answers, in what the node returned.
    const returned = shown.locator('pre').filter({ hasText: 'The demo sends nothing.' })
    await expect(returned).toHaveCount(1)
    await expect(returned).toContainText(/"name":\s*"send_message"/)
    // The route's map reads its own request, so nothing is measured before it is drawn; then the order: turns, load, what it was given.
    await expect(page.getByText('Reading the graph…', { exact: true })).toHaveCount(0)
    const y = async (locator: Locator) => (await locator.boundingBox())!.y
    expect(await y(took)).toBeLessThan(await y(loaded))
    expect(await y(loaded)).toBeLessThan(await y(shown.getByRole('heading', { name: 'What the node was given' })))
    await scanned(page)
  })

  test('J-7: the second turn of the thread had the skill from the first, loads nothing, and its step says both, at three widths', async ({ page }) => {
    expect(played.second, 'the first test played the case').toBeGreaterThan(0)
    const run = ((await (await page.request.get(`/plexus/api/runs/${played.second}`)).json()) as { run: { steps: { node_id: string; turns: unknown; loaded_skills: string[]; kept_skills: string[]; output: { tool_calls: { name: string }[] } }[] } }).run
    const step = run.steps.find((one) => one.node_id === 'answer')!
    expect(step.kept_skills).toEqual([PLAYED])
    expect(step.loaded_skills).toEqual([])
    expect(step.turns).toEqual({ taken: 2, allowed: 3, at_limit: false })
    // It called the tool once and loaded nothing: the step's output holds one send_message and no call of the loader.
    expect(step.output.tool_calls.map((call) => call.name)).toEqual(['send_message'])

    await page.goto(`/plexus/runs/${played.second}`)
    const shown = page.getByRole('region', { name: /^Step \d+/ })
    const kept = shown.getByText(`Had the skill ${PLAYED} from an earlier turn.`, { exact: true })
    const took = shown.getByText('Took 2 of the 3 model turns it is allowed.', { exact: true })
    await expect(kept).toBeVisible()
    await expect(took).toBeVisible()
    await expect(took).not.toHaveClass(/text-warn-ink/)
    await expect(page.getByText(/^Loaded the skill/)).toHaveCount(0)
    // It still called the tool, once.
    await expect(shown.locator('pre').filter({ hasText: 'The demo sends nothing.' })).toHaveCount(1)
    await expect(page.getByText('Reading the graph…', { exact: true })).toHaveCount(0)
    const y = async (locator: Locator) => (await locator.boundingBox())!.y
    expect(await y(took)).toBeLessThan(await y(kept))
    expect(await y(kept)).toBeLessThan(await y(shown.getByRole('heading', { name: 'What the node was given' })))

    await scanned(page)
    for (const [width, height] of [[375, 812], [2560, 1440]] as const) {
      await page.setViewportSize({ width, height })
      await expect(kept).toBeVisible()
      expect(await sideways(page), `at ${width} px`).toBeLessThanOrEqual(0)
    }
  })
})
