import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { typeInto } from './values'

// A version's documents behind their source, against the demo's seeded flow `documented`
// (workbench/database/seeders/DemoSeeder.php): its knowledge base `documents` names the demo's source `demo_documents`,
// and both versions hold what that source gives. Version 1, which calls no model, is active; version 2 is a draft. The
// header X-Plexus-Demo-Documents (workbench/app/Providers/DemoServiceProvider.php) makes the source give, for the
// request that carries it, another text of Contact.md (`changed`), the same documents in the other order (`reordered`),
// or nothing it can read (`unreadable`).
//
// The tests run in the order written, and one of them presses "Draft with the current documents", which makes version
// 3 of `documented`: those before it find two versions. The file runs in a project of its own, on a demo and a database
// of its own, `demo-documents` (playwright.config.ts), since the version it makes changes the lists of flows and versions
// others read; it needs a demo that is fresh: `make ui-e2e` starts one.
test.describe.configure({ mode: 'serial' })

const HEADER = 'X-Plexus-Demo-Documents'
const VERSIONS = '/plexus/flows/documented/versions'
const BEHIND = 'The documents of "documents" have changed at their source since this version was made.'
const UNREADABLE = 'The source of "documents" cannot be read here, so it cannot be told whether its documents have changed.'
const ACTIVE_BEHIND = 'Version 1 answers with the documents it was made with; those of "documents" have changed at their source since.'
const WOULD = 'Version 2 would answer with the documents it was made with.'
const BUTTON = 'Draft with the current documents'
const DRAFTED = 'Version 3 is version 2 with the documents as their source gives them now.'
const NOTHING_NEW = 'The sources give nothing new: no version was made.'
const AXE = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']

test.use({ viewport: { width: 1280, height: 900 } })

const flowCardOf = (page: Page) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: 'Documented', level: 2, exact: true }) })
const cardOf = (page: Page, number: number) => page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Version ${number}`, level: 2, exact: true }) })
const buttonOf = (page: Page) => page.getByRole('button', { name: BUTTON, exact: true })
/** A Versions card's button, named with its version to assistive technology, as "Activate version N" is. */
const rowButtonOf = (page: Page, number: number) => page.getByRole('button', { name: `${BUTTON}, version ${number}`, exact: true })
/** Any button of the press, on either page, whatever its version. */
const anyButtonOf = (page: Page) => page.getByRole('button', { name: /^Draft with the current documents/ })

async function noSidewaysScroll(page: Page): Promise<void> {
  const scrolls = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

  expect(scrolls).toBeLessThanOrEqual(0)
}

async function axeFinds(page: Page, include: string): Promise<void> {
  const found = await new AxeBuilder({ page }).include(include).withTags(AXE).analyze()

  expect(found.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`)).toEqual([])
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of, or its `route.fetch` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test.describe('while the source gives what the versions hold', () => {
  test('nothing is said, and no button offered', async ({ page }) => {
    await page.goto('/plexus/flows')
    await expect(flowCardOf(page).getByText('Version 1', { exact: true })).toBeVisible()
    await expect(flowCardOf(page).getByText(/documents it was made with/)).toHaveCount(0)

    await page.goto(VERSIONS)
    await expect(cardOf(page, 2)).toBeVisible()
    await expect(page.getByText(/have changed at their source/)).toHaveCount(0)
    await expect(page.getByText(/cannot be read here/)).toHaveCount(0)
    await expect(anyButtonOf(page)).toHaveCount(0)

    await page.goto(`${VERSIONS}/1`)
    await expect(page.getByText('This is the active version.', { exact: true })).toBeVisible()
    await expect(buttonOf(page)).toHaveCount(0)
  })
})

