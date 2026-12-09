import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// Undo and Redo of every edit of the canvas, on the edit bar above the drawing, against the demo's seeded flow
// `editable` (workbench/database/seeders/DemoSeeder.php): `start` leads to `answer`, which leads to `route`, whose
// `declined` port leads to `declined` and whose `else` port to `answered`.
//
// Nothing here stores anything: every `PUT …/layout` is fulfilled with a made answer and its body kept, so the drag
// tests may run again and again on one demo. The real round trip of a layout undone is in graph.spec.ts and shape.spec.ts.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const PATH = '/plexus/flows/editable/versions/1'
const SEEDED = {
  start: { x: 0, y: 80 },
  answer: { x: 320, y: 40 },
  route: { x: 640, y: 40 },
  declined: { x: 960, y: 0 },
  answered: { x: 960, y: 220 },
}
const ORIGINAL = 'Answer from the documents in one short paragraph.'

test.use({ viewport: { width: 1920, height: 1080 } })

test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const graphOf = (page: Page) => page.getByRole('region', { name: 'The graph' })
const barOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
const saidOf = (page: Page) => graphOf(page).getByRole('status', { name: 'Edits', exact: true })
const layoutLine = (page: Page) => graphOf(page).getByRole('status', { name: 'Layout', exact: true })
const stateOf = (page: Page) => graphOf(page).getByRole('status', { name: "The graph's state", exact: true })
const undoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Undo', exact: true })
const redoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Redo', exact: true })
const panelOf = (page: Page) => page.getByRole('complementary')
const cards = (page: Page) => page.locator('.vue-flow__node')
const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
const idField = (page: Page) => panelOf(page).getByLabel('Id', { exact: true })
const instructions = (page: Page) => panelOf(page).getByLabel('Instructions', { exact: true })
const leadsTo = (page: Page, port: string) => panelOf(page).getByLabel(`${port} leads to`, { exact: true })
const typeOf = (page: Page, words: string) => page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: words, exact: true })
const nothingEdited = (page: Page) => page.getByText('Nothing is edited.', { exact: true })

type Positions = Record<string, { x: number; y: number }>

/** Every layout the page asks to save, answered at once by a made `200`, and what was sent. */
async function layoutsOf(page: Page): Promise<Positions[]> {
  const sent: Positions[] = []

  await page.route('**/plexus/api/versions/*/layout', async (route) => {
    if (route.request().method() !== 'PUT') {
      await route.continue()

      return
    }

    const { positions } = route.request().postDataJSON() as { positions: Positions }
    sent.push(positions)
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ positions }) })
  })

  return sent
}

/** Every request that is not a read or a check. */
function sentOf(page: Page): string[] {
  const sent: string[] = []
  page.on('request', (request) => {
    if (request.method() !== 'GET' && !/\/api\/graphs\/check$/.test(request.url())) {
      sent.push(`${request.method()} ${new URL(request.url()).pathname}`)
    }
  })

  return sent
}

/** Waits until the element has stopped moving: the page's check of an edit answers a moment after it, and may shift what lies below. */
async function still(element: Locator): Promise<void> {
  let before = ''
  await expect
    .poll(
      async () => {
        const box = JSON.stringify(await element.boundingBox())
        const same = box === before
        before = box

        return same
      },
      { intervals: [250] },
    )
    .toBe(true)
}

/**
 * An edit, and then the page's check of it: the answer grows what lies above the bar, which moves the bar under a pointer
 * at rest. The response is waited for (registered before the edit), then the state line until it no longer says
 * "Checking…" (an edit typed over more than the check's 400 ms is checked more than once, and only the last answer is the
 * edit's), then the bar's button until it stands still.
 */
async function edited(page: Page, act: () => Promise<void>): Promise<void> {
  const check = page.waitForResponse((response) => /\/api\/graphs\/check$/.test(response.url()))
  await act()
  await check
  await expect(stateOf(page)).not.toHaveText(/Checking/)
  await still(undoOf(page))
}

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree. */
async function settled<T>(sent: T[]): Promise<T[]> {
  let before = -1
  await expect
    .poll(
      async () => {
        const same = sent.length === before
        before = sent.length

        return same
      },
      { intervals: [300] },
    )
    .toBe(true)

  return sent
}

/**
 * The page opened (and `id` chosen), once it knows who reads it. Until the registry has come, Canvas.vue's `editing` is
 * false and one who may edit is read as one who may only arrange: Delete, Ctrl+D and F2 are refused, a menu is an
 * arranger's. So for one who may edit this waits until the list of node types holds its types; one who may not edit has
 * no list, and waits for nothing.
 */
async function opened(page: Page, id?: string): Promise<void> {
  await page.goto(PATH)
  await expect(cards(page).first().or(page.getByRole('button', { name: /^start /, exact: false }))).toBeVisible()
  await expect(saidOf(page)).toBeVisible()
  await expect(page.locator('section[aria-label="Node types"]:not(:has(button))')).toHaveCount(0)

  if (id !== undefined) {
    await choose(page, id)
  }
}

async function choose(page: Page, id: string): Promise<void> {
  // The list's row by its `data-row`: with several chosen, the panel's lines are buttons of the same name.
  const line = page.locator(`button[data-row="${id}"]`)
  const card = cardOf(page, id)
  await expect(line.or(card)).toBeVisible()

  if (await line.isVisible()) {
    await line.click()
  } else {
    await card.click()
  }

  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

async function rename(page: Page, from: string, to: string): Promise<void> {
  await choose(page, from)
  await idField(page).fill(to)
  await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: to, level: 2 })).toBeVisible()
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

/** Takes a card by its head and drops it `by` further, in steps, from boxes measured now. */
async function drag(page: Page, id: string, by: { x: number; y: number }): Promise<void> {
  const frame = (await page.locator('.vue-flow').boundingBox())!
  let box = (await cardOf(page, id).boundingBox())!

  if (box.x < frame.x || box.y < frame.y || box.x + box.width > frame.x + frame.width || box.y + box.height > frame.y + frame.height) {
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    await expect
      .poll(async () => {
        const at = (await cardOf(page, id).boundingBox())!

        return at.x >= frame.x && at.y >= frame.y && at.x + at.width <= frame.x + frame.width && at.y + at.height <= frame.y + frame.height
      })
      .toBe(true)
    box = (await cardOf(page, id).boundingBox())!
  }

  const from = { x: box.x + box.width / 2, y: box.y + 14 }

  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + by.x / 2, from.y + by.y / 2, { steps: 5 })
  await page.mouse.move(from.x + by.x, from.y + by.y, { steps: 5 })
  await page.mouse.up()
}

const far = (a: { x: number; y: number }, b: { x: number; y: number }) => Math.abs(a.x - b.x) + Math.abs(a.y - b.y)

