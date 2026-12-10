import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page, type Request } from '@playwright/test'

// Ticking a skill on an agent and saving it, against the demo's seeded flow `skilled`
// (workbench/database/seeders/DemoSeeder.php): one version, a chat trigger, the agent `answer` with one model turn and
// no skill, and an output, its nodes placed. The demo's library reads the skill `draft-message` from files
// (workbench/resources/skills), which brings the tool `send_message` its provider registers, and offers one more,
// `office-hours`, written by the seeder. The demo's model `demo-model` runs no tool (`demo-agent` does, in
// skills-journey.spec.ts), and this flow's agent has none, so no load is played here: what is shown is that a skill is
// offered, ticked, saved and held.
//
// The tests of this file share one database and run in the order written, because the last one saves: the file runs
// only whole, on a freshly seeded database (make ui-e2e starts the demo afresh each time). It runs in a project of its
// own, on a demo and a database of its own, `demo-skills` (playwright.config.ts): saving adds a version to a flow,
// which the lists of flows and versions show beside every other.
test.describe.configure({ mode: 'serial' })

const CANVAS = '/plexus/flows/skilled/versions'
const VALID = 'The graph is valid: 3 nodes, 2 connections, 1 node calls a model.'
const ONE_TURN = 'an agent with skills needs max_steps of at least 2: loading a skill takes a turn of its own'
const TWO_TURNS =
  'skill "draft-message" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.'
const GIVEN_HELP =
  'Of the skills ticked above, those whose instructions the agent is given with its own on every call. Nothing is loaded and no turn is spent on them.'
const HELP = 'Skills of the library this agent may load when a task calls for one. Each brings its own tools. Loading takes a turn: count one to load, one for each tool call and one to answer in Max steps, unless the skill is given at once (below).'

const panelOf = (page: Page) => page.getByRole('complementary')
const skillsOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Skills', exact: true })
const givenOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Given at once', exact: true })
const draftMessage = (page: Page) => skillsOf(page).getByRole('checkbox', { name: 'draft-message', exact: true })
const sentenceOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })
const problemsOf = (page: Page) => page.getByRole('list', { name: 'Problems of the graph' })
const isSave = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/flows\/skilled\/versions$/.test(request.url())

