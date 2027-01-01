import { expect, test, type APIRequestContext, type Locator, type Page } from '@playwright/test'
import { token } from './api'
import { MARKUP, NAME, VIEWER } from './demo'
import { FAIL_INK, watched, writes } from './library'
import { closesOf, countCloses, field, scan, sideways } from './page'
import { DRAFT_MESSAGE, NAME_RULE, NEW_SKILL, OFFICE_HOURS, OFFICE_HOURS_EDIT, REACHES, SKILLS_PAGE } from './skills'
import { DISCARD, servedAs } from './kept'

// Writing the library of skills: a skill made, opened, edited and deleted in the dashboard, against the demo's seed
// (workbench/database/seeders/DemoSeeder.php): the file `draft-message`, which brings `send_message` (one of the two tools
// the demo registers); a `draft-message` written here that the file hides; `office-hours`, written here; and the file
// `price-list`, which cannot be used.
//
// It writes the library, which other files read and count: it runs in a project of its own, on a demo and a database of
// its own, `demo-writing` (playwright.config.ts). Every skill it makes is named `e2e-…`, which no other file reads, and
// every one is deleted through the API after each test, also when the test fails, so the demo's library is left as it
// was seeded. The seeded skills are never written: the delete of the row a file hides is answered by a routed JSON answer.

const LEAVE = 'Leave without saving? Your edits to this skill are not stored.'
const DESCRIPTION_HELP = 'The one line the model always sees, beside the name. It decides from this whether to load the skill.'
/** Makes a skill through the API, as one who may edit, named ada@example.com. */
async function made(api: APIRequestContext, name: string, over: Record<string, unknown> = {}): Promise<{ saved_at: string }> {
  await api.get('/plexus/api/skills')
  const answer = await api.post('/plexus/api/skills', {
    data: { name, description: `The skill ${name}.`, instructions: 'Say it plainly.', tools: [], ...over },
    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...NAME },
  })
  expect(answer.status(), await answer.text()).toBe(201)

  return ((await answer.json()) as { skill: { saved_at: string } }).skill
}