// Fails without: the bar's `v-if="history || deletes"` toolbar or its status line in EditBar.vue (reasoned, not tried by hand).
test('the edit bar stands above the drawing, with Undo and Redo inert and the status line saying what is chosen; shown as a list it stands above the list', async ({ page }) => {
  await opened(page)
  const bar = barOf(page)
  await expect(bar).toBeVisible()
  await expect(bar.getByRole('button')).toHaveText(['Undo', 'Redo', 'Delete', 'Duplicate', 'Copy', 'Paste'])
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(redoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(undoOf(page)).toHaveAccessibleDescription('Nothing to undo.')
  await expect(redoOf(page)).toHaveAccessibleDescription('Nothing to redo.')
  await expect(saidOf(page)).toHaveText('start chosen')

  const above = async (lower: Locator) => {
    const top = (await bar.boundingBox())!
    const under = (await lower.boundingBox())!

    expect(top.y + top.height).toBeLessThanOrEqual(under.y + 0.5)
  }
  await above(page.locator('.vue-flow'))
  await scan(page)

  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.getByRole('button', { name: /^start /, exact: false }).first()).toBeVisible()
  await above(page.getByRole('button', { name: /^start /, exact: false }).first())
  await scan(page)
})

// Fails without: a command's `run()` recording in canvasEdits.ts, or `put()` of the whole snapshot in step() (reasoned, not tried by hand).
test('each edit is undone and redone in order: a port, a rename, a setting, a node added; no request is sent but checks', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page)

  await choose(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'declined' })
  await rename(page, 'answer', 'writer')
  await instructions(page).fill(`${ORIGINAL} More.`)
  // The focus leaves the panel: the settings are one entry, sealed.
  await page.getByRole('button', { name: 'Discard edits' }).focus()
  await typeOf(page, 'Agent').click()
  await expect(panelOf(page).getByRole('heading', { name: 'agent', level: 2 })).toBeVisible()
  await expect(cards(page)).toHaveCount(6)

  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: add node agent.')
  await expect(cards(page)).toHaveCount(5)
  await expect(panelOf(page).getByRole('heading', { name: 'writer', level: 2 })).toBeVisible()

  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: change the settings of writer.')
  await expect(instructions(page)).toHaveValue(ORIGINAL)

  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: rename answer to writer.')
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()

  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
  await expect(panelOf(page).getByRole('heading', { name: 'route', level: 2 })).toBeVisible()
  await expect(leadsTo(page, 'else')).toHaveValue('answered')
  await expect(nothingEdited(page)).toBeVisible()
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(redoOf(page)).not.toHaveAttribute('aria-disabled', 'true')

  await redoOf(page).click()
  await expect(saidOf(page)).toHaveText('Redone: connect else to declined.')
  await expect(leadsTo(page, 'else')).toHaveValue('declined')

  await redoOf(page).click()
  await expect(saidOf(page)).toHaveText('Redone: rename answer to writer.')
  await expect(panelOf(page).getByRole('heading', { name: 'writer', level: 2 })).toBeVisible()

  await redoOf(page).click()
  await expect(saidOf(page)).toHaveText('Redone: change the settings of writer.')
  await expect(instructions(page)).toHaveValue(`${ORIGINAL} More.`)

  await redoOf(page).click()
  await expect(saidOf(page)).toHaveText('Redone: add node agent.')
  await expect(cards(page)).toHaveCount(6)
  await expect(panelOf(page).getByRole('heading', { name: 'agent', level: 2 })).toBeVisible()
  await expect(redoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await scan(page)

  expect(await settled(sent)).toEqual([])
})

// Fails without: the join of record() in history.ts, or the `@focusout` seal of NodePanel.vue (reasoned, not tried by hand).
test('typing is one entry until the focus leaves the panel', async ({ page }) => {
  await opened(page, 'answer')
  await instructions(page).click()
  await page.keyboard.press('End')
  await edited(page, () => page.keyboard.type('abc'))

  await undoOf(page).hover()
  const tip = barOf(page).getByRole('tooltip')
  await expect(tip).toContainText('Undo: change the settings of answer')
  await expect(tip).toContainText('1 edit can be undone, back to the last save.')

  // The focus goes to the page's version picker, outside the panel, and back.
  await page.getByLabel('Version', { exact: true }).focus()
  await instructions(page).click()
  await page.keyboard.press('End')
  await edited(page, () => page.keyboard.type('d'))
  await undoOf(page).hover()
  await expect(tip).toContainText('2 edits can be undone, back to the last save.')

  await undoOf(page).click()
  await expect(instructions(page)).toHaveValue(`${ORIGINAL}abc`)
  await expect(saidOf(page)).toHaveText('Undone: change the settings of answer.')
})

test("a field's own Ctrl+Z is the field's: the rename stands and the typing typed back is no entry", async ({ page }) => {
  await opened(page)
  await rename(page, 'answer', 'writer')
  await instructions(page).click()
  await page.keyboard.press('End')
  await page.keyboard.type('abc')
  await expect(instructions(page)).toHaveValue(`${ORIGINAL}abc`)
  // The browser keeps the typing in steps of its own: pressed until the field is as it was.
  for (let step = 0; step < 3 && (await instructions(page).inputValue()) !== ORIGINAL; step++) {
    await page.keyboard.press('Control+z')
  }

  await expect(instructions(page)).toHaveValue(ORIGINAL)
  await expect(panelOf(page).getByRole('heading', { name: 'writer', level: 2 })).toBeVisible()
  // The key was the field's, not the drawing's: nothing was undone on the bar and the status line says nothing of it.
  await expect(saidOf(page)).not.toContainText('Undone')
  // The settings typed back are no entry, though the rename's copy is another object than the stored graph: the
  // rename alone is under Undo, so one Undo gives the stored name back.
  // Fails without: the content comparison of the typed-back drop (a second Undo would be needed, and the first would say it undid the settings).
  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: rename answer to writer.')
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  await expect(nothingEdited(page)).toBeVisible()
  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
})

test('a field opened wide and closed seals what was typed: the next typing is another entry', async ({ page }) => {
  await opened(page, 'answer')
  const tips = barOf(page).getByRole('tooltip')

  await instructions(page).click()
  await page.keyboard.press('End')
  await page.keyboard.type('a')
  await panelOf(page).getByRole('button', { name: 'Open Instructions wide', exact: true }).click()
  const wide = page.getByRole('dialog', { name: 'answer: Instructions', exact: true })
  await wide.getByRole('textbox').fill(`${ORIGINAL}ab`)
  await wide.getByRole('button', { name: 'Done', exact: true }).click()
  await expect(wide).toHaveCount(0)

  await instructions(page).click()
  await page.keyboard.press('End')
  await edited(page, () => page.keyboard.type('c'))
  await undoOf(page).hover()
  // Fails without: `@close.capture="emit('leave')"` in NodePanel.vue (the focus comes back to a button of the panel, so nothing else seals).
  await expect(tips).toContainText('2 edits can be undone, back to the last save.')

  await undoOf(page).click()
  await expect(instructions(page)).toHaveValue(`${ORIGINAL}ab`)
})

