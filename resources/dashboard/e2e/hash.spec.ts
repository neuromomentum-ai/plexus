import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page } from '@playwright/test'

// A version's short hash, beside its number on every page that names one by its number, against the demo's seeded
// database (workbench/database/seeders/DemoSeeder.php): the real answers, which hold every hash, changed in no test. The
// hash stands beside the element that holds the number, so the element keeps its name; its eight characters are in an
// element whose title is the whole hash, and a screen reader hears "hash" before them. Nothing here writes: the canvas is
// opened as one who may only view, which saves no layout.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }

type Listed = { versions: { id: number; number: number; hash: string }[] }

test.use({ viewport: { width: 1280, height: 900 }, extraHTTPHeaders: VIEWER })

async function hashes(page: Page, slug: string): Promise<Record<number, string>> {
  const read = (await (await page.request.get(`/plexus/api/flows/${slug}/versions`)).json()) as Listed

  return Object.fromEntries(read.versions.map((version) => [version.number, version.hash]))
}

/** The element that says a hash: the eight characters, the whole hash in its title. */
const hashIn = (where: Locator | Page, hash: string): Locator => where.locator(`span[title="${hash}"]`).first()

/** The hash is said in its short form, in the mono face, and a screen reader hears "hash" before it. */
async function said(where: Locator | Page, hash: string): Promise<void> {
  await expect(hashIn(where, hash)).toBeVisible()
  await expect(hashIn(where, hash)).toHaveText(`hash ${hash.slice(0, 8)}`)
  await expect(hashIn(where, hash).locator('.sr-only')).toHaveText('hash')
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test('Flows: the card of decide shows the active version\'s hash beside "Version 1", which is still found by its text', async ({ page }) => {
  const hash = (await hashes(page, 'decide'))[1]!
  await page.goto('/plexus/flows')
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Decide, then act', level: 2 }) })
  await expect(card).toBeVisible()

  await said(card, hash)
  await expect(card.getByText('Version 1', { exact: true }).first()).toBeVisible()
  await scan(page)
})

test('Versions: each card keeps the name Version N and shows its own hash beside it, and What changed says the hashes in both column heads and in the From and To options', async ({ page }) => {
  const held = await hashes(page, 'revised')
  await page.goto('/plexus/flows/revised/versions')
  await expect(page.getByRole('heading', { name: 'Version 3', level: 2, exact: true })).toBeVisible()

  await test.step('Versions: each card keeps the name Version N and shows its own hash beside it', async () => {
    for (const number of [1, 2, 3]) {
      const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${number}`, level: 2, exact: true }) })
      await said(card, held[number]!)
    }
  })

  await test.step('What changed: both column heads and the From and To options say the hashes', async () => {
    const panel = page.getByRole('region', { name: 'What changed' })
    await expect(panel.getByRole('columnheader', { name: /^Version 2/ }).first()).toBeVisible()

    await expect(panel.getByRole('columnheader', { name: new RegExp(`^Version 2 hash ${held[2]!.slice(0, 8)}$`) }).first()).toBeVisible()
    await expect(panel.getByRole('columnheader', { name: new RegExp(`^Version 3 hash ${held[3]!.slice(0, 8)}$`) }).first()).toBeVisible()
    await said(panel.getByRole('columnheader').filter({ hasText: 'Version 2' }).first(), held[2]!)
    await said(panel.getByRole('columnheader').filter({ hasText: 'Version 3' }).first(), held[3]!)
    for (const select of ['From', 'To']) {
      await expect(panel.getByRole('combobox', { name: select, exact: true }).locator('option')).toHaveText(
        [3, 2, 1].map((number) => `Version ${number} (${held[number]!.slice(0, 8)})`),
      )
    }
  })

  // One scan for the two former tests: they opened the same page and scanned it in the same state.
  await scan(page)
})

test('the canvas: the hash stands beside the heading, and the picker\'s options carry it', async ({ page }) => {
  const held = await hashes(page, 'revised')
  await page.goto('/plexus/flows/revised/versions/2')
  const heading = page.getByRole('heading', { name: 'Revised twice, version 2', level: 1, exact: true })
  await expect(heading).toBeVisible()

  await said(page.getByRole('navigation', { name: 'Breadcrumb' }), held[2]!)
  const options = await page.getByLabel('Version', { exact: true }).locator('option').allTextContents()
  expect(options).toHaveLength(3)
  for (const number of [1, 2, 3]) {
    expect(options.some((option) => option.startsWith(`Version ${number} (${held[number]!.slice(0, 8)}), `))).toBe(true)
  }
  await scan(page)
})

test('a run: its page and the runs list say the hash of its version', async ({ page }) => {
  const read = (await (await page.request.get('/plexus/api/runs?flow=decide')).json()) as { runs: { id: number; version: { hash: string } }[] }
  const run = read.runs[0]!
  await page.goto(`/plexus/runs/${run.id}`)
  await expect(page.getByText(/, version \d+$/).first()).toBeVisible()
  await said(page, run.version.hash)
  await scan(page)

  await page.goto('/plexus/runs')
  const row = page.getByRole('row').filter({ has: page.getByRole('link', { name: `Run ${run.id}`, exact: true }) })
  await said(row, run.version.hash)
  await scan(page)
})

test('an evaluation: its page says the hash of its version, with a space between "version N" and the hash, and the evaluations list says it too', async ({ page }) => {
  const read = (await (await page.request.get('/plexus/api/evaluations')).json()) as { evaluations: { id: number; version: { number: number; hash: string } }[] }
  const evaluation = read.evaluations[0]!
  await page.goto(`/plexus/evaluations/${evaluation.id}`)
  const link = page.getByRole('link', { name: `version ${evaluation.version.number}`, exact: true })
  await expect(link).toBeVisible()

  // Fails without: the space before <VersionHash> in Evaluation.vue. The link and the hash are two elements on two lines,
  // between which Vue leaves no space, so the page read "version 183bcc214" for version 1 with the hash 83bcc214….
  await test.step('an evaluation\'s page: a space stands between "version N" and the hash, in the words and on the screen', async () => {
    await expect(link.locator('xpath=..')).toHaveText(new RegExp(`,\\s+version ${evaluation.version.number}\\s+hash ${evaluation.version.hash.slice(0, 8)}\\s*$`))
    const number = (await link.boundingBox())!
    const hash = (await hashIn(page, evaluation.version.hash).boundingBox())!
    expect(hash.x - (number.x + number.width), 'the gap between the number and the hash, in px').toBeGreaterThan(2)
  })

  await test.step('an evaluation: its page and the evaluations list say the hash of its version', async () => {
    await expect(page.getByRole('link', { name: /^version \d+$/ })).toBeVisible()
    await said(page, evaluation.version.hash)
    await scan(page)

    await page.goto('/plexus/evaluations')
    const row = page.getByRole('row').filter({ has: page.getByRole('link', { name: `Evaluation ${evaluation.id}`, exact: true }) })
    await said(row, evaluation.version.hash)
    await scan(page)
  })
})

test('a skill\'s page and a base\'s page say the hash of each version that holds it, beside the link', async ({ page }) => {
  const skill = ((await (await page.request.get('/plexus/api/skills/draft-message')).json()) as { skill: { versions: { number: number; hash: string; flow: { name: string } }[] } }).skill
  expect(skill.versions.length).toBeGreaterThan(0)
  await page.goto('/plexus/skills/draft-message')
  const held = page.getByRole('region', { name: 'Versions that hold it' })

  for (const version of skill.versions) {
    const item = held.getByRole('listitem').filter({ has: page.getByRole('link', { name: `${version.flow.name}, version ${version.number}`, exact: true }) })
    await said(item, version.hash)
  }

  await scan(page)

  const base = ((await (await page.request.get('/plexus/api/knowledge/harbour-office')).json()) as { base: { versions: { number: number; hash: string; flow: { name: string } }[] } }).base
  expect(base.versions.length).toBeGreaterThan(0)
  await page.goto('/plexus/knowledge/harbour-office')
  const holders = page.getByRole('region', { name: 'Versions that hold it' })

  for (const version of base.versions) {
    const item = holders.getByRole('listitem').filter({ has: page.getByRole('link', { name: `${version.flow.name}, version ${version.number}`, exact: true }) })
    await said(item, version.hash)
  }

  await scan(page)
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('a version\'s card with its hash and the canvas\'s bar with its picker scroll nowhere sideways', async ({ page }) => {
    const held = await hashes(page, 'revised')
    await page.goto('/plexus/flows/revised/versions')
    await expect(page.getByRole('heading', { name: 'Version 3', level: 2, exact: true })).toBeVisible()
    await said(page, held[3]!)
    expect(await sideways(page)).toBeLessThanOrEqual(0)

    await page.goto('/plexus/flows/revised/versions/2')
    await expect(page.getByRole('heading', { name: 'Revised twice, version 2', level: 1, exact: true })).toBeVisible()
    await said(page, held[2]!)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
})
