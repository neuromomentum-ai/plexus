import { expect, test, type Locator, type Page } from '@playwright/test'

// Making a flow from the Flows page, against the demo's seeded database (workbench/database/seeders/DemoSeeder.php). The
// demo has no login: it allows editing unless a request carries a header that takes the ability away.
//
// The whole run shares one database. A flow made here has a slug of its own, unique within the run (the worker's index and
// the time), so that no other test's list of flows is changed except by one more card, and nothing here rests on another
// test's flows. The slug a test makes is the only thing it leaves behind.
const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const ARRANGER = { 'X-Plexus-Demo-Arranger': '1' }
const BAD_SLUG = 'Slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters.'

test.use({ viewport: { width: 1280, height: 700 } })

const buttonOf = (page: Page) => page.getByRole('button', { name: 'New flow', exact: true })
const dialogOf = (page: Page) => page.getByRole('dialog', { name: 'New flow', exact: true })
const nameOf = (page: Page) => dialogOf(page).getByLabel('Name', { exact: true })
const slugOf = (page: Page) => dialogOf(page).getByLabel('Slug', { exact: true })
const sentenceOf = (page: Page) => page.getByRole('region', { name: 'The graph' }).getByRole('status', { name: "The graph's state", exact: true })

/** A slug no other test makes: lower-case letters and digits, in words joined by hyphens. */
const unique = (worker: number, name = 'made'): string => `${name}-${worker}-${Date.now().toString(36)}`

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree. */
async function settled<T>(sent: T[]): Promise<T[]> {
  let before = -1
  await expect
    .poll(async () => {
      const same = sent.length === before
      before = sent.length

      return same
    }, { intervals: [300] })
    .toBe(true)

  return sent
}

/** Opens the Flows page once its cards are there, and the dialog by its button. */
async function opened(page: Page): Promise<void> {
  await page.goto('/plexus/flows')
  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  await buttonOf(page).click()
  await expect(dialogOf(page)).toBeVisible()
}

/** The words under a field: the element `aria-describedby` names last holds them. */
async function describedBy(field: Locator, page: Page): Promise<string[]> {
  const ids = ((await field.getAttribute('aria-describedby')) ?? '').split(' ').filter((id) => id !== '')

  return Promise.all(ids.map(async (id) => (await page.locator(`[id="${id}"]`).textContent())?.trim() ?? ''))
}

test.describe('one who may only view', () => {
  test.use({ extraHTTPHeaders: VIEWER })

  test('sees the flows and no New flow', async ({ page }) => {
    await page.goto('/plexus/flows')
    await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Flows', level: 1 })).toBeVisible()
    await expect(buttonOf(page)).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)
  })
})

test.describe('one who may only arrange', () => {
  test.use({ extraHTTPHeaders: ARRANGER })

  test('sees the flows and no New flow', async ({ page }) => {
    await page.goto('/plexus/flows')
    await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Flows', level: 1 })).toBeVisible()
    await expect(buttonOf(page)).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)
  })
})

test('opening focuses Name; the slug follows the name until it is changed by hand, then stays', async ({ page }) => {
  await opened(page)
  await expect(nameOf(page)).toBeFocused()
  await expect(nameOf(page)).toHaveValue('')
  await expect(slugOf(page)).toHaveValue('')

  await nameOf(page).pressSequentially('Klientų aptarnavimas')
  await expect(slugOf(page)).toHaveValue('klientu-aptarnavimas')
  await nameOf(page).pressSequentially(' 2')
  await expect(slugOf(page)).toHaveValue('klientu-aptarnavimas-2')

  await slugOf(page).fill('mine')
  await nameOf(page).pressSequentially(' and more')
  await expect(slugOf(page)).toHaveValue('mine')
  await nameOf(page).fill('Another name')
  await expect(slugOf(page)).toHaveValue('mine')
})

