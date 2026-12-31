import { expect, type Locator, type Page } from '@playwright/test'

// The two boxes of the outside agents, as the demo's seed fills them (DemoSeeder.php, offered()).

export const toolBoxOf = (page: Page): Locator => page.getByRole('region', { name: 'As a tool for outside agents' })
export const agentsBoxOf = (page: Page): Locator => page.getByRole('region', { name: 'Outside agents', exact: true })

/** Each state a box is drawn in by the seed, where it stands, and a sentence that says it has been read. */
export const AGENT_BOXES = [
  {
    name: 'a flow offered and called', path: '/plexus/flows/tenders/versions', boxOf: toolBoxOf,
    read: /Outside agents called it 14 times in the last 24 hours\./,
  },
  {
    name: 'a flow offered and not shown', path: '/plexus/flows/morning-stories/versions', boxOf: toolBoxOf,
    read: 'Not shown to agents now: the flow has no active version.',
  },
  {
    name: 'a flow not offered', path: '/plexus/flows/news-digest/versions', boxOf: toolBoxOf,
    read: 'This flow is not offered.',
  },
  { name: 'the outside agents', path: '/plexus/triggers', boxOf: agentsBoxOf, read: 'May call morning_stories.' },
] as const

/** Opens the page of a box and answers the box, once it shows what the seed gave it. */
export async function openedBox(page: Page, { path, boxOf, read }: (typeof AGENT_BOXES)[number]): Promise<Locator> {
  await page.goto(path)
  const box = boxOf(page)
  await expect(box.getByText(read)).toBeVisible()

  return box
}
