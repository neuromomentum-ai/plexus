import { expect, test, type Locator, type Page } from '@playwright/test'
import { conversationAt, KEYLESS, threadIdOf } from './conversations'
import { HARBOUR_OFFICE, HARBOUR_OFFICE_EDIT, KNOWLEDGE_PAGE, NEW_KNOWLEDGE } from './knowledge'
import { ALL_WIDTHS, atEveryWidth, beside, box, button, cardsOf, frameEdges, overflow, reachable, regionOf, settingsWithEveryRow, under } from './page'
import { DRAFT_MESSAGE, OFFICE_HOURS_EDIT, SKILLS_PAGE } from './skills'

// Where the parts of a page stand at the widths of a wide screen and a narrow one: a page read has a main part and a
// side, a form a column at its right, Settings its tables beside its limits, a list two cards a row. Read as one who may
// change, who alone has the columns and the save bar of Settings, against the demo's flows `cased` and `fenced`, the
// skills, bases and conversations of workbench/database/seeders/DemoSeeder.php. Nothing here writes. cases.spec.ts
// changes `cased` meanwhile, so no count of its cases is named.

const CASES = '/plexus/flows/cased/cases'
const A_CASE = `${CASES}/declining-1`
const FENCES = '/plexus/flows/fenced/fences'
const NEW_DOCUMENT = '/plexus/knowledge/harbour-office/documents/new'
const SETTINGS = '/plexus/settings'

const holds = (check: () => Promise<boolean>, said: string) => expect.poll(check, said).toBe(true)
const resize = (page: Page, width: number, height = 900) => page.setViewportSize({ width, height })
const caseTable = (page: Page) => page.getByRole('region', { name: /^\d+ cases?$/ })
const formOf = (page: Page, save: string) => page.locator('main form').filter({ has: button(page, save) })
const conversationOf = (page: Page) => regionOf(page, 'The conversation')
const lastChanges = (page: Page) => regionOf(page, 'Its last changes')
const settingsLinks = (page: Page) => page.getByRole('navigation', { name: 'Sections of the settings' })

const opened = async (page: Page, address: string, seen: Locator) => {
  await page.goto(address)
  await expect(seen).toBeVisible()
}

interface Read {
  name: string
  address: string
  main: (page: Page) => Locator
  /** The first box of the side. */
  side: (page: Page) => Locator
}

const READ: Read[] = [
  { name: 'a flow\'s cases', address: CASES, main: caseTable, side: (page) => regionOf(page, 'The set') },
  { name: 'a knowledge base', address: HARBOUR_OFFICE, main: (page) => regionOf(page, 'Documents'), side: (page) => regionOf(page, 'Versions that hold it') },
]

for (const { name, address, main, side } of READ) {
  // Fails without: the side beside the main part from 1280 px of content, at most 520 px wide, and under it below.
  test(`${name}: the side stands beside the main part on a wide screen and under it on a narrow one`, async ({ page }) => {
    await opened(page, address, side(page))
    for (const width of [1440, 1920, 2560]) {
      await resize(page, width)
      await holds(() => beside(page, main(page), side(page)), `beside at ${width} px`)
      expect((await box(side(page))).width, `the side at ${width} px`).toBeLessThanOrEqual(520)
    }
    for (const width of [1280, 768, 375]) {
      await resize(page, width)
      // On a flow's cases "The set" stands over the table, and its last changes under it.
      if (address === CASES) {
        await holds(() => under(page, side(page), main(page)), `the set over the table at ${width} px`)
        await holds(() => under(page, main(page), lastChanges(page)), `the changes under the table at ${width} px`)
      } else {
        await holds(() => under(page, main(page), side(page)), `under at ${width} px`)
      }
    }
  })
}

// Fails without: a skill's two halves equally wide, each at least 420 px, and one under the other where they do not fit.
test('a skill: its instructions stand beside its tools in two equal columns, and over them on a narrow screen', async ({ page }) => {
  const [text, tools] = [regionOf(page, 'Instructions'), regionOf(page, 'Tools it brings')]
  await opened(page, DRAFT_MESSAGE, tools)
  for (const width of [1024, 1440, 1920, 2560]) {
    await resize(page, width)
    await holds(() => beside(page, text, tools), `beside at ${width} px`)
    expect(Math.abs((await box(text)).width - (await box(tools)).width), `the halves at ${width} px`).toBeLessThanOrEqual(1)
  }
  for (const width of [768, 375]) {
    await resize(page, width)
    await holds(() => under(page, text, tools), `under at ${width} px`)
  }
})

