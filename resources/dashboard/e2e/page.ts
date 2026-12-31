import AxeBuilder from '@axe-core/playwright'
import { expect, type Locator, type Page, type Route } from '@playwright/test'

// What the test of any page needs: the accessibility scan, the sideways check, the named dialogs, articles and regions, the waits that settle, and the sentences of the demo's refusals.

/** What axe finds of the page, or of the part of it that matches `within`, against WCAG 2.1 A and AA: a line for each rule and its elements. */
export async function violationsOf(page: Page, within?: string): Promise<string[]> {
  const builder = new AxeBuilder({ page })
  const found = await (within === undefined ? builder : builder.include(within)).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()

  return found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )
}

/** The page, or the part of it that matches `within`, against WCAG 2.1 A and AA: a finding fails the test and names the rule and the elements. */
export async function scan(page: Page, within?: string): Promise<void> {
  const lines = await violationsOf(page, within)

  expect(lines, lines.join('\n')).toEqual([])
}

/** How far the page scrolls sideways, in px: 0 where nothing is wider than the window. */
export async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

/** Answers a read with the real answer, `change` having changed its body first. */
export async function changed<T>(route: Route, change: (body: T) => void): Promise<void> {
  const real = await route.fetch()
  const body = (await real.json()) as T
  change(body)
  await route.fulfill({ response: real, json: body })
}

/** Holds every request to an address, and answers with what lets them go. */
export async function hold(page: Page, address: string | RegExp): Promise<() => void> {
  let letGo: () => void = () => {}
  const gate = new Promise<void>((resolve) => {
    letGo = resolve
  })
  await page.route(address, async (route) => {
    await gate
    await route.fallback()
  })

  return letGo
}

/** The read of the list of runs with no filter set. */
export const RUNS_READ = /\/plexus\/api\/runs$/

/** The page's aside: beside the list or the drawing, the panel of what is chosen. */
export const panelOf = (page: Page) => page.getByRole('complementary')

/** A group of the panel by its name. */
export const panelGroupOf = (page: Page, name: string) => panelOf(page).getByRole('group', { name, exact: true })

export type Row = Record<string, unknown>

export const WIDTHS = [375, 768, 1280, 1920, 2560]

/** The same with a small laptop between them. */
export const ALL_WIDTHS = [375, 768, 1024, 1280, 1920, 2560]

/** The text of a file of the package, read through a file input: the specs have no node types, and so no node:fs. */
export async function fileText(page: Page, path: string): Promise<string> {
  await page.setContent('<input type="file">')
  await page.locator('input').setInputFiles(path)

  return page.locator('input').evaluate((input) => (input as HTMLInputElement).files![0]!.text())
}

/** The words that describe a control: the elements its `aria-describedby` names. */
export async function describedBy(control: Locator, page: Page): Promise<string[]> {
  const ids = ((await control.getAttribute('aria-describedby')) ?? '').split(' ').filter((id) => id !== '')

  return Promise.all(ids.map(async (id) => (await page.locator(`[id="${id}"]`).textContent())?.trim() ?? ''))
}

/** The page, at the 375 px window it asserts, scrolls no wider than the window. */
export async function noScrollOfThePage(page: Page): Promise<void> {
  const [scrolls, shown] = await page.evaluate(() => [
    document.documentElement.scrollWidth - document.documentElement.clientWidth,
    document.documentElement.clientWidth,
  ])

  expect(shown).toBe(375)
  expect(scrolls).toBeLessThanOrEqual(0)
}

/** What a token of an outside caller or of a webhook looks like in clear. */
export const TOKEN_SHAPE = /plx_[0-9A-Za-z]{40}/

/** The clipboard of a secure page, which the demo is not: a stand-in that keeps its text in `window.__copied`. */
export async function withClipboard(page: Page): Promise<void> {
  await page.addInitScript(() => {
    Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true })
    Object.defineProperty(navigator, 'clipboard', {
      value: { writeText: (text: string) => { window.__copied = text; return Promise.resolve() } },
      configurable: true,
    })
  })
}

declare global {
  interface Window {
    __copied?: string
  }
}

export const dialogOf = (page: Page) => page.getByRole('dialog')

/**
 * The state shown at each of `widths`: no sideways scroll of the page or of a dialog, and no finding of axe. The
 * window is `height` high meanwhile and `back` after; `also` looks at more, once a width is scanned.
 */
export async function atEveryWidth(
  page: Page,
  state: string,
  { back = { width: 1920, height: 1080 }, height = back.height, widths = WIDTHS, also = async () => {} }: { back?: { width: number; height: number }; height?: number; widths?: readonly number[]; also?: (width: number) => Promise<void> } = {},
): Promise<void> {
  for (const width of widths) {
    await page.setViewportSize({ width, height })
    await expect.poll(() => sideways(page), `${state} at ${width} px`).toBeLessThanOrEqual(0)
    const dialog = dialogOf(page)

    if (await dialog.count()) {
      await expect.poll(() => dialog.evaluate((shown) => shown.scrollWidth - shown.clientWidth), `${state}, the dialog at ${width} px`).toBeLessThanOrEqual(0)
    }

    await scan(page)
    await also(width)
  }

  await page.setViewportSize(back)
}

export const dialogNamed = (page: Page, name: string) => page.getByRole('dialog', { name, exact: true })

