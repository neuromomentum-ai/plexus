import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type Locator, type Page } from '@playwright/test'

// The suite's TypeScript has no Node types (see import.spec.ts): the one thing taken of Buffer, to give a file its bytes, is
// declared here, and Playwright runs this file in Node, where it is.
declare const Buffer: { from(data: string, encoding: 'utf8'): Uint8Array }

// How each page uses the width and height of its window, against the demo's seeded database
// (workbench/database/seeders/DemoSeeder.php). The file's requests are those of one who may only view; the tests that
// say otherwise (`extraHTTPHeaders: {}`, or the arranger's header) open `editable` as one who may edit or arrange and
// change nothing that is stored, since its nodes are all placed and nothing is saved, or a Versions page, which stores
// nothing by being opened. So no test here stores an arrangement of a graph or a version: graph.spec.ts and
// editing.spec.ts own what one who may change stores.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const MARKUP = '<img src=x onerror="document.title=\'broken\'">Is this shown as text?'

test.use({ extraHTTPHeaders: VIEWER })

const cards = (page: Page) => page.locator('.vue-flow__node')
/** The drawing of the canvas: Vue Flow's own box, inside the region that holds it. */
const drawingOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).locator('.vue-flow')
const panelOf = (page: Page) => page.getByRole('complementary')
/** The grid that holds the flows' cards, and the first card in it. */
const firstCard = (page: Page) => page.getByRole('article').first()
const cardGrid = (page: Page) => firstCard(page).locator('xpath=..')
/** The versions' page's two parts: the list of versions and the panel of what changed. */
const versionList = (page: Page) => page.getByRole('region', { name: /^Versions of / })
const whatChanged = (page: Page) => page.getByRole('region', { name: 'What changed' })

async function answeredRun(request: APIRequestContext): Promise<number> {
  const listed = (await (await request.get('/plexus/api/runs')).json()) as { runs: { id: number; flow: { slug: string }; triggered_by: string }[] }

  return listed.runs.find((run) => run.flow.slug === 'decide' && run.triggered_by === 'manual')!.id
}

async function box(locator: Locator): Promise<{ x: number; y: number; width: number; height: number }> {
  const found = await locator.boundingBox()
  expect(found, 'the element is drawn').not.toBeNull()

  return found!
}

/** How far the document scrolls each way: zero or less when it does not. */
async function overflow(page: Page): Promise<{ sideways: number; down: number }> {
  return page.evaluate(() => ({
    sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    down: document.documentElement.scrollHeight - document.documentElement.clientHeight,
  }))
}

/** Opens version 2 of `held-skills` and chooses its agent, from the list a narrow window opens or from the drawing. */
async function openAgent(page: Page): Promise<void> {
  await page.goto('/plexus/flows/held-skills/versions/2')
  const list = page.getByRole('button', { name: 'answer Agent' })
  const card = page.locator('.vue-flow__node[data-id="answer"]')
  await expect(list.or(card)).toBeVisible()
  await ((await list.isVisible()) ? list : card).click()
  await expect(page.getByRole('complementary').getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
}

/** Opens the canvas of `reviewed` and chooses its approval, as openAgent() chooses an agent. */
async function openApproval(page: Page): Promise<void> {
  await page.goto('/plexus/flows/reviewed/versions/1')
  const list = page.getByRole('button', { name: 'review Approval' })
  const card = page.locator('.vue-flow__node[data-id="review"]')
  await expect(list.or(card)).toBeVisible()
  if (await list.isVisible()) {
    await list.click()
  } else {
    // The drawing is narrower beside the list of types and the panel: the whole graph is one press away.
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
    await card.click()
  }
  await expect(page.getByRole('complementary').getByRole('heading', { name: 'review', level: 2 })).toBeVisible()
}

interface Shown {
  name: string
  open: (page: Page) => Promise<void>
  /** The page has no rule of its own between 768 and 2560 px: it is drawn at 1280 px as at 768 or as at 2560, and is run at WIDTHS_OF_A_PAGE_WITHOUT_A_RULE. */
  plain?: true
}

const PAGES: Shown[] = [
  {
    name: 'Flows',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/flows')
      await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
    },
  },
  {
    name: 'a flow\'s Versions',
    open: async (page) => {
      await page.goto('/plexus/flows/decide/versions')
      await expect(page.getByRole('heading', { name: 'Version 1', level: 2 })).toBeVisible()
      await expect(cards(page)).toHaveCount(5)
    },
  },
  {
    name: 'a flow\'s Versions, holding skills',
    open: async (page) => {
      await page.goto('/plexus/flows/held-skills/versions')
      await expect(page.getByText('Holds 2 skills: draft-message and old-pricing.', { exact: true })).toBeVisible()
    },
  },
  {
    name: 'a flow\'s Versions, comparing two that hold skills',
    open: async (page) => {
      await page.goto('/plexus/flows/held-skills/versions?from=1&to=2')
      await expect(whatChanged(page).getByText('draft-message: its text changed', { exact: true })).toBeVisible()
    },
  },
  {
    name: 'the canvas of a version that holds skills, with the agent\'s settings open',
    open: async (page) => {
      await openAgent(page)
      await expect(page.getByRole('complementary').getByRole('list', { name: 'The skills this version holds', exact: true })).toBeVisible()
    },
  },
  {
    name: 'a flow\'s Versions, comparing two',
    open: async (page) => {
      await page.goto('/plexus/flows/sketch/versions')
      await expect(whatChanged(page).getByText(/are the same\.$/)).toBeVisible()
      await expect(whatChanged(page).locator('.vue-flow__node')).toHaveCount(4)
    },
  },
  {
    name: 'a flow\'s Versions, comparing two that differ in every way',
    open: async (page) => {
      await page.goto('/plexus/flows/revised/versions')
      // Version 2 and version 3: a settings table with two long values, nodes added, removed and changed, a map.
      await expect(whatChanged(page).getByRole('region', { name: 'Settings of loud' })).toBeVisible()
      await expect(whatChanged(page).locator('.vue-flow__node')).toHaveCount(5)
    },
  },
  {
    name: 'the canvas',
    open: async (page) => {
      await page.goto('/plexus/flows/decide/versions/1')
      await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
      // A phone opens the list, anything wider the drawing.
      await expect(page.getByRole('button', { name: 'Show as a drawing' }).or(page.locator('.vue-flow__node[data-id="decide"]'))).toBeVisible()
    },
  },
  {
    name: 'the canvas of a flow that waits, with its approval chosen',
    open: openApproval,
  },
  {
    name: 'Runs',
    open: async (page) => {
      await page.goto('/plexus/runs')
      await expect(page.getByRole('region', { name: 'The runs' }).getByText(MARKUP, { exact: true }).filter({ visible: true })).toBeVisible()
    },
  },
  {
    name: 'Runs played by an evaluation',
    open: async (page) => {
      await page.goto('/plexus/runs?evaluation=1')
      await expect(page.getByText('Runs played by evaluation 1.')).toBeVisible()
      // The table's heading, or the words of each row of the list.
      await expect(page.getByRole('region', { name: 'The runs' }).getByText(/^ended at\b/i).filter({ visible: true }).first()).toBeVisible()
    },
  },
  {
    name: 'a run',
    open: async (page) => {
      await page.goto(`/plexus/runs/${await answeredRun(page.request)}`)
      await expect(page.getByRole('region', { name: 'Steps of this run' })).toBeVisible()
      await expect(cards(page)).toHaveCount(5)
    },
  },
  {
    name: 'Evaluations',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/evaluations')
      await expect(page.getByRole('link', { name: 'Evaluation 1' })).toBeVisible()
    },
  },
  {
    name: 'an evaluation',
    open: async (page) => {
      await page.goto('/plexus/evaluations/1')
      await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: /answering-1/ })).toBeVisible()
    },
  },
  {
    name: 'an evaluation set beside another, with a long case name',
    open: async (page) => {
      // The seed has one finished evaluation of a flow: the answer is changed to hold another before it.
      await page.route('**/plexus/api/evaluations/1', async (route) => {
        const real = await route.fetch()
        const body = (await real.json()) as { evaluation: Record<string, unknown> }
        body.evaluation.against = {
          with: { id: 7, version: { id: 107, number: 1 }, status: 'failed', finished_at: '2026-11-20T09:00:00+00:00' },
          same_version: true,
          same_cases: false,
          before: true,
          better: [{ id: `a-case-whose-name-has-no-space-to-break-at-${'x'.repeat(80)}`, before: '1/3', after: '3/3' }],
          worse: [{ id: MARKUP, before: '3/3', after: '2/3' }],
        }
        body.evaluation.others = [
          { id: 1234567, version: { number: 12 }, status: 'passed', finished_at: '2026-11-29T10:00:00+00:00' },
          { id: 7, version: { number: 1 }, status: 'failed', finished_at: '2026-11-20T09:00:00+00:00' },
        ]
        await route.fulfill({ response: real, json: body })
      })
      await page.goto('/plexus/evaluations/1')
      await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('combobox', { name: 'Compare with' })).toBeVisible()
      await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('heading', { name: 'Worse' })).toBeVisible()
    },
  },
  {
    name: 'an evaluation set beside the one before it, with a play of several turns open',
    open: async (page) => {
      await page.goto('/plexus/evaluations/3')
      await page.getByRole('button', { name: /^Show all \d+ cases$/ }).click()
      await page.getByRole('row').filter({ has: page.getByRole('rowheader', { name: 'declining-2', exact: true }) }).getByRole('link', { name: /^play 1, / }).click()
      await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('listitem')).toHaveCount(2)
      await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('heading', { name: 'Worse' })).toBeVisible()
    },
  },
  {
    name: 'an evaluation of a draft, with a play of three turns open',
    open: async (page) => {
      await page.goto('/plexus/evaluations/4')
      await page.getByRole('button', { name: /^Show all \d+ cases$/ }).click()
      await page.getByRole('link', { name: /^play 1, / }).click()
      await expect(page.getByRole('region', { name: 'The selected play' }).getByRole('heading', { name: 'The rest of the output' })).toBeVisible()
    },
  },
  {
    name: 'a run that is a turn of a thread',
    open: async (page) => {
      await page.goto('/plexus/evaluations/4')
      await page.getByRole('button', { name: /^Show all \d+ cases$/ }).click()
      await page.getByRole('link', { name: /^play 1, / }).click()
      await page.getByRole('region', { name: 'The selected play' }).getByRole('link', { name: /^Run \d+, ended at drafted$/ }).nth(1).click()
      await expect(page.getByRole('navigation', { name: 'Its thread' }).getByText(/^Run 2 of 3 in the conversation [0-9a-f]{8}$/)).toBeVisible()
    },
  },
  {
    name: 'an evaluation asked to compare with markup',
    open: async (page) => {
      await page.goto(`/plexus/evaluations/1?with=${encodeURIComponent(MARKUP.repeat(3))}`)
      await expect(page.getByRole('region', { name: 'Against another evaluation' }).getByRole('status')).toHaveText(/^There is no evaluation /)
    },
  },
  {
    name: 'Components',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/components')
      await expect(page.getByRole('heading', { name: 'Node types' })).toBeVisible()
    },
  },
  {
    name: 'Skills',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/skills')
      await expect(page.getByRole('heading', { name: 'price-list', level: 2 })).toBeVisible()
    },
  },
  {
    name: 'a skill',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/skills/draft-message')
      await expect(page.getByRole('link', { name: 'Held skills, version 1' })).toBeVisible()
    },
  },
  {
    name: 'Knowledge',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/knowledge')
      await expect(page.getByRole('heading', { name: 'returns', level: 2 })).toBeVisible()
    },
  },
  {
    name: 'a knowledge base',
    plain: true,
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await expect(page.getByRole('link', { name: 'Harbour assistant, version 3' })).toBeVisible()
    },
  },
]

const opened = (name: string) => PAGES.find((one) => one.name === name)!.open