// Fails without: the last changes in the side of a flow's cases.
test('a flow\'s cases have their last changes in the side too', async ({ page }) => {
  await resize(page, 1920)
  await opened(page, CASES, lastChanges(page))

  const [main, changes] = [await box(caseTable(page)), await box(lastChanges(page))]

  expect(changes.x).toBeGreaterThanOrEqual(main.x + main.width)
  expect(await under(page, regionOf(page, 'The set'), lastChanges(page))).toBe(true)
})

interface Form {
  name: string
  open: (page: Page) => Promise<unknown>
  /** The form, or the conversation, held to its measure. */
  main: (page: Page) => Locator
  /** The widest it may be. */
  measure: number
  /** What the column begins with. */
  column: (page: Page) => Locator
  /** What of the column stands under the form in one column. */
  below: (page: Page) => Locator
}

const writing = (name: string, address: string, save: string, below: (page: Page) => Locator): Form => ({
  name,
  open: (page) => page.goto(address),
  main: (page) => formOf(page, save),
  measure: 880,
  column: (page) => page.getByRole('note'),
  below,
})

const ofCases = (name: string, address: string, save: string, first: string): Form => ({
  name,
  open: (page) => page.goto(address),
  main: (page) => formOf(page, save),
  measure: 960,
  column: (page) => regionOf(page, first),
  below: (page) => regionOf(page, first),
})

const FORMS: Form[] = [
  ofCases('the form of a case', A_CASE, 'Save the case', 'The set'),
  ofCases('the form of a new case', `${CASES}/new`, 'Save the case', 'The set'),
  ofCases('the form of the set', '/plexus/flows/cased/case-set', 'Save runs, groups and judge', 'Its cases'),
  ofCases('the form of the fences', FENCES, 'Save the fences', 'Its last changes'),
  writing('the form of a skill', OFFICE_HOURS_EDIT, 'Save the skill', (page) => regionOf(page, 'Versions that hold it')),
  writing('the form of a knowledge base', HARBOUR_OFFICE_EDIT, 'Save the knowledge base', (page) => regionOf(page, 'Documents')),
  writing('the form of a document', NEW_DOCUMENT, 'Save the document', (page) => page.getByRole('note')),
  {
    name: 'a conversation',
    open: async (page) => page.goto(conversationAt(await threadIdOf(page, 'user-42'))),
    main: conversationOf,
    measure: 960,
    column: (page) => regionOf(page, 'Its runs'),
    below: (page) => regionOf(page, 'Its runs'),
  },
]

for (const { name, open, main, measure, column, below } of FORMS) {
  // Fails without: the column at the right of the measure from 1280 px of content, and under it below.
  test(`${name}: the column stands beside it on a wide screen and under it on a narrow one`, async ({ page }) => {
    await open(page)
    await expect(main(page)).toBeVisible()
    for (const width of [1440, 1920]) {
      await resize(page, width)
      await holds(() => beside(page, main(page), column(page)), `beside at ${width} px`)
      expect((await box(main(page))).width, `the measure at ${width} px`).toBeLessThanOrEqual(measure)
    }
    for (const width of [1280, 768, 375]) {
      await resize(page, width)
      await holds(() => under(page, main(page), below(page)), `under at ${width} px`)
    }
  })
}

// Fails without: a form's column held 20 px under the window's top while the form is scrolled.
test('the column of the fences stays in view while the form is scrolled', async ({ page }) => {
  await resize(page, 1440)
  await opened(page, FENCES, lastChanges(page))
  const column = lastChanges(page).locator('xpath=..')

  await page.evaluate(() => window.scrollTo(0, 600))

  await expect.poll(async () => Math.round((await box(column)).y)).toBe(20)
})

// Fails without: a column taller than the window held to it and scrolled inside itself.
test('a column taller than the window is no higher than it, and its last line is reached inside it', async ({ page }) => {
  await resize(page, 1440, 400)
  await opened(page, A_CASE, lastChanges(page))
  const column = regionOf(page, 'The set').locator('xpath=..')

  await page.evaluate(() => window.scrollTo(0, 600))

  await expect.poll(async () => Math.round((await box(column)).y)).toBe(20)
  expect((await box(column)).height).toBeLessThanOrEqual(400 - 40)
  expect(await column.evaluate((element) => element.scrollHeight - element.clientHeight)).toBeGreaterThan(0)
  await reachable(lastChanges(page).getByRole('listitem').last())
})

