import AxeBuilder from '@axe-core/playwright'
import { expect, test, type APIRequestContext, type Locator, type Page, type Request, type Route } from '@playwright/test'

// The tokens of a flow's webhook, on the flow's page: "Make a token", the dialog that asks a name and shows the token
// once, each token's "Delete" and its question, and "Copy the address". They are made and deleted for real on the
// demo's flow `decide`, each token named `e2e-…` and deleted through the API after each test, also when a test fails,
// so this file runs on the demo `demo-triggers-writing`, which only schedules-setting.spec.ts and listener-setting.spec.ts
// share, and those touch no token. What the demo has no row for (an active version started at a webhook, an address) is the real
// answer changed, never the HTML; the tokens the box lists are the real ones. The demo is not a secure context, so its
// clipboard is given a stand-in that keeps what it was given in `window.__copied`.

declare global {
  interface Window {
    __copied?: string
  }
}

/** Answers a request with the real answer, changed. */
async function changed<T>(route: Route, change: (body: T) => void): Promise<void> {
  const real = await route.fetch()
  const body = (await real.json()) as T
  change(body)
  await route.fulfill({ response: real, json: body })
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** How far the document scrolls sideways: zero or less when it does not. */
const sideways = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

type Row = Record<string, unknown>

const VIEWER = { 'X-Plexus-Demo-Viewer': '1' }
const FLOW = /\/plexus\/api\/flows\/decide$/
const ADDRESS = 'https://example.test/hooks/decide'
const OFF = 'No address answers on this host: its configuration names no path for hooks.'
const SHAPE = /plx_[0-9A-Za-z]{40}/
const UNSOUND = "A token's name must be 1 to 64 letters, digits, - or _."

/** The token the demo set in its cookie, as a write sends it back. */
async function xsrf(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

const headers = async (api: APIRequestContext, more: Record<string, string> = {}) => ({ Accept: 'application/json', 'X-XSRF-TOKEN': await xsrf(api), ...more })

interface Listed {
  id: number
  name: string
}

async function listed(api: APIRequestContext): Promise<Listed[]> {
  const answer = (await (await api.get('/plexus/api/flows/decide')).json()) as { trigger: { hooks: { tokens: Listed[] } } }

  return answer.trigger.hooks.tokens
}

/** Makes a token through the API, as one who may set; answers its id. The token itself is dropped here. */
async function made(api: APIRequestContext, name: string): Promise<number> {
  await api.get('/plexus/api/flows/decide')
  const answer = await api.post('/plexus/api/flows/decide/hook-tokens', { data: { name }, headers: await headers(api) })
  expect(answer.status(), await answer.text()).toBe(201)

  return ((await answer.json()) as { made: { id: number } }).made.id
}

/** Deletes every token of `decide` this file made (`e2e-…`), so a failed test leaves the demo as seeded. */
test.afterEach(async ({ page, request }) => {
  // A failed press reads the flow again: a read in flight when the test ends is let go, or it throws into the next test.
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  for (const token of (await listed(request)).filter((one) => one.name.startsWith('e2e-'))) {
    const answer = await request.delete(`/plexus/api/flows/decide/hook-tokens/${token.id}`, { headers: await headers(request) })
    expect([200, 404]).toContain(answer.status())
  }

  expect((await listed(request)).filter((one) => one.name.startsWith('e2e-'))).toEqual([])
})

/** The clipboard of a secure page, with a stand-in that keeps what it was given. */
async function withClipboard(page: Page): Promise<void> {
  await page.addInitScript(() => {
    Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true })
    Object.defineProperty(navigator, 'clipboard', {
      value: { writeText: (text: string) => { window.__copied = text; return Promise.resolve() } },
      configurable: true,
    })
  })
}

