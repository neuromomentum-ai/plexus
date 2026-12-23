import type { Locator, Page, Request } from '@playwright/test'

export const FAIL_INK = 'rgb(153, 27, 27)'
export const writes = (requests: Request[]) => requests.filter((request) => request.method() !== 'GET').map((request) => `${request.method()} ${new URL(request.url()).pathname}`)

export function watched(page: Page): Request[] {
  const requests: Request[] = []
  page.on('request', (request) => request.url().includes('/plexus/api/') && requests.push(request))

  return requests
}

/** The cards of the library, by the heading each has. */
export const entryOf = (page: Page, name: string): Locator =>
  page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { name, level: 2, exact: true }) })

/** What a card says under a term of its list. */
export const termOf = (card: Locator, term: string): Locator => card.locator('dt', { hasText: term }).locator('xpath=following-sibling::dd[1]')