test('an Undo of a setting draws the form again from what is stored, and forgets what a field held that could not be sent', async ({ page }) => {
  await opened(page, 'answer')
  const unsent = page.getByText('A field holds what cannot be sent: mend it to save.', { exact: true })

  await instructions(page).click()
  await page.keyboard.press('End')
  await page.keyboard.type('x')
  // The focus leaves the panel: the settings are one entry, sealed.
  await page.getByLabel('Version', { exact: true }).focus()
  await panelOf(page).getByLabel('Other settings', { exact: true }).fill('{')
  await expect(unsent).toBeVisible()
  await expect(panelOf(page).getByText('This is not valid JSON.', { exact: true })).toBeVisible()

  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: change the settings of answer.')
  // A pin: with the form's epoch and the dropped marks of done() both taken out by hand, it still passes (the form is drawn
  // again from the stored config by itself, and clears its mark), so neither line is shown to be needed by a browser test.
  await expect(instructions(page)).toHaveValue(ORIGINAL)
  await expect(panelOf(page).getByLabel('Other settings', { exact: true })).not.toHaveValue('{')
  await expect(panelOf(page).getByText('This is not valid JSON.', { exact: true })).toHaveCount(0)
  await expect(unsent).toHaveCount(0)
})

// Fails without: `undone: []` in record() of history.ts (reasoned, not tried by hand).
test('a new edit empties Redo', async ({ page }) => {
  await opened(page)
  await choose(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'declined' })
  await undoOf(page).click()
  await expect(redoOf(page)).not.toHaveAttribute('aria-disabled', 'true')
  await rename(page, 'answer', 'writer')

  await expect(redoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(redoOf(page)).toHaveAccessibleDescription('Nothing to redo.')
})

// Fails without: the hover and focus handlers of EditBar.vue, its Escape put-away, or the arrow walk of its keydown() (reasoned, not tried by hand).
test('the tooltip of Undo: on hover and on focus, put away by Escape with the focus kept, one at a time, and the arrows walk the bar', async ({ page }) => {
  await opened(page)
  await edited(page, () => rename(page, 'answer', 'writer'))
  const tips = barOf(page).getByRole('tooltip')
  await expect(tips).toHaveCount(0)

  await undoOf(page).hover()
  await expect(tips).toHaveCount(1)
  await expect(tips).toContainText('Undo: rename answer to writer')
  await expect(tips).toContainText('Ctrl+Z')
  await expect(tips).toContainText('1 edit can be undone, back to the last save.')
  await expect(undoOf(page)).toHaveAccessibleDescription(/Undo: rename answer to writer/)
  await scan(page)

  await page.mouse.move(0, 0)
  await expect(tips).toHaveCount(0)

  await undoOf(page).focus()
  await expect(tips).toHaveCount(1)
  await page.keyboard.press('Escape')
  await expect(tips).toHaveCount(0)
  await expect(undoOf(page)).toBeFocused()
  await scan(page)

  await page.keyboard.press('ArrowRight')
  await expect(redoOf(page)).toBeFocused()
  await expect(tips).toHaveCount(1)
  await expect(tips).toContainText('Nothing to redo.')
  await page.keyboard.press('ArrowLeft')
  await expect(undoOf(page)).toBeFocused()
  await expect(tips).toHaveCount(1)
  // End lands on the bar's last button: Paste, which stands right of Copy, in a group of their own after Duplicate, since slice 4.
  await page.keyboard.press('End')
  await expect(barOf(page).getByRole('button', { name: 'Paste', exact: true })).toBeFocused()
  await page.keyboard.press('Home')
  await expect(undoOf(page)).toBeFocused()

  // Undo has the focus and Redo is hovered: only one tooltip stands.
  await redoOf(page).hover()
  await expect(tips).toHaveCount(1)
  await expect(tips).toContainText('Nothing to redo.')
})

for (const width of [375, 1280]) {
  test.describe(`at ${width} px a tooltip of the bar meets WCAG 1.4.13`, () => {
    test.beforeEach(async ({ page }) => {
      await page.setViewportSize({ width, height: 800 })
      await opened(page)
      await edited(page, () => rename(page, 'answer', 'writer'))
      await page.mouse.move(0, 700)
    })

    for (const [name, buttonOf] of [
      ['Undo', (page: Page) => undoOf(page)],
      ['Redo', (page: Page) => redoOf(page)],
      ['Delete', (page: Page) => deleteOf(page)],
    ] as const) {
      test(`the tooltip of ${name} stays while the pointer moves from its button onto it, and goes when the pointer leaves both`, async ({ page }) => {
        const tips = barOf(page).getByRole('tooltip')
        await buttonOf(page).hover()
        await expect(tips).toHaveCount(1)

        const button = (await buttonOf(page).boundingBox())!
        const tip = (await tips.boundingBox())!
        const from = { x: button.x + button.width / 2, y: button.y + button.height / 2 }
        const to = { x: tip.x + tip.width / 2, y: tip.y + tip.height / 2 }

        // Fails without: the pointer handlers on the wrapper of the button and its tooltip, the bridge over the gap, or (below 640 px) a tooltip as wide as the bar, which lies under every button.
        // Straight down from the button to the tooltip's top edge, then across it.
        for (let step = 1; step <= 10; step++) {
          await page.mouse.move(from.x, from.y + ((tip.y + 4 - from.y) * step) / 10)
          await expect(tips).toHaveCount(1)
        }

        for (let step = 1; step <= 10; step++) {
          await page.mouse.move(from.x + ((to.x - from.x) * step) / 10, tip.y + 4 + ((to.y - tip.y - 4) * step) / 10)
          await expect(tips).toHaveCount(1)
        }

        await page.mouse.move(0, 700)
        await expect(tips).toHaveCount(0)
      })

      test(`Escape puts the tooltip of ${name} away while the pointer is on it, and the focus does not move`, async ({ page }) => {
        const tips = barOf(page).getByRole('tooltip')
        const version = page.getByLabel('Version', { exact: true })
        await version.focus()
        await buttonOf(page).hover()
        await expect(tips).toHaveCount(1)

        // Fails without: the listener of Escape on the document while a tooltip stands (the focus is not in the bar).
        await page.keyboard.press('Escape')
        await expect(tips).toHaveCount(0)
        await expect(version).toBeFocused()
      })
    }

    test('it stays while the focus is on its button, whatever the pointer does', async ({ page }) => {
      const tips = barOf(page).getByRole('tooltip')
      await undoOf(page).focus()
      await redoOf(page).hover()
      await expect(tips).toContainText('Nothing to redo.')

      // Fails without: the tooltip of the focused button coming back when the pointer leaves another one.
      await page.mouse.move(0, 700)
      await expect(tips).toHaveCount(1)
      await expect(tips).toContainText('Undo: rename answer to writer')
      await undoOf(page).hover()
      await page.mouse.move(0, 700)
      await expect(tips).toContainText('Undo: rename answer to writer')
      await expect(undoOf(page)).toBeFocused()
    })
  })
}

