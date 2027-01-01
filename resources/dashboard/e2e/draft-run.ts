import { type Page, type Request } from '@playwright/test'
import { newestRun } from './api'
import { readingsOf, step, type Readings } from './faked-run'
import { dialogNamed, type Row } from './page'

// A run of version 2 of the demo's flow `held-skills` asked for from the editor, made in the test: the request to ask
// is answered with the number 9001, and so is each read of that run. Nothing reaches the demo's queue.

export const RUN = 9001
const RUNS = /\/plexus\/api\/flows\/held-skills\/runs$/

const unended = {
  output: null, finished_at: null, duration_ms: null, answered: null, ended_at: null, failure: null, error: null,
  expired: false, abandoned: false, halts: [], go_on: null,
}
const start = step(1, 'start', 'trigger.chat', 'out', 0, false)
const answered = { ...step(2, 'answer', 'agent', 'out', 12, true), input: { text: 'What do you build?' }, output: { text: 'We build agent flows.' } }

/** The run with its trigger played and nothing more. */
export const begun = (): Row => ({ ...unended, status: 'running', steps: [start] })
/** The run with its agent at work for 4 seconds. */
export const atWork = (): Row => ({ ...unended, status: 'running', steps: [start, step(2, 'answer', 'agent', null, null, true, 4_000)] })
/** The run ended at its output. */
export const done = (): Row => ({ ...unended, status: 'done', duration_ms: 12, steps: [start, answered, step(3, 'reply', 'output', null, 0, false)] })

/** Answers the press of "Run now" as queued, and each read of the run it made with what `change` gives. */
export async function fakedDraftRun(page: Page, change: () => Row): Promise<Readings & { sent: Request[] }> {
  const sent: Request[] = []
  const base = await newestRun(page.request, 'triggered_by=draft')
  await page.route(RUNS, async (route) => {
    sent.push(route.request())
    await route.fulfill({ status: 202, contentType: 'application/json', body: JSON.stringify({ run: RUN }) })
  })

  return { sent, ...(await readingsOf(page, RUN, change, base)) }
}

/** The editor's button of a run, of any version where none is named. */
export const runOf = (page: Page, number?: number) => page.getByRole('button', { name: number === undefined ? /^Run version \d+$/ : `Run version ${number}`, exact: true })

/** The window of version 2's run, opened and filled. */
export async function windowOfTheDraft(page: Page) {
  await runOf(page, 2).click()
  const dialog = dialogNamed(page, 'Run version 2 of held-skills')
  await dialog.getByRole('textbox', { name: 'What the run is given' }).fill('What do you build?')

  return dialog
}

/** Opens version 2 and asks for its run from the window. */
export async function askedFromTheEditor(page: Page): Promise<void> {
  await page.goto('/plexus/flows/held-skills/versions/2')
  await (await windowOfTheDraft(page)).getByRole('button', { name: 'Run now', exact: true }).click()
}

/** The line over the drawing that says which run it shows. */
export const runLine = (page: Page) => page.locator('p').filter({ hasText: `Run ${RUN} of version 2.` })
