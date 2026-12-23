import { expect, test, type Page } from '@playwright/test'
import { atRest, HEAD_FROM, menuOf, openSections, pressAndHold, sectionsOf } from './head'
import { PATH } from './editable'
import { SKILLS_PAGE } from './skills'
import { servedAs } from './kept'

// Under `HEAD_FROM` the head is one row, whose "Menu" button unfolds the sections under it; from there the sections stand in
// the head and there is no button. Nothing here is saved.

const brandOf = (page: Page) => page.getByRole('banner').getByRole('link', { name: 'Plexus', exact: true })
const headingOf = (page: Page) => page.getByRole('heading', { level: 1 })

/** The one line that marks the current section, inside the link at the place given; a shadow of no colour is none. */
const accentAt = (place: string) => new RegExp(`^(rgba\\(0, 0, 0, 0\\) 0px 0px 0px 0px, )*rgb\\(200, 38, 10\\) ${place} 0px 0px inset$`)

/** The boxes of the sections a reader has now, in their order. */
async function boxesOf(page: Page): Promise<{ x: number; y: number; width: number; height: number }[]> {
  return Promise.all((await sectionsOf(page).all()).map(async (link) => (await link.boundingBox())!))
}

/** The narrow head with its menu closed: the brand and the button in one row, and no section. */
async function oneRow(page: Page): Promise<void> {
  await expect(menuOf(page)).toBeVisible()
  await expect(menuOf(page)).toHaveAttribute('aria-expanded', 'false')
  await expect(sectionsOf(page)).toHaveCount(0)
  await atRest(page)
  const brand = (await brandOf(page).boundingBox())!
  const button = (await menuOf(page).boundingBox())!
  expect(Math.abs(brand.y + brand.height / 2 - (button.y + button.height / 2))).toBeLessThanOrEqual(1)
  expect(button.x).toBeGreaterThan(brand.x + brand.width)
  const head = (await page.getByRole('banner').boundingBox())!
  expect(head.y + head.height).toBeLessThan(60)
}

/** The wide head: the brand, every section and whatever stands beside them in one line, and no button. */
async function allInOneRow(page: Page): Promise<void> {
  await expect(menuOf(page)).toBeHidden()
  await expect(sectionsOf(page).last()).toBeVisible()
  const links = await page.getByRole('banner').getByRole('link').all()
  const middles = (await Promise.all(links.map(async (link) => (await link.boundingBox())!))).map((box) => box.y + box.height / 2)
  expect(middles.length).toBeGreaterThan(9)
  expect(Math.max(...middles) - Math.min(...middles), middles.join(', ')).toBeLessThanOrEqual(1)
  await expect(sectionsOf(page).last()).toHaveCSS('opacity', '1')
}

for (const width of [375, 768, HEAD_FROM - 1]) {
  // Fails without: the button, its press area 44 px high, and the sections as a column under the head's one row.
  test(`at ${width} px the head is one row, whose button unfolds the sections one under another and folds them back`, async ({ page }) => {
    await page.setViewportSize({ width, height: 812 })
    await page.goto('/plexus/flows')
    await oneRow(page)
    const before = (await headingOf(page).boundingBox())!

    const button = (await menuOf(page).boundingBox())!
    const middle = { x: button.x + button.width / 2, y: button.y + button.height / 2 }
    await page.mouse.click(middle.x, middle.y - 21)
    await expect(menuOf(page)).toHaveAttribute('aria-expanded', 'true')
    await expect(sectionsOf(page).last()).toBeVisible()
    await atRest(page)
    const boxes = await boxesOf(page)
    expect(boxes.length).toBe(9)
    for (const [at, box] of boxes.entries()) {
      expect(box.x).toBe(boxes[0]!.x)
      expect(box.y).toBeGreaterThanOrEqual(at === 0 ? button.y + button.height : boxes[at - 1]!.y + boxes[at - 1]!.height)
      expect(box.height).toBeGreaterThanOrEqual(44)
      expect(box.x + box.width).toBeLessThanOrEqual(width)
    }
    expect((await headingOf(page).boundingBox())!.y).toBeGreaterThan(before.y + boxes.length * 44)

    await page.mouse.click(middle.x, middle.y + 21)
    await oneRow(page)
  })
}

for (const width of [HEAD_FROM, 1280]) {
  // Fails without: the button, the column, and the links that start out of sight kept to a window under the fold.
  test(`at ${width} px the sections stand in one row, with no button and the current one underlined`, async ({ page }) => {
    await page.setViewportSize({ width, height: 812 })
    await page.goto('/plexus/flows')
    await allInOneRow(page)
    await expect(sectionsOf(page).and(page.locator('[aria-current=page]'))).toHaveCSS('box-shadow', accentAt('0px -2px'))
  })
}

