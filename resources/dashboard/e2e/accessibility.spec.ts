import { expect, test, type Page } from '@playwright/test'
import { AGENT_BOXES, openedBox } from './agents'
import { MARKUP, VIEWER } from './demo'
import { openSections } from './head'
import { MAIL_FLOW } from './mail'
import { ALL_WIDTHS, articleNamed, atEveryWidth, flowsWith, hold, RUNS_READ, scan, settingsWithEveryRow } from './page'
import { openConnections } from './canvas'
import { done, fakedDraftRun, runLine, windowOfTheDraft } from './draft-run'
import { flowReadWithScheduler } from './scheduler'
import { PATH, troubledAgent } from './editable'
import { HARBOUR_OFFICE, HARBOUR_OFFICE_EDIT, KNOWLEDGE_PAGE, NEW_KNOWLEDGE } from './knowledge'
import { DRAFT_MESSAGE, NEW_SKILL, OFFICE_HOURS, OFFICE_HOURS_EDIT, SKILLS_PAGE } from './skills'

// The suite's TypeScript has no Node types (see import.spec.ts): the one thing taken of Buffer, to give a file its bytes, is
// declared here, and Playwright runs this file in Node, where it is.
declare const Buffer: { from(data: string, encoding: 'utf8'): Uint8Array }

// Every page of the dashboard, with the demo's seeded rows (workbench/database/seeders/DemoSeeder.php), against
// WCAG 2.1 A and AA. A violation fails the test, and names the rule and the elements it found.
// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('Flows', async ({ page }) => {
  await page.goto('/plexus/flows')
  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  await scan(page)
})

// Fails without: a row and cards, narrowed by a text, that a screen reader and every width can take.
test('Flows, with a text typed, at every width', async ({ page }) => {
  await page.goto(flowsWith('news'))
  await expect(page.getByRole('heading', { name: 'Morning news', level: 2 })).toBeVisible()
  await atEveryWidth(page, 'Flows, with a text typed', { widths: ALL_WIDTHS })
})

// Fails without: the row of links and every row of the two tables, taken by a screen reader and every width.
test('Settings, with its held rows shown, at every width', async ({ page }) => {
  await settingsWithEveryRow(page)
  await atEveryWidth(page, 'Settings, with its held rows shown', { widths: ALL_WIDTHS })
})

test('the flow\'s Versions', async ({ page }) => {
  await page.goto('/plexus/flows/decide/versions')
  await expect(page.getByRole('heading', { name: 'Version 1', level: 2 })).toBeVisible()
  await scan(page)
})

// Fails without: ink dark enough for the pill, the rows, the foot and the question, a name for every button, and the rows and the facts marked up as lists.
test('the Versions of a flow whose trigger watches a record, and the question before it is turned on', async ({ page }) => {
  await page.goto('/plexus/flows/order-follow-up/versions')
  await expect(page.getByRole('list', { name: 'What it would have started, newest first' }).getByRole('listitem')).toHaveCount(5)
  await scan(page)
  await page.getByRole('button', { name: 'Turn on the trigger', exact: true }).click()
  await expect(page.getByRole('dialog', { name: 'Turn the trigger on?' })).toBeVisible()
  await scan(page)
})

// Fails without: several values under one name of a fact, and the sentence of what waits, marked up so that the rules hold.
test('the Versions of a flow whose trigger has conditions and a window', async ({ page }) => {
  await flowReadWithScheduler(page, /\/plexus\/api\/flows\/paid-order-thanks$/)
  await page.goto('/plexus/flows/paid-order-thanks/versions')
  await expect(page.getByText('2 runs wait for their time.', { exact: true })).toBeVisible()
  await scan(page)
})

// The versions' page of `revised`, comparing version 2 with version 3: a settings table with two long values, nodes
// added, removed and changed, connections, and the map.
async function comparing(page: Page): Promise<void> {
  await page.goto('/plexus/flows/revised/versions')
  await expect(page.getByRole('region', { name: 'Settings of loud' })).toBeVisible()
  await expect(page.getByRole('region', { name: 'What changed' }).locator('.vue-flow__node')).toHaveCount(5)
}

