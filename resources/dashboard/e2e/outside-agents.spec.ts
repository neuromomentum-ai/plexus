import { expect, test, type APIRequestContext, type Page } from '@playwright/test'
import { agentsBoxOf, toolBoxOf } from './agents'
import { write, writeHeaders } from './api'
import { VIEWER } from './demo'
import { scan, said, withClipboard, TOKEN_SHAPE } from './page'

// The two boxes of the outside agents: "As a tool for outside agents" on a flow's page, where a flow is offered, edited
// and no longer offered, and "Outside agents" on the page Triggers, where a token is made and deleted. Writes are real,
// so this file runs on a demo of its own, `demo-agents`. It offers the flow `daily-digest`, which the demo does not
// offer, and ends that offer after each test; the tokens it makes are named `e2e-…` and deleted after each test. The
// demo offers `tenders` and `morning-stories` and holds two tokens (DemoSeeder.php, offered()), which it leaves alone.

const FLOW = '/plexus/flows/daily-digest/versions'

interface Tool {
  offer: { name: string; text: string } | null
  stamp: string
}

interface Listed {
  id: number
  name: string
  flows: string[] | null
}

const toolOf = async (api: APIRequestContext, slug: string): Promise<Tool> =>
  ((await (await api.get(`/plexus/api/flows/${slug}`)).json()) as { tool: Tool }).tool

const tokensOf = async (api: APIRequestContext): Promise<Listed[]> =>
  ((await (await api.get('/plexus/api/triggers')).json()) as { agents: { tokens: Listed[] } }).agents.tokens

const made = async (api: APIRequestContext) => (await tokensOf(api)).filter((one) => one.name.startsWith('e2e-'))

const endOffer = async (api: APIRequestContext) => {
  const { offer, stamp } = await toolOf(api, 'daily-digest')

  if (offer !== null) {
    const headers = await writeHeaders(api)
    const answer = await api.put('/plexus/api/flows/daily-digest/tool', { data: { tool: null, stamp }, headers })
    expect(answer.status(), await answer.text()).toBe(200)
  }
}

test.afterEach(async ({ request }) => {
  try {
    await endOffer(request)
  } finally {
    for (const token of await made(request)) {
      const headers = await writeHeaders(request)
      const answer = await request.delete(`/plexus/api/agent-tokens/${token.id}`, { headers })
      expect([200, 404]).toContain(answer.status())
    }
  }

  expect(await made(request)).toEqual([])
})

const offeredRowOf = (page: Page, flow: string) =>
  agentsBoxOf(page).getByRole('listitem').filter({ has: page.getByRole('link', { name: flow, exact: true }) })

// Fails without: the box's window or its question sending nothing the server stores, or a list that does not follow.
test('a flow is offered as a tool, its tool is renamed, and it is no longer offered', async ({ page, request }) => {
  await page.goto(FLOW)
  const box = toolBoxOf(page)
  await expect(box.getByText('This flow is not offered.', { exact: true })).toBeVisible()

  await box.getByRole('button', { name: 'Offer as a tool' }).click()
  const offering = page.getByRole('dialog', { name: 'Offer Daily digest as a tool' })
  await expect(offering.getByLabel("The tool's name")).toHaveValue('daily_digest')
  await expect(offering.getByLabel("The tool's name")).toBeFocused()
  await offering.getByLabel('What it does').fill('Says the digest of the day is done.')
  await scan(page)
  await offering.getByRole('button', { name: 'Offer the flow' }).click()

  await expect(said(page, 'The tool is saved.')).toBeVisible()
  await expect(box.getByText('daily_digest', { exact: true })).toBeVisible()
  await expect(box.getByText('Says the digest of the day is done.', { exact: true })).toBeVisible()
  await expect(box.getByText('No outside agent called it in the last 24 hours.')).toBeVisible()
  expect((await toolOf(request, 'daily-digest')).offer?.name).toBe('daily_digest')
  await scan(page)

  await box.getByRole('button', { name: 'Edit', exact: true }).click()
  const editing = page.getByRole('dialog', { name: 'The tool of Daily digest' })
  await expect(editing.getByLabel('What it does')).toHaveValue('Says the digest of the day is done.')
  await editing.getByLabel("The tool's name").fill('tenders')
  await editing.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(editing.getByText('Another flow is offered as tenders.')).toBeVisible()
  await editing.getByLabel("The tool's name").fill('e2e_digest')
  await editing.getByRole('button', { name: 'Save', exact: true }).click()

  await expect(editing).toBeHidden()
  await expect(box.getByText('e2e_digest', { exact: true })).toBeVisible()
  expect((await toolOf(request, 'daily-digest')).offer?.name).toBe('e2e_digest')

  await page.goto('/plexus/triggers')
  await expect(offeredRowOf(page, 'Daily digest').getByText('e2e_digest', { exact: true })).toBeVisible()
  await expect(offeredRowOf(page, 'Daily digest').getByText('No call in the last 24 hours')).toBeVisible()

  await page.goto(FLOW)
  await box.getByRole('button', { name: 'Stop offering' }).click()
  const question = page.getByRole('dialog', { name: 'Stop offering Daily digest?' })
  await scan(page)
  await question.getByRole('button', { name: 'Stop offering' }).click()

  await expect(said(page, 'The flow is no longer offered.')).toBeVisible()
  await expect(box.getByText('This flow is not offered.', { exact: true })).toBeVisible()
  expect((await toolOf(request, 'daily-digest')).offer).toBeNull()
})

