import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Request } from '@playwright/test'
import { pressUnder, storedTextOf, typeInto } from './values'
import { listOf, opened, panelOf, promptOf, testsOfBothEngines } from './values-both'

// A text with values in a node's panel (ValueText.vue), in chromium, on the seeded flow `editable`
// (workbench/database/seeders/DemoSeeder.php): a chat trigger, the agent `answer`, the condition `route` and the outputs
// `declined` and `answered`, one version. It saves nothing. The tests written once for both engines are in
// values-both.ts; values-webkit.spec.ts runs them in webkit.

testsOfBothEngines()

const INPUT = '{{ input.text }}'
const INPUT_WORDS = 'input › text'
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const CLIP_KEY = 'plexus:clipboard'

const cardOf = (page: Page, id: string): Locator => page.locator(`.vue-flow__node[data-id="${id}"]`)
const textOf = (page: Page): Locator => panelOf(page).getByRole('textbox', { name: 'Text', exact: true })
const barOf = (page: Page): Locator => page.getByRole('toolbar', { name: 'Edit the drawing' })
const piecesIn = (field: Locator): Locator => field.locator('.cm-piece')
const isCheck = (request: Request): boolean => request.method() === 'POST' && /\/plexus\/api\/graphs\/check$/.test(request.url())
const isSave = (request: Request): boolean => request.method() === 'POST' && /\/plexus\/api\/flows\/editable\/versions$/.test(request.url())

/** Chooses the card of `id` on the drawing fitted to the view, so that no panel covers it; its panel open. */
async function chosen(page: Page, id: string): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
  await cardOf(page, id).getByText(id, { exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Puts the caret at the end of the field by a press in its bottom right corner, past its words and its pieces. */
async function atEnd(field: Locator): Promise<void> {
  const box = (await field.boundingBox())!
  await field.click({ position: { x: box.width - 4, y: box.height - 4 } })
}

/** Every request from now on that is neither a GET nor a check of the graph. */
function writesOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => request.method() !== 'GET' && !isCheck(request) && sent.push(request))

  return sent
}