test('the flow\'s Versions, with a comparison shown and then a long value unfolded', async ({ page }) => {
  await comparing(page)

  await test.step('the flow\'s Versions, with a comparison shown', async () => {
    await scan(page)
  })

  await test.step('the flow\'s Versions, with a long value unfolded', async () => {
    await page.getByRole('region', { name: 'Settings of loud' }).getByRole('button', { name: /^Show all/ }).first().click()
    await expect(page.getByRole('group', { name: 'text of loud, version 2' })).toBeVisible()
    await scan(page)
  })
})

test('the run an evaluation played', async ({ page }) => {
  await page.goto('/plexus/evaluations/1')
  await page.getByRole('region', { name: 'The selected play' }).getByRole('link', { name: /^Run \d+, ended at answered$/ }).click()
  await expect(page.getByRole('region', { name: 'Steps of this run' })).toBeVisible()
  await scan(page)
})

test('the Evaluation, with its first miss open', async ({ page }) => {
  await page.goto('/plexus/evaluations/1')
  await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /answering-1/ })).toBeVisible()
  await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /The judge/ })).toBeVisible()
  await scan(page)
})

test('the Evaluation, set beside another', async ({ page }) => {
  // The seed has one finished evaluation of a flow: the answer is changed to hold another before it.
  await page.route('**/plexus/api/evaluations/1', async (route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { evaluation: Record<string, unknown> }
    body.evaluation.against = {
      with: { id: 7, version: { id: 107, number: 1 }, status: 'failed', finished_at: '2026-11-20T09:00:00+00:00' },
      same_version: false,
      same_cases: false,
      before: true,
      better: [{ id: 'answering-1', before: '1/3', after: '3/3' }],
      worse: [{ id: MARKUP, before: '3/3', after: '2/3' }],
    }
    body.evaluation.others = [{ id: 7, version: { number: 1 }, status: 'failed', finished_at: '2026-11-20T09:00:00+00:00' }]
    await route.fulfill({ response: real, json: body })
  })
  await page.goto('/plexus/evaluations/1')
  await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('heading', { name: 'Worse' })).toBeVisible()
  await scan(page)
})

test('the Evaluation, asked to compare with itself', async ({ page }) => {
  await page.goto('/plexus/evaluations/1?with=1')
  await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByText('Choose another evaluation.')).toBeVisible()
  await scan(page)
})

// Evaluation 3 is the second of `decide`'s version, set beside the first; its case declining-2 holds two turns.
// Evaluation 4 is `contact`'s: a case of three turns, each play ending in a draft with a subject beside its text.
async function openedPlay(page: Page, evaluation: number, row: string): Promise<void> {
  await page.goto(`/plexus/evaluations/${evaluation}`)
  await page.getByRole('button', { name: /^Show all \d+ cases$/ }).click()
  await page.getByRole('row').filter({ has: page.getByRole('rowheader', { name: row, exact: true }) }).getByRole('link', { name: /^play 1, / }).click()
  await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: new RegExp(`${row}, play 1`) })).toBeVisible()
}

async function openedTurnOfAThread(page: Page): Promise<void> {
  await openedPlay(page, 4, 'drafting-1')
  await page.getByRole('region', { name: 'The selected play' }).getByRole('link', { name: /^Run \d+, ended at drafted$/ }).nth(1).click()
  await expect(page.getByRole('navigation', { name: 'Its thread' }).getByText(/^Run 2 of 3 in the conversation [0-9a-f]{8}$/)).toBeVisible()
}

test('the Evaluation, set beside the one before it, with a play of two turns open', async ({ page }) => {
  await openedPlay(page, 3, 'declining-2')
  await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('heading', { name: 'Worse' })).toBeVisible()
  await scan(page)
})

test('the Evaluation of a draft, with a play of three turns open', async ({ page }) => {
  await openedPlay(page, 4, 'drafting-1')
  await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: 'The rest of the output' })).toBeVisible()
  await scan(page)
})

test('a run that is a turn of a thread', async ({ page }) => {
  await openedTurnOfAThread(page)
  await scan(page)
})