/** Opens a version of `skilled` and chooses the agent, from the list a narrow window opens or from the drawing. */
async function opened(page: Page, number = 1): Promise<void> {
  await page.goto(`${CANVAS}/${number}`)
  const list = page.getByRole('button', { name: 'answer Agent' })
  const card = page.locator('.vue-flow__node[data-id="answer"]')
  await expect(list.or(card)).toBeVisible()
  await ((await list.isVisible()) ? list : card).click()
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(skillsOf(page)).toBeVisible()
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test("the agent's form offers the library's skill, unticked, after its tools", async ({ page }) => {
  await opened(page)

  await expect(draftMessage(page)).not.toBeChecked()
  await expect(skillsOf(page).getByRole('checkbox')).toHaveCount(2)
  await expect(panelOf(page).getByText(HELP, { exact: true })).toBeVisible()
  const legends = (await panelOf(page).locator('legend').allTextContents()).map((legend) => legend.trim())
  expect(legends.indexOf('Skills')).toBe(legends.indexOf('Tools') + 1)
  // The tool the skill brings is registered, so it is one of the tools to tick too.
  await expect(panelOf(page).getByRole('group', { name: 'Tools', exact: true }).getByRole('checkbox', { name: 'send_message', exact: true })).toBeVisible()
  await expect(sentenceOf(page)).toHaveText(VALID)
  await scan(page)
})

test('a skill ticked with one model turn is a problem of the agent, and the save says why it cannot be made', async ({ page }) => {
  await opened(page)

  await draftMessage(page).check()

  await expect(sentenceOf(page)).toHaveText('1 problem')
  await expect(problemsOf(page).getByRole('button', { name: `answer: ${ONE_TURN}`, exact: true })).toBeVisible()
  await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Save as version 2', exact: true })).toHaveAttribute('aria-disabled', 'true')
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the form with a skill ticked does not scroll sideways, and axe finds nothing', async ({ page }) => {
    await opened(page)
    await draftMessage(page).check()
    await expect(problemsOf(page).getByRole('button', { name: `answer: ${ONE_TURN}`, exact: true })).toBeAttached()
    await skillsOf(page).scrollIntoViewIfNeeded()

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test('with two model turns a skill that brings a tool is a problem; with three the save makes version 2, which holds the skill and shows it ticked', async ({
  page,
}) => {
  const saves: Request[] = []
  page.on('request', (request) => isSave(request) && saves.push(request))
  await opened(page)

  await draftMessage(page).check()
  // draft-message brings send_message: with two turns the tool would be called on the last one and never run.
  await panelOf(page).getByLabel('Max steps', { exact: true }).fill('2')
  await expect(sentenceOf(page)).toHaveText('1 problem')
  await expect(problemsOf(page).getByRole('button', { name: `answer: ${TWO_TURNS}`, exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Save as version 2', exact: true })).toHaveAttribute('aria-disabled', 'true')

  await panelOf(page).getByLabel('Max steps', { exact: true }).fill('3')
  await expect(sentenceOf(page)).toHaveText(VALID)
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: 'Save as version 2', exact: true }).click()
  expect((await made).status()).toBe(201)

  await expect(page).toHaveURL(new RegExp(`${CANVAS}/2$`))
  await expect(page.getByRole('heading', { name: 'Skilled, version 2', level: 1 })).toBeVisible()
  expect(saves).toHaveLength(1)

  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await expect(draftMessage(page)).toBeChecked()
  await expect(panelOf(page).getByLabel('Max steps', { exact: true })).toHaveValue('3')

  // The version holds its own copy of the skill: its detail names it.
  const listed = (await (await page.request.get('/plexus/api/flows/skilled/versions')).json()) as { versions: { id: number; number: number }[] }
  const second = listed.versions.find((version) => version.number === 2)!
  const read = (await (await page.request.get(`/plexus/api/versions/${second.id}`)).json()) as { version: { skills: string[] } }
  expect(read.version.skills).toEqual(['draft-message'])
})

const NONE_TICKED = 'No skill is ticked above.'
const AT_ONCE = 'Brings send_message. Given at once.'

/** The number a save would give: the button says it. */
async function nextNumber(page: Page): Promise<number> {
  const button = page.getByRole('button', { name: /^Save as version \d+$/ })
  await expect(button).not.toHaveAttribute('aria-disabled', 'true')

  return Number((await button.textContent())!.replace(/\D/g, ''))
}

/** The agent `answer` of the newest version of `skilled`, as the API holds it. */
async function savedAnswer(page: Page): Promise<Record<string, unknown>> {
  const listed = (await (await page.request.get('/plexus/api/flows/skilled/versions')).json()) as { versions: { id: number; number: number }[] }
  const newest = [...listed.versions].sort((a, b) => b.number - a.number)[0]!
  const read = (await (await page.request.get(`/plexus/api/versions/${newest.id}`)).json()) as {
    version: { graph: { nodes: { id: string; config: Record<string, unknown> }[] } }
  }

  return read.version.graph.nodes.find((node) => node.id === 'answer')!.config
}

test('given at once: with no skill ticked above it says so in the muted ink, with no ticks, and the group is named and described', async ({ page }) => {
  await opened(page)

  await expect(givenOf(page)).toBeVisible()
  // Why the group holds no tick is part of what is heard on reaching it, after its help.
  await expect(givenOf(page)).toHaveAccessibleDescription(`${GIVEN_HELP} ${NONE_TICKED}`)
  await expect(panelOf(page).getByText(GIVEN_HELP, { exact: true })).toBeVisible()
  await expect(givenOf(page).getByText(NONE_TICKED, { exact: true })).toHaveClass(/text-muted/)
  await expect(givenOf(page).getByRole('checkbox')).toHaveCount(0)
  const legends = (await panelOf(page).locator('legend').allTextContents()).map((legend) => legend.trim())
  expect(legends.indexOf('Given at once')).toBe(legends.indexOf('Skills') + 1)
  await scan(page)
})

test('given at once: lists the skills ticked above and no others, and ticking one there says so under it; with Max steps at 1 there is no problem', async ({ page }) => {
  await opened(page)

  await draftMessage(page).check()
  await expect(givenOf(page).getByRole('checkbox')).toHaveCount(1)
  await expect(givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true })).not.toBeChecked()
  await expect(givenOf(page).getByText('draft-message', { exact: true })).toHaveCSS('font-family', /JetBrains Mono/)
  await expect(givenOf(page).getByText(NONE_TICKED)).toHaveCount(0)
  await expect(givenOf(page)).toHaveAccessibleDescription(GIVEN_HELP)
  await expect(skillsOf(page).getByText('Brings send_message.', { exact: true })).toBeVisible()
  await expect(skillsOf(page).getByText(AT_ONCE, { exact: true })).toHaveCount(0)
  await expect(sentenceOf(page)).toHaveText('1 problem')

  await givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true }).check()

  await expect(skillsOf(page).getByText(AT_ONCE, { exact: true })).toBeVisible()
  await expect(panelOf(page).getByLabel('Max steps', { exact: true })).toHaveValue('')
  await expect(sentenceOf(page)).toHaveText(VALID)
  await expect(problemsOf(page)).toHaveCount(0)
  await scan(page)

  // Saved with Max steps at 1, it is held as it is read: a skill that is never loaded takes no turn.
  await panelOf(page).getByLabel('Max steps', { exact: true }).fill('1')
  await expect(sentenceOf(page)).toHaveText(VALID)
  const number = await nextNumber(page)
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: `Save as version ${number}`, exact: true }).click()
  expect((await made).status()).toBe(201)
  await expect(page.getByRole('heading', { name: `Skilled, version ${number}`, level: 1 })).toBeVisible()

  const held = await savedAnswer(page)
  expect(held.skills).toEqual(['draft-message'])
  expect(held.preload).toEqual(['draft-message'])
  expect(held.max_steps).toBe(1)
})

