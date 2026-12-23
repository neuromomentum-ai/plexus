import { expect, type Locator, type Page } from '@playwright/test'

/** Nothing shown in the box ends beyond its right edge, and neither the box, a scroller in it nor the page scrolls sideways. */
export async function fits(page: Page, box: Locator): Promise<void> {
  const found = await box.evaluate((one) => {
    const edge = one.getBoundingClientRect().right
    const shown = [...one.querySelectorAll('*')].filter((inner) => inner.checkVisibility())
    const scrollers = shown.filter((inner) => ['auto', 'scroll'].includes(getComputedStyle(inner).overflowX))

    return {
      beyond: shown
        .filter((inner) => inner.getBoundingClientRect().right > edge + 1)
        .map((inner) => `${inner.tagName.toLowerCase()}: ${inner.textContent.trim().slice(0, 40)}`),
      box: Math.max(0, ...[one, ...scrollers].map((scroller) => scroller.scrollWidth - scroller.clientWidth)),
      page: Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth),
    }
  })

  expect(found, `at ${page.viewportSize()!.width} px`).toEqual({ beyond: [], box: 0, page: 0 })
}

/** The box shows its list of rows or its table, a screen reader finds that one alone, and Tab stops at the table's scroller but at no box of a list. */
export async function oneDrawing(box: Locator, rowsShown: boolean): Promise<void> {
  await expect(box.getByRole(rowsShown ? 'list' : 'table')).toBeVisible()
  await expect(box.getByRole(rowsShown ? 'table' : 'list')).toHaveCount(0)

  const stops = await box.evaluate((one) => [one, ...one.querySelectorAll('*')].filter((inner) => inner.getAttribute('tabindex') === '0' && inner.checkVisibility()).length)
  expect(stops, 'the tab stops that are no link or button').toBe(rowsShown ? 0 : 1)
}

/** From a phone to a very wide screen. */
export const LIST_WIDTHS = [375, 640, 768, 1000, 1158, 1280, 1920, 2560]

/** The narrowest window whose list is 640 px wide, where two cards stand beside each other. */
export const LIST_TWO_FROM = 674

/** The narrowest window whose list is 900 px wide, where the table fits with one button for what a row can do. */
export const LIST_TABLE_FROM = 948

/** The narrowest window whose list is 1100 px wide, where the table fits with every button. */
export const LIST_BUTTONS_FROM = 1158