// Fails without: the mark in the status line of a page that reads.
test('Runs, while its list reads', async ({ page }) => {
  await hold(page, RUNS_READ)
  await page.goto('/plexus/runs')
  await expect(page.getByRole('main').getByRole('status').locator('svg')).toHaveCSS('opacity', '1')
  await scan(page)
})

test('Runs, narrowed to an evaluation', async ({ page }) => {
  await page.goto('/plexus/runs?evaluation=4')
  await expect(page.getByText('Runs played by evaluation 4.', { exact: true })).toBeVisible()
  await scan(page)
})

// Its first miss is a play the judge alone flagged: for one who may overrule and is named, the form to overrule it,
// with what that would change (read, never sent: nothing here is overruled).
test.describe('the Evaluation, with a play the judge alone flagged, for one who may overrule', () => {
  test.use({ extraHTTPHeaders: { 'X-Plexus-Demo-Name': 'ada@example.com' } })

  test('the form to overrule it', async ({ page }) => {
    await page.goto('/plexus/evaluations/1')
    const section = page.getByRole('region', { name: 'The selected play' }).getByRole('region', { name: 'Overrule the judge' })
    await expect(section.getByLabel('Why the flag is set aside')).toBeVisible()
    await expect(section.getByText('It is recorded with your name, ada@example.com. Everyone who may view this dashboard can read it.')).toBeVisible()
    await scan(page)
  })
})

test('the Evaluation, with a play a check missed', async ({ page }) => {
  await page.goto('/plexus/evaluations/1')
  await page.getByRole('link', { name: 'play 2, missed a check, failed outright' }).click()
  await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: 'What a check found' })).toBeVisible()
  await scan(page)
})

test('the Versions of a flow this application cannot run', async ({ page }) => {
  await page.goto('/plexus/flows/stored/versions')
  await expect(page.getByText('This application cannot run this version: it is shown as stored.')).toBeVisible()
  await expect(page.getByText('(not checked against the cases, which cannot be read here)')).toBeVisible()
  await scan(page)
})

test('the Evaluation of a flow this application cannot run', async ({ page }) => {
  await page.goto('/plexus/evaluations/2')
  await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /greeting-1/ })).toBeVisible()
  await scan(page)
})

test('Schedules', async ({ page }) => {
  await page.goto('/plexus/schedules')
  await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()
  await scan(page)
})

test('Triggers', async ({ page }) => {
  await page.goto('/plexus/triggers')
  await expect(page.getByText(/^11 triggers: /)).toBeVisible()
  await scan(page)
})

// Fails without: a box of the outside agents, its buttons drawn, with a finding of axe
// or wider than the window at a width.
test('the boxes of the outside agents, at every width', async ({ page }) => {
  // A page is loaded for each box, and scanned at each width.
  test.slow()

  for (const shown of AGENT_BOXES) {
    await test.step(shown.name, async () => {
      await openedBox(page, shown)
      await atEveryWidth(page, shown.name)
    })
  }
})

test('Tools', async ({ page }) => {
  await page.goto('/plexus/tools')
  await expect(page.getByRole('heading', { name: 'send_message' })).toBeVisible()
  await scan(page)
})

test('Components', async ({ page }) => {
  await page.goto('/plexus/components')
  await expect(page.getByRole('heading', { name: 'Node types' })).toBeVisible()
  await scan(page)
})

test('Skills', async ({ page }) => {
  await page.goto(SKILLS_PAGE)
  await expect(page.getByRole('heading', { name: 'price-list', level: 2 })).toBeVisible()
  await scan(page)
})

test('a skill, with the versions that hold it', async ({ page }) => {
  await page.goto(DRAFT_MESSAGE)
  await expect(page.getByRole('link', { name: 'Held skills, version 1' })).toBeVisible()
  await scan(page)
})

test('Knowledge', async ({ page }) => {
  await page.goto(KNOWLEDGE_PAGE)
  await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
  await scan(page)
})

test('a knowledge base, with the text of a document open', async ({ page }) => {
  await page.goto(HARBOUR_OFFICE)
  await expect(page.getByRole('heading', { name: 'Services.md', level: 3 })).toBeVisible()
  await page.locator('summary', { hasText: 'Services.md' }).click()
  await expect(page.getByText('Is this shown as text?')).toBeVisible()
  await scan(page)
})