// Fails without: the fold wide enough for the whole head, at the fold; the wider room between the sections kept for
// 1280 px and up, at 1024 and 1040 px. At 1280 px it is a guard.
for (const width of [HEAD_FROM, 1024, 1040, 1280]) {
  test(`at ${width} px the head with a count of two digits and a way back is one line, beside a scrollbar too`, async ({ page }) => {
    await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Back': 'Admin panel|/admin' })
    await page.route('**/plexus/api/waits?kind=person', (route) =>
      route.fulfill({ json: { waits: [], newest: null, page: 1, pages: 1, total: 12, can: { approve: true } } }),
    )
    await page.setViewportSize({ width, height: 812 })
    await page.goto('/plexus/flows')
    const head = page.getByRole('banner')
    await expect(head.getByRole('link', { name: '12 runs wait for a person', exact: true })).toBeVisible()
    await expect(head.getByRole('link', { name: 'Admin panel', exact: true })).toBeVisible()
    await allInOneRow(page)

    // The browser of the suite hides its scrollbars: the page gives up the 17 px a wide one takes, in a window as wide as before.
    await page.evaluate(() => void (document.documentElement.style.marginRight = '17px'))
    expect((await head.boundingBox())!.width).toBe(width - 17)
    await allInOneRow(page)
  })
}

// Fails without: the wider room between the sections from 1280 px.
test('at 1280 px the sections stand wider apart than at 1100 px', async ({ page }) => {
  await page.goto('/plexus/flows')
  /** From where the first section starts to where the second does. */
  const apart = async (width: number): Promise<number> => {
    await page.setViewportSize({ width, height: 812 })
    await allInOneRow(page)
    const [first, second] = await boxesOf(page)

    return second!.x - first!.x
  }
  const narrower = await apart(1100)

  expect(await apart(1280)).toBeGreaterThan(narrower)
})

// Fails without: the head folded at 800 px; of the canvas's own narrow width, 768 px, apart from the head's, a guard.
test('at 800 px the canvas has the head folded over its list of types, its drawing and its panel', async ({ page }) => {
  await page.setViewportSize({ width: 800, height: 900 })
  await page.goto(PATH)
  await expect(page.locator('.vue-flow__node')).toHaveCount(5)
  await oneRow(page)

  const drawing = page.getByRole('region', { name: 'The graph' }).locator('.vue-flow')
  const types = page.getByRole('region', { name: 'Node types' })
  const panel = page.getByRole('complementary')
  await expect(types).toBeHidden()
  await page.getByRole('button', { name: 'Add a node', exact: true }).click()
  await expect(types).toBeVisible()
  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await expect(panel.getByRole('heading', { name: 'answer', level: 2 })).toBeVisible()
  const [listed, drawn, chosen] = [(await types.boundingBox())!, (await drawing.boundingBox())!, (await panel.boundingBox())!]
  expect(listed.y + listed.height).toBeLessThanOrEqual(drawn.y)
  expect(drawn.y + drawn.height).toBeLessThanOrEqual(chosen.y)
  expect(drawn.width).toBeGreaterThan(700)

  await openSections(page)
  await expect(sectionsOf(page)).toHaveCount(9)
  expect((await drawing.boundingBox())!.width).toBe(drawn.width)
})

// Fails without: the one navigation laid out twice by the window's width alone, whatever the button was pressed to.
test('a window widened with the menu open has the wide head whole, and the one row again when narrowed', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await page.goto('/plexus/flows')
  await openSections(page)
  const names = await sectionsOf(page).allTextContents()

  await page.setViewportSize({ width: 1280, height: 812 })
  await allInOneRow(page)
  await expect(sectionsOf(page)).toHaveText(names)
  await expect(page.getByRole('navigation', { name: 'Sections', includeHidden: true })).toHaveCount(1)

  await page.setViewportSize({ width: 375, height: 812 })
  await expect(menuOf(page)).toHaveAttribute('aria-expanded', 'true')
  await menuOf(page).click()
  await oneRow(page)
  await expect(page.getByRole('navigation', { name: 'Sections', includeHidden: true })).toHaveCount(1)
})