/** The status line that holds this sentence. */
export const said = (page: Page, sentence: string) => page.getByRole('status').filter({ hasText: sentence })

/** Where an element stands and how large it is drawn. */
export type Box = { x: number; y: number; width: number; height: number }

export async function box(locator: Locator): Promise<Box> {
  const found = await locator.boundingBox()
  expect(found, 'the element is drawn').not.toBeNull()

  return found!
}

export const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/** The day an estimate's evaluation was played, as the dialog writes it (UTC). */
export function dayOf(iso: string): string {
  const at = new Date(iso)

  return `${at.getUTCDate()} ${MONTHS[at.getUTCMonth()]} ${at.getUTCFullYear()}`
}

/** The article whose level-2 heading is exactly this name. */
export const articleNamed = (page: Page, name: string) => page.getByRole('article').filter({ has: page.getByRole('heading', { name, level: 2, exact: true }) })

export const versionCardOf = (page: Page, number: number) => articleNamed(page, `Version ${number}`)

export const DECIDE_READ = /\/plexus\/api\/flows\/decide$/

/** How far the panel scrolls sideways, and the page. */
export async function sidewaysOfPanel(page: Page): Promise<{ panel: number; page: number }> {
  const panel = await panelOf(page).evaluate((element) => element.scrollWidth - element.clientWidth)
  const whole = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

  return { panel, page: whole }
}

export const field = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true })

export const saveCase = (page: Page) => page.getByRole('button', { name: 'Save the case', exact: true })

export const playPanelOf = (page: Page) => page.getByRole('region', { name: 'The selected play' })

export const SKETCH_READ = /\/plexus\/api\/flows\/sketch$/

export const groupOf = (page: Page, name: string) => page.getByRole('group', { name, exact: true })

/**
 * A request of the page that no route matches, awaited to its answer: the demo answers one request at a time, so when it
 * is back any request the page made before it has been sent and answered, and the page has had it. It is no comparison,
 * so it is never one of `asked`.
 */
export const applied = (page: Page): Promise<void> =>
  page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })

export const NO_HOOK_ADDRESS = 'No address answers on this host: its configuration names no path for hooks.'

export const FLOW_UNREAD = 'The flow could not be read again: try once more, or reload the page.'

export const regionOf = (page: Page, name: string) => page.getByRole('region', { name, exact: true })

/** The box in which a person answers a run that waits. */
export const personBox = (page: Page) => regionOf(page, 'Waiting for a person')

export const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })

/** The page's own pace, 10 seconds while a run waits or is queued, and the worker's play. */
export const PLAYED = { timeout: 25_000 }

/** The part of a flow's box "How this flow is started" that says its trigger's mode and holds the buttons that set it. */
export const triggerPartOf = (box: Locator) => box.getByRole('group', { name: 'The trigger', exact: true })

/** The list, in that box, of what a trigger that only watches would have started. */
export const recordedOf = (box: Locator) => box.getByRole('list', { name: 'What it would have started, newest first', exact: true })

export const routeMapOf = (page: Page) => page.getByRole('region', { name: 'The route on the graph' })

/** What the form of a time says its time means: the status inside its fields, not the one of the kept edits below them. */
export const timesOf = (dialog: Locator) => dialog.locator('fieldset').getByRole('status')

/** The page's first status line for a screen reader: the others come after it. */
export const srStatusOf = (page: Page) => page.locator('p.sr-only[role="status"]').first()

export const READ_AGAIN_FAILED = /^What this page shows was read at \d\d:\d\d\. Reading it again failed, so it may be out of date\.$/

/** Starts counting the close events of the open dialog. */
export const countCloses = (page: Page): Promise<void> =>
  page.evaluate(() => {
    const shown = document.querySelector('dialog[open]') as HTMLDialogElement & { closes?: number }
    shown.closes = 0
    shown.addEventListener('close', () => (shown.closes = (shown.closes ?? 0) + 1))
  })

/** The close events of the open dialog since `countCloses`; -1 where no dialog is open. */
export const closesOf = (page: Page): Promise<number> =>
  page.evaluate(() => (document.querySelector('dialog[open]') as (HTMLDialogElement & { closes?: number }) | null)?.closes ?? -1)

/** What was sent, once it has stopped changing: two readings, a moment apart, that agree. */
export async function settled<T>(sent: T[]): Promise<T[]> {
  let before = -1
  await expect
    .poll(
      async () => {
        const same = sent.length === before
        before = sent.length

        return same
      },
      { intervals: [300] },
    )
    .toBe(true)

  return sent
}

/** Waits until the element has stopped moving. */
export async function still(element: Locator): Promise<void> {
  let before = ''
  await expect
    .poll(
      async () => {
        const box = JSON.stringify(await element.boundingBox())
        const same = box === before
        before = box

        return same
      },
      { intervals: [250] },
    )
    .toBe(true)
}

/** Records what the page's browser dialogs say, in `asked`, and answers each as `answerWith` last said (first as `first`). */
export function recordsDialogs(page: Page, first: 'accept' | 'dismiss' = 'dismiss'): { asked: string[]; answerWith: (how: 'accept' | 'dismiss') => void } {
  const asked: string[] = []
  let answer = first

  page.on('dialog', (question) => {
    asked.push(question.message())
    void (answer === 'accept' ? question.accept() : question.dismiss())
  })

  return { asked, answerWith: (how) => { answer = how } }
}