/** The flow's page as one started by a webhook with an active version 2; its tokens are the real ones. */
async function opened(page: Page, options: { viewer?: boolean; off?: boolean; ability?: { trigger?: boolean } } = {}): Promise<void> {
  if (options.viewer === true) {
    await page.setExtraHTTPHeaders(VIEWER)
  }

  await page.route(FLOW, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: { hooks: Row } & Row; can: { trigger: boolean } }>(route, (body) => {
      if (options.ability?.trigger !== undefined) {
        body.can = { ...body.can, trigger: options.ability.trigger }
      }

      body.trigger = {
        ...body.trigger,
        kind: 'trigger.webhook',
        asleep: [],
        queue: null,
        hooks: { ...body.trigger.hooks, address: options.off === true ? null : ADDRESS, off: options.off === true ? OFF : null },
      }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 2 }
    }),
  )
  await page.goto('/plexus/flows/decide/versions')
}

const box = (page: Page) => page.getByRole('region', { name: 'How this flow is started: by a webhook' })
const dialogOf = (page: Page) => page.locator('dialog.make-token[open]')
const questionOf = (page: Page, name: string) => page.getByRole('dialog', { name: `Delete the token ${name}?` })

/** Opens the dialog and makes a token of that name; answers the dialog, showing the token. */
async function making(page: Page, name: string): Promise<{ dialog: Locator; token: string }> {
  await box(page).getByRole('button', { name: 'Make a token' }).click()
  const dialog = dialogOf(page)
  await expect(dialog.getByRole('heading', { name: 'Make a token for decide' })).toBeVisible()
  await dialog.getByLabel('Name').fill(name)
  await dialog.getByRole('button', { name: 'Make the token' }).click()
  await expect(dialog.getByRole('heading', { name: `The token ${name} is made` })).toBeVisible()
  const token = (await dialog.locator('code').innerText()).trim()
  expect(token).toMatch(new RegExp(`^${SHAPE.source}$`))

  return { dialog, token }
}

test('a token is made, shown once with a way to copy it, and kept nowhere after the dialog closes', async ({ page, request }) => {
  await withClipboard(page)
  await opened(page)
  await expect(box(page).getByText('e2e-crm')).toHaveCount(0)

  await box(page).getByRole('button', { name: 'Make a token' }).click()
  const dialog = dialogOf(page)
  await expect(dialog.getByRole('heading', { name: 'Make a token for decide' })).toBeVisible()
  await expect(dialog.getByLabel('Name')).toBeFocused()
  await expect(dialog.getByText('Letters, digits, - and _. The runs it starts are counted under this name.')).toBeVisible()
  await scan(page)

  await dialog.getByLabel('Name').fill('e2e-crm')
  await dialog.getByRole('button', { name: 'Make the token' }).click()

  await expect(dialog.getByRole('heading', { name: 'The token e2e-crm is made' })).toBeVisible()
  await expect(
    dialog.getByText(
      'This is the only time it is shown. Copy it now and give it to the service that will call decide. Plexus keeps no copy it could show you again: a lost token is deleted and a new one made.',
    ),
  ).toBeVisible()
  const code = dialog.locator('code')
  const token = (await code.innerText()).trim()
  expect(token).toMatch(/^plx_[0-9A-Za-z]{40}$/)
  await expect(dialog.getByRole('button', { name: 'Copy the token' })).toBeFocused()
  await scan(page)

  await dialog.getByRole('button', { name: 'Copy the token' }).click()
  await expect(dialog.getByRole('status')).toHaveText('Copied.')
  expect(await page.evaluate(() => window.__copied)).toBe(token)
  await scan(page)

  // Escape closes nothing: it says why.
  await page.keyboard.press('Escape')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByRole('status')).toHaveText('This is the only time the token is shown: copy it, then press "I have it, close".')
  await expect(dialog.locator('code')).toHaveText(token)
  await scan(page)

  await dialog.getByRole('button', { name: 'I have it, close' }).click()
  await expect(page.locator('dialog.make-token')).toBeHidden()

  // The box, read again, lists the token by its name and last four: never the token.
  const row = box(page).getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'e2e-crm' }) })
  await expect(row.getByText(`plx_…${token.slice(-4)}`)).toBeVisible()

  const answer = await (await request.get('/plexus/api/flows/decide')).text()
  const kept = await page.evaluate(() => ({
    html: document.documentElement.outerHTML,
    href: location.href,
    state: JSON.stringify(history.state),
    local: JSON.stringify(Object.entries(localStorage)),
    session: JSON.stringify(Object.entries(sessionStorage)),
  }))

  for (const [place, text] of Object.entries({ ...kept, answer })) {
    expect(text, place).not.toContain(token)
    expect(text, place).not.toMatch(SHAPE)
  }
})

