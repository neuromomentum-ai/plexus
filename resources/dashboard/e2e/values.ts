import type { Locator } from '@playwright/test'

// The helpers of a text with values (ValueText.vue), an editor and no textarea: what `fill()` and `toHaveValue()` were
// to a textarea.

/** Replaces the whole text of the field by `text`, as `fill()` does: the field is focused, its text chosen whole and emptied, and the text given at once. */
export async function typeInto(field: Locator, text: string): Promise<void> {
  await field.focus()
  await field.press('ControlOrMeta+a')
  await field.press('Delete')

  if (text !== '') {
    await field.page().keyboard.insertText(text)
  }
}

/**
 * The field's text as a version would store it, placeholders in braces. It is read from the editor's document, which the
 * box holding the editor gives as `storedText`: the view draws only the lines in sight, so its elements may hold less.
 */
export async function storedTextOf(field: Locator): Promise<string> {
  return field.evaluate((element) => {
    const box = element.closest('.value-text') as (Element & { storedText?: string }) | null

    if (box?.storedText === undefined) {
      throw new Error('This is no text with values.')
    }

    return box.storedText
  })
}

/** Presses in the box the editor is drawn in, a little above its bottom edge: under the last line of a short text. */
export async function pressUnder(field: Locator): Promise<void> {
  const box = field.locator('xpath=ancestor::div[contains(concat(" ", normalize-space(@class), " "), " cm-editor ")]')
  const { width, height } = (await box.boundingBox())!
  await box.click({ position: { x: width / 2, y: height - 6 } })
}