test('Discard edits empties both lists', async ({ page }) => {
  await opened(page)
  await rename(page, 'answer', 'writer')
  await undoOf(page).click()
  await redoOf(page).click()
  await expect(undoOf(page)).not.toHaveAttribute('aria-disabled', 'true')

  page.once('dialog', (dialog) => void dialog.accept())
  await page.getByRole('button', { name: 'Discard edits' }).click()

  await expect(undoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(redoOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(nothingEdited(page)).toBeVisible()
  // Fails without: the status line said again in discard() (it would still say "Redone: rename answer to writer.").
  await expect(saidOf(page)).not.toContainText(/Undone|Redone|Deleted/)
  await expect(undoOf(page)).toHaveAccessibleDescription('Nothing to undo.')
})

// Fails without: `@moved="moved"` of Canvas.vue or the layout rule of ask() in canvasEdits.ts (reasoned, not tried by hand).
test('@drag a stored card is dragged, undone and redone: a layout each time, the places as they were and as they were put', async ({ page }) => {
  const layouts = await layoutsOf(page)
  await opened(page)
  await expect(cardOf(page, 'answered')).toBeVisible()

  await drag(page, 'answered', { x: 90, y: 70 })
  await expect.poll(() => layouts.length).toBe(1)
  const moved = layouts[0]!
  expect(Object.keys(moved).sort()).toEqual(Object.keys(SEEDED).sort())
  expect(far(moved.answered!, SEEDED.answered)).toBeGreaterThan(20)

  for (const id of ['start', 'answer', 'route', 'declined'] as const) {
    expect(moved[id], id).toEqual(SEEDED[id])
  }

  await expect(layoutLine(page)).toHaveText('Layout saved.')

  await undoOf(page).click()
  await expect.poll(() => layouts.length).toBe(2)
  expect(layouts[1]).toEqual(SEEDED)
  await expect(saidOf(page)).toHaveText('Undone: move answered.')
  await expect(layoutLine(page)).toHaveText('Layout saved.')

  await redoOf(page).click()
  await expect.poll(() => layouts.length).toBe(3)
  expect(layouts[2]).toEqual(moved)
  expect(await settled(layouts)).toHaveLength(3)
})

// Fails without: the stored-ids filter of layoutOf() in canvasEdits.ts (an added card's drag would ask a save; reasoned, not tried by hand).
test('@drag the card of an added node is dragged: no layout is sent, by the drag or by its undo', async ({ page }) => {
  const layouts = await layoutsOf(page)
  await opened(page)
  // The add may move the view to bring the new card in, and its check answers 400 ms later: the answer (the card is reached
  // from no trigger) grows the page above the drawing and shortens the drawing, and the view keeps its middle only in the
  // frame after. A press sent between the two lands on the ground, 27 px above the card's head, and pans the view. So the
  // card is measured, and taken by its head, once the answer is said and the card stands still.
  await edited(page, () => typeOf(page, 'Output').click())
  await expect(cardOf(page, 'output')).toBeVisible()
  await expect(saidOf(page)).toHaveText('output chosen')
  await expect(stateOf(page)).toHaveText('1 problem')
  await still(cardOf(page, 'output'))

  await drag(page, 'output', { x: 60, y: 90 })
  // The drag is known by the move it recorded, never by the card's box: a pan of the view moves the box as far.
  await undoOf(page).hover()
  await expect(barOf(page).getByRole('tooltip')).toContainText('Undo: move output')
  expect(await settled(layouts)).toEqual([])

  await undoOf(page).click()
  await expect(saidOf(page)).toHaveText('Undone: move output.')
  expect(await settled(layouts)).toEqual([])
})

// Fails without: the `history` and `deletes` flags of EditBar.vue, `historyShown` or `editing` in Canvas.vue (reasoned, not tried by hand).
test.describe('as one who may only arrange', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  test('@drag the bar holds Undo and Redo and no Delete, and a move is undone', async ({ page }) => {
    const layouts = await layoutsOf(page)
    await opened(page)
    await expect(barOf(page).getByRole('button')).toHaveText(['Undo', 'Redo', 'Copy'])
    await expect(barOf(page).getByRole('button', { name: 'Delete' })).toHaveCount(0)

    await drag(page, 'answered', { x: 90, y: 70 })
    await expect.poll(() => layouts.length).toBe(1)
    await undoOf(page).hover()
    await expect(barOf(page).getByRole('tooltip')).toContainText('Undo: move answered')
    await expect(barOf(page).getByRole('tooltip')).toContainText('1 move can be undone.')
    await scan(page)

    await undoOf(page).click()
    await expect.poll(() => layouts.length).toBe(2)
    expect(layouts[1]).toEqual(SEEDED)
  })
})

// Fails without: the `v-if` of the toolbar in EditBar.vue (the viewer would see Undo and Delete; reasoned, not tried by hand).
test.describe('as one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('there is no edit bar, and the status line stands alone', async ({ page }) => {
    await opened(page)
    await expect(barOf(page)).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('start chosen')
    await scan(page)
  })
})

for (const width of [375, 768, 1024, 1280, 1920, 2560]) {
  test(`at ${width} px the bar with its tooltip lies inside the window, its buttons are 32 px high and nothing scrolls sideways`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 })
    await opened(page)
    await expect(barOf(page)).toBeVisible()

    await undoOf(page).focus()
    const tip = barOf(page).getByRole('tooltip')
    await expect(tip).toBeVisible()
    const box = (await tip.boundingBox())!
    expect(box.x).toBeGreaterThanOrEqual(0)
    expect(box.x + box.width).toBeLessThanOrEqual(width)
    expect(box.width).toBeLessThanOrEqual(width < 640 ? width - 32 : 248)

    for (const button of [undoOf(page), redoOf(page)]) {
      expect((await button.boundingBox())!.height).toBe(32)
    }

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    if (width === 375) {
      const toList = page.getByRole('button', { name: 'Show as a list' })

      if (await toList.isVisible()) {
        await toList.click()
      }

      await expect(page.getByRole('button', { name: /^start /, exact: false }).first()).toBeVisible()
      await expect(barOf(page)).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await scan(page)
    }
  })
}

test('at 375 px each tooltip of the bar stands inside the window with a node of 30 characters, and nothing scrolls sideways', async ({ page }) => {
  const long = 'abcdefghijklmnopqrstuvwxyz0123'
  await page.setViewportSize({ width: 375, height: 800 })
  await opened(page)
  await edited(page, () => rename(page, 'answer', long))
  await expect(deleteOf(page)).toHaveAccessibleDescription(new RegExp(`^Delete ${long}`))

  // Fails without: the tooltips held inside the window and their words broken (Delete's would pass 375 px, and the page scroll sideways).
  for (const button of [undoOf(page), redoOf(page), deleteOf(page)]) {
    for (const how of ['focus', 'hover'] as const) {
      await page.getByLabel('Version', { exact: true }).focus()
      await page.mouse.move(0, 700)
      await (how === 'focus' ? button.focus() : button.hover())
      const tip = barOf(page).locator('[role="tooltip"]:visible')
      await expect(tip).toHaveCount(1)
      const box = (await tip.boundingBox())!
      expect(box.x, `${how} ${await button.textContent()}`).toBeGreaterThanOrEqual(0)
      expect(box.x + box.width, `${how} ${await button.textContent()}`).toBeLessThanOrEqual(375)
      expect(await sideways(page)).toBeLessThanOrEqual(0)
    }
  }
})

/** The page's dialogs, counted and accepted: a delete that asks is seen by the count and by what it then deletes. */
function dialogsOf(page: Page): { count: number } {
  const seen = { count: 0 }
  page.on('dialog', (dialog) => {
    seen.count++
    void dialog.accept()
  })

  return seen
}

const deleteOf = (page: Page) => barOf(page).getByRole('button', { name: 'Delete', exact: true })
const CHOOSE = 'Choose a node to see its id, its ports and its settings.'
const REACH = 'Undo and Redo reach every edit since the last save: adding, deleting, renaming, connecting, settings and moves. Saving starts the list again.'

