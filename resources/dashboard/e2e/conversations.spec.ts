import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Locator, type Page, type Route } from '@playwright/test'

// A flow's conversations, as the mockups I1–I4 draw them: the box "Its conversations" on the flow's page, the list of
// them at `/flows/{slug}/conversations` (I2), a conversation (I3, and I4 at a phone's width) and the line of a run's page
// that names its conversation. They read the demo's flow `assistant` (workbench/database/seeders/DemoSeeder.php), which
// no other test names: `user-42` (three runs, the application's entries `ready`, `sent` and a long `form`, a turn
// refused by a limit), `user-17` (two runs) and one with no key, refused by the day's budget. What the demo has no row
// for (no conversation, a failed run, a second page, turns before the newest fifty, no retention) is the real answer
// changed, never the HTML. Nothing here writes.

const SLUG = 'assistant'
const PAGE = `/plexus/flows/${SLUG}/versions`
const LIST = `/plexus/flows/${SLUG}/conversations`
const KEYLESS = '8f3c2d10-5b7e-4a91-9c3e-1d2f3a4b5a91'
const conversationAt = (id: string) => `/plexus/conversations/${id}`

const FLOW = new RegExp(`/plexus/api/flows/${SLUG}$`)
const THREADS = new RegExp(`/plexus/api/flows/${SLUG}/threads(\\?.*)?$`)
const THREAD = /\/plexus\/api\/threads\/[^/?]+(\?.*)?$/

const LONG_WORD = 'Lengthy'.repeat(60)

type Row = Record<string, unknown>
interface Turn {
  kind: string
  key: string
  run_id?: number
  status?: string
  asked: string | null
  answered: string | null
  failure?: string | null
}
interface Conversation {
  thread: Row
  turns: Turn[]
  earlier: string | null
  retention_days: number | null
}

async function scan(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const lines = found.violations.map(
    (violation) => `${violation.id} (${violation.impact}): ${violation.help}\n${violation.nodes.map((node) => `  ${node.target.join(' ')}`).join('\n')}`,
  )

  expect(lines, lines.join('\n')).toEqual([])
}

/** How far the document scrolls sideways: zero or less when it does not. */
async function sideways(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
}

/** Answers a request with the real answer, changed. */
async function changed<T>(route: Route, change: (body: T) => void): Promise<void> {
  const real = await route.fetch()
  const body = (await real.json()) as T
  change(body)
  await route.fulfill({ response: real, json: body })
}

/** The id of the demo's conversation of a key. */
async function idOf(page: Page, key: string): Promise<string> {
  const read = (await (await page.request.get(`/plexus/api/flows/${SLUG}/threads?key=${key}`)).json()) as { threads: { id: string }[] }

  return read.threads[0]!.id
}

/** The demo's conversation of `user-42`, as the API gives it. */
async function user42(page: Page): Promise<{ id: string; answer: Conversation }> {
  const id = await idOf(page, 'user-42')

  return { id, answer: (await (await page.request.get(`/plexus/api/threads/${id}`)).json()) as Conversation }
}

/** The conversation's first read (not one of the turns before a turn) changed as `change` says. */
async function conversationSaid(page: Page, change: (answer: Conversation) => void): Promise<void> {
  await page.route(THREAD, (route) => (new URL(route.request().url()).searchParams.has('before') ? route.fallback() : changed<Conversation>(route, change)))
}

// A read the page sends through a route may still be on its way when a test ends: it is let go of.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const box = (page: Page) => page.getByRole('region', { name: 'Its conversations', exact: true })
const allOf = (page: Page) => page.getByRole('link', { name: 'All conversations', exact: true })
const rowsOf = (page: Page) => page.getByRole('table').getByRole('row').filter({ has: page.getByRole('cell') })
const bubblesOf = (page: Page) => page.getByRole('region', { name: 'The conversation', exact: true }).getByRole('listitem')
const fieldOf = (page: Page, name: string) => page.getByLabel(name, { exact: true })
const showOf = (page: Page) => page.getByRole('button', { name: 'Show', exact: true })

async function opened(page: Page, id: string): Promise<void> {
  await page.goto(conversationAt(id))
  await expect(page.getByRole('heading', { name: 'A conversation with Assistant', level: 1 })).toBeVisible()
  await expect(bubblesOf(page).first()).toBeVisible()
}