test('unticking a skill under Skills takes it out of Given at once, and the config holds neither', async ({ page }) => {
  await opened(page)
  await draftMessage(page).check()
  await givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true }).check()
  await expect(sentenceOf(page)).toHaveText(VALID)

  await draftMessage(page).uncheck()

  await expect(givenOf(page).getByRole('checkbox')).toHaveCount(0)
  await expect(givenOf(page).getByText(NONE_TICKED, { exact: true })).toBeVisible()
  await draftMessage(page).check()
  await expect(givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true })).not.toBeChecked()
  await draftMessage(page).uncheck()
  await expect(sentenceOf(page)).toHaveText(VALID)

  // With neither tick left the node is as the stored version has it, so a change of another setting makes a save; what
  // is saved holds the name in neither key, and no empty `preload`.
  await panelOf(page).getByLabel('Max steps', { exact: true }).fill('2')
  const number = await nextNumber(page)
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: `Save as version ${number}`, exact: true }).click()
  expect((await made).status()).toBe(201)
  await expect(page.getByRole('heading', { name: `Skilled, version ${number}`, level: 1 })).toBeVisible()

  const saved = await savedAnswer(page)
  expect(saved.skills ?? []).not.toContain('draft-message')
  expect(saved).not.toHaveProperty('preload')
})

test.describe('at 375 px, given at once', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the list with a skill given at once does not scroll sideways, and axe finds nothing', async ({ page }) => {
    await opened(page)
    await draftMessage(page).check()
    await givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true }).check()
    await expect(skillsOf(page).getByText(AT_ONCE, { exact: true })).toBeVisible()
    await givenOf(page).scrollIntoViewIfNeeded()

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test('a skill given at once is saved as preload; the skill unticked, the next save holds it in neither key', async ({ page }) => {
  await opened(page)
  await draftMessage(page).check()
  await givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true }).check()
  // Another skill, which the model loads and which brings a tool: three turns, as without the first.
  await skillsOf(page).getByRole('checkbox', { name: 'office-hours', exact: true }).check()
  await panelOf(page).getByLabel('Max steps', { exact: true }).fill('3')
  await expect(sentenceOf(page)).toHaveText(VALID)

  const first = await nextNumber(page)
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: `Save as version ${first}`, exact: true }).click()
  expect((await made).status()).toBe(201)
  await expect(page.getByRole('heading', { name: `Skilled, version ${first}`, level: 1 })).toBeVisible()

  const given = await savedAnswer(page)
  expect(given.skills).toEqual(['draft-message', 'office-hours'])
  expect(given.preload).toEqual(['draft-message'])

  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await expect(draftMessage(page)).toBeChecked()
  await expect(givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true })).toBeChecked()
  await expect(skillsOf(page).getByText(AT_ONCE, { exact: true })).toBeVisible()

  await draftMessage(page).uncheck()
  await expect(sentenceOf(page)).toHaveText(VALID)
  const second = await nextNumber(page)
  const again = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: `Save as version ${second}`, exact: true }).click()
  expect((await again).status()).toBe(201)
  await expect(page.getByRole('heading', { name: `Skilled, version ${second}`, level: 1 })).toBeVisible()

  const none = await savedAnswer(page)
  expect(none.skills).toEqual(['office-hours'])
  expect(none).not.toHaveProperty('preload')
})

test('skills given at once are saved in the order of the skills, whatever the order they were ticked in', async ({ page }) => {
  await opened(page)
  await skillsOf(page).getByRole('checkbox', { name: 'office-hours', exact: true }).check()
  await draftMessage(page).check()
  await givenOf(page).getByRole('checkbox', { name: 'draft-message', exact: true }).check()
  await givenOf(page).getByRole('checkbox', { name: 'office-hours', exact: true }).check()
  await expect(sentenceOf(page)).toHaveText(VALID)

  const number = await nextNumber(page)
  const made = page.waitForResponse((response) => isSave(response.request()))
  await page.getByRole('button', { name: `Save as version ${number}`, exact: true }).click()
  expect((await made).status()).toBe(201)
  await expect(page.getByRole('heading', { name: `Skilled, version ${number}`, level: 1 })).toBeVisible()

  const saved = await savedAnswer(page)
  expect(saved.skills).toEqual(['office-hours', 'draft-message'])
  expect(saved.preload).toEqual(['office-hours', 'draft-message'])
})
