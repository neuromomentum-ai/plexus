import type { Page, Route } from '@playwright/test'
import type { Row } from './page'

/** The scheduler in the answer of a trigger with a window as one that ran `seconds` before the read, or never: the demo's own last ran twelve minutes before it was seeded. */
export function ranAgo(listener: Row, seconds: number | null): void {
  const scheduler = listener.scheduler as Row | null

  if (scheduler !== null) {
    scheduler.ran_at = seconds === null ? null : new Date(Date.parse(scheduler.now as string) - seconds * 1000).toISOString()
  }
}

/** Answers a flow's read with the real answer beside a scheduler that runs, with the trigger and the active version's number changed by `change`. The last one set on a page answers. */
export async function flowReadWithScheduler(page: Page, flows: RegExp, change: (listener: Row, flow: { active_version: Row }) => void = () => {}): Promise<void> {
  await page.route(flows, async (route: Route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { flow: { active_version: Row }; trigger: { listener: Row } }
    ranAgo(body.trigger.listener, 40)
    change(body.trigger.listener, body.flow)
    await route.fulfill({ response: real, json: body })
  })
}

export const addOf = (page: Page) => page.getByRole('main').getByRole('button', { name: 'Add a time', exact: true })

export const STALE_BOX = 'The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.'

export const STALE_FORM = 'The times of this flow have been changed since the page read them. They have been read again: save again to put this time among them as they are now.'

export const STAMP = 'a'.repeat(64)

/** The note of a trigger whose application now gives other fields of `orders` than the version was made with: `email` was added. */
export const OTHER_FIELDS_NOTE = {
  words: 'The application now gives other fields of orders than this version was made with: email was added. The trigger watches until a new version is made, evaluated and turned on.',
  names: ['orders', 'email'],
}