test.describe('at the width of a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  // Fails without: the sections the "Menu" button names as its own.
  test('the head, its menu closed and then open', async ({ page }) => {
    await page.route('**/plexus/api/waits?kind=person', (route) =>
      route.fulfill({ json: { waits: [], newest: null, page: 1, pages: 1, total: 2, can: { approve: true } } }),
    )
    await page.goto('/plexus/flows')
    await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
    await expect(page.getByRole('banner').getByRole('link', { name: '2 runs wait for a person', exact: true })).toBeVisible()
    await scan(page)
    await openSections(page)
    await scan(page)
  })

  test('Knowledge', async ({ page }) => {
    await page.goto(KNOWLEDGE_PAGE)
    await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
    await scan(page)
  })

  test('a knowledge base, with the text of a document open', async ({ page }) => {
    await page.goto(HARBOUR_OFFICE)
    await expect(page.getByRole('heading', { name: 'Services.md', level: 3 })).toBeVisible()
    await page.locator('summary', { hasText: 'Services.md' }).click()
    await expect(page.getByText('Is this shown as text?')).toBeVisible()
    await scan(page)
  })
})

// Writing the library, as one who may: the form and the question before a delete are opened, and nothing is sent.
test('a skill written here, with Edit and Delete, and the question before it is deleted', async ({ page }) => {
  await page.goto(OFFICE_HOURS)

  await test.step('a skill written here, with Edit and Delete', async () => {
    await expect(page.getByRole('link', { name: 'Edit', exact: true })).toBeVisible()
    await scan(page)
  })

  await test.step('the question before a skill is deleted', async () => {
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Delete office-hours?' })).toBeVisible()
    await scan(page)
    await page.keyboard.press('Escape')
  })
})

test('the form of a new skill', async ({ page }) => {
  await page.goto(NEW_SKILL)
  await expect(page.getByRole('textbox', { name: 'Name', exact: true })).toBeVisible()
  await scan(page)
})

test('the form of an edit, with the note under it', async ({ page }) => {
  await page.goto(OFFICE_HOURS_EDIT)
  await expect(page.getByRole('note')).toBeVisible()
  await scan(page)
})

// The library of knowledge, written: the library with its button and a base with its two controls are the two tests of
// Knowledge above (these pages are read as one who may edit); the forms and the question before a delete are opened, and
// nothing is sent.
test('the form of a new knowledge base', async ({ page }) => {
  await page.goto(NEW_KNOWLEDGE)
  await expect(page.getByRole('textbox', { name: 'Name', exact: true })).toBeVisible()
  await scan(page)
})

test("the form of a base's description, with its note", async ({ page }) => {
  await page.goto(HARBOUR_OFFICE_EDIT)
  await expect(page.getByRole('note')).toBeVisible()
  await scan(page)
})

// A document's form: the way in and each row's Edit are on the base's page, which the tests of Knowledge above scan as one
// who may edit; the forms are opened here, nothing is sent.
test("the form of a new document, with what a node is sent", async ({ page }) => {
  await page.goto('/plexus/knowledge/harbour-office/documents/new')
  await page.getByRole('textbox', { name: 'Name', exact: true }).fill('Parking.md')
  await page.getByRole('textbox', { name: 'Text', exact: true }).fill('One\nTwo\nThree\nFour')
  await expect(page.getByRole('note').locator('pre')).toBeVisible()
  await scan(page)
})

test('the form of a document being edited, and its text opened wide', async ({ page }) => {
  await page.goto(HARBOUR_OFFICE)
  await page.getByRole('link', { name: 'Edit Opening hours.md', exact: true }).click()
  await expect(page.getByRole('textbox', { name: 'Text', exact: true })).toHaveValue(/Opening hours/)
  await scan(page)
  await page.getByRole('button', { name: 'Open wide, Text', exact: true }).click()
  await expect(page.getByRole('dialog', { name: 'Text', exact: true })).toBeVisible()
  await scan(page)
  await page.keyboard.press('Escape')
})