/** The heads of the bubbles, in their order: who or what, and when. */
async function heads(bubbles: Locator): Promise<string[]> {
  return bubbles.evaluateAll((all) => all.map((one) => one.querySelector('p')?.textContent?.trim() ?? ''))
}

test.describe("the box on the flow's page", () => {
  test('counts the conversations and shows the three newest, with the filled button that opens them, after its cases', async ({ page }) => {
    await page.goto(PAGE)
    const own = box(page)
    await expect(own).toBeVisible()

    await expect(own.getByText('3 threads; 2 had a turn refused. The newest:', { exact: true })).toBeVisible()
    const rows = own.getByRole('listitem')
    await expect(rows).toHaveCount(3)
    await expect(rows.nth(0).getByRole('link', { name: 'user-42', exact: true })).toHaveAttribute('href', conversationAt(await idOf(page, 'user-42')))
    await expect(rows.nth(0).getByText('1 Dec, 14:09 · 7 turns, 1 refused', { exact: true })).toBeVisible()
    await expect(rows.nth(0).getByText('“And another draft, for a florist?”', { exact: true })).toBeVisible()
    await expect(rows.nth(1).getByText('30 Nov, 11:52 · 2 turns', { exact: true })).toBeVisible()
    await expect(rows.nth(1).getByText('“Thank you, that helps.”', { exact: true })).toBeVisible()
    // A thread with no key is named by the start of its id.
    await expect(rows.nth(2).getByRole('link', { name: '8f3c2d10', exact: true })).toHaveAttribute('href', conversationAt(KEYLESS))
    await expect(rows.nth(2).getByText('29 Nov, 22:15 · 1 turn, 1 refused', { exact: true })).toBeVisible()

    await expect(allOf(page)).toHaveAttribute('href', LIST)
    await expect(allOf(page)).toHaveClass(/\bprimary-action\b/)

    const cases = (await page.getByRole('region', { name: 'Its cases', exact: true }).boundingBox())!
    const mine = (await own.boundingBox())!
    expect(mine.y).toBeGreaterThan(cases.y + cases.height)
    await scan(page)
  })

  test('a flow with no conversation says so, with no button', async ({ page }) => {
    await page.route(FLOW, (route) =>
      changed<{ threads_box: Row }>(route, (body) => {
        body.threads_box = { count: 0, refused: 0, latest: [] }
      }),
    )
    await page.goto(PAGE)

    await expect(box(page).getByText('This flow has no conversation yet.', { exact: true })).toBeVisible()
    await expect(allOf(page)).toHaveCount(0)
    await expect(box(page).getByRole('listitem')).toHaveCount(0)
    await scan(page)
  })

  test('a flow whose host has not run the entries\' migration draws no box, and nothing in its place', async ({ page }) => {
    await page.route(FLOW, (route) =>
      changed<{ threads_box: Row | null }>(route, (body) => {
        body.threads_box = null
      }),
    )
    await page.goto(PAGE)

    await expect(page.getByRole('region', { name: 'Its cases', exact: true })).toBeVisible()
    await expect(box(page)).toHaveCount(0)
    await expect(page.getByText('Its conversations could not be read.', { exact: true })).toHaveCount(0)
  })

  test('All conversations opens the list', async ({ page }) => {
    await page.goto(PAGE)
    await allOf(page).click()

    await expect(page).toHaveURL(new RegExp(`${LIST}$`))
    await expect(page.getByRole('heading', { name: 'The conversations of Assistant', level: 1 })).toBeVisible()
  })
})

