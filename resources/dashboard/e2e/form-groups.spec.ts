import { expect, test, type Locator, type Page, type Route } from '@playwright/test'
import { added, choose, problemsOf, typesUnread } from './canvas'
import { VIEWER } from './demo'
import { PATH } from './editable'
import { changed, EVERY_GROUP, faultOf, openAgentGroups, groupHeadOf, onlyRead, openGroup, panelOf, sidewaysOfPanel } from './page'

// A step's panel in groups that fold, on the seeded flow `editable`; nothing is saved: project `forms`.
test.use({ viewport: { width: 1440, height: 900 } })

const AGENT_SAYS = 'Asks a model one question and gives its answer to the next step.'
const TIMEOUT = 'timeout must be a whole number of seconds from 1 to 600'

async function opened(page: Page): Promise<void> {
  await page.goto(PATH)
  await expect(page.locator('.vue-flow__node').first()).toBeVisible()
  await expect(typesUnread(page)).toHaveCount(0)
}

const fieldIn = (page: Page, label: string) => panelOf(page).getByLabel(label, { exact: true })
const sentenceOfAgent = (page: Page) => panelOf(page).getByText(AGENT_SAYS)
const expandedOf = (page: Page, titles: string[]) => Promise.all(titles.map((title) => groupHeadOf(page, title).getAttribute('aria-expanded')))

/** Closes the group of that title if it is open. */
async function closeGroup(page: Page, title: string): Promise<void> {
  const head = groupHeadOf(page, title)

  if ((await head.getAttribute('aria-expanded')) === 'true') {
    await head.click()
  }

  await expect(head).toHaveAttribute('aria-expanded', 'false')
}

/** A text area draws all of its text: nothing of it is scrolled away. */
const whole = (box: Locator) => box.evaluate((area) => area.clientHeight > 40 && area.scrollHeight <= area.clientHeight + 1)

// Fails without: a first group that starts open, and every other closed.
test('an agent opens with its first group open and the other six closed', async ({ page }) => {
  await opened(page)
  await choose(page, 'answer')

  await expect(sentenceOfAgent(page)).toBeVisible()
  expect(await expandedOf(page, EVERY_GROUP)).toEqual(['true', 'false', 'false', 'false', 'false', 'false', 'false'])
  await expect(fieldIn(page, 'Instructions')).toBeVisible()
  await expect(fieldIn(page, 'Max tokens')).toBeHidden()
})

// Fails without: what a person opened kept by the step's type while the page is open, and no longer.
test('a group opened on one agent is open on the next agent chosen, and closed after a reload', async ({ page }) => {
  await opened(page)
  await added(page, 'Agent', 'agent')
  await choose(page, 'answer')
  await openGroup(page, 'Model')

  await choose(page, 'agent')
  await expect(groupHeadOf(page, 'Model')).toHaveAttribute('aria-expanded', 'true')

  page.on('dialog', (question) => void question.accept())
  await opened(page)
  await choose(page, 'answer')
  await expect(groupHeadOf(page, 'Model')).toHaveAttribute('aria-expanded', 'false')
})

// Fails without: a closed group's fields kept in the page (`v-show`).
test('a text typed into Max tokens is there after its group was closed and opened', async ({ page }) => {
  await opened(page)
  await choose(page, 'answer')
  await openGroup(page, 'Model')
  await fieldIn(page, 'Max tokens').fill('123')

  await closeGroup(page, 'Model')
  await expect(fieldIn(page, 'Max tokens')).toBeHidden()
  await openGroup(page, 'Model')
  await expect(fieldIn(page, 'Max tokens')).toHaveValue('123')
})

// Fails without: a pressed problem that opens its field's group, then focuses the field and brings it into view.
test('a problem pressed under the drawing opens its group, the focus in the field, the field and its sentence in view', async ({ page }) => {
  await opened(page)
  await choose(page, 'answer')
  await openGroup(page, 'Model')
  await fieldIn(page, 'Timeout, seconds').fill('700')
  const problem = problemsOf(page).getByRole('button', { name: `answer: ${TIMEOUT}`, exact: true })
  await expect(problem).toBeVisible()
  await closeGroup(page, 'Model')
  await expect(fieldIn(page, 'Timeout, seconds')).toBeHidden()

  await problem.click()

  await expect(groupHeadOf(page, 'Model')).toHaveAttribute('aria-expanded', 'true')
  await expect(fieldIn(page, 'Timeout, seconds')).toBeFocused()
  await expect(fieldIn(page, 'Timeout, seconds')).toBeInViewport({ ratio: 1 })
  await expect(faultOf(page, TIMEOUT)).toBeInViewport({ ratio: 1 })
})

