import { expect, test, type Locator, type Page } from '@playwright/test'
import { pressUnder, storedTextOf, typeInto } from './values'

// The tests of a text with values that run in both engines: values.spec.ts runs them in chromium and
// values-webkit.spec.ts in webkit. Each opens the agent `answer` of the seeded flow `editable` and edits its Prompt,
// whose default reads `{{ input.text }}`; none saves.

export const CANVAS = '/plexus/flows/editable/versions/1'
export const panelOf = (page: Page): Locator => page.getByRole('complementary')
export const promptOf = (page: Page): Locator => panelOf(page).getByRole('textbox', { name: 'Prompt', exact: true })
export const listOf = (page: Page): Locator => panelOf(page).getByRole('dialog', { name: 'Choose a value' })

const INPUT = '{{ input.text }}'

/** Opens version 1 of `editable` and chooses the card of `id`, as one who may change. */
export async function opened(page: Page, id = 'answer'): Promise<void> {
  await page.goto(CANVAS)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await page.locator(`.vue-flow__node[data-id="${id}"]`).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

export function testsOfBothEngines(): void {
  // Fails without: the list opened by two braces typed, and on its close the braces kept as words and the focus given back.
  test('typing {{ opens the list at the caret; Escape keeps the braces as words; a row chosen after a new {{ takes its place alone', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await typeInto(prompt, 'Hello ')

    await page.keyboard.type('{{')
    await expect(listOf(page)).toBeVisible()
    await expect(listOf(page).getByRole('combobox', { name: 'Find a value' })).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(listOf(page)).toHaveCount(0)
    await expect(prompt).toBeFocused()
    expect(await storedTextOf(prompt)).toBe('Hello {{')

    // The braces kept stay words; the new pair asks, and the choice takes its place alone.
    await page.keyboard.type('{{')
    await listOf(page).getByRole('option', { name: /^text/ }).first().click()
    expect(await storedTextOf(prompt)).toBe(`Hello {{${INPUT}`)
    await expect(prompt.locator('.cm-piece')).toHaveCount(1)
  })

  // Fails without: the editor's words as tall as its box, so that a press under the last line lands in them.
  test('a press in the empty part of the box, under its last line, puts the caret at the end of the words', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await typeInto(prompt, 'One')
    await prompt.blur()

    await pressUnder(prompt)

    await expect(prompt).toBeFocused()
    await page.keyboard.type(' two')
    expect(await storedTextOf(prompt)).toBe('One two')
  })

  // Fails without: the keys the editor binds on the view's own moves, and Home and End by the line of the text.
  test('the keys no package of the library gives here: Enter, the arrows, Home, End, a word back, Shift over a piece, select all, Tab', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await typeInto(prompt, `One\nTwo ${INPUT}\nThree\nFour`)

    await page.keyboard.press('Enter')
    expect(await storedTextOf(prompt)).toBe(`One\nTwo ${INPUT}\nThree\nFour\n`)
    await page.keyboard.press('Backspace')

    await page.keyboard.press('ArrowUp')
    await page.keyboard.type('U')
    expect(await storedTextOf(prompt)).toBe(`One\nTwo ${INPUT}\nThreUe\nFour`)
    await page.keyboard.press('ArrowDown')
    await page.keyboard.type('D')
    expect(await storedTextOf(prompt)).toBe(`One\nTwo ${INPUT}\nThreUe\nFourD`)

    await page.keyboard.press('Home')
    await page.keyboard.type('H')
    await page.keyboard.press('End')
    await page.keyboard.type('E')
    expect(await storedTextOf(prompt)).toBe(`One\nTwo ${INPUT}\nThreUe\nHFourDE`)

    // On the line of the piece: from its end a word back stops before the piece, never inside it.
    await page.keyboard.press('ArrowUp')
    await page.keyboard.press('ArrowUp')
    await page.keyboard.press('End')
    await page.keyboard.press('Control+ArrowLeft')
    await page.keyboard.type('W')
    expect(await storedTextOf(prompt)).toBe(`One\nTwo W${INPUT}\nThreUe\nHFourDE`)

    // Shift and the right arrow from before the piece hold it whole: what is typed takes its place.
    await page.keyboard.press('Shift+ArrowRight')
    await page.keyboard.type('S')
    expect(await storedTextOf(prompt)).toBe('One\nTwo WS\nThreUe\nHFourDE')

    // Select all and Delete take the words and the pieces.
    await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
    await listOf(page).getByRole('option', { name: /^text/ }).first().click()
    expect(await storedTextOf(prompt)).toBe(`One\nTwo WS${INPUT}\nThreUe\nHFourDE`)
    await page.keyboard.press('ControlOrMeta+a')
    await page.keyboard.press('Delete')
    expect(await storedTextOf(prompt)).toBe('')

    await page.keyboard.press('Tab')
    await expect(prompt).not.toBeFocused()
  })

  // Fails without: the pieces as atomic ranges, and deleteBackward() and deleteForward(), which take a piece whole.
  test('the caret steps over a piece in one press, Backspace takes it whole, at the start, at the end and side by side', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await typeInto(prompt, `${INPUT}${INPUT} and ${INPUT}`)

    // Home and End go past the pieces that begin and end the line.
    await page.keyboard.press('Home')
    await page.keyboard.type('h')
    await page.keyboard.press('End')
    await page.keyboard.type('e')
    expect(await storedTextOf(prompt)).toBe(`h${INPUT}${INPUT} and ${INPUT}e`)
    await page.keyboard.press('Backspace')
    await page.keyboard.press('Home')
    await page.keyboard.press('Delete')
    await page.keyboard.press('End')

    await page.keyboard.press('ArrowLeft')
    await page.keyboard.type('a')
    expect(await storedTextOf(prompt)).toBe(`${INPUT}${INPUT} and a${INPUT}`)

    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Backspace')
    expect(await storedTextOf(prompt)).toBe(`${INPUT}${INPUT} and a`)

    await page.keyboard.press('Home')
    await page.keyboard.press('ArrowRight')
    await page.keyboard.type('b')
    expect(await storedTextOf(prompt)).toBe(`${INPUT}b${INPUT} and a`)
    await page.keyboard.press('Backspace')
    await page.keyboard.press('Backspace')
    expect(await storedTextOf(prompt)).toBe(`${INPUT} and a`)

    await page.keyboard.press('Home')
    await page.keyboard.press('Delete')
    expect(await storedTextOf(prompt)).toBe(' and a')
  })

  // Fails without: the list kept open while a press inside it is held, so that the press on "Use this key" acts in WebKit.
  test('a key named by hand under a source that names none is put in by "Use this key"', async ({ page }) => {
    await opened(page)
    const prompt = promptOf(page)
    await typeInto(prompt, 'Order ')
    await panelOf(page).getByRole('button', { name: 'Insert a value', exact: true }).click()
    await listOf(page).getByRole('textbox', { name: 'Key' }).first().fill('order')

    await listOf(page).getByRole('button', { name: 'Use this key' }).first().click()

    await expect(listOf(page)).toHaveCount(0)
    expect(await storedTextOf(prompt)).toBe('Order {{ input.order }}')
  })
}