for (const closing of ['Cancel', 'Escape']) {
  test(`closing with ${closing} returns focus to New flow, and opened again the fields and sentences are empty`, async ({ page }) => {
    await opened(page)
    await nameOf(page).fill('Bad name')
    await slugOf(page).fill('Bad Slug')
    await dialogOf(page).getByRole('button', { name: 'Make the flow', exact: true }).click()
    await expect(dialogOf(page).getByText(BAD_SLUG, { exact: true })).toBeVisible()

    if (closing === 'Cancel') {
      await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()
    } else {
      await page.keyboard.press('Escape')
    }

    await expect(dialogOf(page)).toHaveCount(0)
    await expect(buttonOf(page)).toBeFocused()

    await buttonOf(page).click()
    await expect(nameOf(page)).toBeFocused()
    await expect(nameOf(page)).toHaveValue('')
    await expect(slugOf(page)).toHaveValue('')
    await expect(dialogOf(page).getByText(BAD_SLUG, { exact: true })).toHaveCount(0)
    await expect(slugOf(page)).not.toHaveAttribute('aria-invalid', 'true')
    await expect(dialogOf(page).getByRole('status')).toHaveText('')
  })
}

test('by keyboard alone: Enter opens the dialog on Name, Escape closes it and gives the focus back, and opened again at once it is whole', async ({ page }) => {
  await page.goto('/plexus/flows')
  await expect(page.getByRole('heading', { name: 'Decide, then act', level: 2 })).toBeVisible()
  const button = await buttonOf(page).elementHandle()
  await buttonOf(page).focus()
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toBeVisible()
  await expect(nameOf(page)).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(buttonOf(page)).toBeFocused()

  // At once again, as a quick hand would: the dialog opens whole.
  await page.keyboard.press('Enter')
  await expect(nameOf(page)).toBeFocused()

  // And opened again before the closing's own event has come, which a quick hand may do: the late event leaves it whole.
  await dialogOf(page).evaluate((dialog, opener) => {
    ;(dialog as HTMLDialogElement).close()
    ;(opener as HTMLElement).click()
  }, button)
  await expect(dialogOf(page)).toBeVisible()
  await expect(nameOf(page)).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(slugOf(page)).toBeFocused()
  await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).focus()
  await page.keyboard.press('Enter')
  await expect(dialogOf(page)).toHaveCount(0)
  await expect(buttonOf(page)).toBeFocused()
})

test('a slug the server refuses is said under the slug field, tied to it, with focus on it, and goes when the field is edited', async ({ page }) => {
  await opened(page)
  await nameOf(page).fill('A flow')
  await slugOf(page).fill('Bad Slug')
  await dialogOf(page).getByRole('button', { name: 'Make the flow', exact: true }).click()

  const refusal = dialogOf(page).getByText(BAD_SLUG, { exact: true })
  await expect(refusal).toBeVisible()
  await expect(slugOf(page)).toHaveAttribute('aria-invalid', 'true')
  await expect(slugOf(page)).toBeFocused()
  expect(await describedBy(slugOf(page), page)).toContain(BAD_SLUG)
  // It is the slug's, not the name's.
  await expect(nameOf(page)).not.toHaveAttribute('aria-invalid', 'true')

  await slugOf(page).pressSequentially('x')
  await expect(refusal).toHaveCount(0)
  await expect(slugOf(page)).not.toHaveAttribute('aria-invalid', 'true')
  expect(await describedBy(slugOf(page), page)).not.toContain(BAD_SLUG)
})

test('a slug a flow has is said under the slug field, and no flow is made', async ({ page }) => {
  const made: string[] = []
  page.on('response', (response) => response.request().method() === 'POST' && response.status() === 201 && made.push(response.url()))
  await opened(page)
  await nameOf(page).fill('Editable again')
  await slugOf(page).fill('editable')
  await dialogOf(page).getByRole('button', { name: 'Make the flow', exact: true }).click()

  const refusal = dialogOf(page).getByText('A flow with the slug editable already exists.', { exact: true })
  await expect(refusal).toBeVisible()
  await expect(slugOf(page)).toHaveAttribute('aria-invalid', 'true')
  await expect(slugOf(page)).toBeFocused()
  expect(await describedBy(slugOf(page), page)).toContain('A flow with the slug editable already exists.')
  await expect(dialogOf(page)).toBeVisible()
  expect(made).toEqual([])
})