/** The pages that write the library, as one who may edit opens them; nothing is sent. */
const WRITING: Shown[] = [
  {
    name: 'the library with "New skill" and the hidden row\'s Delete',
    open: async (page) => {
      await page.goto('/plexus/skills')
      await expect(page.getByRole('button', { name: 'Delete draft-message, the one written here' })).toBeVisible()
    },
  },
  {
    name: 'a skill written here with Edit and Delete',
    open: async (page) => {
      await page.goto('/plexus/skills/office-hours')
      await expect(page.getByRole('link', { name: 'Edit', exact: true })).toBeVisible()
    },
  },
  {
    name: 'the form of a new skill',
    open: async (page) => {
      await page.goto('/plexus/skills/new')
      await expect(page.getByRole('textbox', { name: 'Name', exact: true })).toBeVisible()
    },
  },
  {
    name: 'the form of an edit, with its note',
    open: async (page) => {
      await page.goto('/plexus/skills/office-hours/edit')
      await expect(page.getByRole('note')).toBeVisible()
    },
  },
  {
    name: 'the question before a delete',
    open: async (page) => {
      await page.goto('/plexus/skills/office-hours')
      await page.getByRole('button', { name: 'Delete', exact: true }).click()
      await expect(page.getByRole('dialog', { name: 'Delete office-hours?' })).toBeVisible()
    },
  },
  {
    name: 'the library of knowledge with "New knowledge base"',
    open: async (page) => {
      await page.goto('/plexus/knowledge')
      await expect(page.getByRole('link', { name: 'New knowledge base', exact: true })).toBeVisible()
    },
  },
  {
    name: 'a knowledge base with Edit the description and Delete',
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await expect(page.getByRole('link', { name: 'Edit the description', exact: true })).toBeVisible()
      await expect(page.getByRole('button', { name: 'Delete', exact: true })).toBeVisible()
    },
  },
  {
    name: 'the form of a new knowledge base',
    open: async (page) => {
      await page.goto('/plexus/knowledge/new')
      await expect(page.getByRole('textbox', { name: 'Name', exact: true })).toBeVisible()
    },
  },
  {
    name: "the form of a base's description, with its note",
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office/edit')
      await expect(page.getByRole('note')).toBeVisible()
    },
  },
  {
    name: 'the question before a delete of a knowledge base',
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await page.getByRole('button', { name: 'Delete', exact: true }).click()
      await expect(page.getByRole('dialog', { name: 'Delete harbour-office?' })).toBeVisible()
    },
  },
  {
    name: 'a knowledge base with Add a document, Upload files and the four controls of each row',
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await expect(page.getByRole('link', { name: 'Add a document', exact: true })).toBeVisible()
      await expect(page.getByRole('button', { name: 'Upload files', exact: true })).toBeVisible()
      for (const control of ['Move up', 'Move down', 'Edit', 'Delete']) {
        await expect(page.getByRole('region', { name: 'Documents', exact: true }).getByRole(control === 'Edit' ? 'link' : 'button', { name: `${control} Opening hours.md`, exact: true })).toBeVisible()
      }
    },
  },
  {
    name: "the upload's dialog before a choice",
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await page.getByRole('button', { name: 'Upload files', exact: true }).click()
      await expect(page.getByRole('dialog', { name: 'Upload files to harbour-office', exact: true })).toBeVisible()
    },
  },
  {
    name: "the upload's dialog with four files, two of them refused",
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await page.getByRole('button', { name: 'Upload files', exact: true }).click()
      const text = (content: string) => Buffer.from(content, 'utf8')
      await page.locator('input[type="file"]').setInputFiles([
        { name: 'Parking.md', mimeType: 'text/markdown', buffer: text('Free.') },
        { name: 'Fees 2027.txt', mimeType: 'text/plain', buffer: text('Fees.') },
        { name: 'Contact.txt', mimeType: 'text/plain', buffer: text('Again.') },
        { name: 'Floor plan.pdf', mimeType: 'application/pdf', buffer: text('%PDF') },
      ])
      await expect(page.getByRole('dialog', { name: 'Upload files to harbour-office', exact: true }).getByRole('alert')).toBeVisible()
    },
  },
  {
    name: "the question before a document's delete",
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await page.getByRole('button', { name: 'Delete Opening hours.md', exact: true }).click()
      await expect(page.getByRole('dialog', { name: 'Delete Opening hours.md?', exact: true })).toBeVisible()
    },
  },
  {
    name: 'the form of a new document, with its note',
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office/documents/new')
      await page.getByRole('textbox', { name: 'Name', exact: true }).fill('Parking.md')
      await page.getByRole('textbox', { name: 'Text', exact: true }).fill('One\nTwo\nThree\nFour')
      await expect(page.getByRole('note').locator('pre')).toBeVisible()
    },
  },
  {
    name: 'the form of a document being edited',
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await page.getByRole('link', { name: 'Edit Opening hours.md', exact: true }).click()
      await expect(page.getByRole('textbox', { name: 'Text', exact: true })).toHaveValue(/Opening hours/)
    },
  },
  {
    name: "a document's text opened wide",
    open: async (page) => {
      await page.goto('/plexus/knowledge/harbour-office')
      await page.getByRole('link', { name: 'Edit Opening hours.md', exact: true }).click()
      await page.getByRole('button', { name: 'Open wide, Text', exact: true }).click()
      await expect(page.getByRole('dialog', { name: 'Text', exact: true })).toBeVisible()
    },
  },
]

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

// 1920 px is not run: it is 2560 px for every page here. The frame stops growing at 1760 px (`--container-frame` in
// styles.css), so a page that is not the canvas is one box from 1760 px up, and the canvas's panel stops at 440 px from 1692 px
// (`clamp(340px,26vw,440px)` in Canvas.vue), the bar's rules (`@5xl`, 1024 px of bar) being passed at both.
const SIDEWAYS_WIDTHS = [375, 768, 1280, 2560]
// A page marked `plain` has no rule of its own above 768 px, and is the same box at 1280 as at 768 (the flows' cards, one to a
// row below 1460 px of frame) or at 2560 (the lists and pages of the library, held to 1120 px), so 1280 is not run for it.
const WIDTHS_OF_A_PAGE_WITHOUT_A_RULE = [375, 768, 2560]

for (const width of SIDEWAYS_WIDTHS) {
  test.describe(`${width} px wide`, () => {
    test.use({ viewport: { width, height: 900 } })

    for (const shown of PAGES.filter((one) => one.plain !== true || WIDTHS_OF_A_PAGE_WITHOUT_A_RULE.includes(width))) {
      test(`${shown.name} does not scroll sideways`, async ({ page }) => {
        await shown.open(page)
        expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      })
    }

    // The pages above are read as one who may only view; the agent's form is drawn for one who may change.
    test.describe('for one who may change', () => {
      test.use({ extraHTTPHeaders: {} })

      test("the canvas of a version that holds skills, with the agent's form open, does not scroll sideways", async ({ page }) => {
        await openAgent(page)
        const skills = page.getByRole('complementary').getByRole('group', { name: 'Skills', exact: true })
        await expect(skills).toBeVisible()
        await skills.scrollIntoViewIfNeeded()
        expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      })

      // Fails without: the panel of the approval's form kept to its column beside the list of types.
      test("the canvas of a flow that waits, with the approval's form open, does not scroll sideways", async ({ page }) => {
        await openApproval(page)
        await expect(page.getByRole('complementary').getByLabel('Question', { exact: true })).toBeVisible()
        expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      })

      // Fails without: the part of the case's form that says what the person answers, drawn inside the page's width.
      test('the case of a flow that waits does not scroll sideways', async ({ page }) => {
        await page.goto('/plexus/flows/reviewed/cases/published-at-the-second-draft')
        await expect(page.getByRole('heading', { name: 'What the person answers', exact: true })).toBeVisible()
        expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      })

      // Writing the library: its ways in, the form and the question before a delete, opened and left as they are. Its pages are all `plain`.
      for (const writing of WIDTHS_OF_A_PAGE_WITHOUT_A_RULE.includes(width) ? WRITING : []) {
        test(`${writing.name} does not scroll sideways`, async ({ page }) => {
          await writing.open(page)
          expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
        })
      }
    })
  })
}

test.describe('on a wide screen, 1920 by 1080', () => {
  test.use({ viewport: { width: 1920, height: 1080 } })

  test('Flows uses the width: its cards span more than 1500 px, two to a row', async ({ page }) => {
    await opened('Flows')(page)
    expect((await box(cardGrid(page))).width).toBeGreaterThan(1500)
    // The seed has eight flows (and the tests make more): two share the first row, each wider than the 720 px a card needs.
    const card = await box(firstCard(page))
    const second = await box(page.getByRole('article').nth(1))
    expect(card.width).toBeGreaterThan(720)
    expect(second.y).toBe(card.y)
    expect(second.x).toBeGreaterThan(card.x + card.width)
  })

  test('the canvas fills the window, with the node\'s panel docked at its right, and choosing a node shows it in the panel, the page not scrolling', async ({ page }) => {
    await opened('the canvas')(page)

    await test.step('the canvas fills the window, with the node\'s panel docked at its right, and the page does not scroll', async () => {
      const drawing = await box(drawingOf(page))
      expect(drawing.width).toBeGreaterThan(1300)
      expect(drawing.height).toBeGreaterThan(700)
      expect((await overflow(page)).down).toBeLessThanOrEqual(0)

      const panel = await box(panelOf(page))
      expect(panel.x).toBeGreaterThanOrEqual(drawing.x + drawing.width)
      expect(panel.x + panel.width).toBeLessThanOrEqual(1920)
      expect(panel.y).toBeGreaterThanOrEqual(0)
      expect(panel.y + panel.height).toBeLessThanOrEqual(1080)
    })

    await test.step('choosing a node on the drawing shows it in the panel without the page scrolling', async () => {
      await page.locator('.vue-flow__node[data-id="decide"]').click()
      const listbox = page.getByRole('listbox', { name: 'The drawing' })
      await expect(listbox).toBeFocused()
      await expect(listbox).toHaveAttribute('aria-activedescendant', (await page.locator('.vue-flow__node[data-id="decide"]').getAttribute('id'))!)
      await expect(panelOf(page).getByRole('heading', { name: 'decide', level: 2 })).toBeInViewport()
      expect(await page.evaluate(() => window.scrollY)).toBe(0)
      expect((await overflow(page)).down).toBeLessThanOrEqual(0)
    })
  })
})

test.describe('on a very wide screen, 2560 by 1300', () => {
  test.use({ viewport: { width: 2560, height: 1300 } })

  test('the frame of Flows stops at 1760 px and stands in the middle', async ({ page }) => {
    await opened('Flows')(page)
    const main = await box(page.locator('main'))
    expect(main.width).toBeLessThanOrEqual(1760)
    expect(main.width).toBeGreaterThan(1700)
    expect(Math.abs(main.x - (2560 - (main.x + main.width)))).toBeLessThanOrEqual(1)
    // The cards stay inside the frame.
    const grid = await box(cardGrid(page))
    expect(grid.width).toBeLessThanOrEqual(1760)
    expect(grid.x).toBeGreaterThanOrEqual(main.x)
    expect(grid.x + grid.width).toBeLessThanOrEqual(main.x + main.width)
  })

  test('the canvas takes the full width', async ({ page }) => {
    await opened('the canvas')(page)
    expect((await box(page.locator('main'))).width).toBe(2560)
    const drawing = await box(drawingOf(page))
    const panel = await box(panelOf(page))
    // No gutter: the drawing starts at the window's left edge and the panel ends at its right one.
    expect(Math.abs(drawing.x)).toBeLessThanOrEqual(1)
    expect(Math.abs(panel.x + panel.width - 2560)).toBeLessThanOrEqual(1)
  })
})

// 1920 px is not run: it is the same box as 2560 px (the frame stops at 1760 px, the cards at 1120 px).
for (const width of [2560]) {
  test.describe(`the library of skills at ${width} px`, () => {
    test.use({ viewport: { width, height: 1000 } })

    test('stands one card a row, each as high as it needs, with its three terms in a row and a path on two lines at most', async ({ page }) => {
      await opened('Skills')(page)
      const cards = page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { level: 2 }) })
      const boxes = await Promise.all((await cards.all()).map((card) => box(card)))
      expect(boxes.length).toBe(4)
      for (const one of boxes) {
        expect(one.x).toBe(boxes[0]!.x)
        expect(one.width).toBe(boxes[0]!.width)
      }

      // The file's card: three terms side by side, and its path on one or two lines.
      const file = cards.first()
      const terms = await Promise.all((await file.locator('dt').all()).map((term) => box(term)))
      expect(terms.map((term) => term.y)).toEqual([terms[0]!.y, terms[0]!.y, terms[0]!.y])
      const path = await box(file.locator('dt', { hasText: 'Read from' }).locator('xpath=following-sibling::dd[1]'))
      expect(path.height).toBeLessThanOrEqual(2 * 20 + 1)

      // A short card is as high as its own content: the hidden row has no third term and is not stretched.
      const hidden = cards.nth(1)
      const inner = await hidden.evaluate((card) => [...card.children].reduce((sum, child) => sum + child.getBoundingClientRect().height, 0))
      expect(Math.abs((await box(hidden)).height - inner)).toBeLessThanOrEqual(3)
    })

    test("its cards keep to the mockups' measure, at most 1120 px, from the heading's left edge", async ({ page }) => {
      await opened('Skills')(page)
      const heading = await box(page.getByRole('heading', { name: 'Skills', level: 1 }))
      const cards = page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { level: 2 }) })
      for (const card of await cards.all()) {
        const one = await box(card)
        expect(one.width).toBeLessThanOrEqual(1120)
        expect(Math.abs(one.x - heading.x)).toBeLessThanOrEqual(1)
      }
    })

    test.describe('for one who may change', () => {
      test.use({ extraHTTPHeaders: {} })

      test("the form keeps to S3's measure, at most 880 px, from its heading's left edge", async ({ page }) => {
        for (const address of ['/plexus/skills/new', '/plexus/skills/office-hours/edit']) {
          await page.goto(address)
          await expect(page.getByRole('note')).toBeVisible()
          const heading = await box(page.getByRole('heading', { level: 1 }))
          const parts = await Promise.all(
            [page.locator('main form > div').first(), page.getByRole('note'), page.getByRole('button', { name: 'Save the skill' })].map((part) => box(part)),
          )
          expect(Math.abs(Math.min(...parts.map((one) => one.x)) - heading.x)).toBeLessThanOrEqual(1)
          for (const part of parts) {
            expect(part.x + part.width - heading.x).toBeLessThanOrEqual(880)
          }
          expect(parts[0]!.width).toBeGreaterThan(860)
        }
      })

      test('"New skill" and a skill\'s Delete stand at the head\'s right, within the 1120 px measure', async ({ page }) => {
        await page.goto('/plexus/skills')
        const heading = await box(page.getByRole('heading', { name: 'Skills', level: 1 }))
        const way = await box(page.getByRole('link', { name: 'New skill', exact: true }))
        expect(way.x + way.width - heading.x).toBeLessThanOrEqual(1120)
        expect(way.x + way.width - heading.x).toBeGreaterThan(1100)
        expect(way.y).toBeLessThan(heading.y + heading.height)

        await page.goto('/plexus/skills/office-hours')
        const name = await box(page.getByRole('heading', { name: 'office-hours', level: 1 }))
        const remove = await box(page.getByRole('button', { name: 'Delete', exact: true }))
        expect(remove.x + remove.width - name.x).toBeLessThanOrEqual(1120)
        expect(remove.x + remove.width - name.x).toBeGreaterThan(1100)
      })
    })

    test("a skill's parts keep to the same measure, from its heading's left edge", async ({ page }) => {
      await opened('a skill')(page)
      const heading = await box(page.getByRole('heading', { name: 'draft-message', level: 1 }))
      const parts = await Promise.all(
        ['Instructions', 'Tools it brings', 'Versions that hold it'].map((name) => box(page.getByRole('region', { name, exact: true }))),
      )
      expect(Math.abs(Math.min(...parts.map((part) => part.x)) - heading.x)).toBeLessThanOrEqual(1)
      expect(Math.max(...parts.map((part) => part.x + part.width)) - heading.x).toBeLessThanOrEqual(1120)
    })
  })
}