test.describe('the list', () => {
  test('lists each conversation, newest first by its last turn, as I2 draws it', async ({ page }) => {
    await page.goto(LIST)
    await expect(page.getByRole('heading', { name: '3 conversations', level: 2 })).toBeVisible()
    await expect(page.getByRole('columnheader')).toHaveText(['Thread', 'Began', 'Last turn', 'Turns', 'Refused', 'Last said'])

    const rows = rowsOf(page)
    await expect(rows).toHaveCount(3)
    await expect(rows.nth(0).getByRole('cell')).toHaveText(['user-42', '1 Dec 2026, 14:02', '14:09', '7', '1', 'And another draft, for a florist?'])
    await expect(rows.nth(1).getByRole('cell')).toHaveText(['user-17', '30 Nov 2026, 11:40', '11:52', '2', '0', 'Thank you, that helps.'])
    await expect(rows.nth(2).getByRole('cell')).toHaveText(['8f3c2d10', '29 Nov 2026, 22:15', '22:15', '1', '1', 'What is your budget?'])
    await expect(rows.nth(2).getByRole('link', { name: '8f3c2d10' })).toHaveAttribute('href', conversationAt(KEYLESS))
    await expect(page.getByRole('link', { name: 'Older conversations' })).toHaveCount(0)

    // A page of a flow's: the breadcrumb leads back to it, and the head marks Flows.
    await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Assistant', exact: true })).toHaveAttribute('href', PAGE)
    await expect(page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows', exact: true })).toHaveAttribute('aria-current', 'true')
    await expect(page).toHaveTitle('The conversations of Assistant · Plexus')
    await scan(page)
  })

  test('its filters are kept in the address: the key, only those refused, and the days', async ({ page }) => {
    await page.goto(LIST)
    await expect(rowsOf(page)).toHaveCount(3)

    await fieldOf(page, 'Thread').fill('user-17')
    await showOf(page).click()
    await expect(page).toHaveURL(new RegExp(`${LIST}\\?key=user-17$`))
    await expect(rowsOf(page)).toHaveCount(1)
    await expect(rowsOf(page).first().getByRole('cell').first()).toHaveText('user-17')

    // A reload shows the same list, and the form says what it holds.
    await page.reload()
    await expect(fieldOf(page, 'Thread')).toHaveValue('user-17')
    await expect(rowsOf(page)).toHaveCount(1)

    await page.getByRole('link', { name: 'Clear', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`${LIST}$`))
    await expect(rowsOf(page)).toHaveCount(3)
    await expect(fieldOf(page, 'Thread')).toHaveValue('')

    await page.getByRole('checkbox', { name: 'Only those with a refused turn' }).check()
    await showOf(page).click()
    await expect(page).toHaveURL(new RegExp(`${LIST}\\?refused=1$`))
    await expect(rowsOf(page)).toHaveCount(2)

    await fieldOf(page, 'From (UTC)').fill('2026-12-01')
    await showOf(page).click()
    await expect(page).toHaveURL(new RegExp(`${LIST}\\?refused=1&from=2026-12-01$`))
    await expect(rowsOf(page)).toHaveCount(1)
    await expect(rowsOf(page).first().getByRole('cell').first()).toHaveText('user-42')

    await page.goto(`${LIST}?to=2026-11-30`)
    await expect(fieldOf(page, 'To (UTC)')).toHaveValue('2026-11-30')
    await expect(rowsOf(page)).toHaveCount(2)
  })

  test('Clear empties what was typed, also where the address holds no filter', async ({ page }) => {
    await page.goto(LIST)
    await expect(rowsOf(page)).toHaveCount(3)

    await fieldOf(page, 'Thread').fill('user-17')
    await page.getByRole('checkbox', { name: 'Only those with a refused turn' }).check()
    await fieldOf(page, 'From (UTC)').fill('2026-12-01')
    await page.getByRole('link', { name: 'Clear', exact: true }).click()

    await expect(page).toHaveURL(new RegExp(`${LIST}$`))
    await expect(fieldOf(page, 'Thread')).toHaveValue('')
    await expect(page.getByRole('checkbox', { name: 'Only those with a refused turn' })).not.toBeChecked()
    await expect(fieldOf(page, 'From (UTC)')).toHaveValue('')
    await expect(rowsOf(page)).toHaveCount(3)
  })

  test('a flow with no conversation says so on its list, and not that none matches', async ({ page }) => {
    await page.route(THREADS, (route) =>
      changed<Row>(route, (body) => {
        Object.assign(body, { threads: [], page: 1, pages: 1, total: 0 })
      }),
    )
    await page.goto(LIST)

    await expect(page.getByText('This flow has no conversation yet.', { exact: true })).toBeVisible()
    await expect(page.getByText('No conversation of this flow matches.', { exact: true })).toHaveCount(0)
    await expect(page.getByRole('table')).toHaveCount(0)
  })

  test('a filter that matches none says so', async ({ page }) => {
    await page.goto(`${LIST}?key=nobody`)

    await expect(page.getByText('No conversation of this flow matches.', { exact: true })).toBeVisible()
    await expect(page.getByRole('table')).toHaveCount(0)
    await scan(page)
  })

  test('a value the API refuses is said in its own sentence', async ({ page }) => {
    await page.goto(`${LIST}?refused=2`)

    await expect(page.getByRole('status').filter({ hasText: 'refused must be 1.' })).toBeVisible()
  })

  test('page by fifty: Older conversations reads the next page with the filters kept, and Newer conversations the one before', async ({ page }) => {
    await page.route(THREADS, async (route) => {
      const asked = new URL(route.request().url()).searchParams

      if (asked.get('page') === '2') {
        const row = { id: KEYLESS, key: null, began: '2026-11-29T22:15:00+00:00', last: '2026-11-29T22:15:00+00:00', turns: 1, refused: 1, last_said: 'What is your budget?' }

        return route.fulfill({ json: { flow: { slug: SLUG, name: 'Assistant' }, threads: [row], page: 2, pages: 2, total: 51 } })
      }

      return changed<Row>(route, (body) => {
        Object.assign(body, { pages: 2, total: 51 })
      })
    })
    await page.goto(`${LIST}?refused=1`)
    await expect(page.getByRole('heading', { name: '51 conversations', level: 2 })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Newer conversations' })).toHaveCount(0)

    const older = page.getByRole('link', { name: 'Older conversations' })
    await expect(older).toHaveAttribute('href', `${LIST}?refused=1&page=2`)
    await older.click()
    await expect(page).toHaveURL(new RegExp(`${LIST}\\?refused=1&page=2$`))
    await expect(rowsOf(page)).toHaveCount(1)
    await expect(page.getByRole('link', { name: 'Older conversations' })).toHaveCount(0)

    await page.getByRole('link', { name: 'Newer conversations' }).click()
    await expect(page).toHaveURL(new RegExp(`${LIST}\\?refused=1$`))
    await expect(rowsOf(page)).toHaveCount(2)
  })
})

test.describe('a conversation', () => {
  test('reads words first, as I3 draws it: the user on the left, the answers on the right, each with what it is', async ({ page }) => {
    const { id, answer } = await user42(page)
    const runs = answer.turns.filter((turn) => turn.kind === 'run').map((turn) => turn.run_id!)
    await opened(page, id)

    // The head: the thread, its span, its counts and cost, the housekeeping's rule, and its runs.
    await expect(page.getByText('Thread user-42, from 1 Dec 2026, 14:02 to 14:09 UTC: 3 runs, 1 refused, 3 entries of the application, 0.02 USD.', { exact: true })).toBeVisible()
    await expect(page.getByText('Turns older than 90 days are removed by the housekeeping.', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Its runs', exact: true })).toHaveAttribute('href', `/plexus/runs?thread=${id}`)
    const crumbs = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(crumbs.getByRole('link', { name: 'Its conversations', exact: true })).toHaveAttribute('href', LIST)
    await expect(crumbs.getByText('user-42', { exact: true })).toBeVisible()
    await expect(page.getByRole('navigation', { name: 'Sections' }).getByRole('link', { name: 'Flows', exact: true })).toHaveAttribute('aria-current', 'true')
    await expect(page).toHaveTitle('user-42, a conversation with Assistant · Plexus')

    const bubbles = bubblesOf(page)
    expect(await heads(bubbles)).toEqual([
      'The user · 14:02',
      'The answer · 14:02, 3.10 s',
      'The application · 14:03 · ready',
      'The user · 14:05',
      'The answer · 14:05, 6.40 s',
      'The application · 14:07 · sent',
      'The application · 14:07 · form',
      'The user · 14:08',
      'The answer · 14:08, 2.90 s',
      'The user · 14:09',
      'Refused · 14:09 · a limit of runs',
    ])

    // What the user said stands on the left, what was answered on the right.
    const list = (await page.getByRole('region', { name: 'The conversation', exact: true }).getByRole('list').boundingBox())!
    const asked = (await bubbles.nth(0).boundingBox())!
    const said = (await bubbles.nth(1).boundingBox())!
    expect(Math.abs(asked.x - list.x)).toBeLessThanOrEqual(1)
    expect(Math.abs(said.x + said.width - (list.x + list.width))).toBeLessThanOrEqual(1)
    await expect(bubbles.nth(0).getByText('What does it cost to build a flow like yours?', { exact: true })).toBeVisible()

    // A run's answer carries its run, version, end, tag and cost.
    await expect(bubbles.nth(1).getByRole('link', { name: `Run ${runs[0]}`, exact: true })).toHaveAttribute('href', `/plexus/runs/${runs[0]}`)
    await expect(bubbles.nth(1)).toContainText(`Run ${runs[0]} · version 1 · ended at answered · 0.00400 USD`)
    await expect(bubbles.nth(4)).toContainText(`Run ${runs[1]} · version 1 · ended at answered · tag draft · 0.01 USD`)

    // The application's entries are dashed, with their kind, and say that no model was called.
    for (const at of [2, 5, 6]) {
      await expect(bubbles.nth(at).getByText('Added by the application: no model was called.', { exact: true })).toBeVisible()
      expect(await bubbles.nth(at).evaluate((one) => getComputedStyle(one).borderStyle)).toBe('dashed')
    }
    await expect(bubbles.nth(2).getByText('The user read the ready answer “Prices”.', { exact: true })).toBeVisible()

    // The refused turn, in the warning's ink: the flow's words and the limit's line.
    const refused = bubbles.nth(10)
    await expect(bubbles.nth(9).getByText('And another draft, for a florist?', { exact: true })).toBeVisible()
    await expect(refused.getByText("The flow's refusal: You have asked a lot today. Please try again tomorrow.", { exact: true })).toBeVisible()
    await expect(refused.getByText('A limit for the caller user-42 and the tag draft was reached: no model was called, nothing was paid.', { exact: true })).toBeVisible()
    expect(await refused.evaluate((one) => getComputedStyle(one).borderColor)).toBe('rgb(146, 64, 14)')

    // All fifty-or-fewer turns are here: there are no earlier ones to read.
    await expect(page.getByRole('button', { name: 'Earlier turns' })).toHaveCount(0)
    await scan(page)
  })

  test('a failed run says it has no answer, why, and its run', async ({ page }) => {
    const { id, answer } = await user42(page)
    const third = answer.turns.filter((turn) => turn.kind === 'run')[2]!
    await conversationSaid(page, (body) => {
      Object.assign(body.turns.find((turn) => turn.key === third.key)!, { status: 'failed', answered: null, failure: 'provider', ended_at: null })
    })
    await opened(page, id)

    const failed = bubblesOf(page).nth(8)
    await expect(failed.getByText("No answer: the run failed (the model's provider).", { exact: true })).toBeVisible()
    await expect(failed.getByRole('link', { name: `Run ${third.run_id}`, exact: true })).toHaveAttribute('href', `/plexus/runs/${third.run_id}`)
    await expect(page.getByText('Yes: three lines, the hours and the pay.')).toHaveCount(0)
    await scan(page)
  })

  test('a run still running, or waiting on the queue, says so and not that it answered no text', async ({ page }) => {
    const { id, answer } = await user42(page)
    const runs = answer.turns.filter((turn) => turn.kind === 'run')
    await conversationSaid(page, (body) => {
      Object.assign(body.turns.find((turn) => turn.key === runs[1]!.key)!, { status: 'running', answered: null, ended_at: null })
      Object.assign(body.turns.find((turn) => turn.key === runs[2]!.key)!, { status: 'queued', answered: null, ended_at: null })
    })
    await opened(page, id)

    await expect(page.getByText('This run has not finished.', { exact: true })).toBeVisible()
    await expect(page.getByText('This run waits on the queue.', { exact: true })).toBeVisible()
    await expect(page.getByText('No text was answered.', { exact: true })).toHaveCount(0)
  })

  test('Earlier turns reads the turns before those shown and puts them ahead, and goes when there are no more', async ({ page }) => {
    const { id, answer } = await user42(page)
    const first = answer.turns[2]!
    // The newest turns alone, as a conversation longer than fifty is first read; the turns before them are the demo's own.
    await conversationSaid(page, (body) => {
      body.turns = body.turns.slice(2)
      body.earlier = first.key
    })
    await opened(page, id)
    await expect(bubblesOf(page)).toHaveCount(8)
    expect((await heads(bubblesOf(page)))[0]).toBe('The user · 14:05')

    const before = page.waitForRequest((request) => request.url().includes(`/plexus/api/threads/${id}?before=${encodeURIComponent(first.key)}`))
    await page.getByRole('button', { name: 'Earlier turns', exact: true }).click()
    await before
    await expect(bubblesOf(page)).toHaveCount(11)
    expect((await heads(bubblesOf(page))).slice(0, 4)).toEqual(['The user · 14:02', 'The answer · 14:02, 3.10 s', 'The application · 14:03 · ready', 'The user · 14:05'])
    await expect(page.getByRole('button', { name: 'Earlier turns' })).toHaveCount(0)
    // The reader is taken to the first of them.
    await expect(bubblesOf(page).first()).toBeFocused()
  })

  test('earlier turns that cannot be read are said, and can be asked for again from the button, which has the focus back', async ({ page }) => {
    const { id, answer } = await user42(page)
    await conversationSaid(page, (body) => {
      body.turns = body.turns.slice(2)
      body.earlier = answer.turns[2]!.key
    })
    await page.route(/\/plexus\/api\/threads\/[^/?]+\?before=/, (route) => route.fulfill({ status: 500, json: { message: 'Server Error' } }))
    await opened(page, id)

    await page.getByRole('button', { name: 'Earlier turns', exact: true }).click()
    await expect(page.getByRole('status').filter({ hasText: 'The earlier turns could not be read.' })).toBeVisible()
    await expect(bubblesOf(page)).toHaveCount(8)
    await expect(page.getByRole('button', { name: 'Earlier turns', exact: true })).toBeEnabled()
    // The button was disabled while it read: the focus is given back to it.
    await expect(page.getByRole('button', { name: 'Earlier turns', exact: true })).toBeFocused()
  })

  test('with no retention, the head says nothing of the housekeeping', async ({ page }) => {
    const { id } = await user42(page)
    await conversationSaid(page, (body) => {
      body.retention_days = null
    })
    await opened(page, id)

    await expect(page.getByText(/housekeeping/)).toHaveCount(0)
  })

  test('a conversation with no key is named by the start of its id, and a refusal by the budget says so', async ({ page }) => {
    await opened(page, KEYLESS)

    await expect(page.getByText('Thread 8f3c2d10, from 29 Nov 2026, 22:15 to 22:15 UTC: 0 runs, 1 refused.', { exact: true })).toBeVisible()
    const bubbles = bubblesOf(page)
    expect(await heads(bubbles)).toEqual(['The user · 22:15', 'Refused · 22:15 · the budget'])
    await expect(bubbles.nth(1).getByText("The flow's refusal: We have reached today's limit. Please come back tomorrow.", { exact: true })).toBeVisible()
    await expect(bubbles.nth(1).getByText("The flow's budget for the day was spent: no model was called, nothing was paid.", { exact: true })).toBeVisible()
    await scan(page)
  })

  test('one that is not there says so', async ({ page }) => {
    await page.goto(conversationAt('00000000-0000-4000-8000-000000000000'))

    await expect(page.getByText('There is no such conversation here.', { exact: true })).toBeVisible()
  })

  test("its runs: Its runs opens the runs list filtered by the thread", async ({ page }) => {
    const { id } = await user42(page)
    await opened(page, id)
    await page.getByRole('link', { name: 'Its runs', exact: true }).click()

    await expect(page).toHaveURL(new RegExp(`/plexus/runs\\?thread=${id}$`))
    await expect(page.getByText(`Runs of thread ${id}.`, { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'The runs' }).getByRole('row')).toHaveCount(4)
  })
})

test.describe("a run's page", () => {
  test('names its place in the conversation, which links to it', async ({ page }) => {
    const { id } = await user42(page)
    await opened(page, id)
    await bubblesOf(page).nth(4).getByRole('link', { name: /^Run \d+$/ }).click()
    await expect(page).toHaveURL(/\/plexus\/runs\/\d+$/)

    const thread = page.getByRole('navigation', { name: 'Its thread' })
    await expect(thread.getByText('Run 2 of 3 in the conversation user-42', { exact: true })).toBeVisible()
    await thread.getByRole('link', { name: 'user-42', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`${conversationAt(id)}$`))
    await expect(bubblesOf(page)).toHaveCount(11)
  })

  test('a run alone on its thread names its conversation too, with no run before or after', async ({ page }) => {
    const id = await idOf(page, 'user-17')
    const read = (await (await page.request.get(`/plexus/api/threads/${id}`)).json()) as Conversation
    const run = read.turns.find((turn) => turn.kind === 'run')!.run_id!
    await page.route(`**/plexus/api/runs/${run}`, (route) =>
      changed<{ run: { thread: { runs: { id: number }[] } } }>(route, (body) => {
        body.run.thread.runs = body.run.thread.runs.filter((one) => one.id === run)
      }),
    )
    await page.goto(`/plexus/runs/${run}`)

    const thread = page.getByRole('navigation', { name: 'Its thread' })
    await expect(thread.getByText('Run 1 of 1 in the conversation user-17', { exact: true })).toBeVisible()
    await expect(thread.getByRole('link', { name: 'user-17', exact: true })).toHaveAttribute('href', conversationAt(id))
    await expect(thread.getByRole('link', { name: /^Run (before|after)$/ })).toHaveCount(0)
  })

  test('a run on no thread says no conversation', async ({ page }) => {
    const { answer } = await user42(page)
    const run = answer.turns.find((turn) => turn.kind === 'run')!.run_id!
    await page.route(`**/plexus/api/runs/${run}`, (route) =>
      changed<{ run: Record<string, unknown> }>(route, (body) => {
        Object.assign(body.run, { thread: null, thread_id: null })
      }),
    )
    await page.goto(`/plexus/runs/${run}`)

    await expect(page.getByRole('heading', { name: 'Answered at answered' })).toBeVisible()
    await expect(page.getByRole('navigation', { name: 'Its thread' })).toHaveCount(0)
    await expect(page.getByText(/in the conversation/)).toHaveCount(0)
  })
})

for (const width of [375, 768, 1280, 1920, 2560]) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 900 } })

    test('the box, the list and a conversation with a long entry do not scroll sideways', async ({ page }) => {
      await page.goto(PAGE)
      await expect(box(page)).toBeVisible()
      expect(await sideways(page), 'the box').toBeLessThanOrEqual(0)

      await page.goto(LIST)
      await expect(page.getByRole('heading', { name: '3 conversations', level: 2 })).toBeVisible()
      expect(await sideways(page), 'the list').toBeLessThanOrEqual(0)

      const { id } = await user42(page)
      await opened(page, id)
      expect(await sideways(page), 'a conversation').toBeLessThanOrEqual(0)

      // The long entry wraps inside its bubble, a word with no place to break among it.
      const long = bubblesOf(page).filter({ hasText: LONG_WORD })
      await expect(long).toHaveCount(1)
      const list = (await page.getByRole('region', { name: 'The conversation', exact: true }).getByRole('list').boundingBox())!
      const own = (await long.boundingBox())!
      expect(own.x + own.width).toBeLessThanOrEqual(list.x + list.width + 1)
      expect(await long.evaluate((one) => one.scrollWidth - one.clientWidth)).toBeLessThanOrEqual(0)
    })
  })
}