// Fails without: remove() in canvasEdits.ts or the bar's `emit('delete')` (reasoned, not tried by hand).
test('Delete on the bar takes the chosen node at once, says so, chooses nothing, and Undo and Redo bring it and take it again', async ({ page }) => {
  const dialogs = dialogsOf(page)
  await opened(page, 'answered')
  await expect(deleteOf(page)).toHaveAccessibleDescription(/^Delete answered/)

  await deleteOf(page).click()
  await expect(cards(page)).toHaveCount(4)
  await expect(cardOf(page, 'answered')).toHaveCount(0)
  await expect(saidOf(page)).toHaveText('Deleted answered and its connection. Ctrl+Z brings it back.')
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  await expect(panelOf(page).getByText(CHOOSE, { exact: true })).toBeVisible()
  await expect(panelOf(page).getByText(REACH, { exact: true })).toBeVisible()
  await expect(deleteOf(page)).toHaveAttribute('aria-disabled', 'true')
  await expect(deleteOf(page)).toHaveAccessibleDescription('Choose a node first.')
  await expect(deleteOf(page)).toBeFocused()
  await scan(page)

  await undoOf(page).click()
  await expect(cardOf(page, 'answered')).toBeVisible()
  await expect(panelOf(page).getByRole('heading', { name: 'answered', level: 2 })).toBeVisible()
  await expect(saidOf(page)).toHaveText('Undone: delete node answered.')

  await redoOf(page).click()
  await expect(cardOf(page, 'answered')).toHaveCount(0)
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  expect(dialogs.count).toBe(0)
})

test('Delete this node in the panel does the same, and the focus is on the drawing, so that Ctrl+Z brings the node back', async ({ page }) => {
  const dialogs = dialogsOf(page)
  await opened(page, 'answered')

  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'answered')).toHaveCount(0)
  await expect(saidOf(page)).toHaveText('Deleted answered and its connection. Ctrl+Z brings it back.')
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  // Fails without: `focusDrawing()` after a delete from the panel (the focus would be on the heading, where no key acts).
  await expect(listboxOf(page)).toBeFocused()
  await activeIs(page, 'declined')

  await page.keyboard.press('Control+Z')
  await expect(cardOf(page, 'answered')).toBeVisible()
  await expect(saidOf(page)).toHaveText('Undone: delete node answered.')
  await expect(panelOf(page).getByRole('heading', { name: 'answered', level: 2 })).toBeVisible()
  expect(dialogs.count).toBe(0)
})

// Fails without: the readers passed to remove() and deletedWords() in editWords.ts (reasoned, not tried by hand).
test.describe('in the list, as at 375 px', () => {
  /** The list's row of a node: by its `data-row`, since the panel for several has a line button of the same name. */
  const rowOf = (page: Page, id: string) => page.locator(`button[data-row="${id}"]`)

  test.beforeEach(async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 })
  })

  test('Delete this node in the panel puts the focus on the next row, where Ctrl+Z brings the node back', async ({ page }) => {
    await opened(page, 'answered')
    await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
    await expect(rowOf(page, 'answered')).toHaveCount(0)
    await expect(saidOf(page)).toHaveText('Deleted answered and its connection. Ctrl+Z brings it back.')

    // Fails without: the focus of the next row in deleteChosen() (it would stay on the heading, outside the column).
    await expect(rowOf(page, 'declined')).toBeFocused()
    await page.keyboard.press('Control+Z')
    await expect(saidOf(page)).toHaveText('Undone: delete node answered.')
    await expect(rowOf(page, 'answered')).toBeVisible()
  })

  test('Delete on a focused row takes its node, the next row has the focus, and Ctrl+Z brings the node back', async ({ page }) => {
    await opened(page, 'answer')
    await rowOf(page, 'answer').focus()
    await page.keyboard.press('Delete')
    await expect(rowOf(page, 'answer')).toHaveCount(0)

    // Fails without: the focus of the next row in deleteChosen() (the row that held the focus is gone).
    await expect(rowOf(page, 'route')).toBeFocused()
    await page.keyboard.press('Control+Z')
    await expect(saidOf(page)).toHaveText('Undone: delete node answer.')
    await expect(rowOf(page, 'answer')).toBeVisible()
  })
})

test('a node others read is deleted with their names said; a node nothing touches with Nothing chosen', async ({ page }) => {
  const dialogs = dialogsOf(page)
  await opened(page, 'answer')
  await deleteOf(page).click()
  await expect(saidOf(page)).toHaveText('Deleted answer and its 2 connections. The nodes answered and route read it. Ctrl+Z brings it back.')
  await undoOf(page).click()
  await expect(cards(page)).toHaveCount(5)

  await choose(page, 'route')
  await leadsTo(page, 'declined').selectOption({ label: 'nowhere' })
  await choose(page, 'declined')
  await deleteOf(page).click()
  await expect(saidOf(page)).toHaveText('Deleted declined. Nothing chosen.')
  expect(dialogs.count).toBe(0)
})

for (const [who, headers, reach] of [
  ['arrange', ARRANGER, 'Undo and Redo reach the moves and tidying since this version was opened.'],
  ['view', VIEWER, null],
] as const) {
  test(`one who may only ${who} sees the panel with nothing chosen: ${reach === null ? 'its first line alone' : 'its two lines'}, and no Delete`, async ({ page }) => {
    await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
      const response = await route.fetch()
      const body = await response.json()
      body.version.graph.nodes = []
      body.version.graph.edges = []
      await route.fulfill({ response, json: body })
    })
    await page.context().setExtraHTTPHeaders(headers)
    await page.goto(PATH)
    const panel = panelOf(page)
    await expect(panel.getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
    await expect(panel.getByText(CHOOSE, { exact: true })).toBeVisible()

    if (reach === null) {
      await expect(panel.locator('p')).toHaveCount(1)
    } else {
      await expect(panel.getByText(reach, { exact: true })).toBeVisible()
      await expect(panel.locator('p')).toHaveCount(2)
    }

    await expect(page.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0)
    await scan(page)
  })
}

// Fails without: the width classes of NothingChosen in Canvas.vue: tried with `lg:w-[200px]`, it fails.
test('the drawing keeps its width when the panel has nothing to show', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 })
  await opened(page)
  const before = (await page.locator('.vue-flow').boundingBox())!

  await deleteOf(page).click()
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  const after = (await page.locator('.vue-flow').boundingBox())!
  expect(after.width).toBeCloseTo(before.width, 0)
})

for (const width of [375, 768, 1024, 1280, 1920, 2560]) {
  test(`at ${width} px the panel with nothing chosen lies ${width < 1024 ? 'under' : 'beside'} the drawing and nothing scrolls sideways`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 })
    await opened(page)
    await deleteOf(page).click()
    const heading = panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })
    await expect(heading).toBeVisible()

    const panel = (await panelOf(page).boundingBox())!
    expect(panel.x).toBeGreaterThanOrEqual(0)
    expect(panel.x + panel.width).toBeLessThanOrEqual(width + 0.5)

    if (width < 1024) {
      const list = (await page.getByRole('region', { name: 'The graph' }).boundingBox())!
      expect(panel.y).toBeGreaterThanOrEqual(list.y + list.height - 0.5)
    } else {
      const drawing = (await page.locator('.vue-flow').boundingBox())!
      expect(panel.x).toBeGreaterThanOrEqual(drawing.x + drawing.width - 0.5)
    }

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
}