// 1920 px is not run: it is the same box as 2560 px (the frame stops at 1760 px, the cards at 1120 px).
for (const width of [2560]) {
  test.describe(`the library of knowledge and a base at ${width} px`, () => {
    test.use({ viewport: { width, height: 1000 } })

    test("the library's cards stand one a row, each as high as it needs, and keep to 1120 px from the heading's left edge", async ({ page }) => {
      await opened('Knowledge')(page)
      const heading = await box(page.getByRole('heading', { name: 'Knowledge', level: 1 }))
      const cards = page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { level: 2 }) })
      expect(await cards.count()).toBe(6)
      for (const card of await cards.all()) {
        const one = await box(card)
        expect(one.width).toBeLessThanOrEqual(1120)
        expect(Math.abs(one.x - heading.x)).toBeLessThanOrEqual(1)
      }

      // A card with no third term is as high as its own content: the empty base is not stretched to the others.
      const empty = cards.filter({ has: page.getByRole('heading', { name: 'returns', level: 2 }) })
      const inner = await empty.evaluate((card) => [...card.children].reduce((sum, child) => sum + child.getBoundingClientRect().height, 0))
      expect(Math.abs((await box(empty)).height - inner)).toBeLessThanOrEqual(3)
    })

    test("a base's two sections keep to the same measure, from its heading's left edge", async ({ page }) => {
      await opened('a knowledge base')(page)
      const heading = await box(page.getByRole('heading', { name: 'harbour-office', level: 1 }))
      const parts = await Promise.all(['Documents', 'Versions that hold it'].map((name) => box(page.getByRole('region', { name, exact: true }))))
      expect(Math.abs(Math.min(...parts.map((part) => part.x)) - heading.x)).toBeLessThanOrEqual(1)
      expect(Math.max(...parts.map((part) => part.x + part.width)) - heading.x).toBeLessThanOrEqual(1120)
    })

    test.describe('for one who may change', () => {
      test.use({ extraHTTPHeaders: {} })

      test("the form keeps to 880 px from its heading's left edge", async ({ page }) => {
        for (const address of ['/plexus/knowledge/new', '/plexus/knowledge/harbour-office/edit']) {
          await page.goto(address)
          await expect(page.getByRole('note')).toBeVisible()
          const heading = await box(page.getByRole('heading', { level: 1 }))
          const parts = await Promise.all([page.locator('main form > div').first(), page.getByRole('note'), page.getByRole('button', { name: 'Save the knowledge base' })].map((part) => box(part)))
          expect(Math.abs(Math.min(...parts.map((one) => one.x)) - heading.x)).toBeLessThanOrEqual(1)
          for (const part of parts) {
            expect(part.x + part.width - heading.x).toBeLessThanOrEqual(880)
          }
          expect(parts[0]!.width).toBeGreaterThan(860)
        }
      })

      test("a document's form keeps to 880 px from its heading's left edge, and a row's Edit and Add a document to the base's 1120", async ({ page }) => {
        await page.goto('/plexus/knowledge/harbour-office/documents/new')
        await expect(page.getByRole('note')).toBeVisible()
        const heading = await box(page.getByRole('heading', { level: 1 }))
        const parts = await Promise.all([page.locator('main form > div').first(), page.getByRole('note'), page.getByRole('button', { name: 'Save the document' })].map((part) => box(part)))
        expect(Math.abs(Math.min(...parts.map((one) => one.x)) - heading.x)).toBeLessThanOrEqual(1)
        for (const part of parts) {
          expect(part.x + part.width - heading.x).toBeLessThanOrEqual(880)
        }
        expect(parts[0]!.width).toBeGreaterThan(860)

        await page.goto('/plexus/knowledge/harbour-office')
        const name = await box(page.getByRole('heading', { name: 'harbour-office', level: 1 }))
        for (const control of [
          page.getByRole('link', { name: 'Add a document', exact: true }),
          page.getByRole('button', { name: 'Upload files', exact: true }),
          page.getByRole('link', { name: 'Edit Opening hours.md', exact: true }),
          page.getByRole('button', { name: 'Delete Opening hours.md', exact: true }),
          page.getByRole('button', { name: 'Move down Contact.txt', exact: true }),
        ]) {
          const one = await box(control)
          expect(one.x + one.width - name.x).toBeLessThanOrEqual(1120)
        }
        const upload = await box(page.getByRole('button', { name: 'Upload files', exact: true }))
        expect(upload.x + upload.width - name.x).toBeGreaterThan(1050)
      })

      test('"New knowledge base" and a base\'s two controls stand at the head\'s right, within the 1120 px measure', async ({ page }) => {
        await page.goto('/plexus/knowledge')
        const heading = await box(page.getByRole('heading', { name: 'Knowledge', level: 1 }))
        const way = await box(page.getByRole('link', { name: 'New knowledge base', exact: true }))
        expect(way.x + way.width - heading.x).toBeLessThanOrEqual(1120)
        expect(way.x + way.width - heading.x).toBeGreaterThan(1100)
        expect(way.y).toBeLessThan(heading.y + heading.height)

        await page.goto('/plexus/knowledge/harbour-office')
        const name = await box(page.getByRole('heading', { name: 'harbour-office', level: 1 }))
        const remove = await box(page.getByRole('button', { name: 'Delete', exact: true }))
        expect(remove.x + remove.width - name.x).toBeLessThanOrEqual(1120)
        expect(remove.x + remove.width - name.x).toBeGreaterThan(1100)
      })
    })
  })
}

test.describe('on a laptop, 1280 by 800', () => {
  test.use({ viewport: { width: 1280, height: 800 } })

  test('the canvas\'s drawing is at least 800 px wide and the page does not scroll', async ({ page }) => {
    await opened('the canvas')(page)
    expect((await box(drawingOf(page))).width).toBeGreaterThanOrEqual(800)
    expect((await overflow(page)).down).toBeLessThanOrEqual(0)
  })
})

test.describe('at 900 by 1000', () => {
  test.use({ viewport: { width: 900, height: 1000 } })

  test('the canvas\'s panel is under the drawing, which is 70% of the window high', async ({ page }) => {
    await opened('the canvas')(page)
    const drawing = await box(drawingOf(page))
    const panel = await box(panelOf(page))
    expect(panel.y).toBeGreaterThanOrEqual(drawing.y + drawing.height)
    expect(Math.abs(drawing.height - 700)).toBeLessThanOrEqual(2)
  })
})

test.describe('the way into the canvas', () => {
  test.use({ viewport: { width: 1280, height: 900 } })

  /** The background of the canvas's own primary button, "Open". */
  async function primaryBackground(page: Page): Promise<string> {
    await page.goto('/plexus/flows/decide/versions/1')
    const open = page.getByRole('button', { name: 'Open', exact: true })
    await expect(open).toBeVisible()
    const colour = await open.evaluate((element) => getComputedStyle(element).backgroundColor)
    expect(colour).not.toBe('rgba(0, 0, 0, 0)')

    return colour
  }

  test('a flow\'s card opens its latest version\'s canvas by a primary button, the first of its corner', async ({ page }) => {
    const primary = await primaryBackground(page)
    // The browser tests of other files make flows at the same time, so no count of the page is compared with a count of
    // the API: each seeded flow the API names has its card, and the card has one link if the flow has a version, else none.
    // `releasable` is left out: only activate.spec.ts reads it, and it activates a version while this runs.
    const seeded = ['decide', 'contact', 'sketch', 'revised', 'stored', 'editable', 'shapable']
    const read = (await (await page.request.get('/plexus/api/flows')).json()) as { flows: { slug: string; name: string; latest_version: { number: number } | null }[] }
    const flows = read.flows.filter((flow) => seeded.includes(flow.slug))
    expect(flows.map((flow) => flow.slug).sort()).toEqual([...seeded].sort())

    await page.goto('/plexus/flows')
    await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()

    for (const flow of flows) {
      const own = page.getByRole('article').filter({ has: page.getByRole('heading', { name: flow.name, level: 2, exact: true }) })
      await expect(own).toHaveCount(1)
      await expect(own.getByRole('link', { name: 'Open the canvas' })).toHaveCount(flow.latest_version === null ? 0 : 1)
    }

    const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
    const link = card.getByRole('link', { name: 'Open the canvas' })
    await expect(link).toHaveCount(1)
    expect(await link.evaluate((element) => [...element.parentElement!.children].map((child) => child.textContent!.trim()))).toEqual([
      'Open the canvas',
      'Versions',
      'Runs',
    ])
    expect(await link.evaluate((element) => getComputedStyle(element).backgroundColor)).toBe(primary)

    const latest = flows.find((flow) => flow.slug === 'decide')!.latest_version!.number
    await link.click()
    await expect(page).toHaveURL(new RegExp(`/plexus/flows/decide/versions/${latest}$`))
    await expect(page.getByRole('heading', { name: `Decide, then act, version ${latest}`, level: 1 })).toBeVisible()
  })

  test('a version\'s card opens its canvas by a primary button, beside the button of its graph', async ({ page }) => {
    const primary = await primaryBackground(page)

    await page.goto('/plexus/flows/sketch/versions')
    const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Version 1', level: 2 }) })
    const link = card.getByRole('link', { name: 'Open the canvas' })
    await expect(link).toHaveCount(1)
    expect(await link.evaluate((element) => getComputedStyle(element).backgroundColor)).toBe(primary)
    const toggle = card.getByRole('button', { name: 'Show its graph' })
    expect(await link.evaluate((element, other) => element.parentElement === other!.parentElement, await toggle.elementHandle())).toBe(true)
    expect(await toggle.evaluate((element) => getComputedStyle(element).backgroundColor)).not.toBe(primary)

    await link.click()
    await expect(page).toHaveURL(/\/plexus\/flows\/sketch\/versions\/1$/)
    await expect(page.getByRole('heading', { name: 'Sketch, version 1', level: 1 })).toBeVisible()
  })
})

/**
 * The element can be scrolled into the viewport as a reader does, and then lies whole inside the viewport and every
 * ancestor that would clip it. Only what a reader can scroll is scrolled (overflow auto or scroll, then the document):
 * `scrollIntoView` would also scroll a hidden-overflow box.
 */
async function reachable(locator: Locator): Promise<void> {
  await expect(locator).toBeAttached()
  await locator.evaluate((element) => {
    for (let at = element.parentElement; at !== null && at !== document.body && at !== document.documentElement; at = at.parentElement) {
      const overflowY = getComputedStyle(at).overflowY

      if (overflowY !== 'auto' && overflowY !== 'scroll') {
        continue
      }

      const own = element.getBoundingClientRect()
      const edge = at.getBoundingClientRect()

      if (own.bottom > edge.bottom) {
        at.scrollTop += own.bottom - edge.bottom + 8
      } else if (own.top < edge.top) {
        at.scrollTop -= edge.top - own.top + 8
      }
    }

    const own = element.getBoundingClientRect()

    if (own.bottom > window.innerHeight) {
      window.scrollBy(0, own.bottom - window.innerHeight + 8)
    } else if (own.top < 0) {
      window.scrollBy(0, own.top - 8)
    }
  })
  await expect(locator).toBeInViewport({ ratio: 1 })
  const clipped = await locator.evaluate((element) => {
    const own = element.getBoundingClientRect()
    const found: string[] = []

    for (let at = element.parentElement; at !== null && at !== document.documentElement; at = at.parentElement) {
      const style = getComputedStyle(at)

      if (style.overflowX === 'visible' && style.overflowY === 'visible') {
        continue
      }

      const edge = at.getBoundingClientRect()
      const name = `${at.tagName}.${at.className}`

      if (own.top < edge.top - 0.5 || own.bottom > edge.bottom + 0.5 || own.left < edge.left - 0.5 || own.right > edge.right + 0.5) {
        found.push(`${name} clips ${Math.round(own.top)}..${Math.round(own.bottom)} to ${Math.round(edge.top)}..${Math.round(edge.bottom)}`)
      }

      if ((style.overflowY === 'hidden' || style.overflowX === 'hidden' || style.overflowY === 'clip') && (at.scrollTop !== 0 || at.scrollLeft !== 0)) {
        found.push(`${name} is scrolled, which a reader cannot do`)
      }
    }

    return found
  })
  expect(clipped).toEqual([])
}

