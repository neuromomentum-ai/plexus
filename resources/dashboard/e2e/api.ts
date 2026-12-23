import type { APIRequestContext, Page } from '@playwright/test'

/** The token the demo set in its cookie, as a write sends it back: empty until a read of the API has set it. */
export async function token(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

/** The token the page's own session holds, for a write sent beside the page. */
export async function tokenOfPage(page: Page): Promise<string> {
  return decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
}
