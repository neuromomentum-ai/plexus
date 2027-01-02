import AxeBuilder from '@axe-core/playwright'
import { expect, type Locator, type Page, type Route } from '@playwright/test'

// What the test of any page needs: the accessibility scan, the sideways check, where its parts stand, the named dialogs, articles and regions, the waits that settle, and the sentences of the demo's refusals.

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
  // Waited for: a box asked for in the moment before the element is laid out (a map's line, drawn after its cards) is null.
  await expect(locator, 'the element is drawn').toBeVisible()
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

/** The cards of a library's list. */
export const cardsOf = (page: Page) => page.getByRole('main').getByRole('listitem').filter({ has: page.getByRole('heading', { level: 2 }) })

export const regionOf = (page: Page, name: string) => page.getByRole('region', { name, exact: true })

/** The box in which a person answers a run that waits. */
export const personBox = (page: Page) => regionOf(page, 'Waiting for a person')

export const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })

/** Long enough for a page to read what the worker played: its reads come a second to 10 seconds apart. */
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

/** The address of Flows with this text typed: a flow's card is on the page whatever stands before it by name. */
export const flowsWith = (typed: string): string => `/plexus/flows?q=${encodeURIComponent(typed)}`

/** The address of Flows with every card shown, for what is said of the page as a whole. */
export const EVERY_FLOW = '/plexus/flows?rows=1000'

/** Presses the button of rows held back, by its words, if the page has it closed. The page's rows must be drawn. */
export async function showHeld(page: Page, words: RegExp): Promise<void> {
  const closed = page.getByRole('button', { name: words, expanded: false })

  if ((await closed.count()) > 0) {
    await closed.click()
  }

  await expect(closed).toHaveCount(0)
}

/** The buttons over which Settings holds rows back. */
export const HELD_PROVIDERS = /^Show the \d+ providers? with no key and no model$/
export const HELD_MODELS = /^Show the \d+ models? Plexus brings that no node uses$/

/** Opens Settings and shows the rows it holds back, for what reads every provider and model. */
export async function settingsWithEveryRow(page: Page): Promise<void> {
  await page.goto('/plexus/settings')
  await expect(regionOf(page, 'Models')).toBeVisible()
  await showHeld(page, HELD_PROVIDERS)
  await showHeld(page, HELD_MODELS)
}

/** The head of a folded part of the panel, by its title. */
export const groupHeadOf = (page: Page, title: string) =>
  panelOf(page).locator('h3 > button').filter({ has: page.getByText(title, { exact: true }) })

/**
 * Presses the head of that title in the panel while its group is closed. The page opens a group itself when a check
 * finds a problem in it, so a press that comes just then closes it, and it is pressed again.
 */
export async function openGroup(page: Page, title: string): Promise<void> {
  const head = groupHeadOf(page, title)

  await expect(async () => {
    if ((await head.getAttribute('aria-expanded')) === 'false') {
      await head.click()
    }

    await expect(head).toHaveAttribute('aria-expanded', 'true', { timeout: 500 })
  }).toPass({ timeout: 10_000 })
}

/** What the panel says to one who may not edit the version. */
export const onlyRead = (page: Page) => panelOf(page).getByText('This version is only read here.', { exact: true })

/** The titles of an agent's own groups, the one open at first before the others. */
export const AGENT_GROUPS = ['What it is asked', 'Model', 'Knowledge, tools and skills', 'Conversation and turns', 'What it answers']

/** Opens every group of the chosen agent's own. */
export async function openAgentGroups(page: Page): Promise<void> {
  for (const title of AGENT_GROUPS) {
    await openGroup(page, title)
  }
}

/** Every group of the chosen agent's panel, the two every type has last. */
export const EVERY_GROUP = [...AGENT_GROUPS, 'When this step fails', 'Name and connections']

/** Opens all of them, so that every control of the panel is drawn. */
export async function openEveryGroup(page: Page): Promise<void> {
  for (const title of EVERY_GROUP) {
    await openGroup(page, title)
  }
}

/** A sentence of a problem where it stands at its field, apart from the box that lists them all. */
export const faultOf = (page: Page, sentence: string) => panelOf(page).locator('[id$="-problem"]').filter({ hasText: sentence })