/** The panel's scroll sideways, and the page's. */
async function sideways(page: Page): Promise<{ panel: number; page: number }> {
  const panel = await panelOf(page).evaluate((element) => element.scrollWidth - element.clientWidth)
  const whole = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

  return { panel, page: whole }
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).include('aside').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map((violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`)

  expect(lines, lines.join('\n')).toEqual([])
}

// Fails without: a press on a piece giving its range to the list, whose value takes its place.
test('a press on a piece opens the list, and the value chosen takes its place', async ({ page }) => {
  await opened(page)
  const prompt = promptOf(page)
  await typeInto(prompt, `Sort ${INPUT} now`)

  await piecesIn(prompt).first().locator('span').first().click()
  await expect(listOf(page)).toBeVisible()
  await listOf(page).getByRole('textbox', { name: 'Key' }).first().fill('order')
  await listOf(page).getByRole('button', { name: 'Use this key' }).first().click()

  expect(await storedTextOf(prompt)).toBe('Sort {{ input.order }} now')
  await expect(piecesIn(prompt)).toHaveCount(1)
})

// Fails without: the copy of the view, which carries the document's text, and a copy of nothing left to the browser.
test("copy and paste carry the placeholders in braces; cut empties the field; a copy of nothing leaves the clipboard as it was", async ({ page }) => {
  await opened(page)
  const prompt = promptOf(page)
  const instructions = panelOf(page).getByLabel('Instructions', { exact: true })
  // What the clipboard holds, read by a paste into the agent's Instructions, a textarea, which is then put back.
  const clipboard = async (): Promise<string> => {
    const was = await instructions.inputValue()
    await instructions.fill('')
    await instructions.press('ControlOrMeta+v')
    const held = await instructions.inputValue()
    await instructions.fill(was)

    return held
  }
  await typeInto(prompt, `Hi ${INPUT} there`)

  await prompt.press('ControlOrMeta+a')
  await prompt.press('ControlOrMeta+c')
  expect(await clipboard()).toBe(`Hi ${INPUT} there`)

  await chosen(page, 'answered')
  await textOf(page).click()
  await textOf(page).press('ControlOrMeta+a')
  await textOf(page).press('ControlOrMeta+v')
  expect(await storedTextOf(textOf(page))).toBe(`Hi ${INPUT} there`)
  await expect(piecesIn(textOf(page))).toHaveCount(1)
  await expect(piecesIn(textOf(page)).first()).toContainText(INPUT_WORDS)

  await textOf(page).press('ControlOrMeta+a')
  await textOf(page).press('ControlOrMeta+x')
  expect(await storedTextOf(textOf(page))).toBe('')

  await typeInto(textOf(page), 'Words')
  await textOf(page).press('ControlOrMeta+c')
  await chosen(page, 'answer')
  expect(await clipboard()).toBe(`Hi ${INPUT} there`)
})

// Fails without: the button of a piece, and the piece the caret comes to said in the live region.
test("a piece's own button takes it out, and the caret coming to a piece is said", async ({ page }) => {
  await opened(page)
  const prompt = promptOf(page)
  await typeInto(prompt, `Say ${INPUT}`)

  await page.keyboard.press('ArrowLeft')
  await expect(prompt.locator('xpath=ancestor::*[contains(@class, "cm-editor")]').locator('.cm-announced')).toHaveText(`${INPUT_WORDS}, a value of the run`)

  await prompt.getByRole('button', { name: `Remove ${INPUT_WORDS}` }).click()
  expect(await storedTextOf(prompt)).toBe('Say ')
  await expect(prompt).toBeFocused()
})

// Fails without: the note of a node not on every way, and the look of each piece asked again when the check answers.
test('a piece of a node not every run passes says so once; the node removed, its pieces are gone once the check answers', async ({ page }) => {
  // Tall and wide enough that the pasted card stands clear of the minimap.
  await page.setViewportSize({ width: 1600, height: 1000 })
  await opened(page)
  // The agent `sort`, put in from the tab's clipboard, between the condition's `declined` port and `answered`.
  const clip = {
    plexus: 'nodes',
    v: 1,
    source: { flow: { slug: 'editable', name: 'Editable' }, version: { id: 1, number: 1 } },
    nodes: [{ id: 'sort', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: { instructions: 'Sort it.' }, at: { x: 0, y: 0 } }],
    edges: [],
  }
  await page.evaluate(([key, value]) => window.sessionStorage.setItem(key, value), [CLIP_KEY, JSON.stringify(clip)] as const)
  await page.reload()
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await chosen(page, 'route')
  await page.keyboard.press('ControlOrMeta+v')
  await expect(page.locator('.vue-flow__node')).toHaveCount(6)

  await chosen(page, 'route')
  await panelOf(page).getByLabel('declined leads to', { exact: true }).selectOption('sort')
  await chosen(page, 'sort')
  await panelOf(page).getByLabel('out leads to', { exact: true }).selectOption('answered')

  await chosen(page, 'answered')
  await typeInto(textOf(page), 'Sorted: ')
  await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
  await listOf(page).getByRole('listbox', { name: 'sort, an agent' }).getByRole('option', { name: /^text/ }).click()
  await page.keyboard.type(' and ')
  await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
  await listOf(page).getByRole('listbox', { name: 'sort, an agent' }).getByRole('option', { name: /^text/ }).click()
  const line = panelOf(page).getByText('Not every run passes sort before this node; where it has not run, this is empty.', { exact: true })
  await expect(line).toHaveCount(1)

  await chosen(page, 'sort')
  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await chosen(page, 'answered')
  await expect(piecesIn(textOf(page))).toHaveCount(2)
  await expect(textOf(page).locator('.cm-piece-gone')).toHaveCount(2)
  await expect(panelOf(page).getByRole('alert').filter({ hasText: 'Text reads sort › text, and the graph has no node sort' })).toHaveCount(1)
})

// Fails without: the node's problems said under the field that holds their path, a placeholder broken across lines among them.
test('a pasted placeholder of no node is gone once the check answers, its line stands under the field, and the save is refused; one broken across lines stays words', async ({ page }) => {
  await opened(page)
  const writes = writesOf(page)
  const prompt = promptOf(page)
  const instructions = panelOf(page).getByLabel('Instructions', { exact: true })
  await instructions.fill('Hi {{ nodes.gone.x }}')
  await instructions.press('ControlOrMeta+a')
  await instructions.press('ControlOrMeta+c')
  await instructions.fill('Answer from the documents in one short paragraph.')

  await typeInto(prompt, '')
  await prompt.press('ControlOrMeta+v')
  expect(await storedTextOf(prompt)).toBe('Hi {{ nodes.gone.x }}')
  await expect(prompt.locator('.cm-piece-gone')).toHaveCount(1)
  await expect(panelOf(page).getByRole('alert').filter({ hasText: 'Prompt reads gone › x, and the graph has no node gone' })).toBeVisible()
  const save = page.getByRole('button', { name: 'Save as version 2', exact: true })
  await expect(save).toHaveAttribute('aria-disabled', 'true')
  await save.click({ force: true })
  await expect(page.getByText("Mend the graph's problems to save.", { exact: true })).toBeVisible()
  expect(writes.filter(isSave)).toEqual([])

  await typeInto(prompt, 'Hi {{\n nodes.gone.x }}')
  expect(await storedTextOf(prompt)).toBe('Hi {{\n nodes.gone.x }}')
  await expect(piecesIn(prompt)).toHaveCount(0)
  await expect(panelOf(page).getByRole('alert').filter({ hasText: 'Prompt reads gone › x, and the graph has no node gone' })).toBeVisible()
})

test.describe('Undo and Redo', () => {
  /** The Prompt's text after an Undo or a Redo, once the panel is drawn again. */
  const after = async (prompt: Locator, text: string): Promise<void> => {
    await expect.poll(() => storedTextOf(prompt)).toBe(text)
  }

  // Fails without: Undo and Redo of the field given to the canvas, and the focus put back after the form is drawn again.
  test('Ctrl+Z in the field takes back the last piece and keeps the focus and the caret there; Ctrl+Y puts it back', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await atEnd(prompt)
    await page.keyboard.type(' Hi ')
    await page.waitForTimeout(1_200)
    await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
    await listOf(page).getByRole('option', { name: /^text/ }).first().click()
    await after(prompt, `${INPUT} Hi ${INPUT}`)

    await page.keyboard.press('Control+z')
    await after(prompt, `${INPUT} Hi `)
    await expect(prompt).toBeFocused()

    await page.keyboard.press('Control+y')
    await after(prompt, `${INPUT} Hi ${INPUT}`)
    await expect(prompt).toBeFocused()

    await page.keyboard.press('Control+z')
    await page.keyboard.type('!')
    await after(prompt, `${INPUT} Hi !`)
  })

  // Fails without: an Undo or a Redo asked in the wide view opening it again when the panel is drawn, caret in place.
  test('Ctrl+Z in the wide view takes back the last piece and leaves the wide view open with the caret there; Ctrl+Y puts it back', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await panelOf(page).getByRole('button', { name: 'Open Prompt wide', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'answer: Prompt' })
    const wide = dialog.getByRole('textbox', { name: 'answer: Prompt' })
    await atEnd(wide)
    await page.keyboard.type(' Hi ')
    await page.waitForTimeout(1_200)
    await dialog.getByRole('button', { name: 'Insert a value', exact: true }).click()
    await dialog.getByRole('dialog', { name: 'Choose a value' }).getByRole('option', { name: /^text/ }).first().click()
    await after(prompt, `${INPUT} Hi ${INPUT}`)

    await page.keyboard.press('Control+z')
    await after(prompt, `${INPUT} Hi `)
    await expect(dialog).toBeVisible()
    await expect(wide).toBeFocused()

    await page.keyboard.press('Control+y')
    await after(prompt, `${INPUT} Hi ${INPUT}`)
    await expect(wide).toBeFocused()

    await page.keyboard.press('Control+z')
    await page.keyboard.type('!')
    await expect.poll(() => storedTextOf(wide)).toBe(`${INPUT} Hi !`)
    await dialog.getByRole('button', { name: 'Done', exact: true }).click()
    await after(prompt, `${INPUT} Hi !`)
    await expect(prompt).toBeFocused()
  })

  // Fails without: the seal after a second with no key, so that one Undo takes back one stretch of typing.
  test("typing, a pause of more than a second and more typing are two steps; the edit bar's Undo takes them back the same", async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await atEnd(prompt)
    await page.keyboard.type(' one')
    await page.waitForTimeout(1_200)
    await page.keyboard.type(' two')
    await after(prompt, `${INPUT} one two`)

    await page.keyboard.press('Control+z')
    await after(prompt, `${INPUT} one`)
    await page.keyboard.press('Control+z')
    await after(prompt, INPUT)

    await page.keyboard.press('Control+y')
    await page.keyboard.press('Control+y')
    await after(prompt, `${INPUT} one two`)
    await barOf(page).getByRole('button', { name: 'Undo', exact: true }).click()
    await after(prompt, `${INPUT} one`)
    await barOf(page).getByRole('button', { name: 'Undo', exact: true }).click()
    await after(prompt, INPUT)
  })
})

// Fails without: the wide view's words as tall as the editor its dialog stretches, far taller than the field's rows.
test('in the wide view a press far under the last line puts the caret at the end of the words', async ({ page }) => {
  await opened(page)
  await typeInto(promptOf(page), 'One')
  await panelOf(page).getByRole('button', { name: 'Open Prompt wide', exact: true }).click()
  const wide = page.getByRole('dialog', { name: 'answer: Prompt' }).getByRole('textbox', { name: 'answer: Prompt' })
  await wide.blur()

  await pressUnder(wide)

  await expect(wide).toBeFocused()
  await page.keyboard.type(' two')
  expect(await storedTextOf(wide)).toBe('One two')
})

// Fails without: the slot of WideEditor holding a second editor on the same text, which the field follows.
test('"Open wide" shows the same text and pieces, and a piece put in there is in the field when it closes', async ({ page }) => {
  await opened(page)
  const prompt = promptOf(page)
  await typeInto(prompt, `Sort ${INPUT} now`)

  await panelOf(page).getByRole('button', { name: 'Open Prompt wide', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'answer: Prompt' })
  const wide = dialog.getByRole('textbox', { name: 'answer: Prompt' })
  expect(await storedTextOf(wide)).toBe(`Sort ${INPUT} now`)
  await expect(piecesIn(wide)).toHaveCount(1)

  await wide.click()
  await page.keyboard.press('ArrowDown')
  await dialog.getByRole('button', { name: 'Insert a value', exact: true }).click()
  await dialog.getByRole('dialog', { name: 'Choose a value' }).getByRole('option', { name: /^text/ }).first().click()
  await dialog.getByRole('button', { name: 'Done', exact: true }).click()

  expect(await storedTextOf(prompt)).toBe(`Sort ${INPUT} now${INPUT}`)
  await expect(piecesIn(prompt)).toHaveCount(2)
})

// A pin: composing is the view's own; no piece beside the caret breaks it.
test('text an input method composes beside a piece ends as that text beside the piece, the piece whole', async ({ page }) => {
  await opened(page)
  const prompt = promptOf(page)
  await typeInto(prompt, `Say ${INPUT}`)
  const cdp = await page.context().newCDPSession(page)

  await cdp.send('Input.imeSetComposition', { text: 'に', selectionStart: 1, selectionEnd: 1 })
  await cdp.send('Input.imeSetComposition', { text: 'にほ', selectionStart: 2, selectionEnd: 2 })
  await cdp.send('Input.insertText', { text: 'にほん' })

  await expect.poll(() => storedTextOf(prompt)).toBe(`Say ${INPUT}にほん`)
  await expect(piecesIn(prompt)).toHaveCount(1)
})

// A pin: the view draws only the lines in sight, so a long text keeps up with the keys.
test('a prompt of 10,000 characters with twenty pieces keeps every one of 50 keys typed at its end', async ({ page }) => {
  await opened(page)
  const prompt = promptOf(page)
  const words = 'word '.repeat(97)
  const long = Array.from({ length: 20 }, () => `${words}${INPUT} `).join('')
  await typeInto(prompt, long)
  const keys = 'abcdefghij'.repeat(5)

  await page.keyboard.type(keys)

  expect(await storedTextOf(prompt)).toBe(`${long}${keys}`)
  expect(long.length).toBeGreaterThanOrEqual(10_000)
})

test.describe('the panel of a viewer', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  // Fails without: the registry read for one who may only view, so the stored text
  // with values is drawn with its pieces, read only. A pin: one who may not edit is given no field.
  test('draws the stored text with values with its pieces, and holds no field to edit', async ({ page }) => {
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(page.locator('.vue-flow__node')).toHaveCount(5)
    await chosen(page, 'answered')

    await expect(panelOf(page).locator('[data-path]')).toHaveCount(1)
    await expect(panelOf(page).locator('[data-path]')).toContainText('answer')
    await expect(panelOf(page).locator('[contenteditable="true"], textarea, input, select')).toHaveCount(0)
    await scan(page)
  })
})

test.describe('the panel of one who may arrange but not edit', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  // The registry is not read for one who arranges, so this panel has no form to tell a text with values by: the stored
  // text is shown as it is stored. A pin: one who may not edit is given no field.
  test('shows the stored text as stored, and holds no field to edit', async ({ page }) => {
    await page.goto('/plexus/flows/editable/versions/1')
    await expect(page.locator('.vue-flow__node')).toHaveCount(5)
    await chosen(page, 'answered')

    await expect(panelOf(page).getByRole('definition').filter({ hasText: '{{ nodes.answer.structured.text }}' })).toBeVisible()
    await expect(panelOf(page).locator('[data-path]')).toHaveCount(0)
    await expect(panelOf(page).locator('[contenteditable="true"], textarea, input, select')).toHaveCount(0)
  })
})

// Fails without: the list as wide as its box under 640 px, and the pieces wrapping inside the editor.
test('at 375 px the pieces wrap with the words, the list is as wide as the panel, and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await page.goto('/plexus/flows/editable/versions/1')
  const row = page.getByRole('button', { name: 'answer Agent' })
  await expect(row.or(cardOf(page, 'answer'))).toBeVisible()
  await ((await row.isVisible()) ? row.click() : cardOf(page, 'answer').click({ position: { x: 20, y: 40 } }))
  const prompt = promptOf(page)
  await typeInto(prompt, `${'A long line of words '.repeat(4)}${INPUT} ${'and more '.repeat(6)}{{ nodes.answer.structured.text }} end`)

  const editor = prompt.locator('xpath=ancestor::*[contains(@class, "cm-editor")]')
  expect(await editor.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
  await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
  const list = await listOf(page).boundingBox()
  const field = await editor.boundingBox()
  expect(Math.abs(list!.width - field!.width)).toBeLessThanOrEqual(2)
  const { panel, page: whole } = await sideways(page)
  expect(panel).toBeLessThanOrEqual(0)
  expect(whole).toBeLessThanOrEqual(0)
})

for (const width of [375, 768, 1280, 1920, 2560]) {
  // Fails without: the list kept to the width of its box, at most 360 px, in a panel narrower than that.
  test(`at ${width} px the panel with the list open scrolls nowhere sideways`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await page.goto('/plexus/flows/editable/versions/1')
    const row = page.getByRole('button', { name: 'answer Agent' })
    await expect(row.or(cardOf(page, 'answer'))).toBeVisible()
    await ((await row.isVisible()) ? row.click() : cardOf(page, 'answer').click({ position: { x: 20, y: 40 } }))
    await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
    await expect(listOf(page)).toBeVisible()

    const { panel, page: whole } = await sideways(page)
    expect(panel).toBeLessThanOrEqual(0)
    expect(whole).toBeLessThanOrEqual(0)
  })
}

// Fails without: a name for each piece's button, and the box's aria-controls only while a listbox is drawn.
test('axe finds nothing in the panel with the list open and closed', async ({ page }) => {
  await opened(page)
  await typeInto(promptOf(page), `Sort ${INPUT} now`)
  await scan(page)

  await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
  await expect(listOf(page)).toBeVisible()
  await scan(page)
})