test('leaving the page while the token is shown asks first, and a dismissed question keeps the dialog; the token is emptied when the page is hidden, and Escape past the first does not close the dialog either', async ({ page }) => {
  await opened(page)
  const { dialog, token } = await making(page, 'e2e-x')

  await test.step('leaving the page while the token is shown asks first, and a dismissed question keeps the dialog', async () => {
    const asked: string[] = []

    page.on('dialog', (question) => {
      asked.push(question.message())
      void question.dismiss()
    })

    const head = page.locator('nav[aria-label="Breadcrumb"] a[href$="/plexus/flows"]')
    await head.dispatchEvent('click')
    await expect.poll(() => asked.length).toBe(1)
    expect(asked[0]).toBe('Leave? The token e2e-x is not shown again.')
    await expect(dialog).toBeVisible()
    await expect(page).toHaveURL(/\/plexus\/flows\/decide\/versions$/)
  })

  await test.step('the token is emptied when the page is hidden, and Escape past the first does not close the dialog either', async () => {
    await page.keyboard.press('Escape')
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    await expect(dialog.locator('code')).toHaveText(token)

    await page.evaluate(() => window.dispatchEvent(new Event('pagehide')))
    await expect(dialog.locator('code')).toHaveText('')
    expect(await page.evaluate(() => document.documentElement.outerHTML)).not.toContain(token)
  })
})

test('a name that is not one, or is taken, is said under Name, focused, and nothing is made', async ({ page, request }) => {
  await made(request, 'e2e-crm')
  await opened(page)

  await box(page).getByRole('button', { name: 'Make a token' }).click()
  const dialog = dialogOf(page)
  const name = dialog.getByLabel('Name')

  await name.fill('a b')
  await dialog.getByRole('button', { name: 'Make the token' }).click()
  await expect(dialog.getByText(UNSOUND)).toBeVisible()
  await expect(name).toBeFocused()
  await expect(name).toHaveAttribute('aria-invalid', 'true')
  await scan(page)

  await name.fill('E2E-CRM')
  await dialog.getByRole('button', { name: 'Make the token' }).click()
  await expect(dialog.getByText('The flow decide already has a token named E2E-CRM, whatever the case of its letters.')).toBeVisible()
  await expect(name).toBeFocused()

  expect((await listed(request)).filter((one) => one.name.startsWith('e2e-')).map((one) => one.name)).toEqual(['e2e-crm'])

  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(page.locator('dialog.make-token')).toBeHidden()
  await expect(box(page).getByRole('button', { name: 'Make a token' })).toBeFocused()
})

test('a lost answer (a 502 with an HTML body) is not said to be a token not made: the flow is read again, and no token was made here', async ({ page, request }) => {
  const reads: URL[] = []
  const posts: Request[] = []
  await page.route(/\/plexus\/api\/flows\/decide\/hook-tokens$/, (route) => {
    if (route.request().method() !== 'POST') {
      return route.fallback()
    }

    // The answer of a proxy: no request reaches the demo, so no token is made.
    posts.push(route.request())

    return route.fulfill({ status: 502, contentType: 'text/html', body: '<html><body>Bad gateway</body></html>' })
  })
  await opened(page)
  page.on('request', (request) => {
    const url = new URL(request.url())

    if (request.method() === 'GET' && url.pathname === '/plexus/api/flows/decide') {
      reads.push(url)
    }
  })

  await box(page).getByRole('button', { name: 'Make a token' }).click()
  const dialog = dialogOf(page)
  await dialog.getByLabel('Name').fill('e2e-lost')
  const before = reads.length
  await dialog.getByRole('button', { name: 'Make the token' }).click()

  await expect(dialog.getByRole('alert')).toHaveText('No answer came: the token may have been made. Look at the list before making it again.')
  await expect(dialog.getByRole('alert')).toBeFocused()
  await expect(dialog.getByRole('button', { name: 'Make the token' })).toBeVisible()
  await expect.poll(() => reads.length).toBe(before + 1)
  expect(posts).toHaveLength(1)
  expect((await listed(request)).filter((one) => one.name.startsWith('e2e-'))).toEqual([])
})

