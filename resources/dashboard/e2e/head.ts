import { expect, type Page } from '@playwright/test'

/** The width of the window from which the head's sections stand in one line: `--breakpoint-head` of src/styles.css, in px. */
export const HEAD_FROM = 1048

/** The button that unfolds the head's sections, drawn under `HEAD_FROM`. */
export const menuOf = (page: Page) => page.getByRole('banner').getByRole('button', { name: 'Menu', exact: true })

/** The links of the head's sections that a reader has now: none while the menu of a narrow window is closed. */
export const sectionsOf = (page: Page) => page.getByRole('navigation', { name: 'Sections', exact: true }).getByRole('link')

async function isOpen(page: Page): Promise<boolean | null> {
  await expect(page.getByRole('banner')).toBeVisible()

  return (await menuOf(page).isVisible()) ? (await menuOf(page).getAttribute('aria-expanded')) === 'true' : null
}

/** One property that moves in the head: of which element, by its words or its tag, after how long and for how long, in ms. */
interface Move {
  of: string
  property: string
  delay: number
  duration: number
}

/** Presses the button and holds the head as it is `after` so many ms, however slow the machine: gives what moves, for `atRest` to let go. */
export async function pressAndHold(page: Page, after = 0): Promise<Move[]> {
  return menuOf(page).evaluate(async (button: HTMLElement, after) => {
    button.click()
    // Vue changes the page before this goes on.
    await Promise.resolve()

    return button.closest('header')!.getAnimations({ subtree: true }).map((motion) => {
      motion.pause()
      motion.currentTime = after
      const { target } = motion.effect as KeyframeEffect
      const { delay, duration } = motion.effect!.getTiming()

      return { of: target!.textContent!.trim() || target!.tagName, property: (motion as CSSTransition).transitionProperty, delay: delay!, duration: Number(duration) }
    })
  }, after)
}

/** Goes on once nothing in the head moves, so no box of it is measured on its way. */
export async function atRest(page: Page): Promise<void> {
  await page.getByRole('banner').evaluate(async (head) => {
    const motions = head.getAnimations({ subtree: true })
    motions.forEach((motion) => motion.play())
    await Promise.allSettled(motions.map((motion) => motion.finished))
  })
}

/** Opens the head's menu and goes on once its last section is fully shown; does nothing where the sections always stand. */
export async function openSections(page: Page): Promise<void> {
  if ((await isOpen(page)) === false) {
    await menuOf(page).click()
    await expect(sectionsOf(page).last()).toBeVisible()
    await atRest(page)
  }
}

/** Closes the head's menu and goes on once no section is left; does nothing where the sections always stand. */
export async function closeSections(page: Page): Promise<void> {
  if ((await isOpen(page)) === true) {
    await menuOf(page).click()
    await expect(sectionsOf(page)).toHaveCount(0)
    await atRest(page)
  }
}