// The upload's dialog, empty and with files two of which are refused, and the question before a document's delete. The
// base's page with its four controls on each row is scanned by the tests of Knowledge above.
test("the upload's dialog, empty and with four files two of which are refused", async ({ page }) => {
  await page.goto(HARBOUR_OFFICE)
  await page.getByRole('button', { name: 'Upload files', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Upload files to harbour-office', exact: true })
  await expect(dialog).toBeVisible()
  await scan(page)

  const text = (content: string) => Buffer.from(content, 'utf8')
  await page.locator('input[type="file"]').setInputFiles([
    { name: 'Parking.md', mimeType: 'text/markdown', buffer: text('Free.') },
    { name: 'Fees 2027.txt', mimeType: 'text/plain', buffer: text('Fees.') },
    { name: 'Contact.txt', mimeType: 'text/plain', buffer: text('Again.') },
    { name: 'Floor plan.pdf', mimeType: 'application/pdf', buffer: text('%PDF') },
  ])
  await expect(dialog.getByRole('alert')).toBeVisible()
  await scan(page)
  await page.keyboard.press('Escape')
})

test("the question before a document's delete", async ({ page }) => {
  await page.goto(HARBOUR_OFFICE)
  await page.getByRole('button', { name: 'Delete Opening hours.md', exact: true }).click()
  await expect(page.getByRole('dialog', { name: 'Delete Opening hours.md?', exact: true })).toBeVisible()
  await scan(page)
  await page.keyboard.press('Escape')
})

// The canvas. One who may only view opens `decide`'s version (graph.spec.ts owns what one who may change stores of
// it); the one who may change is scanned on `sketch`, with "Tidy up" in the toolbar.
test.describe('the canvas', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('as a drawing, and then as a list, with a node chosen', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions/1')

    await test.step('as a drawing, with a node chosen', async () => {
      await expect(page.locator('.vue-flow__node')).toHaveCount(5)
      await page.locator('.vue-flow__node[data-id="decide"]').click()
      await expect(page.getByRole('complementary', { name: 'decide' }).getByRole('heading', { name: 'decide', level: 2 })).toBeVisible()
      await scan(page)
    })

    await test.step('as a list, with a node chosen', async () => {
      await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()
      await expect(page.getByRole('button', { name: 'Show as a drawing' })).toBeFocused()
      await page.getByRole('button', { name: 'route Condition' }).click()
      await expect(page.getByRole('complementary', { name: 'route' }).getByRole('heading', { name: 'route', level: 2 })).toBeFocused()
      await scan(page)
    })
  })

  test('a flow this application cannot run', async ({ page }) => {
    await page.goto('/plexus/flows/stored/versions/1')
    await expect(page.locator('.vue-flow__node')).toHaveCount(2)
    await expect(page.getByText('Shown as stored: 2 nodes, 1 connection.')).toBeVisible()
    await scan(page)
  })
})

test('the canvas, for one who may change', async ({ page }) => {
  await page.goto('/plexus/flows/sketch/versions/1')
  await expect(page.locator('.vue-flow__node')).toHaveCount(2)
  await expect(page.getByRole('button', { name: 'Tidy up' })).toBeVisible()
  await scan(page)
})

// Fails without: a label for each field of the approval's form.
test('the canvas of a flow that waits, with the form of its approval open', async ({ page }) => {
  await page.goto('/plexus/flows/reviewed/versions/1')
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
  await page.locator('.vue-flow__node[data-id="review"]').click()
  await expect(page.getByRole('complementary', { name: 'review' }).getByLabel('Question', { exact: true })).toBeVisible()
  await scan(page)
})

// Fails without: a name for the group of what a run is given, and for each tick of the events.
test("the canvas of a flow that starts at a record, with its trigger's form open", async ({ page }) => {
  await page.goto('/plexus/flows/order-follow-up/versions/1')
  await page.locator('.vue-flow__node[data-id="trigger"]').click()
  await expect(page.getByRole('complementary', { name: 'trigger' }).getByRole('group', { name: 'What a run is given', exact: true })).toBeVisible()
  await scan(page)
})

// Fails without: ink dark enough for a kept mail and what is cut of it.
test('the Versions of a flow a mail starts', async ({ page }) => {
  await page.goto(`${MAIL_FLOW}/versions`)
  await expect(page.getByText('Values longer than 255 characters are cut here. A run gets them whole.', { exact: true })).toBeVisible()
  await scan(page)
})