/** The drawing's controls and the line under it: the toolbar's first button, and the sentence that counts the graph. */
async function controlsReachable(page: Page): Promise<void> {
  await reachable(page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Zoom out' }))
  await reachable(page.getByRole('region', { name: 'The graph' }).getByText(/^(The graph is valid|Shown as stored)/))
}

test.describe('in a short window, 1024 by 560', () => {
  test.use({ viewport: { width: 1024, height: 560 } })

  test('the canvas scrolls to its toolbar and its status line, and clips neither', async ({ page }) => {
    await opened('the canvas')(page)
    await expect(page.locator('.vue-flow__node[data-id="decide"]')).toBeVisible()
    await controlsReachable(page)
  })

  test('so does a version this application cannot run, with its problems opened', async ({ page }) => {
    await page.goto('/plexus/flows/stored/versions/1')
    await expect(cards(page)).toHaveCount(2)
    await page.getByText(/^\d+ problems?$/).click()
    await expect(page.getByText('reply: unknown type "host.reply"')).toBeVisible()
    await controlsReachable(page)
  })
})

test.describe('on a laptop\'s browser, 1366 by 650', () => {
  test.use({ viewport: { width: 1366, height: 650 } })

  test('a version this application cannot run, its problems opened, still reaches the toolbar and the status line', async ({ page }) => {
    await page.goto('/plexus/flows/stored/versions/1')
    await expect(cards(page)).toHaveCount(2)
    await page.getByText(/^\d+ problems?$/).click()
    await expect(page.getByText('reply: unknown type "host.reply"')).toBeVisible()
    await controlsReachable(page)
  })
})

const COMPARING = ['a flow\'s Versions, comparing two', 'a flow\'s Versions, comparing two that differ in every way']

for (const width of [1280, 1920]) {
  test.describe(`the versions' page at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    for (const name of COMPARING) {
      test(`${name}: shows what changed to the right of the list, the wider of the two, inside the window's width`, async ({ page }) => {
        await opened(name)(page)
        const list = await box(versionList(page))
        const panel = await box(whatChanged(page))
        expect(panel.x).toBeGreaterThanOrEqual(list.x + list.width)
        expect(panel.x + panel.width).toBeLessThanOrEqual(width)
        expect(panel.width).toBeGreaterThan(list.width)
        expect(Math.abs(panel.y - list.y)).toBeLessThanOrEqual(1)
      })
    }
  })
}

for (const width of [768, 375]) {
  test.describe(`the versions' page at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    for (const name of COMPARING) {
      test(`${name}: shows what changed under the list`, async ({ page }) => {
        await opened(name)(page)
        const list = await box(versionList(page))
        const panel = await box(whatChanged(page))
        expect(panel.y).toBeGreaterThanOrEqual(list.y + list.height)
        expect(panel.x + panel.width).toBeLessThanOrEqual(width)
      })
    }
  })
}

for (const width of [375, 1280]) {
  test.describe(`comparing in place at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('"Compare" keeps the page where it is and focus on itself, and the form\'s status line says the result', async ({ page }) => {
      await opened('a flow\'s Versions, comparing two')(page)
      const panel = whatChanged(page)
      await panel.getByRole('combobox', { name: 'From', exact: true }).selectOption('2')
      await panel.getByRole('combobox', { name: 'To', exact: true }).selectOption('1')
      const compare = panel.getByRole('button', { name: 'Compare' })
      await compare.scrollIntoViewIfNeeded()
      const before = await page.evaluate(() => window.scrollY)
      await compare.click()
      await expect(page).toHaveURL(/\?from=2&to=1$/)
      await expect(panel.getByRole('status').first()).toHaveText(/^2 nodes removed/)
      await expect(compare).toBeFocused()
      expect(await page.evaluate(() => window.scrollY)).toBe(before)
    })
  })
}

const DECIDE = ['start', 'decide', 'route', 'declined', 'answered']
const hundred = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: '100%, zoom to 100%' })

/** Whether the card lies whole inside the drawing, as a reader sees it. */
async function inDrawing(page: Page, id: string): Promise<boolean> {
  const drawing = await box(drawingOf(page))
  const card = await box(page.locator(`.vue-flow__node[data-id="${id}"]`))

  return card.x >= drawing.x && card.y >= drawing.y && card.x + card.width <= drawing.x + drawing.width && card.y + card.height <= drawing.y + drawing.height
}

// The form of a node, for one who may change (every other test of this file is a viewer's): the agent of `editable`
// with its instructions emptied, so that the changed line, the problem, the reason and both buttons are all shown.
// Nothing is saved: editing.spec.ts owns what is.
// 1920 px is not run: it is 2560 px (the panel is 440 px from 1692 px and the bar of one who may edit passes `@5xl` of 1024 px of bar at both).
for (const width of [375, 768, 1280, 2560]) {
  test.describe(`the form of an edited node at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    test('does not scroll sideways, and every control lies inside the panel', async ({ page }) => {
      await page.goto('/plexus/flows/editable/versions/1')
      // A narrow window opens the graph as a list, a wide one as a drawing.
      const list = page.getByRole('button', { name: 'answer Agent' })
      const card = page.locator('.vue-flow__node[data-id="answer"]')
      await expect(list.or(card)).toBeVisible()
      await ((await list.isVisible()) ? list : card).click()
      const field = panelOf(page).getByLabel('Instructions', { exact: true })
      await expect(field).toBeVisible()

      await field.fill('')
      await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
      await expect(panelOf(page).getByText(/^Instructions is “/)).toBeVisible()
      await expect(page.getByRole('button', { name: 'Discard edits' })).toBeVisible()
      // Whatever the number: editing.spec.ts saves a version of this flow while this file runs.
      await expect(page.getByRole('button', { name: /^Save as version \d+$/ })).toBeVisible()

      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      const panel = await box(panelOf(page))
      const controls = panelOf(page).locator('textarea, input, select, [contenteditable="true"]')
      expect(await controls.count()).toBeGreaterThan(5)
      for (const control of await controls.all()) {
        const at = await box(control)
        expect(at.x, 'a control starts inside the panel').toBeGreaterThanOrEqual(panel.x - 0.5)
        expect(at.x + at.width, 'a control ends inside the panel').toBeLessThanOrEqual(panel.x + panel.width + 0.5)
      }

      if (width === 375) {
        // The buttons wrap under the picker: the breadcrumb and the picker leave them no room beside.
        const open = await box(page.getByRole('button', { name: 'Open', exact: true }))
        const save = await box(page.getByRole('button', { name: /^Save as version \d+$/ }))
        const discard = await box(page.getByRole('button', { name: 'Discard edits' }))
        expect(save.y).toBeGreaterThanOrEqual(open.y + open.height - 1)
        expect(discard.y).toBeGreaterThanOrEqual(open.y + open.height - 1)
        expect(save.x + save.width).toBeLessThanOrEqual(375)
      }
    })
  })
}

const MODEL = 'claude-opus-5-5'
const OPUS = { model: MODEL, provider: 'anthropic', path: ['output_config', 'effort'], values: ['low', 'medium', 'high'] }

/** The registry with one effort entry, and its model among those a node may choose, whatever the brought file holds. */
async function withEfforts(page: Page): Promise<void> {
  await page.route('**/plexus/api/registry', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { models: string[]; model_efforts: unknown[] }
    body.models = body.models.includes(MODEL) ? body.models : [...body.models, MODEL]
    body.model_efforts = [OPUS]
    await route.fulfill({ response, json: body })
  })
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

// The note's row and the node form's new lines, for one who may edit; nothing is saved.
// 1920 px is not run: it is 2560 px (the panel is 440 px from 1692 px; the editor's drawing and bar are 1248 and 1888 px wide, over `@5xl` of 1024 px and over 640 px). 1280 px is run: the editor's drawing sits beside the types column (232 px) and the panel (340 px), 452 px wide at 1024 and 708 px at 1280, and the minimap and the view toolbar change at 640 px of drawing (styles.css:247, GraphCanvas.vue:1287).
for (const width of [375, 768, 1024, 1280, 2560]) {
  test.describe(`the note's row and the node form's new lines at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    test('M3 and M4: "Add a note", then its row, inside the window, under axe, nothing scrolling sideways', async ({ page }) => {
      // Fails without: `basis-full` and `min-w-0` on the note's row in Canvas.vue, taken out together (seen red at 2560 px, where the row would stand beside the buttons; a pin at the other widths, where it wraps under them by itself).
      await withEfforts(page)
      await page.goto('/plexus/flows/editable/versions/1')
      const list = page.getByRole('button', { name: 'answer Agent' })
      const card = page.locator('.vue-flow__node[data-id="answer"]')
      await expect(list.or(card)).toBeVisible()
      // By its left edge: at 1024 px the drawing is narrower than the card and the panel covers the card's middle.
      await ((await list.isVisible()) ? list.click() : card.click({ position: { x: 20, y: 40 } }))
      await panelOf(page).getByLabel('Instructions', { exact: true }).fill('Answer in one line.')

      const add = page.getByRole('button', { name: 'Add a note', exact: true })
      await expect(add).toBeVisible()
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      await scan(page)

      await add.click()
      const note = page.getByLabel(/^Note for version \d+$/)
      await expect(note).toBeFocused()
      const at = await box(note)
      const save = await box(page.getByRole('button', { name: /^Save as version \d+$/ }))
      expect(at.x).toBeGreaterThanOrEqual(0)
      expect(at.x + at.width).toBeLessThanOrEqual(width)
      expect(at.y, 'the row stands under the bar\'s buttons').toBeGreaterThanOrEqual(save.y + save.height - 1)
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      await scan(page)
    })

    test('M5: Effort under Model, the refusal in Other settings, a trigger\'s sentence and the Rename reason shown, under axe', async ({ page }) => {
      // Fails without: the EffortField under Model in NodeForm.vue (seen red at every width). A pin: `[overflow-wrap:anywhere]` on Effort's help and the refusal, taken out, left it green at every width (the paths break at their separators).
      await withEfforts(page)
      await page.goto('/plexus/flows/editable/versions/1')
      const list = page.getByRole('button', { name: 'answer Agent' })
      const card = page.locator('.vue-flow__node[data-id="answer"]')
      await expect(list.or(card)).toBeVisible()
      await ((await list.isVisible()) ? list.click() : card.click({ position: { x: 20, y: 40 } }))
      await panelOf(page).getByLabel('Model', { exact: true }).fill(MODEL)
      await panelOf(page).getByLabel('Effort', { exact: true }).selectOption('high')
      await panelOf(page).getByLabel('Other settings', { exact: true }).fill('{"options":{"output_config":{"effort":"low"}}}')
      await expect(panelOf(page).getByText('options › output_config › effort has a field of its own above.', { exact: true })).toBeVisible()

      const panel = await box(panelOf(page))
      for (const control of await panelOf(page).locator('textarea, input, select, [contenteditable="true"]').all()) {
        const at = await box(control)
        expect(at.x + at.width, 'a control ends inside the panel').toBeLessThanOrEqual(panel.x + panel.width + 0.5)
      }
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      await scan(page)

      const startRow = page.getByRole('button', { name: 'start Chat trigger' })
      await ((await startRow.isVisible()) ? startRow.click() : page.locator('.vue-flow__node[data-id="start"]').click({ position: { x: 20, y: 40 } }))
      await expect(panelOf(page).getByLabel('Input', { exact: true })).toBeVisible()
      await expect(panelOf(page).getByText('A trigger has no settings.', { exact: true })).toHaveCount(0)
      // The button says it is disabled (aria-disabled) yet is pressed all the same, as a hand would.
      await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click({ force: true })
      await expect(panelOf(page).getByText('The id is the same: type another to rename.', { exact: true })).toBeVisible()
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      await scan(page)
    })
  })
}

// A knowledge base whose stored name breaks the rule, put first among the library's bases by a route: its card, the
// dialog
// that renames it and the question that deletes it, and the row of four controls of a document, for one who may edit; nothing
// is saved.
const BROKEN_BASE = {
  id: 990001,
  name: 'Pricing & FAQ',
  description: null,
  documents: 2,
  bytes: 3072,
  author: 'ada@example.com',
  saved_at: '2026-12-03T11:05:00+00:00',
  openable: false,
  stamp: 1764324720,
  latest: 1764324730,
  held: { versions: 1, flows: 1, flow: 'Weekly summary', behind: 0 },
}

async function withBroken(page: Page): Promise<void> {
  await page.route('**/plexus/api/knowledge', async (route) => {
    if (route.request().method() !== 'GET') {
      return route.fallback()
    }
    const answer = await route.fetch()
    const body = (await answer.json()) as { bases: unknown[] }
    await route.fulfill({ response: answer, json: { ...body, bases: [BROKEN_BASE, ...body.bases] } })
  })
}

/** The card of the broken base, by the heading it has. */
const brokenCard = (page: Page) => page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'Pricing & FAQ', level: 2, exact: true }) })

