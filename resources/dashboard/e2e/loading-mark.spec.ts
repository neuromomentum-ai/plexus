import { expect, test, type Locator, type Page } from '@playwright/test'
import { hold, playPanelOf, regionOf, RUNS_READ } from './page'

// The mark a read shows once it has lasted 0.3 seconds, over the demo's seeded rows (workbench/database/seeders/DemoSeeder.php).
// Each test holds the one read, or the dashboard's own script, that it looks at, so the page stays as it is. It writes nothing.

const WAIT = { 'animation-name': 'plexus-wait', 'animation-duration': '0.3s' }

const markOf = (within: Locator) => within.locator('svg.plexus-mark')
/** The status line that holds the mark: a panel may have another one, hidden, for its form. */
const readingOf = (page: Page, within: Locator) => within.getByRole('status').filter({ has: page.locator('svg.plexus-mark') })

/** A style of what waits, at a moment of its wait, in ms: the animation is paused there, so no clock is raced. */
async function styleAt(waiting: Locator, moment: number, property: 'opacity' | 'visibility'): Promise<string> {
  return waiting.evaluate((element, [at, name]) => {
    const wait = element.getAnimations()[0]!
    wait.pause()
    wait.currentTime = at

    return getComputedStyle(element)[name]
  }, [moment, property] as const)
}

/** The word the eye sees begins at or after the mark's right edge. */
async function wordAfterMark(word: Locator, mark: Locator): Promise<void> {
  const wordBox = (await word.boundingBox())!
  const markBox = (await mark.boundingBox())!
  expect(wordBox.width).toBeGreaterThan(20)
  expect(wordBox.x).toBeGreaterThanOrEqual(markBox.x + markBox.width)
}

/** The small mark of a part or a button, shown and 16 px wide, before the word the eye sees. */
async function smallMarkBefore(within: Locator): Promise<void> {
  await expect(within).toHaveText('Reading…')
  await expect(markOf(within)).toHaveCSS('width', '16px')
  await expect(markOf(within)).toHaveCSS('opacity', '1')
  await wordAfterMark(within.getByText('Reading…', { exact: true }).last(), markOf(within))
}

// A read a test holds is still on its way when it ends: its route is taken away, not resumed, and it ends with the page.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

// Fails without: the mark in the page's status line, its running stroke, and a wait that keeps it unseen until 0.3 s and shows it then.
test('a page that reads for longer than 0.3 s shows the mark', async ({ page }) => {
  const letGo = await hold(page, RUNS_READ)
  await page.goto('/plexus/runs')
  const status = page.getByRole('main').getByRole('status')
  const mark = markOf(status)

  await expect(status).toHaveText('Reading…')
  await expect(mark).toHaveCSS('opacity', '1')
  await expect(mark.locator('.plexus-mark-run').first()).toHaveCSS('animation-name', 'plexus-mark-run')
  for (const [name, value] of Object.entries(WAIT)) {
    await expect(mark).toHaveCSS(name, value)
  }
  expect(await styleAt(mark, 290, 'opacity')).toBe('0')
  expect(await styleAt(mark, 300, 'opacity')).toBe('1')

  letGo()
  await expect(regionOf(page, 'The runs')).toBeVisible()
  await expect(mark).toHaveCount(0)
})

// Fails without: the whole logo in full colour with no stroke running, the word shown beside it, and the wait kept with less motion.
test('with less motion the mark stands still beside the word', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' })
  await hold(page, RUNS_READ)
  await page.goto('/plexus/runs')
  const status = page.getByRole('main').getByRole('status')
  const word = status.getByText('Reading…', { exact: true })

  await expect(markOf(status).locator('.plexus-mark-whole')).toHaveCSS('opacity', '1')
  await expect(markOf(status).locator('.plexus-mark-run').first()).toHaveCSS('display', 'none')
  await expect(word).toHaveCSS('opacity', '1')
  await expect(word).toHaveCSS('animation-name', 'plexus-wait')
  await wordAfterMark(word, markOf(status))
})

// Fails without: the part's look asked for by "What changed": the page's mark would stand there, its word hidden.
test('the part that says what changed shows the small mark before the word', async ({ page }) => {
  await hold(page, /\/plexus\/api\/versions\/\d+\/compare\/\d+$/)
  await page.goto('/plexus/flows/revised/versions')

  await smallMarkBefore(readingOf(page, regionOf(page, 'What changed')))
})

// Fails without: the part's look asked for by the selected play, a panel of a page that is ready.
test('the selected play of an evaluation shows the small mark before the word', async ({ page }) => {
  await hold(page, /\/plexus\/api\/evaluations\/1\/results\/\d+$/)
  await page.goto('/plexus/evaluations/1')

  await smallMarkBefore(readingOf(page, playPanelOf(page)))
})

// Fails without: the mark in the button that reads the earlier firings, and its own word back once they are read.
test('"Show 20 more" shows the mark while it reads', async ({ page }) => {
  const letGo = await hold(page, /\/plexus\/api\/flows\/order-follow-up\/firings\?/)
  await page.goto('/plexus/flows/order-follow-up/versions')
  const more = page.getByRole('button', { name: /^(Show 20 more|Reading…)$/ })
  await expect(more).toHaveText('Show 20 more')
  await more.click()

  await smallMarkBefore(more)

  letGo()
  await expect(more).toHaveText('Show 20 more')
  await expect(markOf(more)).toHaveCount(0)
})

// Fails without: the view's .plexus-window-late sentence and its rule, which keeps it hidden for 10 s and out of the row, 24 px under the mark.
test('the window says after 10 s that it is still loading, and nothing else moves', async ({ page }) => {
  const letGo = await hold(page, /\/vendor\/plexus\/assets\/main-.*\.js$/)
  // The held script keeps the page's load event from firing.
  await page.goto('/plexus/runs', { waitUntil: 'commit' })
  const drawn = page.locator('.plexus-window-reads')
  const mark = markOf(drawn)
  const late = drawn.getByText('Still loading. If nothing changes, reload the page.', { exact: true })

  await expect(mark).toHaveCSS('width', '48px')
  await wordAfterMark(drawn.getByText('Plexus', { exact: true }), mark)
  await expect(late).toHaveCSS('animation-name', 'plexus-window-late')
  expect(await styleAt(late, 9_990, 'visibility')).toBe('hidden')
  await page.evaluate(() => document.fonts.ready)
  const before = (await mark.boundingBox())!

  expect(await styleAt(late, 10_000, 'visibility')).toBe('visible')
  expect(await mark.boundingBox()).toEqual(before)
  const sentence = (await late.boundingBox())!
  expect(sentence.y).toBeCloseTo(before.y + before.height + 24, 0)
  expect(sentence.x + sentence.width / 2).toBeCloseTo(page.viewportSize()!.width / 2, 0)

  letGo()
  await expect(regionOf(page, 'The runs')).toBeVisible()
  await expect(drawn).toHaveCount(0)
})