test('a 403 whose re-read says the reader no longer may set keeps the dialog, its alert and its focus; closed, the box has no button', async ({ page, request }) => {
  const ability: { trigger?: boolean } = {}
  await page.route(/\/plexus\/api\/flows\/decide\/hook-tokens$/, (route) =>
    route.request().method() === 'POST' ? route.fulfill({ status: 403, json: { message: 'This action is unauthorized.' } }) : route.fallback(),
  )
  await opened(page, { ability })

  await box(page).getByRole('button', { name: 'Make a token' }).click()
  const dialog = dialogOf(page)
  await dialog.getByLabel('Name').fill('e2e-gone')
  // The ability is taken away: the flow read after the press says so.
  ability.trigger = false
  await dialog.getByRole('button', { name: 'Make the token' }).click()

  await expect(dialog.getByRole('alert')).toHaveText("You may not make or delete this flow's tokens.")
  await expect(dialog.getByRole('alert')).toBeFocused()
  // Let the read after the press come in, then the dialog is still there with its alert.
  await expect(box(page).getByRole('button', { name: 'Make a token' })).toHaveCount(0)
  await expect(dialog.getByRole('alert')).toBeVisible()
  await expect(dialog).toBeVisible()

  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(page.locator('dialog.make-token')).toHaveCount(0)
  expect((await listed(request)).filter((one) => one.name.startsWith('e2e-'))).toEqual([])
})

test('a token is deleted after a question: keeping it sends nothing, deleting it does, and the list no longer holds it', async ({ page, request }) => {
  const id = await made(request, 'e2e-old')
  await opened(page)
  const sent: Request[] = []

  page.on('request', (one) => one.method() !== 'GET' && one.url().includes('/plexus/api/') && sent.push(one))

  await box(page).getByRole('button', { name: 'Delete the token e2e-old' }).click()
  const question = questionOf(page, 'e2e-old')
  await expect(question.getByText('Whoever sends with it is refused from now on. This cannot be undone.')).toBeVisible()
  await expect(question.getByRole('button', { name: 'Delete the token' })).toBeVisible()
  await scan(page)

  await question.getByRole('button', { name: 'Keep it' }).click()
  await expect(question).toBeHidden()
  expect(sent).toHaveLength(0)
  expect((await listed(request)).map((one) => one.id)).toContain(id)

  await box(page).getByRole('button', { name: 'Delete the token e2e-old' }).click()
  const answered = page.waitForResponse((response) => response.request().method() === 'DELETE')
  await questionOf(page, 'e2e-old').getByRole('button', { name: 'Delete the token' }).click()
  const response = await answered
  expect(response.status()).toBe(200)
  expect(await response.json()).toEqual({ deleted: true })
  expect(new URL(response.url()).pathname).toBe(`/plexus/api/flows/decide/hook-tokens/${id}`)

  await expect(page.getByText('e2e-old is deleted.')).toBeVisible()
  await expect(box(page).getByRole('heading', { name: 'e2e-old' })).toHaveCount(0)
  expect((await listed(request)).map((one) => one.id)).not.toContain(id)
})

test('Copy the address copies the address and says so, for one who may set and for one who may not', async ({ page }) => {
  await withClipboard(page)
  await opened(page)

  await box(page).getByRole('button', { name: 'Copy the address' }).click()
  await expect(box(page).getByRole('status')).toHaveText('Copied.')
  expect(await page.evaluate(() => window.__copied)).toBe(ADDRESS)
  await scan(page)

  const viewer = await page.context().newPage()
  await withClipboard(viewer)
  await opened(viewer, { viewer: true })
  await viewer.getByRole('button', { name: 'Copy the address' }).click()
  await expect(box(viewer).getByRole('status')).toHaveText('Copied.')
  expect(await viewer.evaluate(() => window.__copied)).toBe(ADDRESS)
  await scan(viewer)
})