// 1024, 1280 and 1920 px are not run: a knowledge base and its dialogs have no rule above 768 px (the dialogs are `min(100vw - 2rem, 480px)`, 480 px from 512 px up), and from 1760 px the frame is one box, so 1024 and 1280 px are 768 px and 1920 px is 2560 px.
for (const width of [375, 768, 2560]) {
  test.describe(`a base whose name breaks the rule, and a base's rows, at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    /** The element's box lies inside the window, and the page scrolls nothing sideways. */
    async function inside(page: Page, element: Locator): Promise<void> {
      const at = await box(element)
      expect(at.x).toBeGreaterThanOrEqual(0)
      expect(at.x + at.width).toBeLessThanOrEqual(width)
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
    }

    test('M6 (a): the card with its line, Rename and Delete, inside the window, under axe', async ({ page }) => {
      // Fails without: the Rename and Delete buttons of a card whose base is not openable, in Knowledge.vue. Its "Saved" term is held by the fixture's `saved_at` (with it null the term reads only the author: seen red at 375 px).
      await withBroken(page)
      await page.goto('/plexus/knowledge')
      const card = brokenCard(page)
      await expect(card.getByText('This name breaks the rule, so the base has no page.', { exact: true })).toBeVisible()
      // Its "Saved" term, drawn: the base has a saved time and an author.
      const saved = card.locator('dt', { hasText: 'Saved' }).locator('xpath=following-sibling::dd[1]')
      await expect(saved).toHaveText('3 Dec 2026, 11:05 UTC, by ada@example.com')
      await inside(page, saved)
      await expect(card.getByRole('button', { name: 'Rename Pricing & FAQ', exact: true })).toBeVisible()
      await expect(card.getByRole('button', { name: 'Delete Pricing & FAQ', exact: true })).toBeVisible()
      await inside(page, card)
      await inside(page, card.getByRole('button', { name: 'Rename Pricing & FAQ', exact: true }))
      await inside(page, card.getByRole('button', { name: 'Delete Pricing & FAQ', exact: true }))
      await scan(page)
    })

    test('M6 (b): the rename dialog with a name typed, inside the window, under axe', async ({ page }) => {
      // A pin: taking `w-[min(calc(100vw-2rem),480px)]` out of RenameKnowledge's dialog leaves it green at every width (a dialog with `m-auto` and `max-w-none` is as wide as its words, and no wider than the window). Tried by hand: `w-[600px]` in its place is seen red at 375 px only, where the box ends outside the window.
      await withBroken(page)
      await page.goto('/plexus/knowledge')
      await brokenCard(page).getByRole('button', { name: 'Rename Pricing & FAQ', exact: true }).click()
      const dialog = page.getByRole('dialog', { name: 'Rename Pricing & FAQ', exact: true })
      await expect(dialog).toBeVisible()
      await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill('pricing-faq')
      await inside(page, dialog)
      await scan(page)
    })

    test("M6 (b2): the rename dialog refused: a problem of the name under the field, then a fixed name with the alert and \"Read it again\", each inside the window, under axe", async ({ page }) => {
      // A pin: it draws the two refused states at the three widths and holds no line of the dialog's layout. Tried by hand: the first answer as a 500 in place of the 422 is seen red at 375 px (the field's problem is not said).
      await withBroken(page)
      let asked = 0
      await page.route('**/plexus/api/knowledge-rows/990001/name', (route) => {
        asked += 1

        return asked === 1
          ? route.fulfill({ status: 422, json: { message: 'The knowledge has problems.', problems: { name: ['name must be at most 64 characters'] } } })
          : route.fulfill({ status: 409, json: { message: 'A name that keeps the rule is fixed once the base is made: versions hold their copies under it.' } })
      })
      await page.goto('/plexus/knowledge')
      await brokenCard(page).getByRole('button', { name: 'Rename Pricing & FAQ', exact: true }).click()
      const dialog = page.getByRole('dialog', { name: 'Rename Pricing & FAQ', exact: true })
      const name = dialog.getByRole('textbox', { name: 'Name', exact: true })
      await name.fill('pricing-faq')
      await dialog.getByRole('button', { name: 'Rename the knowledge base', exact: true }).click()
      await expect(name).toHaveAccessibleDescription(/name must be at most 64 characters/)
      await expect(dialog.getByRole('alert')).toHaveCount(0)
      await inside(page, dialog)
      await scan(page)

      await dialog.getByRole('button', { name: 'Rename the knowledge base', exact: true }).click()
      await expect(dialog.getByRole('alert')).toHaveText('A name that keeps the rule is fixed once the base is made: versions hold their copies under it.')
      const again = dialog.getByRole('button', { name: 'Read it again', exact: true })
      await expect(again).toBeVisible()
      await inside(page, dialog)
      await inside(page, again)
      await scan(page)
    })

    test("M6 (c): the delete's question by the row's id, under axe", async ({ page }) => {
      // Fails without: `deleting?.open({ …, byId: true })` on the broken card's Delete in Knowledge.vue.
      await withBroken(page)
      await page.goto('/plexus/knowledge')
      const methods: string[] = []
      await page.route('**/plexus/api/knowledge-rows/990001', (route) => {
        methods.push(route.request().method())

        return route.fulfill({ json: { deleted: true } })
      })
      await brokenCard(page).getByRole('button', { name: 'Delete Pricing & FAQ', exact: true }).click()
      const dialog = page.getByRole('dialog', { name: 'Delete Pricing & FAQ?', exact: true })
      await expect(dialog).toBeVisible()
      await expect(dialog).toHaveAccessibleDescription('Its 2 documents are deleted with it. 1 version holds it and keeps its copy. This cannot be undone.')
      await inside(page, dialog)
      await scan(page)
      // The question is of the row's id: its Delete goes to the row's address, not to the name's, which no address can hold.
      await dialog.getByRole('button', { name: 'Delete the knowledge base', exact: true }).click()
      await expect.poll(() => methods).toEqual(['DELETE'])
    })

    test("the four controls of a document's row stand in one line, under axe", async ({ page }) => {
      // Fails without: `max-sm:px-2` on the four controls in KnowledgeBase.vue (seen red at 375 px only; green at the other widths, where `max-sm` does not apply), and `max-sm:px-4` on the row's `li` (taken out alone, seen red at 375 px only). `max-sm:basis-full` on the controls' wrapper is held by no test: taken out alone, this test stays green at every width.
      await page.goto('/plexus/knowledge/harbour-office')
      const row = page.getByRole('region', { name: 'Documents', exact: true }).getByRole('listitem').first()
      const ys = await Promise.all(
        ['Move up', 'Move down', 'Edit', 'Delete'].map(async (word) => (await box(row.getByRole(word === 'Edit' ? 'link' : 'button', { name: new RegExp(`^${word} `) }))).y),
      )
      expect(new Set(ys).size, 'the four controls share one line').toBe(1)
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      await scan(page)
    })
  })
}

// The panel's choices of where a port leads, with the sentence under them, for one who may change.
for (const width of [375, 2560]) {
  test.describe(`the choices of a node's ports at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    // Fails without: the hint under the rows of choices in NodePanel.vue (tried by hand).
    test('the sentence under them is seen whole and nothing scrolls sideways', async ({ page }) => {
      await page.goto('/plexus/flows/editable/versions/1')
      const list = page.getByRole('button', { name: /^route / })
      const card = page.locator('.vue-flow__node[data-id="route"]')
      await expect(list.or(card)).toBeVisible()

      if (await list.isVisible()) {
        await list.click()
      } else {
        await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
        await card.click()
      }

      const hint = panelOf(page).getByText('Choosing here connects a port without dragging.', { exact: true })
      await expect(panelOf(page).getByLabel('else leads to', { exact: true })).toBeVisible()
      await hint.scrollIntoViewIfNeeded()
      await expect(hint).toBeVisible()

      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      const panel = await box(panelOf(page))
      const at = await box(hint)
      expect(at.x).toBeGreaterThanOrEqual(panel.x - 0.5)
      expect(at.x + at.width).toBeLessThanOrEqual(panel.x + panel.width + 0.5)
      // Whole: its text is not cut by its own box.
      expect(await hint.evaluate((one) => one.scrollWidth <= one.clientWidth + 1)).toBe(true)
    })
  })
}

test.describe('how a canvas opens in a window its graph does not fit, 1100 by 500', () => {
  test.use({ viewport: { width: 1100, height: 500 } })

  test('at 100%, from the flow\'s start, with the cards as large as they are drawn', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(cards(page)).toHaveCount(5)
    await expect(hundred(page)).toBeVisible()
    expect(await inDrawing(page, 'start')).toBe(true)
    expect((await box(page.locator('.vue-flow__node[data-id="start"]'))).width).toBeCloseTo(240, 0)

    // The whole graph is one press away, and then smaller than it is drawn.
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    await expect(hundred(page)).toHaveCount(0)
    for (const id of DECIDE) {
      expect(await inDrawing(page, id), id).toBe(true)
    }
  })
})

test.describe('how a canvas opens in a window its graph fits, 2560 by 1300', () => {
  test.use({ viewport: { width: 2560, height: 1300 } })

  test('whole, at 100%', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(cards(page)).toHaveCount(5)
    await expect(hundred(page)).toBeVisible()
    for (const id of DECIDE) {
      expect(await inDrawing(page, id), id).toBe(true)
    }
  })
})

test.describe('a flow\'s name', () => {
  test.use({ viewport: { width: 1280, height: 900 } })

  test('leads to the canvas of its latest version, as "Open the canvas" does', async ({ page }) => {
    await page.goto('/plexus')
    const flow = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Sketch', level: 2 }) })
    await flow.getByRole('heading', { level: 2 }).getByRole('link').click()
    await expect(page).toHaveURL(/\/plexus\/flows\/sketch\/versions\/2$/)
    await expect(page.getByRole('heading', { name: 'Sketch, version 2', level: 1 })).toBeVisible()
  })
})

// A long text opened wide (editing.spec.ts owns what it edits): the dialog lies inside the window, the textarea has
// most of its height, and the page behind does not scroll sideways. Nothing is saved.
// 1280 px and 1920 px are not run: the dialog is `min(100vw - 2rem, 1100px)` (`.wide-editor` in styles.css), 1100 px from 1132 px up and as high as the window, so it is the same box at 1280, 1920 and 2560 px, and the page behind is read only for scrolling sideways.
for (const width of [375, 768, 2560]) {
  test.describe(`a long text opened wide at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    test('lies inside the window, and its textarea has most of its height', async ({ page }) => {
      await page.goto('/plexus/flows/editable/versions/1')
      const list = page.getByRole('button', { name: 'answer Agent' })
      const card = page.locator('.vue-flow__node[data-id="answer"]')
      await expect(list.or(card)).toBeVisible()
      await ((await list.isVisible()) ? list : card).click()
      await panelOf(page).getByRole('button', { name: 'Open Instructions wide', exact: true }).click()

      const wide = page.getByRole('dialog', { name: 'answer: Instructions', exact: true })
      await expect(wide).toBeVisible()
      const dialog = await box(wide)
      const area = await box(wide.getByRole('textbox', { name: 'answer: Instructions', exact: true }))

      expect(dialog.x).toBeGreaterThanOrEqual(0)
      expect(dialog.y).toBeGreaterThanOrEqual(0)
      expect(dialog.x + dialog.width).toBeLessThanOrEqual(width + 0.5)
      expect(dialog.y + dialog.height).toBeLessThanOrEqual(900 + 0.5)
      if (width <= 767) {
        expect(dialog.width).toBeCloseTo(width, 0)
        expect(dialog.height).toBeCloseTo(900, 0)
      } else {
        expect(dialog.width).toBeCloseTo(Math.min(width - 32, 1100), 0)
      }
      expect(area.height).toBeGreaterThanOrEqual(dialog.height * 0.6)
      expect(area.x).toBeGreaterThanOrEqual(dialog.x)
      expect(area.x + area.width).toBeLessThanOrEqual(dialog.x + dialog.width + 0.5)
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
    })
  })
}

// The canvas's frame: under the site's header one bar, and under it
// the columns, edge to edge and, from 1024 px, to the window's bottom, divided by lines: the list of node types (for
// one who may edit), the drawing with the graph's line under it, and the node's panel. Narrower, they stack, the list
// of types folded under "Add a node". One who may edit opens `editable` (nothing is edited or saved here); a viewer
// `decide`; one who may only arrange `editable`, whose nodes are all placed, so nothing is stored for it either.
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PEOPLE = [
  { who: 'one who may edit', headers: {}, path: '/plexus/flows/editable/versions/1', edits: true },
  { who: 'a viewer', headers: VIEWER, path: '/plexus/flows/decide/versions/1', edits: false },
  { who: 'an arranger', headers: ARRANGER, path: '/plexus/flows/editable/versions/1', edits: false },
] as const

const typesOf = (page: Page) => page.getByRole('region', { name: 'Node types' })
const foldOf = (page: Page) => page.getByRole('button', { name: 'Add a node', exact: true })
const graphColumn = (page: Page) => page.getByRole('region', { name: 'The graph' })

/** The canvas opened and drawn: a phone opens the list, and is switched to the drawing so that it can be measured. */
async function canvasOpened(page: Page, path: string): Promise<void> {
  await page.goto(path)
  await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
  const toDrawing = page.getByRole('button', { name: 'Show as a drawing' })
  await expect(toDrawing.or(page.locator('.vue-flow__node[data-id="start"]'))).toBeVisible()

  if (await toDrawing.isVisible()) {
    await toDrawing.click()
  }

  await expect(page.locator('.vue-flow__node[data-id="start"]')).toBeVisible()
}

// 1920 px is not run: it is 2560 px (the panel is 440 px from 1692 px, and every drawing is over 640 px and every bar over its `@5xl` or `@3xl`). 1280 px is run for one who may edit only: beside the types column (232 px) and the panel (340 px) their drawing is 452 px at 1024 and 708 px at 1280 (the minimap and the view toolbar change at 640 px, styles.css:247), so 1280 is neither 1024 nor 2560. An arranger and a viewer have no types column, their drawing is the window less the panel (684, 940 and 2120 px at 1024, 1280 and 2560, all over 640 px), and the arranger's bar passes `@3xl` of 768 px at 940 and 2120 but not at 684, so their 1280 is 2560 and is not run.
for (const width of [375, 768, 1024, 1280, 2560]) {
  for (const person of PEOPLE.filter((one) => width !== 1280 || one.edits)) {
    test.describe(`the canvas's frame at ${width} px, for ${person.who}`, () => {
      test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: person.headers })

      test(width >= 1024 ? 'columns from edge to edge and to the bottom, and the page does not scroll' : 'stacked: the list of types folded, the drawing, the panel', async ({ page }) => {
        await canvasOpened(page, person.path)
        const scrolls = await overflow(page)
        expect(scrolls.sideways).toBeLessThanOrEqual(0)

        const drawing = await box(drawingOf(page))
        const graph = await box(graphColumn(page))
        const panel = await box(panelOf(page))
        expect(drawing.height, 'the drawing is at least 320 px tall').toBeGreaterThanOrEqual(320)

        if (!person.edits) {
          await expect(typesOf(page)).toHaveCount(0)
          await expect(foldOf(page)).toHaveCount(0)
          await expect(page.getByLabel('Add a node', { exact: true })).toHaveCount(0)
        }

        if (width >= 1024) {
          expect(scrolls.down, 'the document does not scroll down').toBeLessThanOrEqual(0)
          await expect(foldOf(page)).toBeHidden()
          // The panel ends at the window's right edge, and every column reaches its bottom.
          expect(Math.abs(panel.x + panel.width - width)).toBeLessThanOrEqual(1)
          expect(Math.abs(panel.y + panel.height - 900)).toBeLessThanOrEqual(1)
          expect(Math.abs(graph.y + graph.height - 900)).toBeLessThanOrEqual(1)
          expect(Math.abs(panel.x - (graph.x + graph.width))).toBeLessThanOrEqual(1)
          expect(Math.abs(panel.y - graph.y)).toBeLessThanOrEqual(1)

          if (person.edits) {
            const types = await box(typesOf(page))
            expect(Math.abs(types.width - 232)).toBeLessThanOrEqual(0.5)
            expect(Math.abs(types.x)).toBeLessThanOrEqual(1)
            expect(Math.abs(types.y + types.height - 900)).toBeLessThanOrEqual(1)
            expect(Math.abs(graph.x - (types.x + types.width))).toBeLessThanOrEqual(1)
          } else {
            // The drawing starts at the window's left edge.
            expect(Math.abs(graph.x)).toBeLessThanOrEqual(1)
          }
        } else {
          // Stacked, each as wide as the window: the fold first, then the drawing, then the panel.
          expect(Math.abs(graph.x)).toBeLessThanOrEqual(1)
          expect(Math.abs(graph.width - width)).toBeLessThanOrEqual(1)
          expect(panel.y).toBeGreaterThanOrEqual(graph.y + graph.height - 1)

          if (person.edits) {
            const fold = foldOf(page)
            await expect(fold).toBeVisible()
            await expect(fold).toHaveAttribute('aria-expanded', 'false')
            const controls = await fold.getAttribute('aria-controls')
            expect(controls).not.toBeNull()
            await expect(typesOf(page)).toBeHidden()
            expect((await box(fold)).y + (await box(fold)).height).toBeLessThanOrEqual(graph.y + 1)

            await fold.click()
            await expect(fold).toHaveAttribute('aria-expanded', 'true')
            await expect(typesOf(page)).toBeVisible()
            expect(await typesOf(page).getAttribute('id')).toBe(controls)
            const types = await box(typesOf(page))
            expect(types.y + types.height).toBeLessThanOrEqual((await box(graphColumn(page))).y + 1)
            expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
          }
        }
      })
    })
  }
}