// Fails without: two columns that fit the narrowest window that has them.
test('at 1366 px a case\'s form and a flow\'s cases have their side, at least 300 px wide, and no sideways scroll', async ({ page }) => {
  await resize(page, 1366)
  for (const { address, main } of [
    { address: A_CASE, main: formOf(page, 'Save the case') },
    { address: CASES, main: caseTable(page) },
  ]) {
    await opened(page, address, regionOf(page, 'The set'))

    await holds(() => beside(page, main, regionOf(page, 'The set')), address)
    expect((await box(regionOf(page, 'The set'))).width, address).toBeGreaterThanOrEqual(300)
    expect((await overflow(page)).sideways, address).toBeLessThanOrEqual(0)
  }
})

// Fails without: the table of models given room in the main part of Settings.
test('at the narrowest width of two columns the table of models does not scroll sideways, and no name of a model breaks', async ({ page }) => {
  await resize(page, 1540)
  await settingsWithEveryRow(page)
  const table = regionOf(page, 'Models').getByRole('table')
  await holds(() => beside(page, regionOf(page, 'Providers'), regionOf(page, 'Limits')), 'two columns')

  expect(await table.evaluate((element) => element.scrollWidth - element.parentElement!.clientWidth)).toBeLessThanOrEqual(0)
  const names = table.locator('tbody tr td:first-child > span:first-child')
  expect(await names.count()).toBeGreaterThan(3)
  expect(await names.evaluateAll((spans) => spans.filter((span) => span.getClientRects().length !== 1).map((span) => span.textContent))).toEqual([])
  expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
})

// Fails without: the outline inside the note, where the column that scrolls does not cut it.
test('"What a node is sent" shows that it has the focus, beside the form of a document', async ({ page }) => {
  await resize(page, 1920)
  const note = page.getByRole('note')
  await opened(page, NEW_DOCUMENT, note)
  await button(page, 'Cancel').focus()
  await page.keyboard.press('Tab')

  await expect(note).toBeFocused()
  await expect(note).toHaveCSS('outline-offset', '-2px')
  await expect(note).toHaveCSS('outline-style', 'solid')
})

// Fails without: a writing form's note drawn once, in the column when wide and over the buttons when narrow.
test('a writing form shows its note once, beside it on a wide screen and over the buttons on a narrow one', async ({ page }) => {
  await resize(page, 1920)
  await opened(page, OFFICE_HOURS_EDIT, page.getByRole('note'))
  const [note, form] = [page.getByRole('note'), formOf(page, 'Save the skill')]
  await expect(note).toHaveCount(1)
  await holds(() => beside(page, form, note), 'in the column')

  await resize(page, 768)

  await expect(note).toHaveCount(1)
  await holds(() => under(page, note, button(page, 'Save the skill')), 'over the buttons')
  const [said, narrow] = [await box(note), await box(form)]
  expect(said.y).toBeGreaterThanOrEqual(narrow.y)
  expect(said.y + said.height).toBeLessThanOrEqual(narrow.y + narrow.height)
})

// Fails without: Limits beside Providers, and the bar of "Save the settings" under both, as wide as the frame.
test('at 1920 px Settings has its limits beside its providers, and its save bar under both as wide as the frame', async ({ page }) => {
  await resize(page, 1920)
  await opened(page, SETTINGS, regionOf(page, 'Models'))
  const bar = button(page, 'Save the settings').locator('xpath=..')

  await holds(() => beside(page, regionOf(page, 'Providers'), regionOf(page, 'Limits')), 'Limits beside Providers')
  await holds(() => under(page, regionOf(page, 'Models'), bar), 'the bar under the tables')
  await holds(() => under(page, regionOf(page, 'Keeping and mail'), bar), 'the bar under the side')
  const [shown, frame] = [await box(bar), await frameEdges(page)]
  expect(Math.abs(shown.x - frame.left)).toBeLessThanOrEqual(1)
  expect(Math.abs(shown.x + shown.width - frame.right)).toBeLessThanOrEqual(1)

  await resize(page, 1440)
  await holds(() => under(page, regionOf(page, 'Models'), regionOf(page, 'Limits')), 'one column at 1440 px')
})

// Fails without: of two sections level in two columns, the link of the one read marked.
test('at 1920 px the link of Providers is marked at the top, and that of Limits after its press', async ({ page }) => {
  await resize(page, 1920)
  await opened(page, SETTINGS, regionOf(page, 'Models'))
  const marked = settingsLinks(page).locator('[aria-current="location"]')
  await expect(marked).toHaveText(['Providers'])

  await settingsLinks(page).getByRole('link', { name: 'Limits', exact: true }).click()

  await expect(marked).toHaveText(['Limits'])
})