// Fails without: focusId() that shows the closed last group before it focuses the id.
test('F2 opens Name and connections with the focus in the id', async ({ page }) => {
  await opened(page)
  await choose(page, 'answer')
  await expect(groupHeadOf(page, 'Name and connections')).toHaveAttribute('aria-expanded', 'false')

  await page.keyboard.press('F2')

  await expect(groupHeadOf(page, 'Name and connections')).toHaveAttribute('aria-expanded', 'true')
  await expect(fieldIn(page, 'Id')).toBeFocused()
})

// Fails without: the panel drawn from its top for a step chosen after the focus was sent down it.
test('after F2 on one card, another card shows its panel from the top', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 700 })
  await opened(page)
  await added(page, 'Agent', 'agent')
  await choose(page, 'answer')
  await openAgentGroups(page)
  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await page.keyboard.press('F2')
  await expect(fieldIn(page, 'Id')).toBeFocused()
  await expect(sentenceOfAgent(page)).not.toBeInViewport()

  await page.locator('.vue-flow__node[data-id="agent"]').click()

  await expect(panelOf(page).getByRole('heading', { name: 'agent', level: 2 })).toBeVisible()
  await expect(sentenceOfAgent(page)).toBeInViewport({ ratio: 1 })
})

test.describe('a version only read', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: the stored settings laid in the form's groups, and the sentence that says why nothing can be typed.
  test('shows the groups and says it is only read', async ({ page }) => {
    await page.goto(PATH)
    await page.locator('.vue-flow__node[data-id="answer"]').click()

    await expect(onlyRead(page)).toBeVisible()
    expect(await expandedOf(page, ['What it is asked', 'Model', 'Name and connections'])).toEqual(['true', 'false', 'false'])
    await openGroup(page, 'Name and connections')
    await expect(panelOf(page).getByRole('textbox')).toHaveCount(0)
  })
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 800 } })

  /** The canvas of `editable` as a list, the agent chosen. */
  async function agentOfTheList(page: Page): Promise<void> {
    await page.goto(PATH)
    await page.getByRole('button', { name: 'answer Agent' }).click()
    await expect(sentenceOfAgent(page)).toBeVisible()
  }

  // Fails without: the panel under the list of steps, and a closed group's line cut to one line.
  test('the panel stands under the list of steps, and the line of a closed group is cut', async ({ page }) => {
    await agentOfTheList(page)
    const last = (await page.getByRole('button', { name: 'answered Output' }).boundingBox())!
    expect((await panelOf(page).boundingBox())!.y).toBeGreaterThanOrEqual(last.y + last.height)

    await closeGroup(page, 'What it is asked')
    const line = groupHeadOf(page, 'What it is asked').locator('.truncate')
    await expect(line).toBeVisible()
    expect(await line.evaluate((shown) => [shown.scrollWidth > shown.clientWidth, shown.getBoundingClientRect().height <= 24])).toEqual([true, true])
    expect(await sidewaysOfPanel(page)).toEqual({ panel: 0, page: 0 })
  })

  // Fails without: the title of a host's group that wraps where it is longer than the panel is wide.
  test("a long title of a host's group scrolls neither the panel nor the page sideways", async ({ page }) => {
    const title = 'Which model answers, how long its answer may be and how long it may take'
    await page.route('**/plexus/api/registry', (route: Route) =>
      changed<{ nodes: { type: string; sections: { name: string; title: string }[] }[] }>(route, (body) => {
        body.nodes.find((node) => node.type === 'agent')!.sections.find((section) => section.name === 'model')!.title = title
      }),
    )
    await agentOfTheList(page)

    await expect(groupHeadOf(page, title)).toBeVisible()
    expect(await sidewaysOfPanel(page)).toEqual({ panel: 0, page: 0 })
  })
})

// Fails without: a text area sized again once its group is open: one mounted hidden has no height to size by.
test("a classifier's long Instructions, closed when the step was chosen, is as tall as its text once open", async ({ page }) => {
  await opened(page)
  await added(page, 'Classify', 'classify')
  await openGroup(page, 'Instructions and conversation')
  const box = fieldIn(page, 'Instructions')
  await box.fill(Array.from({ length: 12 }, (_, i) => `Rule ${i + 1}: sort the message by what it asks for.`).join('\n'))
  await closeGroup(page, 'Instructions and conversation')
  await choose(page, 'start')
  await choose(page, 'classify')
  await expect(box).toBeHidden()

  await openGroup(page, 'Instructions and conversation')

  await expect.poll(() => whole(box)).toBe(true)
})

// Fails without: a text with values drawn with its text though its group was closed when the step was chosen.
test('a text with values in a group that was closed when the step was chosen shows its text', async ({ page }) => {
  await opened(page)
  await choose(page, 'answer')
  const prompt = fieldIn(page, 'Prompt')
  await prompt.fill('Answer this: ')
  await closeGroup(page, 'What it is asked')
  await choose(page, 'route')
  await choose(page, 'answer')
  await expect(prompt).toBeHidden()

  await openGroup(page, 'What it is asked')

  await expect(prompt).toContainText('Answer this:')
  await expect(prompt).toBeInViewport()
})