// The drawing as a list of options, and the keys of the graph's column. The tests that follow store nothing.

const listboxOf = (page: Page) => page.getByRole('listbox', { name: 'The drawing' })
const optionOf = (page: Page, name: string) => listboxOf(page).getByRole('option', { name, exact: true })
const toListButton = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' })

/** The listbox names the card as its active option: its `aria-activedescendant` is the id the card's wrapper has. */
async function activeIs(page: Page, id: string): Promise<void> {
  const want = await cardOf(page, id).getAttribute('id')

  expect(want, `the card ${id} has an id`).toBeTruthy()
  await expect(listboxOf(page)).toHaveAttribute('aria-activedescendant', want!)
}

/** Whether the element that has the focus is outside the listbox (the listbox itself is not outside). */
async function focusIsOutsideTheList(page: Page): Promise<boolean> {
  return page.evaluate(() => {
    const here = document.activeElement

    return here !== null && here.closest('[role="listbox"]') === null
  })
}

test('the drawing is one tab stop, the list of options The drawing, whose active option is the chosen start; nothing inside it is ever focused', async ({ page }) => {
  await opened(page)
  await expect(listboxOf(page)).toHaveAttribute('aria-multiselectable', 'true')
  await expect(listboxOf(page).getByRole('option')).toHaveCount(5)

  await page.getByRole('button', { name: 'Show the nodes as a list' }).focus()
  await page.keyboard.press('Tab')
  await expect(undoOf(page)).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(redoOf(page)).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(deleteOf(page)).toBeFocused()
  // One more Tab passes Duplicate, which stands right of Delete on the bar since slice 2.
  await page.keyboard.press('Tab')
  await expect(barOf(page).getByRole('button', { name: 'Duplicate', exact: true })).toBeFocused()
  // And two more pass Copy and Paste, which stand after Duplicate since slice 4.
  await page.keyboard.press('Tab')
  await expect(barOf(page).getByRole('button', { name: 'Copy', exact: true })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(barOf(page).getByRole('button', { name: 'Paste', exact: true })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(listboxOf(page)).toBeFocused()
  await activeIs(page, 'start')
  await expect(optionOf(page, 'start Chat trigger out')).toHaveAttribute('aria-selected', 'true')
  await expect(listboxOf(page).locator('[aria-selected="true"]')).toHaveCount(1)
  await scan(page)

  await page.keyboard.press('Tab')
  expect(await focusIsOutsideTheList(page)).toBe(true)

  for (let i = 0; i < 12; i++) {
    await page.keyboard.press('Shift+Tab')

    if (await listboxOf(page).evaluate((list) => list === document.activeElement)) {
      continue
    }

    expect(await focusIsOutsideTheList(page)).toBe(true)
  }
})

// Deviation from the design's 6.3 sentence for an option's name (`decide, Agent, calls a model, 2 problems`), ruled by the
// controller: the name is the words the card draws, in the order it draws them, so that one who says what they sees says the name
// (WCAG 2.5.3, axe's label-content-name-mismatch). It is the card's own text, so it cannot drift from the drawing.
// The id leads, as the list's rows do; the hidden "calls a model" follows the type's words.
// Fails without: the spaces between the card's parts in NodeCard.vue (the words would run together), its text as the name, or the hidden words after the type's.
test('each option is named by the words its card draws, in order, with the model, the type and each port', async ({ page }) => {
  await opened(page)
  const options = listboxOf(page).getByRole('option')
  await expect(options).toHaveCount(5)

  for (const option of await options.all()) {
    const drawn = await option.evaluate((element) => (element.textContent ?? '').replace(/\s+/g, ' ').trim())
    expect(drawn.length).toBeGreaterThan(0)
    await expect(option).toHaveAccessibleName(drawn)
  }

  await expect(optionOf(page, 'answer Agent calls a model out')).toBeVisible()
  await expect(optionOf(page, 'route Condition declined else')).toBeVisible()
  await expect(optionOf(page, 'start Chat trigger out')).toBeVisible()
  await expect(optionOf(page, 'answered Output')).toBeVisible()
})

test('a press on bare ground focuses the drawing and draws the keyboard\'s ring on no card; the keys then draw it', async ({ page }) => {
  await opened(page)
  const ring = cards(page).locator('div[style*="outline"]')
  const frame = (await page.locator('.vue-flow').boundingBox())!

  // The ground at the bottom left, clear of every card and of the minimap and the zoom controls.
  await page.mouse.click(frame.x + 12, frame.y + frame.height - 130)
  // Fails without: the focus-visible test in gained() (the listbox's focus would draw the ring on the active card).
  await expect(listboxOf(page)).toBeFocused()
  await expect(ring).toHaveCount(0)

  await page.keyboard.press('ArrowDown')
  await expect(ring).toHaveCount(1)
})

test('a Discard after an add and a delete leaves the active card where the loss puts it, not on the node that came back', async ({ page }) => {
  await opened(page)
  await typeOf(page, 'Agent').click()
  await expect(cards(page)).toHaveCount(6)
  await choose(page, 'declined')
  await deleteOf(page).click()
  await expect(cardOf(page, 'declined')).toHaveCount(0)
  await cardOf(page, 'agent').click()
  await activeIs(page, 'agent')

  // Fails without: `props.renaming` in the watch of the order (the lost agent and the returned declined would read as a rename).
  page.once('dialog', (dialog) => void dialog.accept())
  await page.getByRole('button', { name: 'Discard edits' }).click()
  await expect(cardOf(page, 'declined')).toBeVisible()
  await expect(cardOf(page, 'agent')).toHaveCount(0)
  await activeIs(page, 'answered')
})

test('End brings a card that lies out of view into it', async ({ page }) => {
  await opened(page)
  const frame = (await page.locator('.vue-flow').boundingBox())!
  const inside = async (): Promise<boolean> => {
    const card = (await cardOf(page, 'answered').boundingBox())!

    return card.x >= frame.x - 0.5 && card.y >= frame.y - 0.5 && card.x + card.width <= frame.x + frame.width + 0.5 && card.y + card.height <= frame.y + frame.height + 0.5
  }

  // At this size the whole graph is shown: zoomed in until the last card is out of the drawing.
  for (let step = 0; step < 8 && (await inside()); step++) {
    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Zoom in' }).click()
    await still(cardOf(page, 'answered'))
  }

  expect(await inside(), 'answered lies outside the drawing before End').toBe(false)
  await listboxOf(page).focus()
  await page.keyboard.press('End')
  await activeIs(page, 'answered')
  // Fails without: reveal(to) in walk() (the active card would stay where it lies, out of the drawing).
  await expect.poll(inside).toBe(true)
})

// Fails without: walk() of GraphCanvas.vue or stepFocus() of drawingFocus.ts (reasoned, not tried by hand).
test('the arrows walk the cards along the route and only Space chooses; Enter opens the panel', async ({ page }) => {
  await opened(page)
  await listboxOf(page).focus()
  await activeIs(page, 'start')

  await page.keyboard.press('ArrowDown')
  await page.keyboard.press('ArrowDown')
  await activeIs(page, 'route')
  await expect(panelOf(page).getByRole('heading', { name: 'start', level: 2 })).toBeVisible()
  await expect(saidOf(page)).toHaveText('start chosen')

  await page.keyboard.press('End')
  await activeIs(page, 'answered')
  const frame = (await page.locator('.vue-flow').boundingBox())!
  const card = (await cardOf(page, 'answered').boundingBox())!
  expect(card.x).toBeGreaterThanOrEqual(frame.x - 0.5)
  expect(card.y).toBeGreaterThanOrEqual(frame.y - 0.5)
  expect(card.x + card.width).toBeLessThanOrEqual(frame.x + frame.width + 0.5)
  expect(card.y + card.height).toBeLessThanOrEqual(frame.y + frame.height + 0.5)

  await page.keyboard.press('ArrowDown')
  await activeIs(page, 'answered')

  await page.keyboard.press('Space')
  await expect(panelOf(page).getByRole('heading', { name: 'answered', level: 2 })).toBeVisible()
  await expect(saidOf(page)).toHaveText('answered chosen')
  await expect(listboxOf(page)).toBeFocused()
  await expect(optionOf(page, 'answered Output')).toHaveAttribute('aria-selected', 'true')

  await page.keyboard.press('ArrowUp')
  await page.keyboard.press('ArrowLeft')
  await activeIs(page, 'route')
  await page.keyboard.press('Enter')
  await expect(panelOf(page).getByRole('heading', { name: 'route', level: 2 })).toBeFocused()

  await listboxOf(page).focus()
  await page.keyboard.press('Home')
  await activeIs(page, 'start')
  await page.keyboard.press('ArrowUp')
  await activeIs(page, 'start')
  await scan(page)
})

test('at 900 px the drawing is scrolled into view when Delete this node puts the focus on it', async ({ page }) => {
  await opened(page, 'answered')
  await page.setViewportSize({ width: 900, height: 560 })
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight))

  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'answered')).toHaveCount(0)
  await expect(listboxOf(page)).toBeFocused()
  // Fails without: the scroll of focusDrawing() (with `preventScroll` the page stays scrolled to its end, and the drawing's top lies above the window).
  await expect.poll(async () => (await listboxOf(page).boundingBox())!.y).toBeGreaterThanOrEqual(-1)
})

