import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

// The demo is seeded (workbench/database/seeders/DemoSeeder.php): its flow `decide` is listed on Flows.
test('the dashboard opens on Flows, which lists the seeded flow', async ({ page }) => {
  await page.goto('/plexus')
  await expect(page).toHaveURL(/\/plexus\/flows$/)
  await expect(page.getByRole('link', { name: 'Plexus' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Flows', level: 1 })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Flows', exact: true })).toHaveAttribute('aria-current', 'page')
  await expect(page.getByRole('status')).toBeAttached()
  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  await expect(page.getByText('could not read')).toHaveCount(0)
})

test('Components is reached from the navigation and shows what the application registers', async ({ page }) => {
  await page.goto('/plexus')
  await page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Components' }).click()
  await expect(page).toHaveURL(/\/plexus\/components$/)
  await expect(page.getByRole('heading', { name: 'Node types' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'agent', exact: true })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'trigger.schedule', exact: true })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'trigger.webhook', exact: true })).toBeVisible()
  await expect(page.getByText('older than the package')).toHaveCount(0)
})

test('an address the dashboard does not know says so', async ({ page }) => {
  await page.goto('/plexus/no/such/page')
  await expect(page.getByText('There is no such page in the dashboard.')).toBeVisible()
})

// The demo's config names no way back (`plexus.back`); a request that carries this header is answered as by a host
// that names one (workbench/app/Providers/DemoServiceProvider.php), so the link is the one the server's page gives.
async function withBack(page: Page, back: { label: string; url: string }): Promise<void> {
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Back': `${back.label}|${back.url}` })
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test('a host that names no way back gets none: the head holds the brand and the eight sections', async ({ page }) => {
  await page.goto('/plexus/flows')
  await expect(page.getByRole('heading', { name: 'Flows', level: 1 })).toBeVisible()
  await expect(page.getByRole('banner').getByRole('link')).toHaveText(['Plexus', 'Flows', 'Runs', 'Schedules', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings'])
})

test('the way back a host names is one link at the head\'s far end, after the sections, and leaves the dashboard', async ({ page }) => {
  await withBack(page, { label: 'Admin panel', url: '/admin' })
  await page.setViewportSize({ width: 1280, height: 800 })
  await page.goto('/plexus/flows')

  const head = page.getByRole('banner')
  const back = head.getByRole('link', { name: 'Admin panel', exact: true })
  await expect(back).toHaveCount(1)
  await expect(back).toHaveAttribute('href', '/admin')
  await expect(head.getByRole('link')).toHaveText(['Plexus', 'Flows', 'Runs', 'Schedules', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings', 'Admin panel'])
  // It is no section of the dashboard, and stands at the far end of the head's row.
  await expect(page.getByRole('navigation', { name: 'Sections' }).getByRole('link')).toHaveCount(8)
  const last = (await head.getByRole('link', { name: 'Settings', exact: true }).boundingBox())!
  const at = (await back.boundingBox())!
  expect(at.x).toBeGreaterThan(last.x + last.width)
  expect(at.x + at.width).toBeGreaterThan(1280 - 80)
  expect(at.height).toBeGreaterThanOrEqual(44)

  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  expect(found.violations.map((violation) => violation.id)).toEqual([])

  await back.click()
  await expect(page).toHaveURL(/\/admin$/)
})

test('at the width of a phone the way back stands beside the brand, before the sections, and a long label scrolls nothing sideways', async ({ page }) => {
  const label = 'Administration of the harbour office and its workshop'
  await withBack(page, { label, url: 'https://example.com/admin' })
  await page.setViewportSize({ width: 375, height: 800 })

  for (const address of ['/plexus/flows', '/plexus/flows/decide/versions/1']) {
    await page.goto(address)
    const head = page.getByRole('banner')
    const back = head.getByRole('link', { name: label, exact: true })
    await expect(back).toHaveCount(1)
    await expect(back).toHaveAttribute('href', 'https://example.com/admin')
    await expect(head.getByRole('link')).toHaveText(['Plexus', label, 'Flows', 'Runs', 'Schedules', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings'])
    const brand = (await head.getByRole('link', { name: 'Plexus', exact: true }).boundingBox())!
    const at = (await back.boundingBox())!
    const first = (await head.getByRole('link', { name: 'Flows', exact: true }).boundingBox())!
    expect(at.x).toBeGreaterThan(brand.x + brand.width)
    expect(at.x + at.width).toBeLessThanOrEqual(375)
    expect(at.y + at.height).toBeLessThanOrEqual(first.y + 1)
    expect(at.height).toBeGreaterThanOrEqual(44)
    expect(await sideways(page), address).toBeLessThanOrEqual(0)
  }
})

test('at 640 px, the narrowest width past a phone\'s, a long way back scrolls nothing sideways and every link of the head is reached', async ({ page }) => {
  const label = 'Administration of the harbour office and its workshop'
  await withBack(page, { label, url: '/admin' })
  await page.setViewportSize({ width: 640, height: 800 })
  await page.goto('/plexus/skills')
  await expect(page.getByRole('heading', { name: 'Skills', level: 1 })).toBeVisible()

  expect(await sideways(page)).toBeLessThanOrEqual(0)
  const head = page.getByRole('banner')
  await expect(head.getByRole('link')).toHaveText(['Plexus', 'Flows', 'Runs', 'Schedules', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings', label])
  // Every link inside the window; the sections and the way back at least 44 px high (the brand is a word of its own).
  const links = await head.getByRole('link').all()
  for (const [at, link] of links.entries()) {
    const box = (await link.boundingBox())!
    expect(box.x).toBeGreaterThanOrEqual(0)
    expect(box.x + box.width).toBeLessThanOrEqual(640)
    if (at > 0) {
      expect(box.height).toBeGreaterThanOrEqual(44)
    }
  }
  // Each is reached by the keyboard, in the order it is read.
  const reached: string[] = []
  for (let i = 0; i < 10; i++) {
    await page.keyboard.press('Tab')
    reached.push(await page.evaluate(() => document.activeElement?.textContent?.trim() ?? ''))
  }
  expect(reached).toEqual(['Plexus', 'Flows', 'Runs', 'Schedules', 'Evaluations', 'Skills', 'Knowledge', 'Components', 'Settings', label])
  await head.getByRole('link', { name: 'Components', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/components$/)
})

// A section is marked on its own page, as the current page, and on every page under it, as the current place: one
// section only, with the same underline either way.
test('the section a page is under is marked: as the page on its own page, as the place on a page under it', async ({ page }) => {
  const runs = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }
  const evaluation = ((await (await page.request.get('/plexus/api/evaluations/1')).json()) as {
    evaluation: { cases: { plays: { result_id: number }[] }[] }
  }).evaluation
  const play = evaluation.cases[0]!.plays[0]!.result_id
  const sections = page.getByRole('navigation', { name: 'Sections' }).getByRole('link')

  for (const [address, section, value] of [
    ['/plexus/flows', 'Flows', 'page'],
    ['/plexus/flows/decide/versions', 'Flows', 'true'],
    ['/plexus/flows/decide/versions/1', 'Flows', 'true'],
    ['/plexus/runs', 'Runs', 'page'],
    [`/plexus/runs/${runs.runs[0]!.id}`, 'Runs', 'true'],
    ['/plexus/schedules', 'Schedules', 'page'],
    ['/plexus/evaluations', 'Evaluations', 'page'],
    ['/plexus/evaluations/1', 'Evaluations', 'true'],
    [`/plexus/evaluations/1/plays/${play}`, 'Evaluations', 'true'],
    ['/plexus/skills', 'Skills', 'page'],
    ['/plexus/skills/draft-message', 'Skills', 'true'],
    ['/plexus/components', 'Components', 'page'],
    ['/plexus/settings', 'Settings', 'page'],
    ['/plexus/settings/changes', 'Settings', 'true'],
  ] as const) {
    await page.goto(address)
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
    const marked = sections.and(page.locator('[aria-current]'))
    await expect(marked, address).toHaveCount(1)
    await expect(marked, address).toHaveText(section)
    await expect(marked, address).toHaveAttribute('aria-current', value)
    await expect(marked, address).toHaveClass(/shadow-\[inset_0_-2px_0_var\(--color-accent\)\]/)
  }
})