// What the person answers is read only by one who may read a flow's cases; nothing is saved.
async function caseThatWaits(page: Page): Promise<void> {
  await page.goto('/plexus/flows/reviewed/cases/published-at-the-second-draft')
  await expect(page.getByRole('heading', { name: 'What the person answers', exact: true })).toBeVisible()
}

// Fails without: the part of the case's form that says what the person answers, each choice and note with its label.
test('the case of a flow that waits', async ({ page }) => {
  await caseThatWaits(page)
  await scan(page)
})

// The form of the agent of `editable`, as one who may change sees it (editing.spec.ts owns what is saved: nothing here
// is). Its words are those of the seed.
async function formOpen(page: Page): Promise<void> {
  await page.goto(PATH)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await expect(page.getByRole('complementary', { name: 'answer' }).getByLabel('Instructions', { exact: true })).toBeVisible()
}

test('the canvas, with the form of a node open and with a field opened wide: the form, a long text, an edit, a problem, and JSON that does not parse in the form and in the wide field', async ({ page }) => {
  await formOpen(page)

  await test.step('the form', async () => {
    await scan(page)
  })

  await test.step('a long text', async () => {
    await page.getByRole('button', { name: 'Open Instructions wide', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'answer: Instructions', exact: true })).toBeVisible()
    await scan(page)
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog', { name: 'answer: Instructions', exact: true })).toBeHidden()
  })

  await test.step('an edit, with the changed line and the checked graph', async () => {
    await page.getByLabel('Instructions', { exact: true }).fill('Answer from the documents in two short paragraphs.')
    await expect(page.getByText('Instructions is “Answer from the documents in one short paragraph.” in version 1.', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })).toHaveText('The graph is valid: 5 nodes, 4 connections, 1 node calls a model.')
    await expect(page.getByRole('button', { name: 'Discard edits' })).toBeVisible()
    await scan(page)
  })

  await test.step('a problem, listed under the graph and in the panel', async () => {
    await page.getByLabel('Instructions', { exact: true }).fill('')
    await expect(page.getByRole('list', { name: 'Problems of the graph' }).getByRole('button', { name: 'answer: instructions must be a non-empty string' })).toBeVisible()
    await expect(page.getByRole('complementary', { name: 'answer' }).getByRole('heading', { name: '1 problem', level: 3, exact: true })).toBeVisible()
    await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
    await scan(page)
  })

  await test.step('JSON that does not parse', async () => {
    // On a node of the demo's type demo.note, an application's type whose form holds the JSON field Extra.
    await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'demo.note', exact: true }).click()
    await expect(page.getByRole('complementary', { name: 'note' }).getByLabel('Extra', { exact: true })).toBeVisible()
    await page.getByLabel('Extra', { exact: true }).fill('{')
    await expect(page.getByText('This is not valid JSON.', { exact: true })).toBeVisible()
    await expect(page.getByText('A field holds what cannot be sent: mend it to save.', { exact: true })).toBeVisible()
    await scan(page)
  })

  await test.step('JSON that does not parse (in the field opened wide)', async () => {
    // The field the step before left invalid is made valid first, so that the wide field goes from valid to invalid here.
    await page.getByLabel('Extra', { exact: true }).fill('{}')
    await expect(page.getByText('This is not valid JSON.', { exact: true })).toHaveCount(0)
    await page.getByRole('button', { name: 'Open Extra wide', exact: true }).click()
    const wide = page.getByRole('dialog', { name: 'note: Extra', exact: true })
    await wide.getByRole('textbox').fill('{')
    await expect(wide.getByText('This is not valid JSON.', { exact: true })).toBeVisible()
    await scan(page)
  })
})

test('a run with the route on its graph', async ({ page }) => {
  await page.goto('/plexus/runs?flow=decide')
  const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: MARKUP }) })
  await row.getByRole('link', { name: /^Run \d+$/ }).click()
  await expect(page.getByRole('region', { name: 'The route on the graph' }).getByText(/\d+ of 5 nodes were visited\./)).toBeVisible()
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  // Fails without: the `aria-label` of the steps' section in Run.vue (tried by hand with "Steps": no region of this name).
  await expect(page.getByRole('region', { name: 'Steps of this run' })).toBeVisible()
  await scan(page)
})