test('a click that moves no focus of its own still puts the focus on the drawing, the card active', async ({ page }) => {
  await opened(page)
  const version = page.getByLabel('Version', { exact: true })
  await version.focus()
  await expect(version).toBeFocused()

  // A click sent to the card moves no native focus: the page puts it on the listbox itself.
  // Fails without: listbox.focus() in select() (the focus would stay on the version picker).
  await cardOf(page, 'route').dispatchEvent('click')
  await expect(listboxOf(page)).toBeFocused()
  await activeIs(page, 'route')
  await expect(panelOf(page).getByRole('heading', { name: 'route', level: 2 })).toBeVisible()
})

// Fails without: the order watch's afterLoss() of GraphCanvas.vue after the delete (reasoned, not tried by hand).
test('a node chosen from the panel is the active card, so that its delete leaves the active card after it', async ({ page }) => {
  await opened(page, 'route')
  await panelOf(page).getByRole('button', { name: /declined/ }).filter({ hasText: /^Go to/ }).click()
  await expect(panelOf(page).getByRole('heading', { name: 'declined', level: 2 })).toBeVisible()

  // Fails without: the watch of `selected` in GraphCanvas.vue (the active card would stay route, which is not lost).
  await deleteOf(page).click()
  await expect(cardOf(page, 'declined')).toHaveCount(0)
  await listboxOf(page).focus()
  await activeIs(page, 'answered')
})

test('a click on a card keeps the focus on the drawing; Delete then takes the card and the active option is the card after it', async ({ page }) => {
  await opened(page)
  await cardOf(page, 'answer').click()
  await expect(listboxOf(page)).toBeFocused()
  await activeIs(page, 'answer')
  await expect(panelOf(page).getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()

  await page.keyboard.press('Delete')
  await expect(cardOf(page, 'answer')).toHaveCount(0)
  await expect(cards(page)).toHaveCount(4)
  await expect(saidOf(page)).toHaveText(/^Deleted answer and its 2 connections\. .*Ctrl\+Z brings it back\.$/)
  await expect(listboxOf(page)).toBeFocused()
  await activeIs(page, 'route')
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  await scan(page)

  await page.keyboard.press('Control+Z')
  await expect(cardOf(page, 'answer')).toBeVisible()
  await expect(saidOf(page)).toHaveText('Undone: delete node answer.')
  await expect(listboxOf(page)).toBeFocused()
  await scan(page)
})

test('Control+Z, Control+Shift+Z and Control+Y undo and redo from the drawing, the bar and the list of nodes; Backspace deletes and keeps the address', async ({ page }) => {
  const sent = sentOf(page)
  await opened(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'declined' })

  await listboxOf(page).focus()
  await page.keyboard.press('Control+Z')
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
  await expect(leadsTo(page, 'else')).toHaveValue('answered')
  await page.keyboard.press('Control+Shift+Z')
  await expect(saidOf(page)).toHaveText('Redone: connect else to declined.')
  await page.keyboard.press('Control+Z')
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
  await page.keyboard.press('Control+Y')
  await expect(saidOf(page)).toHaveText('Redone: connect else to declined.')

  await undoOf(page).focus()
  await page.keyboard.press('Control+Z')
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
  await expect(undoOf(page)).toBeFocused()
  await page.keyboard.press('Control+Shift+Z')
  await expect(saidOf(page)).toHaveText('Redone: connect else to declined.')

  await toListButton(page).click()
  const row = page.locator('button[data-row="route"]')
  await expect(row).toBeVisible()
  await row.focus()
  await page.keyboard.press('Control+Z')
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
  await page.keyboard.press('Control+Y')
  await expect(saidOf(page)).toHaveText('Redone: connect else to declined.')
  await page.getByRole('button', { name: 'Show as a drawing' }).click()
  await expect(cards(page)).toHaveCount(5)

  const address = page.url()
  await cardOf(page, 'declined').click()
  await expect(listboxOf(page)).toBeFocused()
  // The key is taken by the page, not left to the browser (which went back on it once): a listener after the page's own sees it prevented.
  await page.evaluate(() => {
    const seen = window as unknown as { backspacePrevented: boolean | null }
    seen.backspacePrevented = null
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Backspace') {
        seen.backspacePrevented = event.defaultPrevented
      }
    })
  })
  // Fails without: event.preventDefault() in the page's onKey (tried: the key reached the document unprevented).
  await page.keyboard.press('Backspace')
  expect(await page.evaluate(() => (window as unknown as { backspacePrevented: boolean | null }).backspacePrevented)).toBe(true)
  await expect(cardOf(page, 'declined')).toHaveCount(0)
  await expect(saidOf(page)).toHaveText(/^Deleted declined/)
  expect(page.url()).toBe(address)
  expect(await settled(sent)).toEqual([])
})

