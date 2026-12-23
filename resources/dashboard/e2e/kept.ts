import { expect, type Locator, type Page } from '@playwright/test'

// The edits the dashboard keeps in the browser: the line that offers them, the head's mark, what the storage holds, and a page served as another person or with none.

export const lineOf = (page: Page) => page.getByRole('region', { name: 'Unsaved edits', exact: true })
export const markOf = (page: Page) => page.getByRole('banner').getByRole('link', { name: /^Unsaved edits/ })
export const pressLine = (page: Page, button: string) => lineOf(page).getByRole('button', { name: button, exact: true }).click()

/** What the head's "Unsaved edits" list says of each row, at `/unsaved`. */
export const rowsOf = (page: Page) => page.getByRole('main').getByRole('listitem')

/** The keys and texts of every draft the browser holds, whoever made it. */
export const drafts = (page: Page): Promise<[string, string][]> =>
  page.evaluate(() => Object.entries(localStorage).filter(([key]) => key.startsWith('plexus:unsaved:')) as [string, string][])

export const heldOf = async (page: Page): Promise<string> => (await drafts(page)).map(([, text]) => text).join('\n')

/**
 * The dashboard's page reading its data block with the person of `key`, or with none, as where `unsaved_edits` is off.
 * The block is rewritten in the page: a document answered by the test itself may not load the demo's own files.
 */
export async function servedAs(page: Page, key: string | null): Promise<void> {
  await page.addInitScript((key) => {
    new MutationObserver((_, observer) => {
      const block = document.getElementById('plexus-config')

      if (block?.textContent) {
        const data = JSON.parse(block.textContent) as Record<string, unknown>

        if (key === null) {
          delete data.person
        } else {
          data.person = key
        }

        block.textContent = JSON.stringify(data)
        observer.disconnect()
      }
    }).observe(document, { childList: true, subtree: true })
  }, key)
}

/** What "Discard", "Cancel" and Escape ask of edits made a moment ago. */
export const DISCARD = expect.stringMatching(/^Discard the unsaved edits from today, \d\d:\d\d\? They cannot be brought back\.$/)

/** Writes `over` into every draft the browser holds, as something else than this page would have left it. */
const altered = (page: Page, over: Record<string, unknown>): Promise<void> =>
  page.evaluate((over) => {
    for (const key of Object.keys(localStorage).filter((one) => one.startsWith('plexus:unsaved:'))) {
      localStorage.setItem(key, JSON.stringify({ ...JSON.parse(localStorage.getItem(key)!), ...over }))
    }
  }, over)

/** Every draft of another shape of its form, as after an update of the dashboard. */
export const outdated = (page: Page): Promise<void> => altered(page, { shape: 99 })

/** Every draft made against something else than is stored, as after another person's save. */
export const overtaken = (page: Page): Promise<void> => altered(page, { against: 'as it was before' })

/** Waits until the page says it kept its edits. */
export async function kept(page: Page): Promise<void> {
  await expect(page.getByText(/^Kept in this browser at \d\d:\d\d\.$/)).toBeVisible()
}

/**
 * Asks that `element` stays where it is as the page says it kept the edits of `edit`; `drawn` waits for what else the edit
 * draws. The page's clock is installed before the page is opened, and stands still here but for the time run.
 */
export async function staysAsKept(page: Page, element: Locator, edit: () => Promise<void>, drawn: () => Promise<void> = async () => {}): Promise<void> {
  // Its place in the page: a scrolled page may hide the move by scrolling on.
  const top = (): Promise<number> => element.evaluate((one) => one.getBoundingClientRect().top + window.scrollY)

  await page.clock.pauseAt(new Date(Date.now() + 60_000))
  await edit()
  // The edits are kept two seconds after the last one.
  await page.clock.runFor(1500)
  await drawn()
  const before = await top()
  await expect(page.getByRole('status').filter({ hasText: 'Kept in this browser' })).toHaveCount(0)

  await page.clock.runFor(1000)
  await kept(page)
  expect(await top()).toBe(before)
}