test('the versions of a flow, with graphs open', async ({ page }) => {
  await page.goto('/plexus/flows/sketch/versions')
  const one = articleNamed(page, 'Version 1')
  const two = articleNamed(page, 'Version 2')
  await one.getByRole('button', { name: 'Show its graph' }).click()
  await two.getByRole('button', { name: 'Show its graph' }).click()
  await expect(page.getByRole('region', { name: 'Versions of Sketch' }).locator('.vue-flow__node')).toHaveCount(6)
  await scan(page)
})

// A table wider than the phone scrolls inside its own region, and that region must be reachable by keyboard.
test.describe('at the width of a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the Evaluation', async ({ page }) => {
    await page.goto('/plexus/evaluations/1')
    await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /answering-1/ })).toBeVisible()
    await scan(page)
  })

  test('the Evaluation, set beside the one before it, with a play of two turns open', async ({ page }) => {
    await openedPlay(page, 3, 'declining-2')
    await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('heading', { name: 'Worse' })).toBeVisible()
    await scan(page)
  })

  test('a run that is a turn of a thread', async ({ page }) => {
    await openedTurnOfAThread(page)
    await scan(page)
  })

  test('the Versions of a flow, with a comparison shown and a long value unfolded', async ({ page }) => {
    await comparing(page)
    await scan(page)
    await page.getByRole('region', { name: 'Settings of loud' }).getByRole('button', { name: /^Show all/ }).first().click()
    await expect(page.getByRole('group', { name: 'text of loud, version 2' })).toBeVisible()
    await scan(page)
  })

  test('Runs and a run', async ({ page }) => {
    await page.goto('/plexus/runs?flow=decide')
    const row = page.getByRole('region', { name: 'The runs' }).getByRole('listitem').filter({ hasText: MARKUP })
    await expect(row).toBeVisible()
    await scan(page)
    await row.getByRole('link', { name: /^Run \d+$/ }).click()
    await expect(page.getByRole('region', { name: 'Steps of this run' })).toBeVisible()
    await scan(page)
  })

  test('the list of evaluations, a flow with its latest runs, and Components', async ({ page }) => {
    await page.goto('/plexus/evaluations')
    await expect(page.getByRole('link', { name: 'Evaluation 1', exact: true })).toBeVisible()
    await scan(page)
    await page.goto('/plexus/flows/decide/versions')
    await expect(page.getByRole('region', { name: 'Its latest runs' }).getByRole('listitem').first()).toBeVisible()
    await scan(page)
    await page.goto('/plexus/components')
    await expect(page.getByRole('table').first()).toBeVisible()
    await scan(page)
  })

  test('the canvas, which opens as a list', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(page.getByRole('button', { name: 'Show as a drawing' })).toBeVisible()
    await expect(page.getByRole('complementary', { name: 'start' })).toBeVisible()
    await scan(page)
  })

  // Fails without: the rows of the answers folded to the width of a phone, each choice and note with its label.
  test('the case of a flow that waits', async ({ page }) => {
    await caseThatWaits(page)
    await scan(page)
  })

  test('Schedules', async ({ page }) => {
    await page.goto('/plexus/schedules')
    await expect(page.getByText(/^6 times in 5 flows/)).toBeVisible()
    await scan(page)
  })

  test('Triggers', async ({ page }) => {
    await page.goto('/plexus/triggers')
    await expect(page.getByText(/^11 triggers: /)).toBeVisible()
    await scan(page)
  })

  test('Skills and a skill', async ({ page }) => {
    await page.goto(SKILLS_PAGE)
    await expect(page.getByRole('heading', { name: 'price-list', level: 2 })).toBeVisible()
    await scan(page)
    await page.goto(DRAFT_MESSAGE)
    await expect(page.getByRole('link', { name: 'Held skills, version 1' })).toBeVisible()
    await scan(page)
  })
})