test('Ctrl+Z typed on a layout whose letters are not Latin undoes', async ({ page }) => {
  // Fails without: the `event.code` answer of letterOf().
  await opened(page, 'route')
  await leadsTo(page, 'else').selectOption({ label: 'declined' })

  await listboxOf(page).focus()
  await page.evaluate(() =>
    document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'я', code: 'KeyZ', ctrlKey: true, bubbles: true, cancelable: true })),
  )
  await expect(saidOf(page)).toHaveText('Undone: connect else to declined.')
  await expect(leadsTo(page, 'else')).toHaveValue('answered')
})

// Every field named lies outside the graph's column, where the keys are not heard at all: this is a pin. keys.test.ts holds
// the guard for a field inside the column (a menu's search, slice 2).
test("Delete, Backspace and Control+Z in a field are the field's: five cards, the rename still there", async ({ page }) => {
  await opened(page)
  await rename(page, 'answer', 'writer')

  const unchanged = async () => {
    await expect(cards(page)).toHaveCount(5)
    await expect(cardOf(page, 'writer')).toBeVisible()
    await expect(cardOf(page, 'answer')).toHaveCount(0)
  }
  await unchanged()

  await idField(page).fill('xyz')
  await page.keyboard.press('End')
  await page.keyboard.press('Backspace')
  await expect(idField(page)).toHaveValue('xy')
  await page.keyboard.press('Home')
  await page.keyboard.press('Delete')
  await expect(idField(page)).toHaveValue('y')
  await page.keyboard.press('Control+Z')
  await unchanged()
  await idField(page).fill('writer')

  await instructions(page).fill('Hello')
  await page.keyboard.press('Home')
  await page.keyboard.press('Delete')
  await expect(instructions(page)).toHaveValue('ello')
  await page.keyboard.press('Backspace')
  await page.keyboard.press('Control+Z')
  await unchanged()

  await choose(page, 'route')

  for (const key of ['Delete', 'Backspace', 'Control+Z']) {
    await leadsTo(page, 'else').focus()
    await page.keyboard.press(key)
    await unchanged()
  }

  const search = page.getByLabel('Add a node', { exact: true })
  await search.fill('out')
  await page.keyboard.press('Backspace')
  await expect(search).toHaveValue('ou')
  await page.keyboard.press('Control+Z')
  await page.keyboard.press('Delete')
  await unchanged()

  await page.getByLabel('Version').focus()

  for (const key of ['Delete', 'Backspace', 'Control+Z']) {
    await page.keyboard.press(key)
    await unchanged()
  }

  await expect(panelOf(page).getByRole('heading', { name: 'route', level: 2 })).toBeVisible()
})

test.describe('a key the reader may not use says why', () => {
  test.describe('as one who may only view', () => {
    test.use({ extraHTTPHeaders: VIEWER })

    test('Delete and Control+Z in the drawing say that the version may not be edited, and the five cards stay', async ({ page }) => {
      await opened(page)
      await listboxOf(page).focus()

      await page.keyboard.press('Delete')
      await expect(saidOf(page)).toHaveText('You may not edit this version.')
      await expect(cards(page)).toHaveCount(5)

      await page.keyboard.press('ArrowDown')
      await expect(saidOf(page)).toHaveText('You may not edit this version.')
      await page.keyboard.press('Control+Shift+Z')
      await expect(saidOf(page)).toHaveText('You may not edit this version.')

      await page.keyboard.press('Control+Z')
      await expect(saidOf(page)).toHaveText('You may not edit this version.')
      await expect(cards(page)).toHaveCount(5)
      await scan(page)
    })
  })

  test.describe('as one who may only arrange', () => {
    test.use({ extraHTTPHeaders: ARRANGER })

    test('Delete says so and Control+Z undoes a tidy', async ({ page }) => {
      const layouts = await layoutsOf(page)
      await opened(page)
      await page.getByRole('button', { name: 'Tidy up', exact: true }).click()
      await expect.poll(() => layouts.length).toBe(1)
      await listboxOf(page).focus()

      await page.keyboard.press('Delete')
      await expect(saidOf(page)).toHaveText('You may not edit this version.')
      await expect(cards(page)).toHaveCount(5)

      await page.keyboard.press('Control+Z')
      await expect(saidOf(page)).toHaveText('Undone: tidy up.')
      await expect.poll(() => layouts.length).toBe(2)
      expect(layouts[1]).toEqual(SEEDED)
    })
  })

  test('as one who may edit a version this application cannot run, Delete says that it cannot be edited here', async ({ page }) => {
    // The first arrangement of `stored` is graph.spec.ts's to save: answered here, it is not stored, whichever runs first.
    await layoutsOf(page)
    await page.goto('/plexus/flows/stored/versions/1')
    await expect(cards(page)).toHaveCount(2)
    await expect(saidOf(page)).toBeVisible()
    await cards(page).first().click()
    await expect(listboxOf(page)).toBeFocused()

    await page.keyboard.press('Delete')
    await expect(saidOf(page)).toHaveText('This version cannot be edited here: this application cannot run it.')
    await expect(cards(page)).toHaveCount(2)
  })
})

// A pin: tried with the rename branch of the watch of `order` taken out, it still passes, since the chosen node is the active card
// and follows its rename by the watch of `selected`. The branch is shown needed (and gated) by the Discard test above.
test('a renamed card stays the active one under its new id, and so does its undo', async ({ page }) => {
  await opened(page)
  await cardOf(page, 'answer').click()
  await activeIs(page, 'answer')

  await rename(page, 'answer', 'writer')
  await activeIs(page, 'writer')
  await expect(listboxOf(page).getByRole('option', { name: /writer Agent/ })).toBeVisible()

  await undoOf(page).click()
  await expect(cardOf(page, 'answer')).toBeVisible()
  await activeIs(page, 'answer')
})

// Fails without: the `deleteTip(null)` said by onKey() in Canvas.vue (reasoned, not tried by hand).
test('Delete with a card active and nothing chosen says Choose a node first', async ({ page }) => {
  await opened(page, 'answered')
  await deleteOf(page).click()
  await expect(panelOf(page).getByRole('heading', { name: 'Nothing chosen', level: 2 })).toBeVisible()
  await listboxOf(page).focus()

  await page.keyboard.press('Delete')
  await expect(saidOf(page)).toHaveText('Choose a node first.')
  await expect(cards(page)).toHaveCount(4)
})

// Fails without: `role="listbox"` and `tabindex` drawn only on the canvas in GraphCanvas.vue (reasoned, not tried by hand).
test('the map of the versions page has no list of options and no tab stop', async ({ page }) => {
  await page.goto('/plexus/flows/sketch/versions')
  await expect(page.locator('.plexus-map .vue-flow__node').first()).toBeVisible()
  await expect(page.getByRole('listbox')).toHaveCount(0)
  await expect(page.locator('.plexus-map [tabindex="0"]')).toHaveCount(0)
  await expect(page.locator('.plexus-map [role="option"]')).toHaveCount(0)
})

for (const width of [375, 1024, 1920]) {
  test(`at ${width} px the drawing (or the list) with the focus lies inside the window and axe finds nothing`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 })
    await opened(page)

    if (await listboxOf(page).isVisible()) {
      await listboxOf(page).focus()
      await expect(listboxOf(page)).toBeFocused()
    } else {
      await page.getByRole('button', { name: /^start /, exact: false }).first().focus()
    }

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
}