test('a flow is made once though Enter is pressed twice, and the dialog stays until the answer; then its canvas opens with one chat trigger', async ({ page }, info) => {
  const slug = unique(info.workerIndex)
  const posts: string[] = []
  const writes: string[] = []
  let release!: () => void
  const held = new Promise<void>((resolve) => (release = resolve))
  await page.route('**/plexus/api/flows', async (route) => {
    if (route.request().method() !== 'POST') {
      await route.fallback()

      return
    }

    posts.push(route.request().postData() ?? '')
    await held
    await route.continue()
  })
  page.on('request', (request) => {
    if (request.method() !== 'GET' && !/\/api\/graphs\/check$/.test(request.url())) {
      writes.push(`${request.method()} ${new URL(request.url()).pathname}`)
    }
  })

  await opened(page)
  await nameOf(page).fill('A made flow')
  await slugOf(page).fill(slug)
  await nameOf(page).press('Enter')
  await nameOf(page).press('Enter')
  await expect.poll(() => posts.length).toBe(1)

  // Fails without: `{{ busy ? MAKING : 'Make the flow' }}` in NewFlow.vue.
  await expect(dialogOf(page).getByRole('button', { name: 'Making the flow…', exact: true })).toBeVisible()
  await expect(dialogOf(page).getByRole('status')).toHaveText('Making the flow…')
  await expect(dialogOf(page).getByRole('status')).toHaveClass(/text-muted/)
  await expect(dialogOf(page).getByRole('button', { name: 'Make the flow', exact: true })).toHaveCount(0)

  // While the request is in flight neither Cancel nor Escape closes the dialog (the button says it cannot, and is pressed
  // all the same, as a hand would).
  await expect(dialogOf(page).getByRole('button', { name: 'Cancel', exact: true })).toHaveAttribute('aria-disabled', 'true')
  await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).click({ force: true })
  await expect(dialogOf(page)).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(dialogOf(page)).toBeVisible()
  await expect(dialogOf(page)).toHaveJSProperty('open', true)

  release()
  await expect(page).toHaveURL(new RegExp(`/plexus/flows/${slug}/versions/1$`))
  await expect(page.getByRole('heading', { name: 'A made flow, version 1', level: 1 })).toBeVisible()
  await expect(dialogOf(page)).toHaveCount(0)
  expect(JSON.parse(posts[0]!)).toEqual({ slug, name: 'A made flow' })

  // One node, the chat trigger, and the line under the graph says so.
  const cards = page.locator('.vue-flow__node')
  await expect(cards).toHaveCount(1)
  await expect(cards.first()).toHaveAttribute('data-id', 'start')
  await expect(cards.first()).toContainText('Chat trigger')
  await expect(sentenceOf(page)).toHaveText('The graph is valid: 1 node, 0 connections, no node calls a model.')
  await expect(page.getByRole('complementary').getByRole('heading', { name: 'start', level: 2 })).toBeVisible()

  // Its one node is placed: opening it stores no layout. Nothing but the one POST was sent.
  expect(await settled(writes)).toEqual(['POST /plexus/api/flows'])
  expect(posts).toHaveLength(1)
})

test('the document scrolls again after the dialog is closed', async ({ page }) => {
  await opened(page)
  await dialogOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialogOf(page)).toHaveCount(0)

  const room = await page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight)
  expect(room, 'the Flows page is taller than the window').toBeGreaterThan(200)
  await page.evaluate(() => window.scrollTo(0, 200))
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(200)
  await page.mouse.wheel(0, 100)
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(200)
})

// 768 and 1280 px are not run: the dialog is `min(100vw - 2rem, 480px)` (NewFlow.vue), 480 px from 512 px up, so it is the same box at 768, 1280 and 2560 px, and the page behind is read only for scrolling sideways.
for (const width of [375, 2560]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 700 } })

    test('the dialog lies inside the window with a margin, as wide as it should be, and nothing scrolls sideways', async ({ page }) => {
      await opened(page)
      // With a refusal shown, the dialog is at its fullest.
      await nameOf(page).fill('A flow')
      await slugOf(page).fill('Bad Slug')
      await dialogOf(page).getByRole('button', { name: 'Make the flow', exact: true }).click()
      await expect(dialogOf(page).getByText(BAD_SLUG, { exact: true })).toBeVisible()

      const at = (await dialogOf(page).boundingBox())!
      expect(at.x).toBeGreaterThanOrEqual(15.5)
      expect(at.y).toBeGreaterThanOrEqual(15.5)
      expect(at.x + at.width).toBeLessThanOrEqual(width - 15.5)
      expect(at.y + at.height).toBeLessThanOrEqual(700 - 15.5)
      expect(Math.abs(at.width - Math.min(width - 32, 480))).toBeLessThanOrEqual(1)
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0)
      expect(await dialogOf(page).evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
    })
  })
}