/** How far the document scrolls each way: zero or less when it does not. */
export async function overflow(page: Page): Promise<{ sideways: number; down: number }> {
  return page.evaluate(() => ({
    sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    down: document.documentElement.scrollHeight - document.documentElement.clientHeight,
  }))
}

/** Whether the right one starts at or after the left one's right edge, their tops within 40 px. */
export async function beside(_page: Page, left: Locator, right: Locator): Promise<boolean> {
  const [first, second] = [await box(left), await box(right)]

  return second.x >= first.x + first.width && Math.abs(second.y - first.y) <= 40
}

/** Whether the lower one starts at or under the upper one's bottom. */
export async function under(_page: Page, upper: Locator, lower: Locator): Promise<boolean> {
  const [first, second] = [await box(upper), await box(lower)]

  return second.y >= first.y + first.height
}

/** The left and right edge of the page's frame: its main, inside the gutters. */
export async function frameEdges(page: Page): Promise<{ left: number; right: number }> {
  return page.locator('main').evaluate((main) => {
    const [edge, style] = [main.getBoundingClientRect(), getComputedStyle(main)]

    return { left: edge.left + Number.parseFloat(style.paddingLeft), right: edge.right - Number.parseFloat(style.paddingRight) }
  })
}

/**
 * The element can be scrolled into the viewport as a reader does, and then lies whole inside the viewport and every
 * ancestor that would clip it. Only what a reader can scroll is scrolled (overflow auto or scroll, then the document):
 * `scrollIntoView` would also scroll a hidden-overflow box.
 */
export async function reachable(locator: Locator): Promise<void> {
  await expect(locator).toBeAttached()
  await locator.evaluate((element) => {
    for (let at = element.parentElement; at !== null && at !== document.body && at !== document.documentElement; at = at.parentElement) {
      const overflowY = getComputedStyle(at).overflowY

      if (overflowY !== 'auto' && overflowY !== 'scroll') {
        continue
      }

      const own = element.getBoundingClientRect()
      const edge = at.getBoundingClientRect()

      if (own.bottom > edge.bottom) {
        at.scrollTop += own.bottom - edge.bottom + 8
      } else if (own.top < edge.top) {
        at.scrollTop -= edge.top - own.top + 8
      }
    }

    const own = element.getBoundingClientRect()

    if (own.bottom > window.innerHeight) {
      window.scrollBy(0, own.bottom - window.innerHeight + 8)
    } else if (own.top < 0) {
      window.scrollBy(0, own.top - 8)
    }
  })
  await expect(locator).toBeInViewport({ ratio: 1 })
  const clipped = await locator.evaluate((element) => {
    const own = element.getBoundingClientRect()
    const found: string[] = []

    for (let at = element.parentElement; at !== null && at !== document.documentElement; at = at.parentElement) {
      const style = getComputedStyle(at)

      if (style.overflowX === 'visible' && style.overflowY === 'visible') {
        continue
      }

      const edge = at.getBoundingClientRect()
      const name = `${at.tagName}.${at.className}`

      if (own.top < edge.top - 0.5 || own.bottom > edge.bottom + 0.5 || own.left < edge.left - 0.5 || own.right > edge.right + 0.5) {
        found.push(`${name} clips ${Math.round(own.top)}..${Math.round(own.bottom)} to ${Math.round(edge.top)}..${Math.round(edge.bottom)}`)
      }

      if ((style.overflowY === 'hidden' || style.overflowX === 'hidden' || style.overflowY === 'clip') && (at.scrollTop !== 0 || at.scrollLeft !== 0)) {
        found.push(`${name} is scrolled, which a reader cannot do`)
      }
    }

    return found
  })
  expect(clipped).toEqual([])
}

/**
 * Runs the page's clock past the first minute of a run's page, in which a run that plays or waits on the queue is read
 * every second. The read made on the way is waited for.
 */
export async function pastTheMinute(page: Page, id: number): Promise<void> {
  const read = page.waitForResponse((answer) => new URL(answer.url()).pathname === `/plexus/api/runs/${id}`)
  await page.clock.fastForward(60_000)
  await (await read).finished()
  await applied(page)
}

/** Stops the page's clock, half a second on: from here it is run by the test alone. */
export async function standStill(page: Page): Promise<void> {
  await page.clock.pauseAt(await page.evaluate(() => Date.now() + 500))
}