test.describe('at 375 px, as I4 draws it', () => {
  test.use({ viewport: { width: 375, height: 900 } })

  test("the box's button is full width, the list a list, and a conversation's bubbles and Its runs the whole width", async ({ page }) => {
    await page.goto(PAGE)
    const own = (await box(page).boundingBox())!
    const all = (await allOf(page).boundingBox())!
    const heading = (await box(page).getByRole('heading', { name: 'Its conversations', level: 2 }).boundingBox())!
    expect(Math.abs(all.x - heading.x)).toBeLessThanOrEqual(1)
    expect(all.width).toBeGreaterThanOrEqual(own.width - 2 * (heading.x - own.x) - 1)

    await page.goto(LIST)
    await expect(page.getByRole('table')).toBeHidden()
    const listed = page.getByRole('list', { name: '3 conversations' }).getByRole('listitem')
    await expect(listed).toHaveCount(3)
    await expect(listed.nth(0)).toContainText('user-42')
    await expect(listed.nth(0)).toContainText('1 Dec, 14:09 · 7 turns, 1 refused')
    await expect(listed.nth(0)).toContainText('“And another draft, for a florist?”')
    await scan(page)

    const { id } = await user42(page)
    await opened(page, id)
    const list = (await page.getByRole('region', { name: 'The conversation', exact: true }).getByRole('list').boundingBox())!
    for (const at of [0, 1, 6, 10]) {
      const bubble = (await bubblesOf(page).nth(at).boundingBox())!
      expect(Math.abs(bubble.width - list.width), `bubble ${at}`).toBeLessThanOrEqual(1)
    }
    const runs = (await page.getByRole('link', { name: 'Its runs', exact: true }).boundingBox())!
    const h1 = (await page.getByRole('heading', { level: 1 }).boundingBox())!
    expect(runs.width).toBeGreaterThanOrEqual(h1.width - 1)
    expect(runs.height).toBeGreaterThanOrEqual(44)
    await scan(page)
  })
})
