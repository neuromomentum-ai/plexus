import { expect, type APIRequestContext, type APIResponse, type Page } from '@playwright/test'

/** The token the demo set in its cookie, as a write sends it back: empty until a read of the API has set it. */
export async function token(api: APIRequestContext): Promise<string> {
  const cookie = (await api.storageState()).cookies.find((one) => one.name === 'XSRF-TOKEN')

  return decodeURIComponent(cookie?.value ?? '')
}

/** The token the page's own session holds, for a write sent beside the page. */
export async function tokenOfPage(page: Page): Promise<string> {
  return decodeURIComponent((await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value)
}

/** The headers of a write to the demo's API, as the dashboard sends it: the token is the one a read has set. */
export const writeHeaders = async (
  api: APIRequestContext,
  more: Record<string, string> = {},
): Promise<Record<string, string>> =>
  ({ Accept: 'application/json', 'X-XSRF-TOKEN': await token(api), ...more })

/**
 * A write to the demo's API, as the dashboard sends it: with the token the demo set in its cookie, which a read gives.
 */
export async function write(api: APIRequestContext, address: string, data: object, headers: Record<string, string> = {}): Promise<APIResponse> {
  await api.get('/plexus/api/flows')

  return api.post(address, { data, headers: await writeHeaders(api, headers) })
}

/** A run as the demo gives it now, of the shape `T` that the test reads. */
export const runNow = async <T>(api: APIRequestContext, id: number): Promise<T> => ((await (await api.get(`/plexus/api/runs/${id}`)).json()) as { run: T }).run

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

  const answer = await api.put(`${flow}/trigger`, { data: { mode, stamp }, headers: await writeHeaders(api) })
  expect(answer.status(), await answer.text()).toBe(200)
}