/** Deletes every skill this file made (`e2e-…`, written here), so a failed test leaves the library as seeded. */
async function removeMade(api: APIRequestContext): Promise<void> {
  const list = (await (await api.get('/plexus/api/skills')).json()) as { skills: { name: string; origin: string }[] }

  for (const skill of list.skills.filter((one) => one.origin === 'database' && one.name.startsWith('e2e-'))) {
    const answer = await api.delete(`/plexus/api/skills/${encodeURIComponent(skill.name)}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api) } })
    expect([200, 404]).toContain(answer.status())
  }
}

test.afterEach(async ({ request }) => {
  await removeMade(request)
})

const tools = (page: Page) => page.getByRole('group', { name: 'Tools it brings', exact: true })
const save = (page: Page) => page.getByRole('button', { name: 'Save the skill', exact: true })

async function newForm(page: Page): Promise<void> {
  await page.goto(NEW_SKILL)
  await expect(page.getByRole('heading', { name: 'New skill', level: 1 })).toBeVisible()
  await expect(field(page, 'Name')).toBeVisible()
}

async function editForm(page: Page, name: string): Promise<void> {
  await page.goto(`/plexus/skills/${name}/edit`)
  await expect(page.getByRole('heading', { name: 'Edit the skill', level: 1 })).toBeVisible()
  await expect(field(page, 'What it is for, and when to load it')).toBeVisible()
}

test.describe('a new skill', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"New skill" on the library opens the form, whose fields, helps and note are the plan\'s', async ({ page }) => {
    await page.goto(SKILLS_PAGE)
    const way = page.getByRole('link', { name: 'New skill', exact: true })
    await expect(way).toBeVisible()
    await way.click()
    await expect(page).toHaveURL(/\/plexus\/skills\/new$/)
    await expect(page.getByRole('heading', { name: 'New skill', level: 1 })).toBeFocused()
    await expect(page).toHaveTitle('New skill · Plexus')

    await expect(field(page, 'Name')).toHaveAccessibleDescription(
      'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. A name is fixed once the skill is made: versions hold their copies under it.',
    )
    await expect(field(page, 'What it is for, and when to load it')).toHaveAccessibleDescription(`${DESCRIPTION_HELP} 0 of 1024 characters.`)
    await expect(field(page, 'Instructions')).toHaveAccessibleDescription(
      "Loaded only when a task calls for it, unless an agent is given it at once. A rule that must always hold belongs in the agent's own instructions, not here.",
    )
    await expect(tools(page)).toHaveAccessibleDescription('The tools the application registers. An agent given this skill has the ticked ones without anyone ticking them on the agent.')
    const tick = tools(page).getByRole('checkbox', { name: 'send_message', exact: true })
    await expect(tick).not.toBeChecked()
    await expect(tick).toHaveAccessibleDescription(/\S/)
    // Each tool is a target of at least 44 px.
    const target = await tools(page).locator('label').first().boundingBox()
    expect(target!.height).toBeGreaterThanOrEqual(44)

    await expect(page.getByRole('note').getByText('No version holds a skill until an agent is given it and a version is saved.', { exact: true })).toBeVisible()
    await expect(page.getByText('It is saved under your name, ada@example.com.', { exact: true })).toBeVisible()
    // The button's name begins with its visible words; the three fields a skill needs say they are required.
    await expect(page.getByRole('button', { name: 'Open wide, Instructions', exact: true })).toBeVisible()
    for (const name of ['Name', 'What it is for, and when to load it', 'Instructions']) {
      await expect(field(page, name)).toHaveAttribute('aria-required', 'true')
    }
  })

  test('the count under the line follows the text and turns to the failing ink past 1024', async ({ page }) => {
    await newForm(page)
    const line = field(page, 'What it is for, and when to load it')
    const count = page.getByText(/ of 1024 characters\.$/)

    await line.fill('x'.repeat(118))
    await expect(count).toHaveText('118 of 1024 characters.')
    await line.fill('x'.repeat(1024))
    await expect(count).toHaveText('1024 of 1024 characters.')
    expect(await count.evaluate((element) => getComputedStyle(element).color)).not.toBe(FAIL_INK)
    await line.fill('x'.repeat(1025))
    await expect(count).toHaveText('1025 of 1024 characters.')
    expect(await count.evaluate((element) => getComputedStyle(element).color)).toBe(FAIL_INK)
  })

  test('each field\'s problem is said under it, tied to it, and the focus goes to the first', async ({ page }) => {
    await newForm(page)
    await save(page).click()

    const name = field(page, 'Name')
    await expect(name).toBeFocused()
    await expect(name).toHaveAttribute('aria-invalid', 'true')
    await expect(name).toHaveAccessibleDescription(/name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters/)
    await expect(field(page, 'What it is for, and when to load it')).toHaveAccessibleDescription(/description must be a non-empty string/)
    await expect(field(page, 'Instructions')).toHaveAttribute('aria-invalid', 'true')
    await expect(field(page, 'Instructions')).toHaveAccessibleDescription(/instructions must be a non-empty string/)

    // A field typed in again loses what was said of it, before any other save; the others keep theirs.
    await name.pressSequentially('e')
    await expect(name).not.toHaveAttribute('aria-invalid', 'true')
    await expect(name).not.toHaveAccessibleDescription(/name must be/)
    await expect(field(page, 'Instructions')).toHaveAttribute('aria-invalid', 'true')

    // A name the rule takes, the other two still missing: the focus goes to the line.
    await name.fill('e2e-problems')
    await save(page).click()
    await expect(field(page, 'What it is for, and when to load it')).toBeFocused()
    await expect(name).not.toHaveAttribute('aria-invalid', 'true')

    await scan(page)
  })

  test('the name "new" is refused by the form, and nothing is sent', async ({ page }) => {
    await newForm(page)
    const requests = watched(page)
    await field(page, 'Name').fill('new')
    await field(page, 'What it is for, and when to load it').fill('A line.')
    await field(page, 'Instructions').fill('Text.')
    await save(page).click()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(/"new" is the address of this form: choose another name\./)
    await expect(field(page, 'Name')).toBeFocused()
    expect(writes(requests)).toEqual([])
  })

  test('a name a row has and a name a file has are refused in an alert above the buttons, and the form keeps what was typed', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('office-hours')
    await field(page, 'What it is for, and when to load it').fill('A line.')
    await field(page, 'Instructions').fill('Text\n  kept.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('A skill of that name is in the library already.')
    await expect(field(page, 'Instructions')).toHaveValue('Text\n  kept.')

    await field(page, 'Name').fill('draft-message')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('A skill of that name is read from files, and files are edited in the code.')
    await expect(field(page, 'Name')).toHaveValue('draft-message')
  })

  test('is made with a tool ticked from the registry: its page says so, with the focus on its heading, and the library lists it', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('e2e-made')
    await field(page, 'What it is for, and when to load it').fill('Made by the browser test.')
    await field(page, 'Instructions').fill(MARKUP)
    await tools(page).getByRole('checkbox', { name: 'send_message', exact: true }).check()

    let answer: (() => void) | null = null
    let posts = 0
    await page.route('**/plexus/api/skills', async (route) => {
      if (route.request().method() !== 'POST') {
        return route.fallback()
      }
      posts++
      await new Promise<void>((resolve) => (answer = resolve))
      await route.fallback()
    })
    await save(page).click()
    // While the save is in flight the button says so and takes no press: a second press sends nothing.
    const saving = page.getByRole('button', { name: 'Saving…' })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await saving.click({ force: true })
    await expect.poll(() => answer !== null).toBe(true)
    ;(answer as unknown as () => void)()

    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-made$/)
    await expect(page.getByRole('heading', { name: 'e2e-made', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-made is saved.' })).toHaveText('e2e-made is saved.')
    await expect(page.getByRole('region', { name: 'Tools it brings' }).getByText('send_message', { exact: true })).toBeVisible()
    // Markup is shown as text, never as markup.
    await expect(page.getByRole('region', { name: 'Instructions' }).getByText(MARKUP, { exact: true })).toBeVisible()
    expect(await page.title()).not.toBe('broken')
    await expect(page.getByText('by ada@example.com', { exact: false })).toBeVisible()

    // Made once: a reload does not say it again.
    await page.reload()
    await expect(page.getByRole('heading', { name: 'e2e-made', level: 1 })).toBeVisible()
    await expect(page.getByText('e2e-made is saved.')).toHaveCount(0)

    await page.goto(SKILLS_PAGE)
    await expect(page.getByRole('heading', { name: 'e2e-made', level: 2 })).toBeVisible()
    expect(posts).toBe(1)
  })

  test('without a name to credit, the form says the skill is saved without one', async ({ page }) => {
    await page.setExtraHTTPHeaders({})
    await newForm(page)
    await expect(page.getByText('Your name could not be read: the skill is saved without one.', { exact: true })).toBeVisible()
  })

  test('instructions of 200 KiB are saved and shown', async ({ page }) => {
    test.setTimeout(60_000)
    await newForm(page)
    const text = `${'A line of the instructions, long enough to count.\n'.repeat(4096)}`.slice(0, 200 * 1024)
    await field(page, 'Name').fill('e2e-long')
    await field(page, 'What it is for, and when to load it').fill('Long instructions.')
    await field(page, 'Instructions').evaluate((area, value) => {
      ;(area as HTMLTextAreaElement).value = value
      area.dispatchEvent(new Event('input', { bubbles: true }))
    }, text)
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-long$/)
    await expect(page.getByRole('heading', { name: 'e2e-long', level: 1 })).toBeVisible()
    const shown = await page.getByRole('region', { name: 'Instructions' }).locator('div.whitespace-pre-wrap').textContent()
    expect(shown).toBe(text)
  })

  test('an ended session is said, and the form keeps what was typed', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('e2e-session')
    // The session ends: without its cookies the page sends no token, and the demo itself answers the write 419.
    await page.context().clearCookies()
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('Your session has ended: reload the page to save the skill.')
    await expect(field(page, 'Name')).toHaveValue('e2e-session')
  })

  test('at 375 px it scrolls nothing sideways, and axe finds nothing', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 })
    await newForm(page)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('an edit', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('"Edit" on a skill written here opens the form with the name as text, its note, and what it holds', async ({ page, request }) => {
    await made(request, 'e2e-edited', { tools: ['send_message'], instructions: 'Line one.\n\n  Indented.' })
    await page.goto('/plexus/skills/e2e-edited')
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-edited\/edit$/)
    await expect(page.getByRole('heading', { name: 'Edit the skill', level: 1 })).toBeFocused()
    await expect(page).toHaveTitle('Edit e2e-edited · Plexus')

    await expect(field(page, 'Name')).toHaveCount(0)
    await expect(page.getByText('A name is fixed once the skill is made: versions hold their copies under it.', { exact: true })).toBeVisible()
    await expect(field(page, 'What it is for, and when to load it')).toHaveValue('The skill e2e-edited.')
    await expect(field(page, 'Instructions')).toHaveValue('Line one.\n\n  Indented.')
    await expect(tools(page).getByRole('checkbox', { name: 'send_message', exact: true })).toBeChecked()
    await expect(page.getByRole('note')).toHaveText(/^Saving changes no version: no version holds this skill yet\./)

    await field(page, 'What it is for, and when to load it').fill('Edited by the browser test.')
    await tools(page).getByRole('checkbox', { name: 'send_message', exact: true }).uncheck()
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-edited$/)
    await expect(page.getByRole('heading', { name: 'e2e-edited', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-edited is saved.' })).toBeVisible()
    await expect(page.getByText('Edited by the browser test.', { exact: true })).toBeVisible()
    await expect(page.getByText('It brings no tool.', { exact: true })).toBeVisible()
  })

  test('the note says how many versions hold it, each active one, and how a save goes live', async ({ page, request }) => {
    await made(request, 'e2e-held')
    const holder = (id: number, number: number, state: string, name: string) => ({ id, number, state, flow: { slug: name.toLowerCase(), name }, same: true })
    // Routed: a version holding the skill cannot be made here, since a saved version is never removed and would stay in
    // the demo's flows; the journey (skills-journey.spec.ts) shows real holders.
    let versions = [holder(1, 8, 'active', 'Support'), holder(2, 9, 'draft', 'Support')]
    await page.route('**/plexus/api/skills/e2e-held', async (route) => {
      const answer = await route.fetch()
      const body = (await answer.json()) as { skill: Record<string, unknown> }
      await route.fulfill({ response: answer, json: { ...body, skill: { ...body.skill, versions } } })
    })

    await editForm(page, 'e2e-held')
    const note = page.getByRole('note')
    await expect(note).toHaveText(
      `Saving changes no version. 2 versions hold it as it was, and keep it. Version 8 of Support is live with it as it was. ${REACHES}`,
    )

    versions = [holder(3, 2, 'draft', 'Held skills')]
    await page.reload()
    await expect(note).toHaveText(`Saving changes no version. 1 version holds it as it was, and keeps it. ${REACHES}`)
  })

  test('a tool unregistered between the read and the save is said under the tools; unticking it saves', async ({ page, request }) => {
    await made(request, 'e2e-tools')
    // Routed: the registry's list only, as in the test of the tools' problem below; the 422 is the server's own.
    await page.route('**/plexus/api/registry', async (route) => {
      const answer = await route.fetch()
      const body = (await answer.json()) as { tools: string[]; tool_details: unknown[] }
      await route.fulfill({
        response: answer,
        json: { ...body, tools: [...body.tools, 'e2e_gone'], tool_details: [...body.tool_details, { name: 'e2e_gone', description: 'Gone by the save.', brought_by: [] }] },
      })
    })
    await editForm(page, 'e2e-tools')
    const gone = tools(page).getByRole('checkbox', { name: 'e2e_gone', exact: true })
    await gone.check()
    await save(page).click()
    await expect(tools(page)).toHaveAccessibleDescription(/no tool is registered as "e2e_gone"/)
    await expect(gone).toBeFocused()
    await expect(gone).toHaveAttribute('aria-invalid', 'true')

    await gone.uncheck()
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-tools$/)
  })

  test('a tool the skill names that is no longer registered is ticked and said so', async ({ page, request }) => {
    await made(request, 'e2e-unregistered')
    // Routed: the demo registers send_message always, so a tool a row names that is no longer registered is not seeded.
    await page.route('**/plexus/api/skills/e2e-unregistered', async (route) => {
      const answer = await route.fetch()
      const body = (await answer.json()) as { skill: Record<string, unknown> }
      await route.fulfill({ response: answer, json: { ...body, skill: { ...body.skill, tools: [{ name: 'e2e_away', description: null, registered: false }] } } })
    })
    await editForm(page, 'e2e-unregistered')
    const away = tools(page).getByRole('checkbox', { name: 'e2e_away', exact: true })
    await expect(away).toBeChecked()
    await expect(away).toHaveAccessibleDescription('not registered here')
    await away.uncheck()
    await save(page).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-unregistered$/)
  })

  test('the edit\'s address of a file\'s skill, of a name the library does not have, say the route\'s sentence and the way back', async ({ page }) => {
    const requests = watched(page)
    await page.goto('/plexus/skills/price-list/edit')
    await expect(page.getByText('This skill is read from files: it is edited in the code.', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Back to the skills' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save the skill' })).toHaveCount(0)

    await page.goto('/plexus/skills/draft-message/edit')
    await expect(page.getByText('A file of this name is read in its place: this one can only be deleted.', { exact: true })).toBeVisible()

    await page.goto('/plexus/skills/e2e-nothing/edit')
    await expect(page.getByText('Not found.', { exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'Back to the skills' }).click()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
    expect(writes(requests)).toEqual([])
  })

  test('the form with its note at 375 px scrolls nothing sideways, and axe finds nothing', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 })
    await editForm(page, 'office-hours')
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test.describe('leaving the form', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('without edits, by a link or by Cancel, asks nothing', async ({ page }) => {
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.accept()
    })
    await editForm(page, 'office-hours')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/office-hours$/)
    await newForm(page)
    await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows' }).click()
    await expect(page).toHaveURL(/\/plexus\/flows$/)
    expect(asked).toEqual([])
  })

  test('with edits, by a link, by Cancel and by the browser\'s back, asks first; no keeps the text', async ({ page }) => {
    await servedAs(page, null)
    await page.goto(SKILLS_PAGE)
    await page.getByRole('link', { name: 'New skill', exact: true }).click()
    await expect(field(page, 'Name')).toBeVisible()
    await field(page, 'Instructions').fill('Not saved yet.')

    const answers: boolean[] = [false, false, false, true]
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void (answers.shift() ? dialog.accept() : dialog.dismiss())
    })

    await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows' }).click()
    await expect.poll(() => asked.length).toBe(1)
    await expect(page).toHaveURL(/\/plexus\/skills\/new$/)
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect.poll(() => asked.length).toBe(2)
    await page.goBack()
    await expect.poll(() => asked.length).toBe(3)
    await expect(page).toHaveURL(/\/plexus\/skills\/new$/)
    await expect(field(page, 'Instructions')).toHaveValue('Not saved yet.')

    await page.goBack()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
    expect(asked).toEqual([LEAVE, DISCARD, LEAVE, LEAVE])
  })

  test('with edits, closing the tab asks; without, it does not', async ({ page, context }) => {
    await servedAs(page, null)
    await newForm(page)
    await field(page, 'Instructions').fill('Not saved yet.')
    const kinds: string[] = []
    page.on('dialog', (dialog) => {
      kinds.push(dialog.type())
      void dialog.dismiss()
    })
    await page.close({ runBeforeUnload: true })
    await expect.poll(() => kinds).toEqual(['beforeunload'])

    const other = await context.newPage()
    await servedAs(other, null)
    await newForm(other)
    const none: string[] = []
    other.on('dialog', (dialog) => {
      none.push(dialog.type())
      void dialog.accept()
    })
    await other.close({ runBeforeUnload: true })
    expect(none).toEqual([])
  })
})

test.describe('a delete', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('asks first: its words, Cancel and the focus\'s return; then deletes, and the library says so', async ({ page, request }) => {
    await made(request, 'e2e-deleted')
    await page.goto('/plexus/skills/e2e-deleted')
    const button = page.getByRole('button', { name: 'Delete', exact: true })
    await button.click()

    const dialog = page.getByRole('dialog', { name: 'Delete e2e-deleted?' })
    await expect(dialog).toBeVisible()
    await expect(dialog).toContainText('No version holds it.')
    await expect(dialog).toContainText('No agent can be given it afterwards. This cannot be undone.')
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await scan(page)

    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()

    await button.click()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(button).toBeFocused()

    await button.click()
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
    await expect(page.getByRole('heading', { name: 'Skills', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-deleted is deleted.' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'e2e-deleted', level: 2 })).toHaveCount(0)
  })

  test('says how many versions hold it, and a refusal inside, the dialog staying', async ({ page, request }) => {
    await made(request, 'e2e-refused')
    // Routed: the holders, for the reason given at the note's test above. The refusal is the demo's own.
    await page.route('**/plexus/api/skills/e2e-refused', async (route) => {
      if (route.request().method() === 'DELETE') {
        return route.fallback()
      }
      const answer = await route.fetch()
      const body = (await answer.json()) as { skill: Record<string, unknown> }
      const holder = (id: number) => ({ id, number: id, state: 'draft', flow: { slug: 'support', name: 'Support' }, same: true })
      await route.fulfill({ response: answer, json: { ...body, skill: { ...body.skill, versions: [holder(1), holder(2)] } } })
    })
    await page.goto('/plexus/skills/e2e-refused')
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-refused?' })
    await expect(dialog).toContainText('2 versions hold it and keep their copies.')
    // The session ends while the dialog is open: the demo answers the delete 419, having no token to check.
    await page.context().clearCookies()
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect(dialog.getByRole('alert')).toHaveText('Your session has ended: reload the page to delete the skill.')
    await expect(dialog).toBeVisible()
  })

  test('the row a file hides is deleted from the library\'s row, by a Delete named for it', async ({ page }) => {
    // Routed: the seeded row is never deleted, and a skill a file names cannot be written again once it is (the demo's
    // seed holds no second row a file hides).
    let deleted = false
    const sent: string[] = []
    await page.route('**/plexus/api/skills/draft-message', (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }
      sent.push(route.request().url())
      deleted = true

      return route.fulfill({ status: 200, json: { deleted: true } })
    })
    // The seeded row is never deleted: the library's answer after the routed delete leaves it out.
    await page.route('**/plexus/api/skills', async (route) => {
      if (route.request().method() !== 'GET' || !deleted) {
        return route.fallback()
      }
      const answer = await route.fetch()
      const body = (await answer.json()) as { skills: { name: string; origin: string }[] }
      await route.fulfill({ response: answer, json: { ...body, skills: body.skills.filter((one) => !(one.name === 'draft-message' && one.origin === 'database')) } })
    })

    await page.goto(SKILLS_PAGE)
    const button = page.getByRole('button', { name: 'Delete draft-message, the one written here', exact: true })
    await expect(button).toHaveText('Delete')
    await button.click()
    const dialog = page.getByRole('dialog', { name: 'Delete draft-message?' })
    await expect(dialog).toBeVisible()
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect(dialog).toBeHidden()
    expect(sent).toHaveLength(1)
    await expect(page.getByRole('heading', { name: 'Skills', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'draft-message is deleted.' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Delete draft-message, the one written here' })).toHaveCount(0)
  })

  test('the dialog at 375 px scrolls nothing sideways, axe finds nothing, and it is described by its paragraph', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 })
    await page.goto(OFFICE_HOURS)
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Delete office-hours?' })).toBeVisible()

    await test.step('the dialog at 375 px scrolls nothing sideways, and axe finds nothing', async () => {
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await scan(page)
    })

    await test.step('the dialog is described by its paragraph', async () => {
      const dialog = page.getByRole('dialog', { name: 'Delete office-hours?' })
      // What the paragraph says of the versions comes from the seed and from what this file's own earlier tests saved
      // (none saves a version of this skill), so the test reads the paragraph the dialog names and holds the
      // description to it, whatever it says of them.
      const id = await dialog.getAttribute('aria-describedby')
      expect(id).toBeTruthy()
      const paragraph = ((await page.locator(`[id="${id}"]`).textContent()) ?? '').replace(/\s+/g, ' ').trim()
      await expect(dialog).toHaveAccessibleDescription(paragraph)
      expect(paragraph).toMatch(/No agent can be given it afterwards\. This cannot be undone\.$/)
      await page.keyboard.press('Escape')
      await expect(dialog).toBeHidden()
    })
  })
})

test.describe('what is offered', () => {
  test('a file\'s skill offers neither Edit nor Delete, and says it is edited in the code', async ({ page }) => {
    await page.goto(DRAFT_MESSAGE)
    await expect(page.getByText('It is read from files, and edited in the code.', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Edit', exact: true })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0)
  })

  test('a viewer is offered nothing, and the form\'s addresses refuse with the way back, sending nothing', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    const requests = watched(page)
    await page.goto(DRAFT_MESSAGE)
    await expect(page.getByRole('heading', { name: 'draft-message', level: 1 })).toBeVisible()
    await expect(page.getByText('It is read from files, and edited in the code.')).toHaveCount(0)

    for (const address of [NEW_SKILL, OFFICE_HOURS_EDIT]) {
      await page.goto(address)
      await expect(page.getByText('You may not write a skill.', { exact: true })).toBeVisible()
      await expect(page.getByRole('link', { name: 'Back to the skills' })).toBeVisible()
      await expect(page.getByRole('button', { name: 'Save the skill' })).toHaveCount(0)
    }
    expect(writes(requests)).toEqual([])
  })

  test('a skill a file names "new" is listed without a link to a page', async ({ page }) => {
    await page.route('**/plexus/api/skills', async (route) => {
      const answer = await route.fetch()
      const body = (await answer.json()) as { skills: Record<string, unknown>[] }
      const skill = { ...body.skills[0], name: 'new', openable: true }
      await route.fulfill({ response: answer, json: { ...body, skills: [skill, ...body.skills] } })
    })
    await page.goto(SKILLS_PAGE)
    await expect(page.getByRole('heading', { name: 'new', level: 2, exact: true })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'new', level: 2, exact: true }).getByRole('link')).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Open new', exact: true })).toHaveCount(0)
  })
})

/** Routes one write of a path to a JSON answer (or no answer at all), and lets every other request through. */
async function answerWrite(page: Page, path: string, method: string, answer: { status: number; json: unknown } | 'none'): Promise<void> {
  await page.route(`**/plexus/api/${path}`, (route) => {
    if (route.request().method() !== method) {
      return route.fallback()
    }

    return answer === 'none' ? route.abort('failed') : route.fulfill({ status: answer.status, json: answer.json })
  })
}

/** Answers a skill's detail as the demo does, with some of its fields set otherwise. */
async function detailOf(page: Page, name: string, over: Record<string, unknown>): Promise<void> {
  await page.route(`**/plexus/api/skills/${name}`, async (route) => {
    if (route.request().method() !== 'GET') {
      return route.fallback()
    }
    const answer = await route.fetch()
    const body = (await answer.json()) as { skill: Record<string, unknown> }
    await route.fulfill({ response: answer, json: { ...body, skill: { ...body.skill, ...over } } })
  })
}

test.describe('after the review of the form and the dialog', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test("an edit's problem of the name, which the form has no field for, is said in the alert with the focus on it, and the text is kept", async ({ page, request }) => {
    await made(request, 'e2e-bad-name')
    // Routed: only a host's own code stores a name that breaks the rule; the demo's rows are made through the rule.
    await answerWrite(page, 'skills/e2e-bad-name', 'PUT', { status: 422, json: { message: 'The skill has problems.', problems: { name: [NAME_RULE] } } })
    await editForm(page, 'e2e-bad-name')
    await field(page, 'Instructions').fill('Typed, and kept.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(NAME_RULE)
    await expect(page.getByRole('alert')).toBeFocused()
    await expect(field(page, 'Instructions')).toHaveValue('Typed, and kept.')
  })

  test('an answer the page has no sentence for is never said in the server\'s words: a 500 and no answer, on the form', async ({ page }) => {
    await newForm(page)
    const requests = watched(page)
    await field(page, 'Name').fill('e2e-unanswered')
    // Routed: the demo has no fault to answer 500, and none that answers nothing.
    await answerWrite(page, 'skills', 'POST', { status: 500, json: { message: 'Server Error' } })
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('No answer came: the skill may have been saved. Look at the skills before saving it again.')

    await page.unrouteAll()
    await answerWrite(page, 'skills', 'POST', 'none')
    await save(page).click()
    await expect.poll(() => writes(requests)).toEqual(['POST /plexus/api/skills', 'POST /plexus/api/skills'])
    await expect(page.getByRole('alert')).toHaveText('No answer came: the skill may have been saved. Look at the skills before saving it again.')
    await expect(field(page, 'Name')).toHaveValue('e2e-unanswered')
  })

  test('a 403 on the form says the reader may not write a skill, and keeps the text', async ({ page }) => {
    await newForm(page)
    await field(page, 'Name').fill('e2e-forbidden')
    // The reader's right is withdrawn after the form is drawn: the demo reads the viewer header on each request.
    await page.setExtraHTTPHeaders({ ...NAME, ...VIEWER })
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('You may not write a skill.')
    await expect(field(page, 'Name')).toHaveValue('e2e-forbidden')
  })

  test('the dialog says neither a 500 nor no answer in the server\'s words, and stays', async ({ page, request }) => {
    await made(request, 'e2e-kept')
    await page.goto('/plexus/skills/e2e-kept')
    const requests = watched(page)
    // Routed: the demo has no fault to answer the delete 500, and none that answers nothing.
    await answerWrite(page, 'skills/e2e-kept', 'DELETE', { status: 500, json: { message: 'Server Error' } })
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-kept?' })
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect(dialog.getByRole('alert')).toHaveText('No answer came: it may have been deleted. Press again to make sure.')

    await page.unrouteAll()
    await answerWrite(page, 'skills/e2e-kept', 'DELETE', 'none')
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect.poll(() => writes(requests)).toEqual(['DELETE /plexus/api/skills/e2e-kept', 'DELETE /plexus/api/skills/e2e-kept'])
    await expect(dialog.getByRole('alert')).toHaveText('No answer came: it may have been deleted. Press again to make sure.')
    await expect(dialog).toBeVisible()
  })

  test('before deleting the row a file hides, the dialog counts nothing: the versions of the name keep their copies, whichever they hold', async ({ page }) => {
    await page.goto(SKILLS_PAGE)
    await page.getByRole('button', { name: 'Delete draft-message, the one written here', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete draft-message?' })
    await expect(dialog).toHaveAccessibleDescription(
      'Versions that hold a skill of this name keep their copies. No agent can be given it afterwards. This cannot be undone.',
    )
    await expect(dialog).not.toContainText('No version holds it.')
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
  })

  test('a problem of the tools describes every box; the boxes of the tools it names are invalid, and the focus goes to the first of them', async ({ page, request }) => {
    await made(request, 'e2e-tool-problem')
    // Routed: the registry's list only, since the demo registers send_message alone and no tool can be taken from it
    // between the form's reading and its save; the 422 is the server's own.
    await page.route('**/plexus/api/registry', async (route) => {
      const answer = await route.fetch()
      const body = (await answer.json()) as { tools: string[]; tool_details: unknown[] }
      await route.fulfill({
        response: answer,
        json: { ...body, tools: [...body.tools, 'e2e_gone'], tool_details: [...body.tool_details, { name: 'e2e_gone', description: 'Gone by the save.', brought_by: [] }] },
      })
    })
    const line = 'no tool is registered as "e2e_gone"'
    await editForm(page, 'e2e-tool-problem')
    const sent = tools(page).getByRole('checkbox', { name: 'send_message', exact: true })
    const gone = tools(page).getByRole('checkbox', { name: 'e2e_gone', exact: true })
    await gone.check()
    await save(page).click()
    await expect(gone).toBeFocused()
    await expect(gone).toHaveAttribute('aria-invalid', 'true')
    await expect(sent).not.toHaveAttribute('aria-invalid', 'true')
    await expect(gone).toHaveAccessibleDescription(new RegExp(line))
    await expect(sent).toHaveAccessibleDescription(new RegExp(line))
  })

  test("a skill named new has no form here: its edit address says why, its breadcrumb names it as text, and nothing leads to /skills/new", async ({ page }) => {
    await page.route('**/plexus/api/skills/new', async (route) => {
      const answer = await route.fetch({ url: route.request().url().replace(/\/skills\/new$/, '/skills/office-hours') })
      const body = (await answer.json()) as { skill: Record<string, unknown> }
      await route.fulfill({ response: answer, json: { ...body, skill: { ...body.skill, name: 'new' } } })
    })
    const requests = watched(page)
    await page.goto('/plexus/skills/new/edit')
    await expect(page.getByRole('heading', { name: 'Edit the skill', level: 1 })).toBeVisible()
    await expect(page.getByText('"new" is the address of the form for a new skill: a skill of that name is not edited or deleted here.', { exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save the skill' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Cancel' })).toHaveCount(0)
    const crumbs = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumbs.getByText('new', { exact: true })).toBeVisible()
    await expect(crumbs.getByRole('link', { name: 'new', exact: true })).toHaveCount(0)
    expect(writes(requests)).toEqual([])
  })

  test('leaving after a save that was refused asks first: the edits are still not stored', async ({ page }) => {
    await servedAs(page, null)
    await newForm(page)
    await field(page, 'Name').fill('office-hours')
    await field(page, 'What it is for, and when to load it').fill('A line.')
    await field(page, 'Instructions').fill('Text.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('A skill of that name is in the library already.')

    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })
    await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows' }).click()
    await expect.poll(() => asked).toEqual([LEAVE])
    await expect(page).toHaveURL(/\/plexus\/skills\/new$/)
  })

  test('a description of 1025 characters and instructions over 256 KiB are each refused under their field, with the focus on it', async ({ page }) => {
    test.setTimeout(60_000)
    await newForm(page)

    await test.step('a description of 1025 characters is refused under its field, with the focus on it', async () => {
      await field(page, 'Name').fill('e2e-long-line')
      await field(page, 'What it is for, and when to load it').fill('x'.repeat(1025))
      await field(page, 'Instructions').fill('Text.')
      await save(page).click()
      const line = field(page, 'What it is for, and when to load it')
      await expect(line).toBeFocused()
      await expect(line).toHaveAttribute('aria-invalid', 'true')
      await expect(line).toHaveAccessibleDescription(/description must be at most 1024 characters/)
    })

    await test.step('instructions over 256 KiB are refused under their field, with the focus on it', async () => {
      await field(page, 'Name').fill('e2e-too-long')
      await field(page, 'What it is for, and when to load it').fill('Too long.')
      await field(page, 'Instructions').evaluate((area, value) => {
        ;(area as HTMLTextAreaElement).value = value
        area.dispatchEvent(new Event('input', { bubbles: true }))
      }, 'x'.repeat(256 * 1024 + 1))
      await save(page).click()
      const text = field(page, 'Instructions')
      await expect(text).toBeFocused()
      await expect(text).toHaveAccessibleDescription(/instructions must be at most 256 KiB/)
    })
  })

  test("an edit whose saved_at comes back with a problem says it in the alert", async ({ page, request }) => {
    await made(request, 'e2e-saved-at')
    // Routed: the detail's time, a malformed one, which only a broken read gives; the PUT sending it back is the server's.
    await detailOf(page, 'e2e-saved-at', { saved_at: 'not a time' })
    await editForm(page, 'e2e-saved-at')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('saved_at must be the time the skill was read')
  })

  test('a description read with line breaks is held as one line, each run of breaks a space; it says so, and a save sends it so', async ({ page, request }) => {
    await made(request, 'e2e-lines')
    await detailOf(page, 'e2e-lines', { description: 'Says when the office opens.\r\n\nAnd offers a message.' })
    await editForm(page, 'e2e-lines')
    const line = field(page, 'What it is for, and when to load it')
    await expect(line).toHaveValue('Says when the office opens. And offers a message.')
    await expect(line).toHaveAccessibleDescription(
      `${DESCRIPTION_HELP} 49 of 1024 characters. Its line breaks will be lost when you save: this is one line.`,
    )
    await expect(page.getByText('Its line breaks will be lost when you save: this is one line.', { exact: true })).toBeVisible()

    // Opening it edits nothing: leaving by Cancel, touching nothing, asks nothing.
    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-lines$/)
    expect(asked).toEqual([])
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(line).toHaveValue('Says when the office opens. And offers a message.')

    // A save that leaves the line untouched sends it as shown: no line break, one space between the sentences.
    const sent = page.waitForRequest((request) => request.method() === 'PUT' && request.url().endsWith('/plexus/api/skills/e2e-lines'))
    await save(page).click()
    expect(((await sent).postDataJSON() as { description: string }).description).toBe('Says when the office opens. And offers a message.')
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-lines$/)
    expect(asked).toEqual([])
  })

  test('a description of one line says nothing of line breaks', async ({ page }) => {
    await editForm(page, 'office-hours')
    await expect(page.getByText('Its line breaks will be lost when you save: this is one line.')).toHaveCount(0)
  })
})

test.describe('after the review of the whole slice', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  test('a save refused because another saved meanwhile offers the skill as it is now, in a new tab, and saves the text over it', async ({ page, request }) => {
    const first = await made(request, 'e2e-over')
    await editForm(page, 'e2e-over')
    await field(page, 'Instructions').fill('My text, saved over theirs.')

    // Two saves from one reading: another's first. No wait is needed for the stored time to move past the page's: a skill's
    // save stores the clock's time or the stored one plus a second (`after()` in SkillsController), so it differs from it.
    const other = await request.put('/plexus/api/skills/e2e-over', {
      data: { description: 'Saved by another.', instructions: 'Theirs.', tools: [], saved_at: first.saved_at },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) },
    })
    expect(other.status()).toBe(200)
    const later = ((await other.json()) as { skill: { saved_at: string } }).skill.saved_at
    expect(later).not.toBe(first.saved_at)

    await save(page).click()
    const alert = page.getByRole('alert')
    await expect(alert).toHaveText('This skill has been saved since you opened it: your text is kept here; read the skill again before you save.')
    // Fails without: the draft left as typed by submit() in SkillForm.vue (tried by hand with the instructions emptied: the field is empty).
    await expect(field(page, 'Instructions')).toHaveValue('My text, saved over theirs.')
    // Fails without: the form kept at its own address by submit() in SkillForm.vue (tried by hand with a query put on the address).
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-over\/edit$/)
    // Beside the alert, not in it.
    const now = page.getByRole('link', { name: 'Read it as it is now (opens in a new tab)', exact: true })
    await expect(now).toHaveAttribute('href', '/plexus/skills/e2e-over')
    await expect(now).toHaveAttribute('target', '_blank')
    await expect(alert.getByRole('link')).toHaveCount(0)
    const over = page.getByRole('button', { name: 'Save my text over it', exact: true })
    await expect(alert.getByRole('button')).toHaveCount(0)

    // While it reads and saves it says so, and takes no press.
    let release: (() => void) | null = null
    await page.route('**/plexus/api/skills/e2e-over', async (route) => {
      if (route.request().method() === 'GET' && release === null) {
        await new Promise<void>((resolve) => (release = resolve))
      }
      await route.fallback()
    })
    const sent = page.waitForRequest((request) => request.method() === 'PUT' && request.url().endsWith('/plexus/api/skills/e2e-over'))
    await over.click()
    const saving = page.getByRole('button', { name: 'Saving…', exact: true })
    await expect(saving).toHaveAttribute('aria-disabled', 'true')
    await expect.poll(() => release !== null).toBe(true)
    ;(release as unknown as () => void)()

    const body = (await sent).postDataJSON() as { instructions: string; saved_at: string }
    expect(body.saved_at).toBe(later)
    expect(body.instructions).toBe('My text, saved over theirs.')
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-over$/)
    await expect(page.getByRole('status').filter({ hasText: 'e2e-over is saved.' })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Instructions' }).getByText('My text, saved over theirs.', { exact: true })).toBeVisible()
  })

  test('the link and the button stand after the stale refusal only: another refusal after it takes them away', async ({ page, request }) => {
    const first = await made(request, 'e2e-stale-then')
    await editForm(page, 'e2e-stale-then')
    await field(page, 'Instructions').fill('Mine.')
    // No wait: the other's save stores a time after the page's (`after()` in SkillsController), as in the test above.
    const other = await request.put('/plexus/api/skills/e2e-stale-then', {
      data: { description: 'Saved by another.', instructions: 'Theirs.', tools: [], saved_at: first.saved_at },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) },
    })
    expect(other.status()).toBe(200)

    await save(page).click()
    const now = page.getByRole('link', { name: 'Read it as it is now (opens in a new tab)', exact: true })
    const over = page.getByRole('button', { name: 'Save my text over it', exact: true })
    await expect(now).toBeVisible()
    await expect(over).toBeVisible()

    // The button's own save refused for a problem of a field.
    await field(page, 'Instructions').fill('')
    await over.click()
    await expect(field(page, 'Instructions')).toHaveAccessibleDescription(/instructions must be a non-empty string/)
    await expect(now).toHaveCount(0)
    await expect(over).toHaveCount(0)

    // Stale again, then a 409 of another kind from "Save the skill".
    await field(page, 'Instructions').fill('Mine again.')
    const otherAt = ((await other.json()) as { skill: { saved_at: string } }).skill.saved_at
    const again = await request.put('/plexus/api/skills/e2e-stale-then', {
      data: { description: 'Saved by another, again.', instructions: 'Theirs.', tools: [], saved_at: otherAt },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) },
    })
    expect(again.status()).toBe(200)
    await save(page).click()
    await expect(over).toBeVisible()
    // Routed: the form never offers an edit of a row a file hides, so the server's other 409 cannot be reached from it.
    await answerWrite(page, 'skills/e2e-stale-then', 'PUT', { status: 409, json: { message: 'A file of this name is read in its place: this one can only be deleted.' } })
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText('A file of this name is read in its place: this one can only be deleted.')
    await expect(now).toHaveCount(0)
    await expect(over).toHaveCount(0)
  })

  test("an edit's save answered 404 says the skill was deleted meanwhile, and keeps the text", async ({ page, request }) => {
    await made(request, 'e2e-gone-edit')
    await editForm(page, 'e2e-gone-edit')
    await field(page, 'Instructions').fill('Typed, and kept.')
    // Another deletes it after the form was opened.
    expect((await request.delete('/plexus/api/skills/e2e-gone-edit', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })).status()).toBe(200)
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(
      'This skill has been deleted since you opened it: your text is kept here; copy it, and write the skill again as a new one.',
    )
    await expect(field(page, 'Instructions')).toHaveValue('Typed, and kept.')
  })

  test('a delete answered 404 counts as deleted: the dialog closes and the library says so', async ({ page, request }) => {
    await made(request, 'e2e-gone')
    await page.goto('/plexus/skills/e2e-gone')
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-gone?' })
    // Another deletes it while the dialog is open.
    expect((await request.delete('/plexus/api/skills/e2e-gone', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) } })).status()).toBe(200)
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect(dialog).toBeHidden()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
    await expect(page.getByRole('heading', { name: 'Skills', level: 1 })).toBeFocused()
    await expect(page.getByRole('status').filter({ hasText: 'e2e-gone is deleted.' })).toBeVisible()
  })

  test('while a delete is in flight, Escape, Cancel and a second press do nothing until the answer comes', async ({ page, request }) => {
    await made(request, 'e2e-in-flight')
    await page.goto('/plexus/skills/e2e-in-flight')
    let release: (() => void) | null = null
    let deletes = 0
    await page.route('**/plexus/api/skills/e2e-in-flight', async (route) => {
      if (route.request().method() !== 'DELETE') {
        return route.fallback()
      }
      deletes++
      await new Promise<void>((resolve) => (release = resolve))
      await route.fallback()
    })
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Delete e2e-in-flight?' })
    await dialog.getByRole('button', { name: 'Delete the skill' }).click()
    await expect.poll(() => release !== null).toBe(true)

    const deleting = dialog.getByRole('button', { name: 'Deleting…' })
    await expect(deleting).toHaveAttribute('aria-disabled', 'true')
    // Each guard keeps the dialog from closing at all: no close event, which a closed dialog shown again would fire.
    await countCloses(page)
    await expect(deleting).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    await expect(deleting).toBeFocused()
    expect(await closesOf(page)).toBe(0)
    await dialog.getByRole('button', { name: 'Cancel' }).click({ force: true })
    await expect(dialog).toBeVisible()
    expect(await closesOf(page)).toBe(0)
    await deleting.click({ force: true })
    await expect(dialog).toBeVisible()
    expect(deletes).toBe(1)

    ;(release as unknown as () => void)()
    await expect(dialog).toBeHidden()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
    await expect(page.getByRole('status').filter({ hasText: 'e2e-in-flight is deleted.' })).toBeVisible()
    expect(deletes).toBe(1)
  })

  test('leaving an edited form for another skill\'s form asks first; no keeps the text', async ({ page, request }) => {
    await servedAs(page, null)
    await made(request, 'e2e-first')
    await made(request, 'e2e-second')
    // Both forms reached inside the page, so the step between them is the form's own address changing.
    await editForm(page, 'e2e-first')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    await page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Skills' }).click()
    await page.getByRole('link', { name: 'Open e2e-second', exact: true }).click()
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-second\/edit$/)
    await field(page, 'Instructions').fill('Not saved yet.')

    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })
    await page.evaluate(() => history.go(-4))
    await expect.poll(() => asked).toEqual([LEAVE])
    await expect(page).toHaveURL(/\/plexus\/skills\/e2e-second\/edit$/)
    await expect(field(page, 'Instructions')).toHaveValue('Not saved yet.')
  })

  test('a row whose stored name breaks the rule offers Delete and no Edit, and its edit address says why', async ({ page, request }) => {
    await made(request, 'e2e-broken')
    const broken = { name: 'e2e--broken', problem: 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters' }
    await detailOf(page, 'e2e-broken', broken)
    await page.goto('/plexus/skills/e2e-broken')
    await expect(page.getByRole('button', { name: 'Delete', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Edit', exact: true })).toHaveCount(0)

    await page.goto('/plexus/skills/e2e-broken/edit')
    await expect(page.getByText('Its name breaks the rule for names: this skill can only be deleted.', { exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save the skill' })).toHaveCount(0)
  })
})

/** Gives a field `before` and half of a character, made in the page: a lone surrogate is not carried through the protocol. */
const halved = (box: Locator, before: string) =>
  box.evaluate((element, value) => {
    ;(element as HTMLInputElement | HTMLTextAreaElement).value = value + String.fromCharCode(0xd800)
    element.dispatchEvent(new Event('input', { bubbles: true }))
  }, before)

test.describe('half of a character', () => {
  test.beforeEach(async ({ page }) => {
    await page.setExtraHTTPHeaders(NAME)
  })

  // Fails without: the `brokenNamed` check in submit() of SkillForm.vue.
  test("in a skill's name, description or instructions is refused under its field, and nothing is sent", async ({ page }) => {
    await newForm(page)
    const requests = watched(page)
    const line = field(page, 'What it is for, and when to load it')

    await halved(field(page, 'Name'), 'e2e-half')
    await line.fill('A line.')
    await field(page, 'Instructions').fill('Text.')
    await save(page).click()
    await expect(field(page, 'Name')).toHaveAccessibleDescription(new RegExp(NAME_RULE))
    await expect(field(page, 'Name')).toBeFocused()

    await field(page, 'Name').fill('e2e-half')
    await halved(line, 'A line.')
    await halved(field(page, 'Instructions'), 'Text.')
    await save(page).click()
    await expect(line).toHaveAccessibleDescription(/description must be valid UTF-8/)
    await expect(line).toBeFocused()
    await expect(field(page, 'Instructions')).toHaveAccessibleDescription(/instructions must be valid UTF-8/)

    expect(writes(requests)).toEqual([])
  })

  // Fails without: clearing `alert` after the `brokenNamed` check, not before it, in submit() of SkillForm.vue.
  test("after the stale refusal of a skill's save is refused under its field, and the stale sentence stands over its two ways", async ({ page, request }) => {
    const stale = 'This skill has been saved since you opened it: your text is kept here; read the skill again before you save.'
    const first = await made(request, 'e2e-half-stale')
    await editForm(page, 'e2e-half-stale')
    const requests = watched(page)
    const other = await request.put('/plexus/api/skills/e2e-half-stale', {
      data: { description: 'Saved by another.', instructions: 'Theirs.', tools: [], saved_at: first.saved_at },
      headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(request) },
    })
    expect(other.status()).toBe(200)
    await field(page, 'Instructions').fill('Mine.')
    await save(page).click()
    await expect(page.getByRole('alert')).toHaveText(stale)

    await halved(field(page, 'Instructions'), 'Half')
    await save(page).click()
    await expect(field(page, 'Instructions')).toHaveAccessibleDescription(/instructions must be valid UTF-8/)
    await expect(field(page, 'Instructions')).toBeFocused()
    expect(writes(requests)).toEqual(['PUT /plexus/api/skills/e2e-half-stale'])
    await expect(page.getByRole('alert')).toHaveText(stale)
    await expect(page.getByRole('link', { name: /^Read it as it is now/ })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save my text over it', exact: true })).toBeVisible()
  })
})
