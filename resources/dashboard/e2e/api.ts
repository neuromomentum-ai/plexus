import { expect, type APIRequestContext, type Page } from '@playwright/test'

/** The token the demo set in its cookie, as a write sends it back: empty until a read of the API has set it. */
export async function token(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

/** The token the page's own session holds, for a write sent beside the page. */
export async function tokenOfPage(page: Page): Promise<string> {
  return decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
}

/** The id of the newest run that a filter of the list of runs finds, such as `flow=decide`. */
export async function newestRun(api: APIRequestContext, filter: string): Promise<number> {
  const { runs } = (await (await api.get(`/plexus/api/runs?${filter}`)).json()) as { runs: { id: number }[] }

  return runs[0]!.id
}

export type Mode = 'on' | 'off' | 'trial'

/** Sets the mode of the trigger of the flow `slug`, unless it has it. */
export async function setMode(api: APIRequestContext, slug: string, mode: Mode): Promise<void> {
  const flow = `/plexus/api/flows/${slug}`
  const { mode: now, stamp } = ((await (await api.get(flow)).json()) as { trigger: { listener: { mode: Mode; stamp: string } } }).trigger.listener
  if (now === mode) {
    return
  }

  const answer = await api.put(`${flow}/trigger`, { data: { mode, stamp }, headers: { Accept: 'application/json', 'X-XSRF-TOKEN': await token(api) } })
  expect(answer.status(), await answer.text()).toBe(200)
}
