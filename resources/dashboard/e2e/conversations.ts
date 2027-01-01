import type { Page } from '@playwright/test'

/** The demo's conversation whose thread has no key: one refused turn and no run. */
export const KEYLESS = '8f3c2d10-5b7e-4a91-9c3e-1d2f3a4b5a91'

export const conversationAt = (id: string) => `/plexus/conversations/${id}`

/** The id of the conversation of this key in the demo's flow `assistant`. */
export async function threadIdOf(page: Page, key: string): Promise<string> {
  const read = (await (await page.request.get(`/plexus/api/flows/assistant/threads?key=${key}`)).json()) as { threads: { id: string }[] }

  return read.threads[0]!.id
}