for (const width of [375, 1024, 1920]) {
  test.describe(`the canvas's frame at ${width} px, for one who may edit`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    test('passes the axe check', async ({ page }) => {
      await page.goto('/plexus/flows/editable/versions/1')
      await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
      await expect(page.getByRole('button', { name: /^Save as version \d+$/ })).toBeVisible()
      await expect(typesOf(page).or(foldOf(page)).first()).toBeVisible()
      const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
      const lines = found.violations.map(
        (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
      )
      expect(lines, lines.join('\n')).toEqual([])
    })
  })
}

// The drawing's view when its box changes size: the point of the graph in the middle of the drawing stays in its
// middle, at the same zoom; and a box that only moves (a fold opened above it) leaves the view as it is. A viewer opens
// `decide` and one who may edit `editable`, whose nodes are all placed: nothing is saved, and no layout is sent.
const zoomShown = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: /%, zoom to 100%$/ })

type Seen = Record<string, { fromMiddle: { x: number; y: number }; fromCorner: { x: number; y: number }; onPage: { x: number; y: number } }>

/** Where each card's middle is from the middle of the drawing, from its top-left corner, and on the page, in pixels. */
async function cardsSeen(page: Page): Promise<Seen> {
  return page.evaluate(() => {
    const drawing = document.querySelector('.vue-flow')!.getBoundingClientRect()
    const middle = { x: drawing.left + drawing.width / 2, y: drawing.top + drawing.height / 2 }

    return Object.fromEntries(
      [...document.querySelectorAll<HTMLElement>('.vue-flow__node')].map((card) => {
        const own = card.getBoundingClientRect()
        const at = { x: own.left + own.width / 2, y: own.top + own.height / 2 }

        return [card.dataset.id!, { fromMiddle: { x: at.x - middle.x, y: at.y - middle.y }, fromCorner: { x: at.x - drawing.left, y: at.y - drawing.top }, onPage: at }]
      }),
    )
  })
}

/** Every request that is not a read or a check: a save of a version or of a layout. */
function writesOf(page: Page): string[] {
  const sent: string[] = []
  page.on('request', (request) => {
    if (request.method() !== 'GET' && !/\/api\/graphs\/check$/.test(request.url())) {
      sent.push(`${request.method()} ${new URL(request.url()).pathname}`)
    }
  })

  return sent
}

/** The two readings agree within two pixels, card by card, in the part named. */
function near(before: Seen, after: Seen, part: 'fromMiddle' | 'fromCorner' | 'onPage'): void {
  expect(Object.keys(after).sort()).toEqual(Object.keys(before).sort())

  for (const [id, seen] of Object.entries(before)) {
    expect(Math.abs(after[id]![part].x - seen[part].x), `${id} across, ${part}`).toBeLessThanOrEqual(2)
    expect(Math.abs(after[id]![part].y - seen[part].y), `${id} down, ${part}`).toBeLessThanOrEqual(2)
  }
}

/** The cards once they have stopped moving: two readings, two frames apart, agree. */
async function settled(page: Page): Promise<Seen> {
  let last = await cardsSeen(page)

  await expect
    .poll(async () => {
      await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))))
      const now = await cardsSeen(page)
      const same = JSON.stringify(now) === JSON.stringify(last)
      last = now

      return same
    })
    .toBe(true)

  return last
}

test.describe('the drawing\'s view, in a window of 1920 by 1080 that changes size', () => {
  test.use({ viewport: { width: 1920, height: 1080 }, extraHTTPHeaders: VIEWER })

  test('keeps what was in its middle in its middle, at the same zoom, and is where it was once the window is as it was', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(cards(page)).toHaveCount(5)
    await expect(zoomShown(page)).toBeVisible()
    const zoom = await zoomShown(page).textContent()
    const first = await settled(page)

    for (const size of [
      { width: 1280, height: 1080 },
      { width: 1280, height: 760 },
      { width: 1600, height: 900 },
    ]) {
      const before = await settled(page)
      await page.setViewportSize(size)
      const after = await settled(page)
      await expect(zoomShown(page)).toHaveText(zoom!)
      near(before, after, 'fromMiddle')
    }

    await page.setViewportSize({ width: 1920, height: 1080 })
    const back = await settled(page)
    await expect(zoomShown(page)).toHaveText(zoom!)
    near(first, back, 'onPage')
    expect(sent).toEqual([])
  })

  test('leaves a card it shows whole alone when its node is chosen, which changes what the panel holds and no box\'s size', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/decide/versions/1')
    await expect(cards(page)).toHaveCount(5)
    await expect(zoomShown(page)).toBeVisible()
    const before = await settled(page)

    for (const id of ['decide', 'route']) {
      await page.locator(`.vue-flow__node[data-id="${id}"]`).click()
      await expect(page.getByRole('listbox', { name: 'The drawing' })).toBeFocused()
      await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
      near(before, await settled(page), 'onPage')
    }

    expect(sent).toEqual([])
  })
})

test.describe('the drawing\'s view when the fold of the list of types opens, at 768 px', () => {
  test.use({ viewport: { width: 768, height: 900 }, extraHTTPHeaders: {} })

  test('holds the view in the drawing\'s own box when the box only moves down the page, its size unchanged', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(cards(page)).toHaveCount(5)
    await expect(zoomShown(page)).toBeVisible()
    const box0 = await box(drawingOf(page))
    const before = await settled(page)

    await foldOf(page).click()
    await expect(typesOf(page)).toBeVisible()
    const box1 = await box(drawingOf(page))
    expect(box1.y).toBeGreaterThan(box0.y)
    expect(Math.abs(box1.width - box0.width)).toBeLessThanOrEqual(0.5)
    near(before, await settled(page), 'fromCorner')

    await foldOf(page).click()
    await expect(typesOf(page)).toBeHidden()
    near(before, await settled(page), 'fromCorner')
    expect(sent).toEqual([])
  })
})

// The drawing's box changes size while the window does not: the problems list under the drawing appears and goes. One who
// may edit opens `editable` and adds and deletes a node (nothing is saved).
test.describe('the drawing\'s view when its own box changes size, at 1280 by 900', () => {
  test.use({ viewport: { width: 1280, height: 900 }, extraHTTPHeaders: {} })

  test('keeps what was in its middle in its middle, at the same zoom, as the problems list appears and goes', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(cards(page)).toHaveCount(5)
    await expect(zoomShown(page)).toBeVisible()
    const zoom = await zoomShown(page).textContent()
    const stored = ['start', 'answer', 'route', 'declined', 'answered']
    const ofStored = (seen: Seen): Seen => Object.fromEntries(stored.map((id) => [id, seen[id]!]))

    // An output nothing leads to: the check names it, and the list that says so takes room from the drawing.
    await typesOf(page).getByRole('button', { name: 'Output', exact: true }).click()
    await expect(panelOf(page).getByRole('heading', { name: 'output', level: 2 })).toBeFocused()
    await expect(page.getByRole('list', { name: 'Problems of the graph' })).toBeVisible()
    const withList = ofStored(await settled(page))
    const short = await box(drawingOf(page))

    await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(page.getByRole('list', { name: 'Problems of the graph' })).toHaveCount(0)
    const tall = await box(drawingOf(page))
    expect(tall.height, 'the drawing grew while the window did not').toBeGreaterThan(short.height + 10)
    const without = ofStored(await settled(page))
    await expect(zoomShown(page)).toHaveText(zoom!)
    near(withList, without, 'fromMiddle')

    // And back: the list comes again with a node added, and the drawing is shorter.
    await typesOf(page).getByRole('button', { name: 'Output', exact: true }).click()
    await expect(page.getByRole('list', { name: 'Problems of the graph' })).toBeVisible()
    expect((await box(drawingOf(page))).height).toBeLessThan(tall.height - 10)
    const again = ofStored(await settled(page))
    await expect(zoomShown(page)).toHaveText(zoom!)
    near(without, again, 'fromMiddle')
    expect(sent).toEqual([])
  })
})

// The edit bar keeps its height whatever its status line says, so the drawing under it does not move at an edit, unless a
// sentence is longer than its row: then the line wraps and the bar grows. Where the bar is narrower than 64rem the line has
// a row of its own under the buttons; from 64rem it stands at the right of their row. One who may edit opens `editable`;
// nothing is saved.
const barStatusOf = (page: Page) => graphColumn(page).getByRole('status', { name: 'Edits', exact: true })
const editToolbarOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
/** The bar: the status line's own box, which holds the toolbar and the line. */
const editBarOf = (page: Page) => barStatusOf(page).locator('xpath=..')
const graphStateOf = (page: Page) => graphColumn(page).getByRole('status', { name: "The graph's state", exact: true })

/** The check has answered the last edit (copied from canvas-several.spec.ts): its line says something, and not "Checking…". */
async function checkAnswered(page: Page): Promise<void> {
  await expect(graphStateOf(page)).toHaveText(/\S/)
  await expect(graphStateOf(page)).not.toHaveText(/Checking/)
}

test.describe('the edit bar at 1280 by 900, narrower than 64rem', () => {
  test.use({ viewport: { width: 1280, height: 900 }, extraHTTPHeaders: {} })

  // Fails without: the status line's own row in EditBar.vue whatever it says, `basis-full` with no `sm:basis-auto` beside the
  // buttons (tried: with the classes of d7532e0 the line stands beside the buttons, 26 px above their bottom).
  test('keeps its height whatever the status line says, the line on a row of its own under the buttons', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(typesOf(page).getByRole('button', { name: 'Output', exact: true })).toBeVisible()
    await expect(barStatusOf(page)).toHaveText('start chosen')
    const heights: number[] = []

    const measured = async () => {
      const bar = await box(editBarOf(page))
      const tools = await box(editToolbarOf(page))
      const line = await box(barStatusOf(page))
      expect(line.y, 'the status line lies below the buttons').toBeGreaterThanOrEqual(tools.y + tools.height)
      heights.push(bar.height)
    }

    await measured()
    await typesOf(page).getByRole('button', { name: 'Output', exact: true }).click()
    await expect(barStatusOf(page)).toHaveText('output chosen')
    await expect(page.getByRole('list', { name: 'Problems of the graph' })).toBeVisible()
    await checkAnswered(page)
    await measured()

    await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(barStatusOf(page)).toHaveText('Deleted output. Nothing chosen.')
    await checkAnswered(page)
    await measured()

    expect(heights[1], 'with output chosen').toBe(heights[0])
    expect(heights[2], 'after the delete').toBe(heights[0])
    expect(sent).toEqual([])
  })
})