// Fails without: the window that sends the ticked flows and shows the token once,
// or a row that keeps no way to delete it.
test('a token for chosen flows is made, shown once, listed with them and deleted', async ({ page, request }) => {
  await withClipboard(page)
  await page.goto('/plexus/triggers')
  const box = agentsBoxOf(page)
  await expect(box.locator('code')).toHaveText(/\/agents\/mcp$/)

  await box.getByRole('button', { name: 'Make a token' }).click()
  const dialog = page.getByRole('dialog', { name: 'Make a token for an outside agent' })
  await dialog.getByLabel('Name').fill('e2e-desk')
  await dialog.getByRole('radio', { name: 'Only the flows chosen here' }).click()
  await dialog.getByRole('checkbox', { name: 'tenders' }).check()
  await scan(page)
  await dialog.getByRole('button', { name: 'Make the token' }).click()

  const shown = page.getByRole('dialog', { name: 'The token e2e-desk is made' })
  const token = (await shown.locator('code').innerText()).trim()
  expect(token).toMatch(new RegExp(`^${TOKEN_SHAPE.source}$`))
  await shown.getByRole('button', { name: 'Copy the token' }).click()
  await expect(shown.getByRole('status')).toHaveText('Copied.')
  expect(await page.evaluate(() => window.__copied)).toBe(token)
  await scan(page)
  await shown.getByRole('button', { name: 'I have it, close' }).click()

  const row = box.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'e2e-desk' }) })
  await expect(row.getByText(`plx_…${token.slice(-4)}`)).toBeVisible()
  await expect(row.getByText(/^May call tenders\. /)).toBeVisible()
  expect((await made(request)).map((one) => one.flows)).toEqual([['tenders']])
  expect(await page.content()).not.toMatch(TOKEN_SHAPE)
  expect(await (await request.get('/plexus/api/triggers')).text()).not.toContain(token)

  await box.getByRole('button', { name: 'Delete the token e2e-desk' }).click()
  const question = page.getByRole('dialog', { name: 'Delete the token e2e-desk?' })
  await question.getByRole('button', { name: 'Delete the token' }).click()

  await expect(said(page, 'e2e-desk is deleted.')).toBeVisible()
  await expect(row).toHaveCount(0)
  expect(await made(request)).toEqual([])
})

// Fails without: the gate read by both boxes and asked by the three routes.
test('a reader is shown neither box’s buttons, and the routes refuse him', async ({ page, request }) => {
  // The writes he tries aim at what the clean-up puts back: the offer of `daily-digest` and tokens named `e2e-…`.
  const kept = await write(request, '/plexus/api/agent-tokens', { name: 'e2e-kept', flows: null })
  expect(kept.ok(), await kept.text()).toBe(true)
  const id = (await made(request))[0]!.id
  const { stamp } = await toolOf(request, 'daily-digest')
  await page.setExtraHTTPHeaders(VIEWER)

  for (const flow of ['tenders', 'daily-digest']) {
    await page.goto(`/plexus/flows/${flow}/versions`)
    await expect(toolBoxOf(page).getByText(/^You may read this; offering a flow/)).toBeVisible()
    await expect(toolBoxOf(page).getByRole('button')).toHaveCount(0)
  }

  await page.goto('/plexus/triggers')
  await expect(agentsBoxOf(page).getByRole('heading', { name: 'editor-assistant' })).toBeVisible()
  await expect(agentsBoxOf(page).getByRole('button', { name: /Make a token|Delete the token/ })).toHaveCount(0)
  await scan(page)

  const headers = await writeHeaders(request, VIEWER)
  const offer = { tool: { name: 'e2e_viewer', text: 'No.' }, stamp }
  const refused = [
    await request.put('/plexus/api/flows/daily-digest/tool', { data: offer, headers }),
    await request.post('/plexus/api/agent-tokens', { data: { name: 'e2e-viewer', flows: null }, headers }),
    await request.delete(`/plexus/api/agent-tokens/${id}`, { headers }),
  ]
  expect(refused.map((answer) => answer.status())).toEqual([403, 403, 403])
})