test.describe('when the source gives another text', () => {
  test.use({ extraHTTPHeaders: { [HEADER]: 'changed' } })

  test('the flows page says the active version answers with its own documents, and leads to it', async ({ page }) => {
    await page.goto('/plexus/flows')
    const card = flowCardOf(page)
    await expect(card.getByText(ACTIVE_BEHIND, { exact: true })).toBeVisible()
    await card.getByRole('link', { name: 'Open version 1', exact: true }).click()
    await expect(page).toHaveURL(/\/plexus\/flows\/documented\/versions\/1$/)
    await expect(page.getByText(`This is the active version. ${BEHIND}`, { exact: true })).toBeVisible()
  })

  test('each card says so and offers the press; the canvas says so and offers it beside Activate', async ({ page }) => {
    await page.goto(VERSIONS)
    for (const number of [1, 2]) {
      await expect(cardOf(page, number).getByText(BEHIND, { exact: true })).toBeVisible()
      await expect(cardOf(page, number).getByRole('button', { name: `${BUTTON}, version ${number}`, exact: true })).toBeVisible()
      await expect(rowButtonOf(page, number)).toHaveText(BUTTON)
    }
    await expect(buttonOf(page)).toHaveCount(0)
    await axeFinds(page, 'article')

    await page.goto(`${VERSIONS}/2`)
    await expect(page.getByText(`Version 1 is active. ${BEHIND}`, { exact: true })).toBeVisible()
    await expect(buttonOf(page)).toBeVisible()
    await expect(buttonOf(page)).not.toHaveAttribute('aria-disabled', 'true')
    await axeFinds(page, 'body')
  })

  test('the dialog before activating says what the version would answer with', async ({ page }) => {
    await page.goto(VERSIONS)
    await cardOf(page, 2).getByRole('button', { name: 'Activate version 2', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Activate version 2?', exact: true })
    await expect(dialog.getByText(`${BEHIND} ${WOULD}`, { exact: true })).toBeVisible()
    await axeFinds(page, 'dialog')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
  })

  test('an edit on the canvas makes the press inert, with its reason', async ({ page }) => {
    await page.goto(`${VERSIONS}/2`)
    await expect(buttonOf(page)).toBeVisible()
    // An edit: the reply's text in the node's panel.
    await page.locator('.vue-flow__node[data-id="reply"]').click()
    const text = page.getByRole('complementary').getByLabel('Text', { exact: true })
    await typeInto(text, 'Edited.')
    await expect(page.getByText(/^Edited, not saved\. Version 1 is active\./)).toBeVisible()
    await expect(buttonOf(page)).toHaveAttribute('aria-disabled', 'true')
    await expect(page.getByText('Save or discard your edits to draft with the current documents.', { exact: true })).toBeVisible()
  })

  test('nothing scrolls sideways at 375 px', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto('/plexus/flows')
    await expect(flowCardOf(page).getByText(ACTIVE_BEHIND, { exact: true })).toBeVisible()
    await noSidewaysScroll(page)
    await page.goto(VERSIONS)
    await expect(cardOf(page, 2).getByText(BEHIND, { exact: true })).toBeVisible()
    await noSidewaysScroll(page)
    await page.goto(`${VERSIONS}/2`)
    await expect(buttonOf(page)).toBeVisible()
    await noSidewaysScroll(page)
  })
})

test.describe('when the source gives the same documents in another order', () => {
  test.use({ extraHTTPHeaders: { [HEADER]: 'reordered' } })

  test('they are other documents', async ({ page }) => {
    await page.goto(VERSIONS)
    await expect(cardOf(page, 2).getByText(BEHIND, { exact: true })).toBeVisible()
    await expect(rowButtonOf(page, 2)).toBeVisible()
  })
})

test.describe('when the source cannot be read', () => {
  test.use({ extraHTTPHeaders: { [HEADER]: 'unreadable' } })

  test('the card and the canvas say so, and offer no press', async ({ page }) => {
    await page.goto(VERSIONS)
    await expect(cardOf(page, 2).getByText(UNREADABLE, { exact: true })).toBeVisible()
    await expect(page.getByText(BEHIND, { exact: true })).toHaveCount(0)
    await expect(anyButtonOf(page)).toHaveCount(0)

    await page.goto(`${VERSIONS}/2`)
    await expect(page.getByText(`Version 1 is active. ${UNREADABLE}`, { exact: true })).toBeVisible()
    await expect(buttonOf(page)).toHaveCount(0)

    await page.goto('/plexus/flows')
    await expect(flowCardOf(page).getByText('Version 1', { exact: true })).toBeVisible()
    await expect(flowCardOf(page).getByText(/documents it was made with/)).toHaveCount(0)
  })
})

test.describe('a viewer', () => {
  test.use({ extraHTTPHeaders: { [HEADER]: 'changed', 'X-Plexus-Demo-Viewer': '1' } })

  test('sees the sentences and no button', async ({ page }) => {
    await page.goto('/plexus/flows')
    await expect(flowCardOf(page).getByText(ACTIVE_BEHIND, { exact: true })).toBeVisible()

    await page.goto(VERSIONS)
    await expect(cardOf(page, 2).getByText(BEHIND, { exact: true })).toBeVisible()
    await expect(anyButtonOf(page)).toHaveCount(0)

    await page.goto(`${VERSIONS}/2`)
    await expect(page.getByText(`Version 1 is active. ${BEHIND}`, { exact: true })).toBeVisible()
    await expect(buttonOf(page)).toHaveCount(0)
  })
})

test.describe('the press', () => {
  test.use({ extraHTTPHeaders: { [HEADER]: 'changed' } })

  test('a refusal is an alert where it was pressed', async ({ page }) => {
    await page.route('**/plexus/api/versions/*/documents', (route) =>
      route.fulfill({ status: 409, json: { message: 'The source of "documents" cannot be read here, so no draft was made.' } }),
    )
    await page.goto(VERSIONS)
    await rowButtonOf(page, 2).click()
    await expect(cardOf(page, 2).getByRole('alert')).toHaveText('The source of "documents" cannot be read here, so no draft was made.')

    await page.route('**/plexus/api/versions/*/documents', (route) => route.fulfill({ status: 419, json: { message: 'CSRF token mismatch.' } }))
    await page.goto(`${VERSIONS}/2`)
    await buttonOf(page).click()
    await expect(page.getByRole('alert')).toHaveText('Your session has ended: reload the page to draft with the current documents.')
  })

  const REFUSED = 'The source of "documents" cannot be read here, so no draft was made.'

  test('refused on a card because the source cannot be read by then: the card reads again, says so, and offers no press', async ({ page }) => {
    await page.goto(VERSIONS)
    await expect(rowButtonOf(page, 2)).toBeVisible()
    await page.setExtraHTTPHeaders({ [HEADER]: 'unreadable' })
    await rowButtonOf(page, 2).click()

    await expect(cardOf(page, 2).getByRole('alert')).toHaveText(REFUSED)
    await expect(cardOf(page, 2).getByText(UNREADABLE, { exact: true })).toBeVisible()
    await expect(page.getByText(BEHIND, { exact: true })).toHaveCount(0)
    await expect(anyButtonOf(page)).toHaveCount(0)
    // The button that held the focus is gone: the focus is on the page's heading, as after an activation that took it away.
    await expect(page.getByRole('heading', { name: 'Versions', level: 1 })).toBeFocused()
  })

  test('refused on the canvas because the source cannot be read by then: the canvas reads again, says so, and offers no press', async ({ page }) => {
    await page.goto(`${VERSIONS}/2`)
    await expect(buttonOf(page)).toBeVisible()
    await page.setExtraHTTPHeaders({ [HEADER]: 'unreadable' })
    await buttonOf(page).click()

    await expect(page.getByRole('alert')).toHaveText(REFUSED)
    await expect(page.getByText(`Version 1 is active. ${UNREADABLE}`, { exact: true })).toBeVisible()
    await expect(anyButtonOf(page)).toHaveCount(0)
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
  })

  /** Every press the page sends from now on; the server's answer to each is the refusal, so nothing is made. */
  async function refusedPresses(page: Page): Promise<string[]> {
    const sent: string[] = []
    await page.route('**/plexus/api/versions/*/documents', (route) => {
      sent.push(route.request().url())

      return route.fulfill({ status: 409, json: { message: REFUSED } })
    })

    return sent
  }

  /** Holds every answer of `pattern` that is asked once a press was sent, until `held` is let go. */
  async function holdReadsAfter(page: Page, pattern: RegExp | string, sent: string[]): Promise<() => void> {
    let release: () => void = () => {}
    const held = new Promise<void>((done) => {
      release = done
    })
    await page.route(pattern, async (route) => {
      if (sent.length > 0) {
        await held
      }
      await route.fallback()
    })

    return release
  }

  test('on the canvas, a second press while the page reads again sends nothing, and the first answer is said once it has read', async ({ page }) => {
    const sent = await refusedPresses(page)
    const release = await holdReadsAfter(page, /\/plexus\/api\/versions\/\d+$/, sent)
    await page.goto(`${VERSIONS}/2`)
    await buttonOf(page).click()
    await expect.poll(() => sent.length).toBe(1)
    // The read again is held open: the press is not offered meanwhile.
    await page.getByRole('button', { name: /^(Draft with the current documents|Drafting…)$/ }).click({ force: true })
    await page.waitForTimeout(300)
    expect(sent).toHaveLength(1)

    release()
    await expect(page.getByRole('alert')).toHaveText(REFUSED)
    expect(sent).toHaveLength(1)
  })

  test('on a card, a second press while the list is read again sends nothing, and the first answer is said once it has read', async ({ page }) => {
    const sent = await refusedPresses(page)
    const release = await holdReadsAfter(page, '**/plexus/api/flows/documented/versions', sent)
    await page.goto(VERSIONS)
    await rowButtonOf(page, 2).click()
    await expect.poll(() => sent.length).toBe(1)
    await cardOf(page, 2).getByRole('button', { name: /^(Draft with the current documents|Drafting…)/ }).click({ force: true })
    await page.waitForTimeout(300)
    expect(sent).toHaveLength(1)

    release()
    await expect(cardOf(page, 2).getByRole('alert')).toHaveText(REFUSED)
    expect(sent).toHaveLength(1)
  })

  test('makes the next version, lands on its canvas and says what it is; "What changed" names the document', async ({ page }) => {
    await page.goto(VERSIONS)
    await rowButtonOf(page, 2).click()

    await expect(page).toHaveURL(/\/plexus\/flows\/documented\/versions\/3$/)
    await expect(page.getByRole('status').filter({ hasText: DRAFTED })).toHaveText(DRAFTED)
    // Version 3 holds what the source gives now: nothing is behind, so nothing is said or offered.
    await expect(page.getByText('Version 1 is active.', { exact: true })).toBeVisible()
    await expect(buttonOf(page)).toHaveCount(0)

    await page.goto(VERSIONS)
    await expect(cardOf(page, 3).getByText('Version 2 with the documents of "documents" as their source gives them now.', { exact: true })).toBeVisible()
    const panel = page.getByRole('region', { name: 'What changed' })
    await expect(panel.getByText('Contact.md in documents: changed', { exact: true })).toBeVisible()
  })

  test('pressed on a stale canvas of the new version, it says nothing is new; read again, nothing is behind and no press is offered', async ({ page }) => {
    // The first read of version 3 says it is behind, as a page read before the source changed back would; the reads
    // after the press are the server's own.
    let stale = true
    await page.route(/\/plexus\/api\/versions\/\d+$/, async (route) => {
      const response = await route.fetch()
      const body = (await response.json()) as { version: { number: number; documents: { behind: string[]; unreadable: string[] } } }
      if (stale && body.version.number === 3) {
        stale = false
        body.version.documents = { behind: ['documents'], unreadable: [] }
      }
      await route.fulfill({ response, json: body })
    })
    await page.goto(`${VERSIONS}/3`)
    await expect(page.getByText(`Version 1 is active. ${BEHIND}`, { exact: true })).toBeVisible()
    await buttonOf(page).click()

    await expect(page.getByRole('status').filter({ hasText: NOTHING_NEW })).toHaveText(NOTHING_NEW)
    await expect(page.getByText('Version 1 is active.', { exact: true })).toBeVisible()
    await expect(page.getByText(BEHIND, { exact: true })).toHaveCount(0)
    await expect(anyButtonOf(page)).toHaveCount(0)
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
    await expect(page).toHaveURL(/\/plexus\/flows\/documented\/versions\/3$/)
    const versions = (await (await page.request.get('/plexus/api/flows/documented/versions')).json()) as { versions: unknown[] }
    expect(versions.versions).toHaveLength(3)
  })

  test('pressed on a stale card of the new version, it says nothing is new there; read again, no press is offered', async ({ page }) => {
    let stale = true
    await page.route('**/plexus/api/flows/documented/versions', async (route) => {
      const response = await route.fetch()
      const body = (await response.json()) as { versions: { number: number; documents: { behind: string[]; unreadable: string[] } }[] }
      if (stale) {
        stale = false
        body.versions.find((version) => version.number === 3)!.documents = { behind: ['documents'], unreadable: [] }
      }
      await route.fulfill({ response, json: body })
    })
    await page.goto(VERSIONS)
    await expect(cardOf(page, 3).getByText(BEHIND, { exact: true })).toBeVisible()
    await rowButtonOf(page, 3).click()

    await expect(cardOf(page, 3).getByRole('status').filter({ hasText: NOTHING_NEW })).toHaveText(NOTHING_NEW)
    await expect(cardOf(page, 3).getByText(BEHIND, { exact: true })).toHaveCount(0)
    await expect(rowButtonOf(page, 3)).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Versions', level: 1 })).toBeFocused()
    const versions = (await (await page.request.get('/plexus/api/flows/documented/versions')).json()) as { versions: unknown[] }
    expect(versions.versions).toHaveLength(3)
  })
})