for (const { name, address } of [
  { name: 'Skills', address: SKILLS_PAGE },
  { name: 'Knowledge', address: KNOWLEDGE_PAGE },
]) {
  // Fails without: the cards of the list two a row from 1460 px of content.
  test(`${name} stands two cards a row at 1920 px and one at 1440 px`, async ({ page }) => {
    const cards = cardsOf(page)
    await resize(page, 1920)
    await opened(page, address, cards.first())
    await holds(() => beside(page, cards.nth(0), cards.nth(1)), 'two a row')

    await resize(page, 1440)

    await holds(() => under(page, cards.nth(0), cards.nth(1)), 'one a row')
  })
}

// Fails without: the box "Its runs" left out where the turns shown hold no run, its button in the head staying.
test('a conversation whose turns hold no run has no box "Its runs", and its head\'s button is there', async ({ page }) => {
  await resize(page, 1920)
  await opened(page, conversationAt(KEYLESS), conversationOf(page))

  await expect(page.getByRole('link', { name: 'Its runs', exact: true })).toBeVisible()
  await expect(regionOf(page, 'Its runs')).toHaveCount(0)
})

/** Every page that takes the frame or has a side or a column, and what says it is read. */
const CHANGED: { name: string; open: (page: Page) => Promise<unknown> }[] = [
  { name: 'Settings', open: settingsWithEveryRow },
  ...[
    { name: 'a flow\'s cases', address: CASES, seen: (page: Page) => regionOf(page, 'The set') },
    { name: 'a knowledge base', address: HARBOUR_OFFICE, seen: (page: Page) => regionOf(page, 'Versions that hold it') },
    { name: 'a skill', address: DRAFT_MESSAGE, seen: (page: Page) => regionOf(page, 'Tools it brings') },
    { name: 'the form of a case', address: A_CASE, seen: (page: Page) => regionOf(page, 'The set') },
    { name: 'the form of a new case', address: `${CASES}/new`, seen: (page: Page) => regionOf(page, 'The set') },
    { name: 'the form of the set', address: '/plexus/flows/cased/case-set', seen: (page: Page) => regionOf(page, 'Its cases') },
    { name: 'the form of the fences', address: FENCES, seen: lastChanges },
    { name: 'the form of a skill', address: OFFICE_HOURS_EDIT, seen: (page: Page) => regionOf(page, 'Versions that hold it') },
    { name: 'the form of a new knowledge base', address: NEW_KNOWLEDGE, seen: (page: Page) => page.getByRole('note') },
    { name: 'the form of a knowledge base', address: HARBOUR_OFFICE_EDIT, seen: (page: Page) => regionOf(page, 'Documents') },
    { name: 'the form of a document', address: NEW_DOCUMENT, seen: (page: Page) => page.getByRole('note') },
    { name: 'Skills', address: SKILLS_PAGE, seen: (page: Page) => page.getByRole('heading', { name: 'price-list', level: 2 }) },
    { name: 'Tools', address: '/plexus/tools', seen: (page: Page) => page.getByRole('heading', { name: 'send_message', level: 3 }) },
    { name: 'Knowledge', address: KNOWLEDGE_PAGE, seen: (page: Page) => page.getByRole('heading', { name: 'returns', level: 2 }) },
    { name: 'a flow\'s conversations', address: '/plexus/flows/assistant/conversations', seen: (page: Page) => page.getByRole('link', { name: 'user-42', exact: true }).filter({ visible: true }) },
    { name: 'the changes of a flow\'s cases', address: '/plexus/flows/cased/case-changes', seen: (page: Page) => page.getByRole('main').getByRole('listitem').first() },
    { name: 'the changes of a flow\'s settings', address: '/plexus/flows/fenced/settings-changes', seen: (page: Page) => page.getByRole('main').getByRole('listitem').first() },
    { name: 'the changes of the settings', address: '/plexus/settings/changes', seen: (page: Page) => page.getByRole('heading', { level: 1 }) },
    { name: 'Unsaved edits', address: '/plexus/unsaved', seen: (page: Page) => page.getByRole('heading', { level: 1 }) },
  ].map(({ name, address, seen }) => ({ name, open: (page: Page) => opened(page, address, seen(page)) })),
  {
    name: 'a conversation',
    open: async (page) => opened(page, conversationAt(await threadIdOf(page, 'user-42')), regionOf(page, 'Its runs')),
  },
]

for (const { name, open } of CHANGED) {
  // Fails without: the page's parts laid within its width, and read by axe, at every width.
  test(`${name} does not scroll sideways and passes axe at every width`, async ({ page }) => {
    await resize(page, 1920, 1080)
    await open(page)

    await atEveryWidth(page, name, { widths: ALL_WIDTHS, back: { width: 1920, height: 1080 } })
  })
}