// Fails without: the focus handed on when the width hides what holds it, a section to the button and the button to the sections, with no scroll to it.
test('a window that crosses the width leaves the focus in the head and the page where it was scrolled to', async ({ page }) => {
  const scrolled = () => page.evaluate(() => window.scrollY)
  await page.setViewportSize({ width: HEAD_FROM, height: 400 })
  await page.goto('/plexus/flows')
  await sectionsOf(page).nth(1).focus()
  // The page is as long as that once its flows are read.
  await expect.poll(() => page.evaluate(() => (window.scrollTo(0, 300), window.scrollY))).toBe(300)

  await page.setViewportSize({ width: HEAD_FROM - 1, height: 400 })
  await expect(menuOf(page)).toBeFocused()
  expect(await scrolled()).toBeGreaterThan(200)

  await page.setViewportSize({ width: HEAD_FROM, height: 400 })
  await expect(sectionsOf(page).first()).toBeFocused()
  expect(await scrolled()).toBeGreaterThan(200)
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  // Fails without: the head's transitions, the delay of each row of the menu taken from its place, the way back's last, and the sections in sight until the panel has closed.
  test('the menu unfolds with each row after the one above it, and folds back with all of them together', async ({ page }) => {
    await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Back': 'Admin panel|/admin' })
    await page.goto('/plexus/flows')
    const panel = page.locator('#head-sections').locator('..')

    const opening = await pressAndHold(page)
    const rows = [...(await sectionsOf(page).allTextContents()).map((text) => text.trim()), 'Admin panel']
    const moved = (moves: typeof opening, property: string) => moves.filter((move) => move.property === property && rows.includes(move.of))
    expect(opening.filter((move) => move.property === 'grid-template-rows')).toMatchObject([{ delay: 0, duration: 220 }])
    for (const [property, duration] of [['opacity', 180], ['transform', 220]] as const) {
      const moves = moved(opening, property)
      expect(moves.map((move) => move.of)).toEqual(rows)
      expect(new Set(moves.map((move) => move.duration))).toEqual(new Set([duration]))
      expect(moves.map((move) => Math.round(move.delay))).toEqual(rows.map((_, at) => 22 * (at + 1)))
    }
    expect(new Set(opening.filter((move) => move.of === 'line').map((move) => move.property))).toEqual(new Set(['translate', 'rotate', 'opacity']))

    await atRest(page)
    expect(await panel.evaluate((box) => box.scrollHeight - box.clientHeight)).toBe(0)
    await expect(sectionsOf(page).last()).toHaveCSS('opacity', '1')

    const closing = await pressAndHold(page)
    expect(closing.filter((move) => move.property === 'grid-template-rows')).toMatchObject([{ delay: 0, duration: 220 }])
    expect(moved(closing, 'opacity')).toEqual(rows.map((of) => ({ of, property: 'opacity', delay: 0, duration: 120 })))
    expect(closing).toContainEqual(expect.objectContaining({ property: 'visibility', delay: 220 }))
    await atRest(page)
    await expect(panel).toHaveCSS('visibility', 'hidden')
  })

  // Fails without: the motion kept from a reader whose device asks for less of it.
  test('where the device asks for reduced motion the menu is open or closed at once', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' })
    await page.goto('/plexus/flows')
    await expect(menuOf(page)).toBeVisible()

    expect(await pressAndHold(page)).toEqual([])
    expect(await sectionsOf(page).last().evaluate((link) => getComputedStyle(link).opacity)).toBe('1')

    expect(await pressAndHold(page)).toEqual([])
    expect(await sectionsOf(page).count()).toBe(0)
  })

  // Fails without: the focus a link of the closing panel takes handed to the button: the keyboard still reaches it.
  test('Tab while the menu folds back leaves the focus on its button, then and once it has closed', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    await menuOf(page).focus()
    await pressAndHold(page)
    await expect(sectionsOf(page).first()).toBeVisible()
    await page.keyboard.press('Tab')
    await expect(menuOf(page)).toBeFocused()

    await atRest(page)
    await oneRow(page)
    await expect(menuOf(page)).toBeFocused()
  })

  // Fails without: the closing panel put back at its start, once the browser has scrolled it to the link at its end that the keyboard reached.
  test('Shift+Tab into the menu as it folds back leaves the sections at their start', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    await page.getByRole('button', { name: 'Import a flow file', exact: true }).focus()
    await pressAndHold(page, 110)
    await page.keyboard.press('Shift+Tab')
    await expect(menuOf(page)).toBeFocused()
    expect(await page.locator('#head-sections').locator('..').evaluate((panel) => panel.scrollTop)).toBe(0)
  })

  // Fails without: the mark of the current section at its left edge in the open menu, in place of the line under it.
  test('the current section of the open menu has the accent at its left edge alone', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    const current = sectionsOf(page).and(page.locator('[aria-current]'))
    await expect(current).toHaveText('Flows')
    await expect(current).toHaveAttribute('aria-current', 'page')
    await expect(current).toHaveCSS('box-shadow', accentAt('3px 0px'))
    await expect(current).toHaveCSS('font-weight', '600')
  })

  // Fails without: the menu closed by the press of a section, and the focus of the closed menu handed to the button.
  test('a section chosen from the menu opens with the menu closed, and Enter on the current one closes it alone', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    await sectionsOf(page).filter({ hasText: 'Skills' }).click()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
    await expect(headingOf(page)).toHaveText('Skills')
    await expect(headingOf(page)).toBeFocused()
    await oneRow(page)

    await openSections(page)
    await sectionsOf(page).filter({ hasText: 'Skills' }).press('Enter')
    await oneRow(page)
    await expect(menuOf(page)).toBeFocused()
    await expect(page).toHaveURL(/\/plexus\/skills$/)
  })

  // Fails without: the press left to the browser, which opens a tab: the menu would fold here and its button take the focus.
  test('a section pressed with Ctrl or Cmd opens in a tab of its own, and the menu stays open with the focus where it was', async ({ page, context }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    const opened = context.waitForEvent('page')
    await sectionsOf(page).filter({ hasText: 'Skills' }).click({ modifiers: ['ControlOrMeta'] })
    await expect(await opened).toHaveURL(/\/plexus\/skills$/)
    await expect(menuOf(page)).toHaveAttribute('aria-expanded', 'true')
    await expect(menuOf(page)).not.toBeFocused()
    await expect(page).toHaveURL(/\/plexus\/flows$/)
  })

  // Fails without: the menu closed by the press of the brand, which leads to the address already shown and so changes nothing else.
  test('the brand pressed on the page it leads to closes the menu and keeps the focus', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    await brandOf(page).click()
    await oneRow(page)
    await expect(brandOf(page)).toBeFocused()
  })

  // Fails without: the button focused by the press itself: Safari gives a pressed link no focus, so there is none to hand on.
  test('the current section, and the count of the page shown, leave the focus on the button where a pressed link takes none', async ({ page }) => {
    await page.route('**/plexus/api/waits?kind=person', (route) =>
      route.fulfill({ json: { waits: [], newest: null, page: 1, pages: 1, total: 2, can: { approve: true } } }),
    )

    for (const [address, name] of [[SKILLS_PAGE, 'Skills'], ['/plexus/runs?status=waiting', '2 runs wait for a person']] as const) {
      await page.goto(address)
      await openSections(page)
      await sectionsOf(page).and(page.getByRole('link', { name, exact: true })).evaluate((link: HTMLElement) => {
        // As Safari leaves it; WebKit on Linux focuses a pressed link, so a real press there would show nothing.
        ;(document.activeElement as HTMLElement).blur()
        link.click()
      })
      await expect(menuOf(page), address).toBeFocused()
    }
  })

  // Fails without: Escape heard in the head.
  test('Escape closes the menu and puts the focus on its button, and does nothing to a closed one', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    await sectionsOf(page).last().focus()
    await page.keyboard.press('Escape')
    await oneRow(page)
    await expect(menuOf(page)).toBeFocused()

    await brandOf(page).focus()
    await page.keyboard.press('Escape')
    await expect(brandOf(page)).toBeFocused()
    await oneRow(page)
  })

  // Fails without: a closed menu's links out of the keyboard's reach.
  test('Tab from the button enters the sections of an open menu, and passes those of a closed one', async ({ page }) => {
    await page.goto('/plexus/flows')
    await openSections(page)
    await menuOf(page).focus()
    await page.keyboard.press('Tab')
    await expect(sectionsOf(page).first()).toBeFocused()

    await page.keyboard.press('Shift+Tab')
    await page.keyboard.press('Enter')
    await oneRow(page)
    await page.keyboard.press('Tab')
    await expect(page.locator('main').locator('*:focus')).toHaveCount(1)
  })

  // Fails without: the menu closed by the press itself, not by the change of page, which the reader refuses here.
  test('a section chosen over edits not saved, and the leaving refused, leaves the page, its edits and the focus on the button', async ({ page }) => {
    await servedAs(page, null)
    const address = PATH
    await page.goto(address)
    await page.locator('button[data-row="answer"]').click()
    const instructions = page.getByRole('complementary').getByLabel('Instructions', { exact: true })
    await instructions.fill('Not saved.')
    await expect(page.getByText('Edited, not saved.')).toBeVisible()

    const asked: string[] = []
    page.on('dialog', (dialog) => {
      asked.push(dialog.message())
      void dialog.dismiss()
    })
    await openSections(page)
    await sectionsOf(page).filter({ hasText: 'Runs' }).click()
    await expect.poll(() => asked).toEqual(['Leave without saving? Your edits to version 1 are not stored.'])
    await oneRow(page)
    await expect(menuOf(page)).toBeFocused()
    await expect(page).toHaveURL(new RegExp(`${address}$`))
    await expect(instructions).toHaveValue('Not saved.')
  })
})