test.describe('the edit bar at 1920 by 1080, 64rem or wider', () => {
  test.use({ viewport: { width: 1920, height: 1080 }, extraHTTPHeaders: {} })

  // Fails without: the `@5xl:` classes that put the status line on the buttons' row in EditBar.vue (tried by hand with them
  // taken out: the line has a row of its own, its middle 18 px below the toolbar). On d7532e0's code this test passed: there
  // the line stood beside the buttons wherever it fitted, and at 1920 px these sentences fit.
  test('has the status line at the right of the buttons\' row, and keeps its height for a short and a long sentence', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(page.locator('section[aria-label="Node types"] button').first()).toBeAttached()
    await expect(barStatusOf(page)).toHaveText('start chosen')
    const heights: number[] = []

    const measured = async () => {
      const bar = await box(editBarOf(page))
      const tools = await box(editToolbarOf(page))
      const line = await box(barStatusOf(page))
      const middle = line.y + line.height / 2
      expect(middle, 'the status line on the buttons\' row').toBeGreaterThanOrEqual(tools.y)
      expect(middle, 'the status line on the buttons\' row').toBeLessThanOrEqual(tools.y + tools.height)
      expect(line.x, 'the status line right of the buttons').toBeGreaterThanOrEqual(tools.x + tools.width)
      heights.push(bar.height)
    }

    await measured()
    const card = (id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`).getByText(id, { exact: true })
    await card('route').click()
    await card('declined').click({ modifiers: ['Shift'] })
    await card('answered').click({ modifiers: ['Shift'] })
    await expect(barStatusOf(page)).toHaveText('3 nodes chosen')
    await editToolbarOf(page).getByRole('button', { name: 'Duplicate 3 nodes', exact: true }).click()
    await expect(barStatusOf(page)).toHaveText('Duplicated 3 nodes as route-2, declined-2 and answered-2.')
    await checkAnswered(page)
    await measured()

    expect(heights[1], 'with the long sentence').toBe(heights[0])
    expect(sent).toEqual([])
  })
})

// One who may only arrange has Undo, Redo and Copy on the bar, and no types column: where the bar is 48rem or wider the
// status line stands at the right of their row, and narrower it has a row of its own. The arranger opens `editable`, whose
// nodes are all placed; a click that chooses moves nothing, and nothing is stored.
async function arrangerCopied(page: Page): Promise<number[]> {
  const heights: number[] = []
  await page.goto('/plexus/flows/editable/versions/1')
  await expect(editToolbarOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Copy'])
  await expect(barStatusOf(page)).toHaveText('start chosen')
  await checkAnswered(page)
  heights.push((await box(editBarOf(page))).height)

  await page.getByRole('button', { name: 'Fit to view', exact: true }).click()
  const card = (id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`).getByText(id, { exact: true })
  await card('route').click()
  await card('declined').click({ modifiers: ['Shift'] })
  await card('answered').click({ modifiers: ['Shift'] })
  await expect(barStatusOf(page)).toHaveText('3 nodes chosen')
  await editToolbarOf(page).getByRole('button', { name: 'Copy 3 nodes', exact: true }).click()
  await expect(barStatusOf(page)).toHaveText('3 nodes copied from version 1.')
  await checkAnswered(page)
  heights.push((await box(editBarOf(page))).height)

  return heights
}

test.describe('the edit bar of one who may arrange, at 1280 by 900, 48rem or wider', () => {
  test.use({ viewport: { width: 1280, height: 900 }, extraHTTPHeaders: ARRANGER })

  // Fails without: the `@3xl:` classes given where no Delete, Duplicate or Paste stands in EditBar.vue (tried on the code found,
  // which has `@5xl:` alone: the line has a row of its own under the toolbar, and the bar is 77 px high).
  test('has the status line at the right of the buttons\' row, and keeps its height after a Copy\'s sentence', async ({ page }) => {
    const sent = writesOf(page)
    const heights = await arrangerCopied(page)
    const bar = await box(editBarOf(page))
    const tools = await box(editToolbarOf(page))
    const line = await box(barStatusOf(page))
    const middle = line.y + line.height / 2

    expect(middle, 'the status line on the buttons\' row').toBeGreaterThanOrEqual(tools.y)
    expect(middle, 'the status line on the buttons\' row').toBeLessThanOrEqual(tools.y + tools.height)
    expect(line.x, 'the status line right of the buttons').toBeGreaterThanOrEqual(tools.x + tools.width)
    expect(bar.width, 'the bar is 48rem or wider').toBeGreaterThanOrEqual(768)
    expect(heights[1], 'after the copy').toBe(heights[0])
    expect(sent).toEqual([])
  })
})

test.describe('the edit bar of one who may arrange, at 1024 by 900, narrower than 48rem', () => {
  test.use({ viewport: { width: 1024, height: 900 }, extraHTTPHeaders: ARRANGER })

  // A pin: the bar is 684 px wide here, narrower than 48rem, and the line has a row of its own under the buttons.
  test('has the status line on a row of its own under the buttons, and keeps its height after a Copy\'s sentence', async ({ page }) => {
    const sent = writesOf(page)
    const heights = await arrangerCopied(page)
    const bar = await box(editBarOf(page))
    const tools = await box(editToolbarOf(page))
    const line = await box(barStatusOf(page))

    expect(bar.width, 'the bar is narrower than 48rem').toBeLessThan(768)
    expect(line.y, 'the status line lies below the buttons').toBeGreaterThanOrEqual(tools.y + tools.height)
    expect(heights[1], 'after the copy').toBe(heights[0])
    expect(sent).toEqual([])
  })
})

// The longest sentence the bound of three ids makes in `editable` with no stale reading: a duplicate of four, which names
// three new ids and counts the fourth. A paste of the same four says two stale readings after it, and at 1280 px that
// sentence is longer than its row (867 px of 676) and wraps: the bar grows, as EditBar.vue says it may. One who may edit
// opens `editable`; nothing is saved.
for (const viewport of [
  { width: 1280, height: 900 },
  { width: 1920, height: 1080 },
]) {
  test.describe(`the edit bar at ${viewport.width} by ${viewport.height}, after the longest ordinary sentence`, () => {
    test.use({ viewport, extraHTTPHeaders: {} })

    // Fails without: the cap of the new ids, bounded() in duplicatedWords() of editWords.ts (tried by hand with listed(): the
    // line says `… declined-2 and answered-2.`, and the sentence asserted is not said; at 416 px of 676 it still fits its row).
    test('keeps its height after a duplicate of four, which names three new ids and counts the fourth', async ({ page }) => {
      const sent = writesOf(page)
      await page.goto('/plexus/flows/editable/versions/1')
      await expect(page.locator('section[aria-label="Node types"] button').first()).toBeAttached()
      await expect(barStatusOf(page)).toHaveText('start chosen')
      await checkAnswered(page)
      const before = (await box(editBarOf(page))).height

      // The whole graph shown, so that no card lies under the panel.
      await page.getByRole('button', { name: 'Fit to view', exact: true }).click()
      const card = (id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`).getByText(id, { exact: true })
      await card('answer').click()
      for (const id of ['route', 'declined', 'answered']) {
        await card(id).click({ modifiers: ['Shift'] })
      }
      await expect(barStatusOf(page)).toHaveText('4 nodes chosen')
      await page.keyboard.press('Control+d')
      await expect(barStatusOf(page)).toHaveText('Duplicated 4 nodes as answer-2, route-2, declined-2 and 1 more.')
      await checkAnswered(page)

      expect((await box(editBarOf(page))).height, 'after the duplicate').toBe(before)
      expect(sent).toEqual([])
    })
  })
}

// A tooltip of the edit bar is shown whole: it stays inside the bar's own box, so the node's panel beside the graph's column
// does not cut it, and it still hangs under its button. Paste is the bar's last button with its longest tooltip: `check` and
// `shout` copied in Sketch's version 2 are pasted into `editable`'s version 1, `from Sketch, version 2`. At 375 px the canvas
// opens as a list, whose rows are chosen and copied by the bar's Copy. One who may edit; nothing is saved.
for (const width of [375, 1024, 1280]) {
  test.describe(`the tooltip of Paste on the edit bar at ${width} by 900`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    /** Chooses the node: its row where the canvas opens as a list, else its card, the whole graph shown first. */
    async function choose(page: Page, id: string, modifiers: 'Shift'[] = []): Promise<void> {
      const row = page.locator(`button[data-row="${id}"]`)

      if (await row.isVisible()) {
        await row.click({ modifiers })

        return
      }

      await page.locator(`.vue-flow__node[data-id="${id}"]`).getByText(id, { exact: true }).click({ modifiers })
    }

    /** The page opened, and it knows who reads it: the list of types holds its types (attached, folded below 1024 px). */
    async function opened(page: Page, path: string): Promise<void> {
      await page.goto(path)
      await expect(barStatusOf(page)).toHaveText('start chosen')
      await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)

      if (await page.locator('button[data-row="start"]').count() === 0) {
        await page.getByRole('button', { name: 'Fit to view', exact: true }).click()
      }
    }

    // Fails without (at 1024 and 1280 px; at 375 px, where the bar is the window's width, a pin): the bar's own box as the
    // bounds of placeTip() in EditBar.vue (tried on the code found, the window alone: the tooltip ends 55 and 97 px past the
    // bar, and its right corners are the node's panel). Each corner is read 4 px in: the tooltip's corners are rounded by
    // 8 px, and a point 2 px in lies outside the curve, so it finds what is under the tooltip even where nothing cuts it.
    test('is seen whole, inside the bar, under its button, and the page does not scroll sideways', async ({ page }) => {
      // Sketch's version 2 has nodes with no place, whose layout the page may save once it has placed them: each such save
      // is answered here by a made `200` and never reaches the demo.
      await page.route('**/plexus/api/versions/*/layout', async (route) => {
        if (route.request().method() !== 'PUT') {
          await route.continue()

          return
        }

        const { positions } = route.request().postDataJSON() as { positions: Record<string, { x: number; y: number }> }
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ positions }) })
      })
      const sent = writesOf(page)
      await opened(page, '/plexus/flows/sketch/versions/2')
      await choose(page, 'check')
      await choose(page, 'shout', ['Shift'])
      await expect(barStatusOf(page)).toHaveText('2 nodes chosen')
      await editToolbarOf(page).getByRole('button', { name: 'Copy 2 nodes', exact: true }).click()
      await expect(barStatusOf(page)).toHaveText('2 nodes copied from version 2.')

      // Three chosen: Delete 3, Duplicate 3 and Copy 3 are at their widest, and Paste stands furthest right.
      await opened(page, '/plexus/flows/editable/versions/1')
      await choose(page, 'answer')
      await choose(page, 'route', ['Shift'])
      await choose(page, 'declined', ['Shift'])
      await expect(barStatusOf(page)).toHaveText('3 nodes chosen')
      await checkAnswered(page)
      const paste = editToolbarOf(page).getByRole('button', { name: 'Paste', exact: true })
      await paste.hover()
      const tip = editToolbarOf(page).getByRole('tooltip')
      await expect(tip).toBeVisible()
      await expect(tip).toHaveText(/^Paste 2 nodes check and shout, from Sketch, version 2/)

      const bar = await box(editBarOf(page))
      const own = await box(tip)
      const button = await box(paste)
      expect(own.x, 'the tooltip starts inside the bar').toBeGreaterThanOrEqual(bar.x - 1)
      expect(own.x + own.width, 'the tooltip ends inside the bar').toBeLessThanOrEqual(bar.x + bar.width + 1)
      expect(own.x < button.x + button.width && button.x < own.x + own.width, 'the tooltip lies under its button').toBe(true)

      const corners = await tip.evaluate((element) => {
        const at = element.getBoundingClientRect()
        const points = [
          [at.left + 4, at.top + 4],
          [at.right - 4, at.top + 4],
          [at.left + 4, at.bottom - 4],
          [at.right - 4, at.bottom - 4],
        ] as const

        return points.map(([x, y]) => element.contains(document.elementFromPoint(x, y)))
      })
      expect(corners, 'each corner of the tooltip is the tooltip').toEqual([true, true, true, true])
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      expect(sent.filter((write) => !/^PUT .*\/layout$/.test(write)), 'nothing but a layout, answered here, is sent').toEqual([])
      await page.unrouteAll({ behavior: 'ignoreErrors' })
    })
  })
}

// Each column that scrolls on its own: what scrolls under the pointer is that column, and neither the document nor the
// others. At 1280 by 600 the list of types and the panel of the agent are taller than their columns; at 1280 by 420 so is
// the column of the drawing.
test.describe('the columns at 1280 px, each scrolling on its own', () => {
  test.use({ extraHTTPHeaders: {} })

  /** Each column's scroll position, and the document's. */
  async function scrolled(page: Page): Promise<{ types: number; graph: number; panel: number; document: number }> {
    return page.evaluate(() => ({
      types: document.querySelector('section[aria-label="Node types"]')!.scrollTop,
      graph: document.querySelector('section[aria-label="The graph"]')!.scrollTop,
      panel: document.querySelector('aside')!.scrollTop,
      document: window.scrollY,
    }))
  }

  /** Whether the column holds more than it shows. */
  const overflows = (column: Locator) => column.evaluate((element) => element.scrollHeight - element.clientHeight)

  async function wheelOver(page: Page, column: Locator): Promise<void> {
    const at = await box(column)
    await page.mouse.move(at.x + at.width / 2, at.y + at.height / 2)
    await page.mouse.wheel(0, 120)
  }

  test.describe('at 600 px high', () => {
    test.use({ viewport: { width: 1280, height: 600 } })

    test('the list of types and the panel of the agent scroll alone, and the document does not', async ({ page }) => {
      await page.goto('/plexus/flows/editable/versions/1')
      await expect(cards(page)).toHaveCount(5)
      await page.locator('.vue-flow__node[data-id="answer"]').click()
      await expect(panelOf(page).getByLabel('Instructions', { exact: true })).toBeVisible()
      await expect(typesOf(page).getByRole('button', { name: 'Agent', exact: true })).toBeVisible()
      expect((await overflow(page)).down).toBeLessThanOrEqual(0)
      expect(await overflows(typesOf(page)), 'the list of types is taller than its column').toBeGreaterThan(20)
      expect(await overflows(panelOf(page)), 'the panel is taller than its column').toBeGreaterThan(20)
      expect(await scrolled(page)).toEqual({ types: 0, graph: 0, panel: 0, document: 0 })

      await wheelOver(page, typesOf(page))
      await expect.poll(async () => (await scrolled(page)).types).toBeGreaterThan(0)
      expect(await scrolled(page)).toMatchObject({ graph: 0, panel: 0, document: 0 })
      const types = (await scrolled(page)).types

      await wheelOver(page, panelOf(page))
      await expect.poll(async () => (await scrolled(page)).panel).toBeGreaterThan(0)
      expect(await scrolled(page)).toMatchObject({ types, graph: 0, document: 0 })
      expect((await overflow(page)).down).toBeLessThanOrEqual(0)
    })
  })

  test.describe('at 420 px high', () => {
    test.use({ viewport: { width: 1280, height: 420 } })

    test('the column of the drawing scrolls alone, and the document does not', async ({ page }) => {
      await page.goto('/plexus/flows/editable/versions/1')
      await expect(cards(page)).toHaveCount(5)
      await expect(zoomShown(page)).toBeVisible()
      expect((await overflow(page)).down).toBeLessThanOrEqual(0)
      expect(await overflows(graphColumn(page)), 'the drawing and its line are taller than their column').toBeGreaterThan(20)
      expect(await scrolled(page)).toEqual({ types: 0, graph: 0, panel: 0, document: 0 })

      // Set by the script: in a column this short the drawing fills what shows of it, and a wheel over the drawing zooms it.
      // A script can scroll a box that is `overflow: hidden`, so the column is also asked what a person's wheel may do.
      expect(await graphColumn(page).evaluate((element) => getComputedStyle(element).overflowY)).toBe('auto')
      await graphColumn(page).evaluate((element) => void (element.scrollTop = 40))
      await expect.poll(async () => (await scrolled(page)).graph).toBeGreaterThan(0)
      expect(await scrolled(page)).toMatchObject({ types: 0, panel: 0, document: 0 })
      expect((await overflow(page)).down).toBeLessThanOrEqual(0)
    })
  })
})

test.describe('the frame with the bar at its fullest, at 1024 by 900', () => {
  test.use({ viewport: { width: 1024, height: 900 }, extraHTTPHeaders: {} })

  test('a node added: the save\'s words and both buttons show, the page does not scroll, the columns end at the bottom', async ({ page }) => {
    const sent = writesOf(page)
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
    await typesOf(page).getByRole('button', { name: 'Agent', exact: true }).click()
    await expect(panelOf(page).getByRole('heading', { name: 'agent', level: 2 })).toBeFocused()
    await expect(page.getByRole('button', { name: 'Discard edits' })).toBeVisible()
    await expect(page.getByRole('button', { name: /^Save as version \d+$/ })).toBeVisible()
    await expect(page.getByText(/^Edited, not saved\./)).toBeVisible()
    // Once the check has answered, the save's words say why it cannot save: the bar at its fullest.
    await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()

    const scrolls = await overflow(page)
    expect(scrolls.sideways).toBeLessThanOrEqual(0)
    expect(scrolls.down).toBeLessThanOrEqual(0)
    for (const column of [typesOf(page), graphColumn(page), panelOf(page)]) {
      const at = await box(column)
      expect(Math.abs(at.y + at.height - 900)).toBeLessThanOrEqual(1)
    }
    expect((await box(drawingOf(page))).height).toBeGreaterThanOrEqual(320)
    expect(sent).toEqual([])
  })
})

// What the pointer shows while a port is dragged, wherever a drawing is shown (below 768 px the list stands in its place),
// for one who may edit: it is drawn inside the drawing's own box, which clips what overflows it, moved in from an edge it
// would cross. The view is fitted, so the cards at the drawing's edges stand as near them as they ever do once fitted.
// Each drag ends where letting go connects nothing, the port's own card or the trigger: nothing is edited and nothing is sent.
const connectWords = (page: Page) => page.locator('.plexus-connect-words')
const connectNote = (page: Page) => page.locator('.plexus-connect-note')

/** The canvas of `editable` opened as a drawing, its view fitted and at rest, with the types read so that ports can be dragged. */
async function fittedForDrag(page: Page): Promise<void> {
  await canvasOpened(page, '/plexus/flows/editable/versions/1')
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)
  await drawingOf(page).scrollIntoViewIfNeeded()
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
  await settled(page)
}

/** `route`'s `else` pressed on the outer half of its handle and held over a card's middle, in steps as a hand moves. */
async function heldOver(page: Page, id: string): Promise<{ x: number; y: number }> {
  const handle = await box(page.locator('.vue-flow__node[data-id="route"] .vue-flow__handle.source[data-handleid="p1"]'))
  await page.mouse.move(handle.x + handle.width - 1.5, handle.y + handle.height / 2)
  await page.mouse.down()
  const card = await box(page.locator(`.vue-flow__node[data-id="${id}"]`))
  const over = { x: card.x + card.width / 2, y: card.y + card.height / 2 }
  await page.mouse.move(over.x, over.y, { steps: 20 })

  return over
}

/** Inside the drawing's box, seen whole there (4 px inside each corner is the element), and not under the pointer's point. */
async function wholeInDrawing(page: Page, shown: Locator, pointer: { x: number; y: number }): Promise<void> {
  await expect(shown).toBeVisible()
  const drawing = await box(drawingOf(page))
  const at = await box(shown)
  expect(at.x, 'it starts inside the drawing').toBeGreaterThanOrEqual(drawing.x - 0.5)
  expect(at.y, 'its top is inside the drawing').toBeGreaterThanOrEqual(drawing.y - 0.5)
  expect(at.x + at.width, 'it ends inside the drawing').toBeLessThanOrEqual(drawing.x + drawing.width + 0.5)
  expect(at.y + at.height, 'its bottom is inside the drawing').toBeLessThanOrEqual(drawing.y + drawing.height + 0.5)
  expect(pointer.x >= at.x && pointer.x <= at.x + at.width && pointer.y >= at.y && pointer.y <= at.y + at.height, 'it is not under the pointer').toBe(false)

  // It takes no pointer events, which `elementFromPoint()` would pass through: they are given back for the reading alone.
  const corners = await shown.evaluate((element: HTMLElement) => {
    const r = element.getBoundingClientRect()
    element.style.pointerEvents = 'auto'
    const seen = (
      [
        [r.left + 4, r.top + 4],
        [r.right - 4, r.top + 4],
        [r.left + 4, r.bottom - 4],
        [r.right - 4, r.bottom - 4],
      ] as const
    ).map(([x, y]) => element.contains(document.elementFromPoint(x, y)))
    element.style.pointerEvents = ''

    return seen
  })
  expect(corners, 'each corner of it is itself').toEqual([true, true, true, true])
  expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
}

for (const width of [768, 1024, 1280, 1920, 2560]) {
  test.describe(`a port dragged at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 }, extraHTTPHeaders: {} })

    // Fails without: the moving in from the drawing's edges in `place` of ConnectNote.vue (`inside()`; watched failing at
    // 768, 1024 and 1280 px, where the words are wider than the card and the room right of it).
    test('@drag over the card nearest the drawing\'s right edge, the words lie whole inside the drawing', async ({ page }) => {
      const sent = writesOf(page)
      await fittedForDrag(page)
      // The cards `else` may lead to, the trigger and its own card aside; the one whose right edge is furthest right.
      const rights = await Promise.all(
        ['answer', 'declined', 'answered'].map(async (id) => {
          const card = await box(page.locator(`.vue-flow__node[data-id="${id}"]`))

          return { id, right: card.x + card.width }
        }),
      )
      const nearest = rights.sort((a, b) => b.right - a.right)[0]!.id

      const pointer = await heldOver(page, nearest)
      await expect(connectWords(page)).toHaveText(`Connect else to ${nearest}`)
      await wholeInDrawing(page, connectWords(page), pointer)

      const own = await box(page.locator('.vue-flow__node[data-id="route"]'))
      await page.mouse.move(own.x + own.width / 2, own.y + own.height / 2, { steps: 10 })
      await page.mouse.up()
      await expect(connectWords(page)).toHaveCount(0)
      expect(sent).toEqual([])
    })

    // Fails without: the moving in from the drawing's edges in `place` of ConnectNote.vue (`inside()`; watched failing at
    // 768, 1024 and 1280 px, where the note, under the card's middle, is wider than the card and the room left of it).
    test('@drag over the trigger at the drawing\'s left edge, its note lies whole inside the drawing', async ({ page }) => {
      const sent = writesOf(page)
      await fittedForDrag(page)

      const pointer = await heldOver(page, 'start')
      await expect(connectNote(page)).toHaveText('start is a trigger and takes no input. Letting go here connects nothing.')
      await wholeInDrawing(page, connectNote(page), pointer)

      await page.mouse.up()
      await expect(connectNote(page)).toHaveCount(0)
      expect(sent).toEqual([])
    })
  })
}

// Fails without: `html:has(dialog:modal) { overflow: hidden }` in styles.css. Before it the rule named two dialogs by their
// class, and behind every other a wheel over the backdrop scrolled the page (watched: scrollY 0 to 300 behind this one).
test.describe('behind a modal dialog, in a window of 375 by 240 that neither the page nor the dialog fits', () => {
  // One who may edit, for one who may only view is given no "Import a flow file". This is the Versions page, which has no
  // canvas and so stores no arrangement by being opened; the dialog sends nothing until a file is chosen, and none is.
  test.use({ extraHTTPHeaders: {}, viewport: { width: 375, height: 240 } })

  test('the page does not scroll under a wheel over the backdrop, the dialog scrolls inside, and Cancel gives the page its scrolling back', async ({ page }) => {
    await page.goto('/plexus/flows/decide/versions')
    await page.getByRole('button', { name: 'Import a flow file', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Import a flow file' })
    await expect(dialog).toBeVisible()

    // There is something to scroll, behind the dialog and inside it.
    expect(await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight), 'the page is taller than the window').toBeGreaterThan(200)
    expect(await dialog.evaluate((element) => element.scrollHeight - element.clientHeight), 'the dialog is taller than its box').toBeGreaterThan(20)
    const before = await page.evaluate(() => window.scrollY)

    // A wheel over the backdrop: (4, 4) is outside the dialog's box, which starts 16 px in. Without the rule it scrolls the
    // page; with it, it scrolls nothing, the dialog neither (watched: its scrollTop stays 0).
    await page.mouse.move(4, 4)
    await page.mouse.wheel(0, 300)
    // Then a wheel inside the dialog, which is the one that scrolls it: once it has, the first wheel has had its time too.
    const inside = await box(dialog)
    await page.mouse.move(inside.x + inside.width / 2, inside.y + inside.height / 2)
    await page.mouse.wheel(0, 100)
    await expect.poll(() => dialog.evaluate((element) => element.scrollTop)).toBeGreaterThan(0)
    expect(await page.evaluate(() => window.scrollY), 'the page behind stayed where it was').toBe(before)

    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await page.mouse.move(4, 4)
    await page.mouse.wheel(0, 300)
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(before)
  })
})

// A trigger's list that holds a list of groups, for one who may edit; nothing is saved.
for (const width of [375, 768, 1280, 1920, 2560]) {
  test.describe(`a trigger's list with a list of groups at ${width} px`, () => {
    test.use({ viewport: { width, height: 1700 }, extraHTTPHeaders: {} })

    // Fails without: a group's own rows held to the panel's width; the inner Name and Type would scroll the page sideways.
    test('stands inside the panel, under axe, nothing scrolling sideways', async ({ page }) => {
      await page.goto('/plexus/flows/order-note/versions/1')
      const row = page.getByRole('button', { name: 'start Manual trigger' })
      const card = page.locator('.vue-flow__node[data-id="start"]')
      await expect(row.or(card)).toBeVisible()
      await ((await row.isVisible()) ? row.click() : card.click({ position: { x: 20, y: 40 } }))
      await panelOf(page).getByRole('button', { name: 'Add a field', exact: true }).click()
      await panelOf(page).getByRole('group', { name: 'New field', exact: true }).getByLabel('Name', { exact: true }).fill('items')
      const items = panelOf(page).getByRole('group', { name: 'items', exact: true })
      await items.getByLabel('Type', { exact: true }).first().selectOption({ label: 'List of groups' })
      await items.getByRole('button', { name: 'Add a field to items', exact: true }).click()
      await items.getByRole('group', { name: 'New field', exact: true }).getByLabel('Name', { exact: true }).fill('title')
      await expect(items.getByRole('group', { name: 'title', exact: true })).toBeVisible()

      const panel = await box(panelOf(page))
      for (const control of await panelOf(page).locator('textarea, input, select').all()) {
        const at = await box(control)
        expect(at.x + at.width, 'a control ends inside the panel').toBeLessThanOrEqual(panel.x + panel.width + 0.5)
      }
      expect((await overflow(page)).sideways).toBeLessThanOrEqual(0)
      await scan(page)
      await items.screenshot({ path: `test-results/layout/trigger-list-${width}.png`, animations: 'disabled' })
      await page.screenshot({ path: `test-results/layout/trigger-list-page-${width}.png`, animations: 'disabled' })
    })
  })
}
