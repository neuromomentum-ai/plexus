import { expect, type Page, type Request } from '@playwright/test'
import { faultOf, openGroup, panelOf } from './page'

// The demo's seeded flow `editable`: its address, its drawing's positions, its registry's effort entry, and the requests a page sends: kept or recognised.

export const PATH = '/plexus/flows/editable/versions/1'

export const SEEDED: Positions & Record<'start' | 'answer' | 'route' | 'declined' | 'answered', { x: number; y: number }> = {
  start: { x: 0, y: 80 },
  answer: { x: 320, y: 40 },
  route: { x: 640, y: 40 },
  declined: { x: 960, y: 0 },
  answered: { x: 960, y: 220 },
}

export const ORIGINAL = 'Answer from the documents in one short paragraph.'
export const standing = (edited: boolean) => `${edited ? 'Edited, not saved. ' : ''}No version is active yet.`

export type Positions = Record<string, { x: number; y: number }>

/** Every layout the page asks to save, answered at once by a made `200`, and what was sent. */
export async function layoutsOf(page: Page): Promise<Positions[]> {
  const sent: Positions[] = []

  await page.route('**/plexus/api/versions/*/layout', async (route) => {
    if (route.request().method() !== 'PUT') {
      await route.continue()

      return
    }

    const { positions } = route.request().postDataJSON() as { positions: Positions }
    sent.push(positions)
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ positions }) })
  })

  return sent
}

/** Every request that is not a read or a check. */
export function sentOf(page: Page): string[] {
  const sent: string[] = []
  page.on('request', (request) => {
    if (request.method() !== 'GET' && !/\/api\/graphs\/check$/.test(request.url())) {
      sent.push(`${request.method()} ${new URL(request.url()).pathname}`)
    }
  })

  return sent
}

/** Every request that is not a GET, from now on. */
export function writesOf(page: Page): Request[] {
  const sent: Request[] = []
  page.on('request', (request) => request.method() !== 'GET' && sent.push(request))

  return sent
}

export const isCheck = (request: Request) => request.method() === 'POST' && /\/plexus\/api\/graphs\/check$/.test(request.url())

/** A request that saves a version of the flow `slug`. */
export const isSaveOf = (slug: string) => (request: { method(): string; url(): string }): boolean =>
  request.method() === 'POST' && new RegExp(`/plexus/api/flows/${slug}/versions$`).test(request.url())

export const isSave = isSaveOf('editable')
export const isSaveOfShapable = isSaveOf('shapable')

export const MODEL = 'claude-opus-5-5'
export const OPUS = { model: MODEL, provider: 'anthropic', path: ['output_config', 'effort'], values: ['low', 'medium', 'high'] }

/** The registry with the one effort entry above, and the model among those a node may choose. */
export async function withEfforts(page: Page): Promise<void> {
  await page.route('**/plexus/api/registry', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { models: string[]; model_efforts: unknown[] }
    body.models = body.models.includes(MODEL) ? body.models : [...body.models, MODEL]
    body.model_efforts = [OPUS]
    await route.fulfill({ response, json: body })
  })
}


/** The agent of `editable` chosen, two more of its groups open and a problem at Timeout: a panel with all it can say. */
export async function troubledAgent(page: Page): Promise<void> {
  await page.goto(PATH)
  await page.locator('.vue-flow__node[data-id="answer"]').click()
  await openGroup(page, 'Model')
  await openGroup(page, 'Knowledge, tools and skills')
  await panelOf(page).getByLabel('Timeout, seconds', { exact: true }).fill('700')
  await expect(faultOf(page, 'timeout must be a whole number of seconds from 1 to 600')).toBeVisible()
}