test('where no clipboard is given, the address is selected and copied by the browser, and the box says when that fails', async ({ page }) => {
  await page.addInitScript(() => {
    ;(document as unknown as { execCommand: (command: string) => boolean }).execCommand = (command: string) => {
      window.__copied = command === 'copy' ? (window.getSelection()?.toString() ?? '') : ''

      return window.__copied !== ''
    }
  })
  await opened(page)

  await box(page).getByRole('button', { name: 'Copy the address' }).click()
  await expect(box(page).getByRole('status')).toHaveText('Copied.')
  expect(await page.evaluate(() => window.__copied)).toContain(ADDRESS)

  await page.evaluate(() => {
    ;(document as unknown as { execCommand: () => boolean }).execCommand = () => false
  })
  await box(page).getByRole('button', { name: 'Copy the address' }).click()
  await expect(box(page).getByRole('status')).toHaveText('It could not be copied here: select it and copy it.')
})

test('with hooks off no token can be made from the box, and one that is held can still be deleted', async ({ page, request }) => {
  await made(request, 'e2e-off')
  await opened(page, { off: true })

  await expect(box(page).getByText(OFF)).toBeVisible()
  await expect(box(page).getByRole('heading', { name: 'e2e-off' })).toBeVisible()
  await expect(box(page).getByRole('button', { name: 'Make a token' })).toHaveCount(0)
  await expect(box(page).getByRole('button', { name: 'Copy the address' })).toHaveCount(0)
  await expect(box(page).getByRole('button', { name: 'Delete the token e2e-off' })).toBeVisible()
  await scan(page)
})

test('one who may not set is shown no Make a token and no Delete, and the routes refuse him', async ({ page, request }) => {
  const id = await made(request, 'e2e-keep')
  await opened(page, { viewer: true })

  await expect(box(page).getByRole('heading', { name: 'e2e-keep' })).toBeVisible()
  await expect(page.getByRole('button', { name: /Make a token|Delete the token/ })).toHaveCount(0)
  await expect(box(page).getByRole('button', { name: 'Copy the address' })).toBeVisible()
  await scan(page)

  const post = await request.post('/plexus/api/flows/decide/hook-tokens', { data: { name: 'e2e-viewer' }, headers: await headers(request, VIEWER) })
  expect(post.status()).toBe(403)
  const del = await request.delete(`/plexus/api/flows/decide/hook-tokens/${id}`, { headers: await headers(request, VIEWER) })
  expect(del.status()).toBe(403)

  expect((await listed(request)).map((one) => one.name).filter((name) => name.startsWith('e2e-'))).toEqual(['e2e-keep'])
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 800 } })

  test('the box, both steps of the dialog and the question do not scroll the page sideways, and the dialogs stay inside it', async ({ page, request }) => {
    await made(request, 'e2e-' + 'a'.repeat(60))
    await withClipboard(page)
    await opened(page)

    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await box(page).getByRole('button', { name: 'Make a token' }).click()
    const dialog = dialogOf(page)
    await expect(dialog.getByLabel('Name')).toBeFocused()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await dialog.getByLabel('Name').fill('e2e-narrow')
    await dialog.getByRole('button', { name: 'Make the token' }).click()
    await expect(dialog.getByRole('heading', { name: 'The token e2e-narrow is made' })).toBeVisible()
    await dialog.getByRole('button', { name: 'Copy the token' }).click()
    await expect(dialog.getByRole('status')).toHaveText('Copied.')
    expect(await sideways(page)).toBeLessThanOrEqual(0)

    const rect = await dialog.boundingBox()
    expect(rect!.x).toBeGreaterThanOrEqual(16)
    expect(rect!.x + rect!.width).toBeLessThanOrEqual(375 - 16)
    const inside = await dialog.locator('code').evaluate((element) => element.scrollWidth <= element.clientWidth + 1)
    expect(inside).toBe(true)
    await scan(page)

    await dialog.getByRole('button', { name: 'I have it, close' }).click()
    await expect(page.locator('dialog.make-token')).toBeHidden()

    await box(page).getByRole('button', { name: `Delete the token e2e-${'a'.repeat(60)}` }).click()
    await expect(questionOf(page, `e2e-${'a'.repeat(60)}`)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})