// On a wide screen the pages use the window's width, and the canvas its height too, with the node's panel docked.
test.describe('on a wide screen', () => {
  test.use({ viewport: { width: 1920, height: 1080 } })

  test('Flows', async ({ page }) => {
    await page.goto('/plexus/flows')
    await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
    await scan(page)
  })

  test('the canvas, with a node chosen', async ({ page }) => {
    await page.setExtraHTTPHeaders(VIEWER)
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(page.locator('.vue-flow__node')).toHaveCount(5)
    await page.locator('.vue-flow__node[data-id="decide"]').click()
    await expect(page.getByRole('complementary', { name: 'decide' }).getByRole('heading', { name: 'decide', level: 2 })).toBeVisible()
    await scan(page)
  })
})

// The graph panel and the new-flow page, at the widths this file uses: a phone (types folded, nodes a list), the
// default window, and a wide one. One who may edit opens `editable` (nothing is edited or saved) and the Flows page.
for (const width of [375, 1280, 1920]) {
  test.describe(`the shape of a graph and a new flow, at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('the panel with the choice of each port, and a node added that nothing leads to', async ({ page }) => {
      await page.goto(PATH)
      const line = page.getByRole('button', { name: /^route / })
      const card = page.locator('.vue-flow__node[data-id="route"]')
      await expect(line.or(card)).toBeVisible()

      if (await line.isVisible()) {
        await line.click()
      } else {
        // The drawing is narrower beside the list of types and the panel: the whole graph is one press away.
        await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
        await card.click()
      }

      const panel = page.getByRole('complementary', { name: 'route' })
      await openConnections(page)
      await expect(panel.getByLabel('declined leads to', { exact: true })).toBeVisible()
      await expect(panel.getByLabel('else leads to', { exact: true })).toBeVisible()
      await scan(page)

      // A port led to a node it did not lead to, and a node nothing leads to: the page says it is edited, the graph lists the problem.
      await panel.getByLabel('else leads to', { exact: true }).selectOption({ label: 'declined' })

      if (width < 1024) {
        await page.getByRole('button', { name: 'Add a node', exact: true }).click()
      }

      await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'Output', exact: true }).click()
      await expect(page.getByRole('list', { name: 'Problems of the graph' }).getByRole('button', { name: 'output: no connection reaches this node from the trigger' })).toBeVisible()
      await scan(page)
    })

    test('the New flow dialog, with a refusal shown', async ({ page }) => {
      await page.goto('/plexus/flows')
      await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
      await page.getByRole('button', { name: 'New flow', exact: true }).click()
      const dialog = page.getByRole('dialog', { name: 'New flow', exact: true })
      await expect(dialog).toBeVisible()
      await scan(page)

      await dialog.getByLabel('Name', { exact: true }).fill('A flow')
      await dialog.getByLabel('Slug', { exact: true }).fill('Bad Slug')
      await dialog.getByRole('button', { name: 'Make the flow', exact: true }).click()
      await expect(dialog.getByText(/^Slug must be lower-case letters/)).toBeVisible()
      await scan(page)

      await dialog.getByLabel('Slug', { exact: true }).fill('editable')
      await dialog.getByRole('button', { name: 'Make the flow', exact: true }).click()
      await expect(dialog.getByText('A flow with the slug editable already exists.', { exact: true })).toBeVisible()
      await scan(page)
    })
  })
}

// Fails without: the heads of the groups, what they say and a field's problem passing the scan.
test('the panel of an agent with two more groups open and a problem', async ({ page }) => {
  await troubledAgent(page)
  await scan(page)
})

// Fails without: the window of a version's run and the line, the marks and the rows of a run in the editor, taken by a
// screen reader and every width.
test("the window of a draft's run, and the editor with the run shown, at every width", async ({ page }) => {
  await fakedDraftRun(page, done)
  await page.goto('/plexus/flows/held-skills/versions/2')
  const dialog = await windowOfTheDraft(page)
  await atEveryWidth(page, "the window of a draft's run", { widths: ALL_WIDTHS })

  await dialog.getByRole('button', { name: 'Run now', exact: true }).click()
  await expect(runLine(page)).toBeVisible()
  await atEveryWidth(page, 'the editor with a run shown', { widths: ALL_WIDTHS })
})
