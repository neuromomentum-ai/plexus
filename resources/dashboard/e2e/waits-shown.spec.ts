import { expect, test, type Page } from '@playwright/test'
import { closeSections, HEAD_FROM, menuOf, openSections, pressAndHold, sectionsOf } from './head'
import { ALL_WIDTHS, atEveryWidth, box, changed, EVERY_FLOW, routeMapOf, type Row, scan, sideways, WIDTHS, withClipboard } from './page'

// A run that waits, for a person or a time, and one that was stopped, on a run's page, and what waits in the head, the runs
// list and a flow's card. The demo's seed (workbench/database/seeders/DemoSeeder.php) holds the flow `reviewed` and no run of
// it, so a test answers the first runs listed as runs that wait: the real answer changed in the test, never the HTML. It
// writes nothing.

// The page reads a run that waits every 10 seconds: a read on its way when a test ends is let go of, so that it throws
// into no other test.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

type Body = { run: Row & { waits: Row[]; steps: Row[] }; can: { approve: boolean } }

const SHOWN =
  'Runs can now wait for a person. Plexus 0.4.0 adds an approval node: a flow stops, shows what it drafted, and goes on when someone answers yes or no. A no sends the draft back with a note that says what should change.'
const LATE = 'The run should have gone on 7 minutes ago. Check that php artisan plexus:schedule runs every minute and that a queue worker plays the queue.'
const ANSWERED = { answer: 'yes', note: 'Good. Publish.', answered_by: 'gediminas', answered_at: '2026-12-11T09:12:00Z' }

const step = (sequence: number, node: string, type: string, port: string | null, duration: number | null, cost: string | null, input: unknown = null): Row => ({
  sequence, node_id: node, type, port, duration_ms: duration, cost_usd: cost, provider: null, model: null, input_tokens: 0, output_tokens: 0,
  cache_read_tokens: 0, cache_write_tokens: 0, input, output: null, error: null, failure: null, loaded_skills: [], turns: null, kept_skills: [], running_ms: null,
})

const wait = (id: number, round: number, change: Row): Row => ({
  id, node_id: 'review', kind: 'person', round, rounds: 3, question: 'Publish this?', shown: SHOWN, due_at: '2026-12-13T14:20:00Z',
  answer: null, note: null, answered_by: null, answered_at: null, resumed_at: null, ...change,
})

/**
 * Opens the first run listed, answered at each read as a run of `reviewed` whose first draft was sent back and whose
 * second waits for a person, with `change` made to it; gives its id. The page's clock stands two days before the limit.
 */
async function asWaiting(page: Page, change: (body: Body) => void = () => undefined): Promise<number> {
  await page.clock.install({ time: new Date('2026-12-11T10:00:00Z') })
  const id = ((await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }).runs[0]!.id
  const { flow } = (await (await page.request.get('/plexus/api/flows/reviewed')).json()) as { flow: { active_version: { id: number; number: number; hash: string } } }
  const { id: version, number, hash } = flow.active_version

  await page.route(`**/plexus/api/runs/${id}`, (route) =>
    changed<Body>(route, (body) => {
      Object.assign(body.run, {
        status: 'waiting', failure: null, flow: { slug: 'reviewed', name: 'Waiting news' }, version: { id: version, number, hash },
        triggered_by: 'manual', caller: 'dashboard', input: null, asked: null, output: null, answered: null, error: null, ended_at: null, finished_at: null,
        duration_ms: 41_200, cost_usd: '0.09', called_model: true, expired: false, expired_error: null, fixed: null, running_ms: null, abandoned: false,
        thread: null, thread_id: null, evaluation: null, late: null,
        steps: [
          step(1, 'start', 'trigger.manual', 'out', 0, null),
          step(2, 'draft', 'tool', 'out', 1400, '0.04'),
          step(3, 'review', 'approval', 'no', 2, null, { question: 'Publish this?', shown: 'A longer draft.' }),
          step(4, 'draft', 'tool', 'out', 21_480, '0.05'),
          step(5, 'review', 'approval', null, null, null, { question: 'Publish this?', shown: SHOWN }),
        ],
        waits: [
          wait(1, 1, {
            answer: 'no', note: 'Shorter, and lead with what changed.', answered_by: 'gediminas', answered_at: '2026-12-10T14:19:41Z',
            resumed_at: '2026-12-10T14:19:42Z', step: 3, waiting_since: '2026-12-10T07:00:41Z', shown: 'A longer draft.',
          }),
          wait(2, 2, { step: 5, waiting_since: '2026-12-10T14:20:00Z' }),
        ],
      })
      body.can = { approve: true }
      change(body)
    }),
  )
  await page.goto(`/plexus/runs/${id}`)

  return id
}

const region = (page: Page) => page.getByRole('region', { name: 'What was asked and what is waited for' })
const rounds = (page: Page) => page.getByRole('region', { name: 'Earlier rounds' })
const stepRow = (page: Page, sequence: number) =>
  page.getByRole('region', { name: 'Steps of this run' }).getByRole('row').filter({ has: page.getByRole('cell', { name: String(sequence), exact: true }) })

// Fails without: a run that waits reads as answered, with no box.
test('a run that waits for a person shows its box, its time played and spent, and its earlier rounds', async ({ page }) => {
  await asWaiting(page)

  await expect(page.getByText('Waiting', { exact: true }).first()).toBeVisible()
  await expect(page.getByText(/^\d+ s played$/)).toBeVisible()
  await expect(page.getByText(/ USD so far$/)).toBeVisible()
  await expect(page.getByText('not known yet')).toHaveCount(0)

  const box = region(page).getByRole('region', { name: 'Waiting for a person' })
  await expect(box.getByText('until 13 Dec, 14:20 (2 days left)')).toBeVisible()
  await expect(box.getByRole('heading', { name: 'Publish this?' })).toBeVisible()
  await expect(box.getByText(SHOWN)).toBeVisible()
  await expect(box.getByText('Round 2 of 4')).toBeVisible()
  for (const name of ['Yes', 'No', 'Stop this run']) {
    await expect(box.getByRole('button', { name, exact: true })).toBeVisible()
  }

  await expect(rounds(page).getByRole('listitem')).toHaveCount(1)
  await expect(rounds(page).getByText('Round 1 · Answered no by gediminas, 10 Dec 14:19')).toBeVisible()
  await expect(rounds(page).getByText('"Shorter, and lead with what changed."')).toBeVisible()
  await expect(page.getByText('Answered', { exact: true })).toHaveCount(0)
  await scan(page)
})

// Fails without: the page's reads of a run that waits asked for in a visible tab alone, and at once when the tab is shown again.
test('a hidden tab asks nothing while a run waits, and reads it at once when it is shown again', async ({ page }) => {
  let reads = 0
  let round = 2
  const id = await asWaiting(page, (body) => {
    reads += 1
    body.run.waits[1]!.round = round
  })
  const turn = (state: 'visible' | 'hidden') =>
    page.evaluate((to) => {
      Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => to })
      document.dispatchEvent(new Event('visibilitychange'))
    }, state)
  await expect(page.getByText('Round 2 of 4')).toBeVisible()
  expect(reads).toBe(1)

  await page.clock.runFor(10_000)
  await expect.poll(() => reads).toBe(2)

  await turn('hidden')
  round = 3
  await page.clock.runFor(120_000)
  expect(reads).toBe(2)

  const asked = page.waitForRequest((request) => request.url().endsWith(`/plexus/api/runs/${id}`))
  await turn('visible')
  await asked
  await expect(page.getByText('Round 3 of 4')).toBeVisible()
  expect(reads).toBe(3)
})

// Fails without: the answer's `can.approve` handed to the box.
test('one without the ability reads the line and no button', async ({ page }) => {
  await asWaiting(page, (body) => {
    body.can.approve = false
  })

  await expect(page.getByText('You can read this, but only someone allowed to approve can answer or stop it.')).toBeVisible()
  for (const name of ['Yes', 'No', 'Stop this run']) {
    await expect(page.getByRole('button', { name, exact: true })).toHaveCount(0)
  }
  await scan(page)
})

// Fails without: a long text and a long list of a wait's JSON shown whole, by its fields and as JSON, at every width.
test("a wait whose text is JSON shows it whole by its fields or as JSON, and holds at every width", async ({ page }) => {
  const list = Array.from({ length: 51 }, (_, at) => `item ${at + 1}`)
  await asWaiting(page, (body) => {
    Object.assign(body.run.waits[1]!, { shown: JSON.stringify({ body: 'b'.repeat(942), list }) })
  })
  const box = region(page).getByRole('region', { name: 'Waiting for a person' })
  const shown = box.getByRole('region', { name: 'What the person reads' })

  await expect(shown.getByText('The text is JSON. Shown by its fields.', { exact: true })).toBeVisible()
  await expect(shown.getByRole('listitem')).toHaveCount(51)
  await expect(box.getByRole('button', { name: /^Show all/ })).toHaveCount(0)
  await atEveryWidth(page, 'a wait whose text is JSON, by its fields', { widths: ALL_WIDTHS })

  await shown.getByRole('radio', { name: 'JSON', exact: true }).click()
  await expect(shown).toContainText('"item 51"')
  await expect(box.getByRole('button', { name: /^Show all/ })).toHaveCount(0)
  await atEveryWidth(page, 'a wait whose text is JSON, as JSON', { widths: ALL_WIDTHS })
})

// Fails without: the buttons resting again when a press on "JSON" moves them.
test('pressing "JSON" in the box of a wait rests its buttons for a second', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run.waits[1]!, { shown: JSON.stringify({ draft: 'Dear guest' }) })
  })
  const box = region(page).getByRole('region', { name: 'Waiting for a person' })
  const yes = box.getByRole('button', { name: 'Yes', exact: true })
  await expect(yes).not.toHaveAttribute('aria-disabled', 'true')

  await box.getByRole('radio', { name: 'JSON', exact: true }).click()

  await expect(yes).toHaveAttribute('aria-disabled', 'true')
  await page.clock.runFor(1_000)
  await expect(yes).not.toHaveAttribute('aria-disabled', 'true')
})

// Fails without: the box of a time, whose node and limit are the last wait's.
test('a run that waits a set time shows the time and the stop', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run.waits[1]!, { kind: 'time', node_id: 'wait', round: 1, rounds: null, question: null, shown: null })
  })

  await expect(region(page).getByText('Waiting until 13 Dec, 14:20.')).toBeVisible()
  await expect(region(page).getByText('(in 2 days)')).toBeVisible()
  await expect(region(page).getByRole('button', { name: 'Stop this run' })).toBeVisible()
  await expect(page.getByLabel('Note')).toHaveCount(0)
  await scan(page)
})

// Fails without: the last wait drawn also once it is answered, and not among the earlier rounds.
test('an answer given, the run not yet gone on, says who and that it goes on', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run.waits[1]!, ANSWERED)
  })

  await expect(region(page).getByRole('heading', { name: 'Answered yes by gediminas, 11 Dec 09:12' })).toBeVisible()
  await expect(region(page).getByText('"Good. Publish."')).toBeVisible()
  await expect(region(page).getByText('The run goes on within a minute.')).toBeVisible()
  await expect(rounds(page).getByRole('listitem')).toHaveCount(1)
  await scan(page)
})

// Fails without: the server's `late` handed to the box.
test('a late run says so in the server\'s words', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run.waits[1]!, { due_at: '2026-12-11T09:53:00Z' })
    body.run.late = LATE
  })

  await expect(region(page).getByText(LATE)).toBeVisible()
  await expect(region(page).getByText('until 11 Dec, 09:53', { exact: true })).toBeVisible()
  await expect(region(page).getByRole('button', { name: 'Yes', exact: true })).toBeVisible()
  await scan(page)
})

const STOPPED = { status: 'failed', failure: 'stopped', error: 'The run was stopped by gediminas.', finished_at: '2026-12-11T09:12:00Z' }

// Fails without: the band's code left out when its words are the code, and the stopped wait said under the band.
test('a stopped run says Failed: stopped, who stopped it and the note', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run, STOPPED)
    Object.assign(body.run.waits[1]!, { answer: 'stopped', note: 'Not this week.', answered_by: 'gediminas', answered_at: '2026-12-11T09:12:00Z' })
  })

  await expect(page.getByText('Failed', { exact: true }).locator('..')).toHaveText(/^Failed\s*stopped$/)
  await expect(page.getByRole('heading', { name: 'Failed: stopped', exact: true })).toBeVisible()
  await expect(page.getByText('(stopped)')).toHaveCount(0)
  await expect(page.getByText('The run was stopped by gediminas.')).toBeVisible()
  await expect(page.getByText('Stopped by gediminas, 11 Dec 09:12')).toBeVisible()
  await expect(page.getByText('"Not this week."')).toBeVisible()
  await expect(rounds(page).getByRole('listitem')).toHaveText([/^Round 1 /])
  await scan(page)
})

// Fails without: when a run was stopped after its answer, whose wait keeps the answer, read from the run itself.
test('a run stopped after its answer says when, and keeps the answer among its rounds', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run, STOPPED, { finished_at: '2026-12-11T09:13:00Z' })
    Object.assign(body.run.waits[1]!, ANSWERED)
  })

  await expect(page.getByText('The run was stopped by gediminas.')).toBeVisible()
  await expect(page.getByText('Stopped 11 Dec 09:13', { exact: true })).toBeVisible()
  await expect(rounds(page).getByRole('listitem')).toHaveText([/^Round 1 /, /^Round 2 · Answered yes by gediminas, 11 Dec 09:12/])
})

// Fails without: the refusal held by the page, which outlives the box when the run has gone on.
test('a press that comes after another\'s answer says whose was kept, also once the run has ended', async ({ page }) => {
  const sentence = 'The wait was already answered yes by gediminas at 11 Dec 09:12.'
  let pressed = false
  await page.route('**/plexus/api/waits/2/answer', (route) => {
    pressed = true

    return route.fulfill({ status: 409, json: { message: sentence, answer: 'yes', by: 'gediminas', at: '2026-12-11T09:12:00Z' } })
  })
  await asWaiting(page, (body) => {
    if (pressed) {
      Object.assign(body.run, { status: 'done', output: { text: 'Published.' }, answered: 'Published.', ended_at: 'published', finished_at: '2026-12-11T09:12:02Z' })
      Object.assign(body.run.waits[1]!, ANSWERED, { resumed_at: '2026-12-11T09:12:01Z' })
    }
  })
  await page.getByRole('button', { name: 'Yes', exact: true }).click()

  const alert = page.getByRole('alert')
  await expect(alert).toContainText('This page has read itself again: it shows the answer that was kept.')
  await expect(alert).toContainText(sentence)
  await expect(alert).toBeFocused()
  await expect(page.getByRole('region', { name: 'Waiting for a person' })).toHaveCount(0)
  await expect(page.getByText('Published.', { exact: true })).toBeVisible()
  await expect(rounds(page).getByText('Round 2 · Answered yes by gediminas, 11 Dec 09:12')).toBeVisible()
  await scan(page)
})

// Fails without: the note sent with a stop held against what closed the wait, and said once the stopped run has taken the box away.
test('a stop that comes after another\'s answer says that the run was stopped and its note not kept', async ({ page }) => {
  let pressed = false
  await page.route('**/plexus/api/runs/*/stop', (route) => {
    pressed = true

    return route.fulfill({ json: { run: { waits: [wait(2, 2, ANSWERED)] }, can: { approve: true } } })
  })
  await asWaiting(page, (body) => {
    if (pressed) {
      Object.assign(body.run, STOPPED)
      Object.assign(body.run.waits[1]!, ANSWERED)
    }
  })
  await page.getByRole('button', { name: 'Stop this run', exact: true }).click()
  await page.getByLabel('Note').fill('Not this week.')
  await page.getByRole('button', { name: 'Stop the run', exact: true }).click()

  const alert = page.getByRole('alert')
  await expect(page.getByRole('heading', { name: 'Failed: stopped', exact: true })).toBeVisible()
  await expect(alert).toHaveText('The wait was already answered yes by gediminas. The run was stopped all the same. Your note was not kept.')
  await expect(alert).toBeFocused()
})

// Fails without: the box at rest while the alert above it moves its buttons, and the alert gone at the next press, one that sends nothing too.
test('a refused press is said above the box, which takes no click for a second, until the next press', async ({ page }) => {
  await page.route('**/plexus/api/waits/2/answer', (route) => route.fulfill({ status: 429, json: {} }))
  // Counted in the page, as its `fetch` is called: no wait for a request to reach the route stands between a click and the count.
  await page.addInitScript(() => {
    const counted = window as unknown as { __answers: number }
    const real = window.fetch.bind(window)
    counted.__answers = 0
    window.fetch = (input, init) => {
      if (init?.method === 'POST') {
        counted.__answers += 1
      }

      return real(input, init)
    }
  })
  const sent = () => page.evaluate(() => (window as unknown as { __answers: number }).__answers)
  await asWaiting(page)
  const yes = page.getByRole('button', { name: 'Yes', exact: true })
  const before = (await yes.boundingBox())!
  await expect(yes).toBeEnabled()
  // The second is the page's: its clock stands from here on, however long the clicks take.
  await page.clock.pauseAt(await page.evaluate(() => Date.now() + 500))
  await yes.click()

  const alert = page.getByRole('alert')
  await expect(alert).toHaveText('The answer could not be sent. Try again.')
  await expect(alert).toBeFocused()
  expect((await yes.boundingBox())!.y).toBeGreaterThan(before.y)
  await yes.click({ force: true, noWaitAfter: true })
  expect(await sent()).toBe(1)

  await page.clock.runFor(1000)
  await page.getByRole('button', { name: 'No', exact: true }).click()
  await expect(alert).toHaveText('A no needs a note that says what should change.')
  await expect(page.getByLabel('Note')).toHaveAttribute('aria-invalid', 'true')
  expect(await sent()).toBe(1)
})

// Fails without: a refusal dropped when the page shows another run, and the alert cleared on the way to one.
test('nothing of a press on one run is said on the page of another', async ({ page }) => {
  const other = ((await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }).runs[1]!.id
  let answer: () => void = () => undefined
  let held = new Promise<void>((resolve) => (answer = resolve))
  await page.route('**/plexus/api/waits/2/answer', async (route) => {
    await held
    await route.fulfill({ status: 409, json: { message: 'The wait was already answered yes by gediminas at 11 Dec 09:12.', answer: 'yes' } })
  })
  const id = await asWaiting(page, (body) => {
    const run = (one: number) => ({ id: one, status: 'done', started_at: null, ended_at: null })
    body.run.thread = { id: '0193c1a0-0000-7000-8000-000000000001', key: null, runs: [run(other), run(Number(body.run.id))] }
  })
  const press = () => page.getByRole('button', { name: 'Yes', exact: true }).click()
  const leave = async () => {
    await page.getByRole('link', { name: 'Run before' }).click()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(`Run ${other}`)
    await expect(routeMapOf(page)).toBeVisible()
  }

  await press()
  await leave()
  const refused = page.waitForResponse('**/plexus/api/waits/2/answer')
  answer()
  await refused
  // A request made after the refusal came and answered: what the page made of the refusal is drawn by then.
  await page.evaluate(async () => {
    await fetch('/plexus/api/flows')
  })
  await expect(page.getByRole('alert')).toHaveCount(0)

  await page.goBack()
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(`Run ${id}`)
  held = Promise.resolve()
  await press()
  await expect(page.getByRole('alert')).toBeVisible()
  await leave()
  await expect(page.getByRole('alert')).toHaveCount(0)
})

type Read = 'second round' | 'third round' | 'answered' | 'ended'

/** What the reads after the first find: a third round, its answer, and the run ended. */
function later(body: Body, read: Read): void {
  if (read === 'second round') {
    return
  }

  Object.assign(body.run.waits[1]!, { ...ANSWERED, answer: 'no', resumed_at: '2026-12-11T09:12:01Z' })
  Object.assign(body.run.steps[4]!, { port: 'no', duration_ms: 2 })
  body.run.steps.push(step(6, 'draft', 'tool', 'out', 900, null), step(7, 'review', 'approval', null, null, null, { question: 'Publish this?', shown: SHOWN }))
  body.run.waits.push(wait(3, 3, { step: 7, waiting_since: '2026-12-11T09:13:00Z', ...(read === 'third round' ? {} : ANSWERED) }))

  if (read === 'ended') {
    Object.assign(body.run, { status: 'done', output: { text: 'Published.' }, answered: 'Published.', ended_at: 'published' })
  }
}

// Fails without: a box for each wait, and the focus kept on the page when a read takes the box that held it.
test('a note typed for one round is not in the next, and the focus stays where the box was', async ({ page }) => {
  let read: Read = 'second round'
  await asWaiting(page, (body) => later(body, read))
  await page.getByLabel('Note').fill('Shorter.')

  read = 'third round'
  await page.clock.runFor(10_000)
  await expect(page.getByText('Round 3 of 4')).toBeVisible()
  await expect(page.getByLabel('Note')).toHaveValue('')
  await expect(page.getByRole('heading', { name: 'Waiting for a person' })).toBeFocused()

  read = 'ended'
  await page.clock.runFor(10_000)
  await expect(page.getByText('Published.', { exact: true })).toBeVisible()
  await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
})

// Fails without: the focus moved by a read with no scroll, at the next round, at its answer and at the run's end.
test('a read that moves the focus leaves one who reads the route where they are', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 600 })
  let read: Read = 'second round'
  await asWaiting(page, (body) => later(body, read))
  await page.getByLabel('Note').focus()
  const title = routeMapOf(page).getByRole('heading', { name: 'The route on the graph' })
  // At the top of the window, which the page allows once the map and its line are drawn under it: with a row of the earlier
  // rounds above it in sight, the browser would hold that row in its place, and the next round would push the heading down.
  await expect(async () => {
    await title.evaluate((heading) => heading.scrollIntoView({ block: 'start' }))
    expect((await title.boundingBox())!.y).toBeLessThan(1)
  }).toPass({ timeout: 5_000 })
  const before = (await title.boundingBox())!.y

  for (const [next, focused] of [
    ['third round', page.getByRole('heading', { name: 'Waiting for a person' })],
    ['answered', page.getByRole('heading', { name: 'Answered yes by gediminas, 11 Dec 09:12' })],
    ['ended', page.getByRole('heading', { level: 1 })],
  ] as const) {
    read = next
    await page.clock.runFor(10_000)
    await expect(focused).toBeFocused()
    expect(Math.abs((await title.boundingBox())!.y - before), next).toBeLessThan(2)
  }
})

// Fails without: a new round and an answer told to one who cannot see the box change and whose focus is elsewhere.
test('a screen reader is told of the next round and of its answer, and of nothing on arrival', async ({ page }) => {
  let read: Read = 'second round'
  await asWaiting(page, (body) => later(body, read))
  const told = page.getByRole('status', { name: "The run's status" })
  await expect(page.getByText('Round 2 of 4')).toBeVisible()
  await expect(told).toHaveText('')

  read = 'third round'
  await page.clock.runFor(10_000)
  await expect(told).toHaveText('Now waiting: step 7, review, for a person.')

  read = 'answered'
  await page.clock.runFor(10_000)
  await expect(told).toHaveText('Answered yes by gediminas, 11 Dec 09:12')
})

// Fails without: a waiting node drawn still, in the waiting colour, and the waited time read from the wait's rows.
test('the route says which node waits and for whom, and the table its open step and the time waited', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await asWaiting(page)

  await expect(routeMapOf(page).getByText('3 of 6 nodes were visited. Now waiting: step 5, review, for a person.', { exact: true })).toBeVisible()
  const node = routeMapOf(page).locator('.vue-flow__node[data-id="review"]')
  await expect(node.getByText('waiting for a person', { exact: true })).toBeVisible()
  await expect(node).toContainText('2×')
  await expect(node.locator('span.bg-wait-tint')).toHaveCount(1)
  await expect(page.locator('.plexus-at-work, .is-flowing')).toHaveCount(0)

  await expect(page.getByRole('caption')).toHaveText('The route, 5 steps so far')
  await expect(stepRow(page, 3).getByRole('cell')).toHaveText(['3', 'review', 'approval', 'no', 'waited 7 h 19 min', ''])
  await expect(stepRow(page, 5)).toHaveAttribute('aria-current', 'step')
  await expect(stepRow(page, 5).getByRole('cell')).toHaveText(['5', 'review', 'approval', 'Waiting', '', ''])

  await expect(page.getByRole('heading', { name: 'Step 5, review', level: 2 })).toBeVisible()
  await expect(page.getByText('Nothing yet: it waits for an answer.', { exact: true })).toBeVisible()
})

// Fails without: the line of what waits taken out of the sentence under 640 px and put before it.
test('at the width of a phone the line of what waits stands apart, first', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await asWaiting(page)

  const line = routeMapOf(page).getByText('Now waiting: step 5, review, for a person.', { exact: true })
  const visited = routeMapOf(page).getByText('3 of 6 nodes were visited.', { exact: true })
  await expect(line).toBeVisible()
  await expect(visited).toBeVisible()
  const above = (await line.boundingBox())!
  expect(above.y + above.height).toBeLessThanOrEqual((await visited.boundingBox())!.y)

  const yes = (await page.getByRole('button', { name: 'Yes', exact: true }).boundingBox())!
  const no = (await page.getByRole('button', { name: 'No', exact: true }).boundingBox())!
  expect(no.y).toBe(yes.y)
  for (const button of [yes, no]) {
    expect(button.height).toBeGreaterThanOrEqual(48)
    expect(button.width).toBeGreaterThan(140)
  }
})

// Fails without: the column of types left out under 640 px, and the chip counted in the height of the map.
test('at the width of a phone the time a step waited is seen without scrolling, and the map holds the chip and no empty room', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await asWaiting(page)

  await expect(stepRow(page, 3).getByRole('cell')).toHaveText(['3', 'review', 'no', 'waited 7 h 19 min'])
  const table = (await page.getByRole('region', { name: 'Steps of this run' }).boundingBox())!
  const waited = (await stepRow(page, 3).getByRole('cell').nth(3).boundingBox())!
  expect(waited.x + waited.width).toBeLessThanOrEqual(table.x + table.width)
  await expect(page.getByRole('region', { name: 'Step 5, review' }).getByText('approval', { exact: true })).toBeVisible()

  const frame = (await routeMapOf(page).locator('.vue-flow').boundingBox())!
  expect(frame.height).toBeLessThan(130)
  const chip = (await routeMapOf(page).getByText('waiting for a person', { exact: true }).boundingBox())!
  expect(chip.y + chip.height).toBeLessThanOrEqual(frame.y + frame.height)
})

// Fails without: the waiting step chosen before the last step at work, and a delay's own words on the map and in the panel.
test('the panel goes on to the step that waits, and stays on a step the reader picked', async ({ page }) => {
  let playing = true
  let cost = '0.09'
  await asWaiting(page, (body) => {
    body.run.cost_usd = cost
    Object.assign(body.run.waits[1]!, { kind: 'time', rounds: null, question: null, shown: null })
    if (playing) {
      Object.assign(body.run, { status: 'running', duration_ms: null, running_ms: 30_000 })
      body.run.steps.pop()
      body.run.waits.pop()
      Object.assign(body.run.steps[3]!, { port: null, duration_ms: null, running_ms: 12_000 })
    }
  })
  await expect(page.getByRole('heading', { name: 'Step 4, draft', level: 2 })).toBeVisible()

  playing = false
  await page.clock.runFor(2_000)
  await expect(page.getByRole('heading', { name: 'Step 5, review', level: 2 })).toBeVisible()
  await expect(page.getByText('Nothing yet: it waits until 13 Dec, 14:20.', { exact: true })).toBeVisible()
  await expect(routeMapOf(page).getByText('waiting for a time', { exact: true })).toBeVisible()

  await stepRow(page, 2).getByRole('button').click()
  cost = '0.10'
  await page.clock.runFor(10_000)
  await expect(page.getByText('0.10 USD so far', { exact: true })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Step 2, draft', level: 2 })).toBeVisible()
})

// Fails without: an answered wait told from an open one.
test('once the wait is answered the route and the step no longer ask for an answer', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run.waits[1]!, ANSWERED)
  })

  await expect(page.getByRole('heading', { name: 'Step 5, review', level: 2 })).toBeVisible()
  await expect(page.getByText('Nothing yet.', { exact: true })).toBeVisible()
  await expect(routeMapOf(page).getByText('3 of 6 nodes were visited.', { exact: true })).toBeVisible()
  await expect(routeMapOf(page).getByText(/for a person/)).toHaveCount(0)
  await expect(stepRow(page, 5).getByRole('cell')).toHaveText(['5', 'review', 'approval', 'Waiting', '', ''])
})

// Fails without: the row's duration, the time played until the wait, said as played while the run plays on, and the wait left out of the time of the step at work.
test('a run that plays on after a wait says the time it has played, not how long it took', async ({ page }) => {
  await asWaiting(page, (body) => {
    Object.assign(body.run, { status: 'running', running_ms: 70_000_000 })
    Object.assign(body.run.waits[1]!, ANSWERED, { resumed_at: '2026-12-11T09:12:01Z' })
    Object.assign(body.run.steps[4]!, { running_ms: 68_000_000 })
  })

  await expect(page.getByText('Running', { exact: true }).first()).toBeVisible()
  await expect(page.getByText('41 s played', { exact: true })).toBeVisible()
  await expect(page.getByText('41.20 s', { exact: true })).toHaveCount(0)
  await expect(page.getByText('not known yet', { exact: true })).toHaveCount(1)
  await expect(page.getByText(/ USD so far$/)).toHaveCount(0)
  await expect(routeMapOf(page).getByText('3 of 6 nodes were visited. Now running: step 5, review.', { exact: true })).toBeVisible()
})

for (const width of [375, 1280]) {
  // Fails without: the room the map keeps for the chip, also when the chip comes after the map was drawn.
  test(`the chip of a wait at the lowest node stays inside the map, ${width} px wide`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    // `review` drawn under every other node, and no connection back under it.
    await page.route('**/plexus/api/versions/*', (route) =>
      changed<{ version: { graph: { edges: { port: string }[] }; positions: Record<string, { x: number; y: number }> } }>(route, ({ version }) => {
        version.graph.edges = version.graph.edges.filter((edge) => edge.port !== 'no')
        version.positions = { ...version.positions, review: { x: 640, y: 1400 } }
      }),
    )
    let playing = true
    await asWaiting(page, (body) => {
      if (playing) {
        Object.assign(body.run, { status: 'running', duration_ms: null, running_ms: 30_000 })
        body.run.steps.pop()
        body.run.waits.pop()
        Object.assign(body.run.steps[3]!, { port: null, duration_ms: null, running_ms: 12_000 })
      }
    })
    const chip = routeMapOf(page).getByText('waiting for a person', { exact: true })
    const inside = () =>
      expect(async () => {
        const frame = (await routeMapOf(page).locator('.vue-flow').boundingBox())!
        const drawn = (await chip.boundingBox())!
        expect(drawn.x).toBeGreaterThanOrEqual(frame.x)
        expect(drawn.x + drawn.width).toBeLessThanOrEqual(frame.x + frame.width)
        expect(drawn.y + drawn.height).toBeLessThanOrEqual(frame.y + frame.height)
      }).toPass({ timeout: 5_000 })
    await expect(routeMapOf(page).getByText(/^running \d+ s$/)).toBeVisible()

    playing = false
    await page.clock.runFor(2_000)
    await inside()

    await page.reload()
    await inside()
  })
}

/** A draft of 20,000 characters, with one word of 300 in its middle. */
const LONG_TEXT = `${'Runs can now wait. '.repeat(600).slice(0, 9850)}${'x'.repeat(300)}${' A no sends it back.'.repeat(600).slice(0, 9850)}`

for (const width of WIDTHS) {
  test.describe(`${width} px wide`, () => {
    test.use({ viewport: { width, height: 900 } })

    // Fails without: the shown text held to a region that scrolls, a long word broken anywhere, and the box as wide as its page.
    test('a run that waits with a very long text scrolls it in its own region, and the page not sideways', async ({ page }) => {
      await asWaiting(page, (body) => {
        Object.assign(body.run.waits[0]!, { note: 'y'.repeat(300) })
        Object.assign(body.run.waits[1]!, { shown: LONG_TEXT })
      })
      const box = region(page).getByRole('region', { name: 'Waiting for a person' })
      const shown = box.getByRole('region', { name: 'What the person reads' })
      await expect(shown).toContainText('x'.repeat(300))
      await expect(routeMapOf(page).getByText('waiting for a person', { exact: true })).toBeAttached()
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      const held = await shown.evaluate((one) => ({ sideways: one.scrollWidth - one.clientWidth, down: one.scrollHeight - one.clientHeight, height: one.clientHeight }))
      expect(held.sideways).toBeLessThanOrEqual(0)
      expect(held.down).toBeGreaterThan(0)
      expect(held.height).toBeLessThanOrEqual(480)

      const drawn = (await box.boundingBox())!
      const section = (await region(page).boundingBox())!
      const steps = (await page.getByRole('region', { name: 'Steps of this run' }).boundingBox())!
      const panel = (await page.getByRole('region', { name: 'Step 5, review' }).boundingBox())!
      // Less the border and the room at both sides of the section, 19 px each (13 px on a phone).
      expect(Math.abs(section.width - drawn.width - 2 * (width < 640 ? 13 : 19))).toBeLessThanOrEqual(2)
      expect(Math.abs(steps.x - section.x)).toBeLessThanOrEqual(2)
      expect(Math.abs(panel.x + panel.width - section.x - section.width)).toBeLessThanOrEqual(2)
      if (width >= 1280) {
        expect(drawn.width).toBeGreaterThan(Math.min(width, 1760) * 0.7)
      }
      await scan(page)

      await box.getByRole('button', { name: 'Stop this run', exact: true }).click()
      await expect(box.getByRole('button', { name: 'Keep waiting', exact: true })).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await scan(page)
    })

    // Fails without: the list's rows kept to their box, and a long count held inside the head, beside the button or beside Runs.
    test('the list of runs that wait does not scroll the page sideways, with the count in the head', async ({ page }) => {
      await counted(page, () => 1234)
      await listWaiting(page)
      await expect(page.getByRole('link', { name: '1,234 runs wait for a person', exact: true })).toBeVisible()
      await expect(page.getByText('late: should have gone on 7 minutes ago').filter({ visible: true })).toBeVisible()
      expect(await sideways(page)).toBeLessThanOrEqual(0)
      await scan(page)
    })
  })
}

/** Answers the head's read of what waits for a person with these waits, or with `total` of them and no row. */
async function counted(page: Page, total: () => number, waits: () => Row[] = () => []): Promise<void> {
  await page.route('**/plexus/api/waits?kind=person', (route) =>
    route.fulfill({ json: { waits: waits(), newest: waits().at(-1) ?? null, page: 1, pages: 1, total: total(), can: { approve: true } } }),
  )
}

// Fails without: the head's count, its link to the list filtered by Waiting, and the list's line for a status with its Clear.
test('the head counts the runs that wait for a person and leads to them', async ({ page }) => {
  let total = 2
  await counted(page, () => total)
  await page.goto('/plexus/flows')

  const count = page.getByRole('link', { name: '2 runs wait for a person', exact: true })
  await expect(count).toHaveText('2')
  expect((await count.boundingBox())!.height).toBeGreaterThanOrEqual(44)
  expect((await count.boundingBox())!.width).toBeGreaterThanOrEqual(24)
  await scan(page)
  await count.click()
  await expect(page).toHaveURL(/\/plexus\/runs\?status=waiting$/)
  await expect(page.getByLabel('Status')).toHaveValue('waiting')
  await expect(page.getByText('Status: Waiting', { exact: true })).toBeVisible()

  total = 0
  await page.getByRole('link', { name: 'Clear the status', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/runs$/)
  await expect(page.getByText(/^Status: /)).toHaveCount(0)

  await sectionsOf(page).filter({ hasText: 'Flows' }).click()
  await expect(sectionsOf(page)).toHaveCount(10)
})

for (const width of [375, HEAD_FROM - 1]) {
  // Fails without: the count in the head's row under its fold, out of sight while the list's own is shown.
  test(`at ${width} px the count stands beside the button with the mark of a run that waits, and beside Runs in the open menu`, async ({ page }) => {
    await page.setViewportSize({ width, height: 812 })
    await counted(page, () => 2)
    await page.goto('/plexus/flows')

    const count = page.getByRole('banner').getByRole('link', { name: '2 runs wait for a person', exact: true })
    const inList = sectionsOf(page).and(count)
    await expect(count).toHaveText('2')
    const at = (await count.boundingBox())!
    const button = (await menuOf(page).boundingBox())!
    expect(at.height).toBeGreaterThanOrEqual(44)
    expect(Math.abs(at.y + at.height / 2 - (button.y + button.height / 2))).toBeLessThanOrEqual(1)
    expect(at.x + at.width).toBeLessThanOrEqual(button.x)
    expect(await count.locator('svg').evaluate((mark) => mark.nextSibling?.textContent?.trim())).toBe('2')

    await openSections(page)
    await expect(count).toHaveCount(1)
    await expect(inList).toHaveCount(1)
    expect((await inList.boundingBox())!.y).toBe((await sectionsOf(page).filter({ hasText: 'Runs' }).boundingBox())!.y)

    await page.setViewportSize({ width: 1280, height: 812 })
    await expect(count).toHaveCount(1)
    await expect(inList).toHaveCount(1)

    await page.setViewportSize({ width, height: 812 })
    await closeSections(page)
    await count.click()
    await expect(page).toHaveURL(/\/plexus\/runs\?status=waiting$/)

    // Pressed in the menu on the page it leads to, it closes the menu alone.
    await openSections(page)
    await count.click()
    await expect(menuOf(page)).toBeFocused()
    await expect(inList).toHaveCount(0)

    // The rest of the row, past the count, is Runs' own.
    await openSections(page)
    const row = (await inList.boundingBox())!
    await page.mouse.click(340, row.y + row.height / 2)
    await expect(page).toHaveURL(/\/plexus\/runs$/)
  })
}

// Fails without: the count on the sections' own line, beside the brand, from the width where the head unfolds.
for (const total of [3, 12]) {
  test(`at ${HEAD_FROM} px the sections stand in one row with a count of ${total} beside Runs`, async ({ page }) => {
    await page.setViewportSize({ width: HEAD_FROM, height: 900 })
    await counted(page, () => total)
    await page.goto('/plexus/flows')
    await expect(page.getByRole('link', { name: `${total} runs wait for a person`, exact: true })).toBeVisible()

    // The ten sections and the count.
    await expect(sectionsOf(page)).toHaveCount(11)
    const tops = await sectionsOf(page).evaluateAll((links) => links.map((link) => Math.round(link.getBoundingClientRect().top)))
    expect(new Set(tops).size, tops.join(', ')).toBe(1)
    const brand = (await page.getByRole('banner').getByRole('link', { name: 'Plexus', exact: true }).boundingBox())!
    expect(tops[0]).toBeLessThan(brand.y + brand.height)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
  })
}

// Fails without: the filter's words for a word that is no status of a run.
test('the list says the status it is filtered by in the words of its filter', async ({ page }) => {
  await page.goto('/plexus/runs?flow=decide&status=unwell')
  await expect(page.getByText('Status: Did not end well', { exact: true })).toBeVisible()
  await page.getByRole('link', { name: 'Clear the status', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/runs\?flow=decide$/)
})

/** The runs list whose first three runs wait: for a time, for a person, and for a person past the limit. */
async function listWaiting(page: Page): Promise<void> {
  const waits: Row[] = [
    { kind: 'time', round: 1, rounds: null, due_at: '2026-12-12T08:00:00Z', late_minutes: null },
    { kind: 'person', round: 2, rounds: 3, due_at: '2026-12-13T14:20:00Z', late_minutes: null },
    { kind: 'person', round: 1, rounds: 3, due_at: '2026-12-11T07:00:00Z', late_minutes: 7 },
  ]
  await page.route('**/plexus/api/runs', (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      waits.forEach((one, i) => Object.assign(body.runs[i]!, { status: 'waiting', failure: null, expired: false, ended_at: null, wait: one }))
    }),
  )
  await page.goto('/plexus/runs')
}

// Fails without: the line of a row's wait, and the late one's words beside its mark.
test('the list says under the word what each waiting run waits for, and a late one says so', async ({ page }) => {
  await listWaiting(page)

  const rows = page.getByRole('region', { name: 'The runs' }).locator('tbody').getByRole('row')
  for (const [row, words] of [
    'Waiting until 12 Dec, 08:00',
    'Waiting for a person · round 2 of 4 · until 13 Dec, 14:20',
    'Waiting for a person · round 1 of 4 · until 11 Dec, 07:00 late: should have gone on 7 minutes ago',
  ].entries()) {
    const cells = rows.nth(row).getByRole('cell')
    // The first cell holds the box of a run that can go on.
    await expect(cells.nth(4)).toHaveText(words, { useInnerText: true })
    await expect(cells.nth(5)).toHaveText('')
    // Seen empty: the words are for a screen reader, as of a run being played.
    await expect(cells.nth(8)).toHaveText('not known yet')
  }
  await scan(page)
})

// Fails without: the runs that wait, after the failed ones in the line of a flow's card.
test('a flow\'s card counts its waiting runs as a link to them', async ({ page }) => {
  await page.route('**/plexus/api/flows', (route) =>
    changed<{ flows: Row[] }>(route, (body) => {
      Object.assign(body.flows.find((flow) => flow.slug === 'reviewed')!, { runs: { total: 214, failed: 3, waiting: 2, by_trigger: {} } })
    }),
  )
  await page.goto(EVERY_FLOW)

  const card = page.getByRole('article').filter({ hasText: 'reviewed' })
  await expect(card.getByText('214 runs, 3 failed, 2 waiting', { exact: true })).toBeVisible()
  await expect(page.getByText(/ waiting$/)).toHaveCount(1)
  await card.getByRole('link', { name: '2 waiting', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/runs\?flow=reviewed&status=waiting$/)
})

// Fails without: the count asked again by the run's page, when a read finds the run in another status and after a press.
test('the run\'s page asks the count again when the run starts to wait, and after an answer', async ({ page }) => {
  let total = 0
  let playing = true
  await counted(page, () => total)
  await page.route('**/plexus/api/waits/2/answer', (route) => {
    total = 0

    return route.fulfill({ json: {} })
  })
  await asWaiting(page, (body) => {
    if (playing) {
      Object.assign(body.run, { status: 'running', duration_ms: null, running_ms: 30_000 })
    }
  })
  await expect(page.getByText('Running', { exact: true }).first()).toBeVisible()
  await expect(sectionsOf(page)).toHaveCount(10)

  playing = false
  total = 1
  await page.clock.runFor(2_000)
  await expect(page.getByRole('link', { name: '1 run waits for a person', exact: true })).toBeVisible()

  await page.clock.runFor(1_000)
  await page.getByRole('button', { name: 'Yes', exact: true }).click()
  await expect(sectionsOf(page)).toHaveCount(10)
})

const listed = (id: number, run: number, change: Row = {}): Row => wait(id, 1, { step: 3, waiting_since: null, run_id: run, flow: { slug: 'daily-news', name: 'Daily news' }, ...change })
const notice = (page: Page) => page.getByRole('status').filter({ hasText: 'for an answer' })

/**
 * The page at `path`, whose head has read one wait that stood before it. The function it gives takes the waits that
 * stand from then on, and runs the page's clock the 30 seconds to the head's next read.
 */
async function withWaits(page: Page, path: string): Promise<(waits: Row[]) => Promise<void>> {
  let waits = [listed(1, 2001)]
  await page.clock.install({ time: new Date('2026-12-11T10:00:00Z') })
  await counted(page, () => waits.length, () => waits)
  await page.goto(path)
  await expect(page.getByRole('link', { name: '1 run waits for a person', exact: true })).toBeVisible()

  return async (next) => {
    waits = next
    const read = page.waitForResponse('**/plexus/api/waits?kind=person')
    await page.clock.runFor(30_000)
    await read
    await page.clock.runFor(1_000)
  }
}

for (const width of WIDTHS) {
  // Fails without: the count read again by itself, and the card of a wait that began since, inside the window and out of the way of the focus.
  test(`a card says on any page that a run has started to wait, and stays closed, ${width} px wide`, async ({ page }) => {
    await page.setViewportSize({ width, height: 812 })
    const next = await withWaits(page, '/plexus/flows')
    await openSections(page)
    const at = sectionsOf(page).filter({ hasText: 'Flows' })
    await at.focus()
    await expect(notice(page)).toHaveCount(0)

    await next([listed(1, 2001), listed(2, 2048)])
    const card = notice(page)
    await expect(card.getByRole('paragraph')).toHaveText(['Daily news waits for an answer', 'Publish this?', 'Round 1 of 4, until 13 Dec, 14:20 UTC'])
    await expect(page.getByRole('link', { name: '2 runs wait for a person', exact: true })).toBeVisible()
    await expect(at).toBeFocused()
    const box = (await card.boundingBox())!
    expect(box.x).toBeGreaterThanOrEqual(12)
    expect(box.x + box.width).toBeLessThanOrEqual(width - 12)
    expect(box.y + box.height).toBeLessThanOrEqual(812 - 12)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)

    await card.getByRole('button', { name: 'Close this notice' }).click()
    await expect(card).toHaveCount(0)
    await expect(at).toBeFocused()
    // The same read takes the older wait away: once the count says one, the card had its chance to come back.
    await next([listed(2, 2048)])
    await expect(page.getByRole('link', { name: '1 run waits for a person', exact: true })).toBeVisible()
    await expect(card).toHaveCount(0)
  })
}

// Fails without: a wait seen once its run's page is opened, by the card's link or another way, while another that is new is told still.
test('a run opened from its card, or from a list, is not told of again', async ({ page }) => {
  const [first, second] = ((await (await page.request.get('/plexus/api/runs')).json()) as { runs: { id: number }[] }).runs.map((run) => run.id) as [number, number]
  const next = await withWaits(page, '/plexus/runs')
  await next([listed(1, 2001), listed(2, first), listed(3, second)])
  await expect(notice(page)).toContainText('2 runs wait for an answer')

  await page.getByRole('region', { name: 'The runs' }).getByRole('link', { name: `Run ${second}`, exact: true }).click()
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(`Run ${second}`)
  await notice(page).getByRole('link', { name: `Open run ${first}`, exact: true }).click()
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(`Run ${first}`)
  await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
  await expect(notice(page)).toHaveCount(0)

  await sectionsOf(page).filter({ hasText: 'Flows' }).click()
  await expect(page.getByRole('heading', { name: 'Flows', level: 1 })).toBeVisible()
  await expect(notice(page)).toHaveCount(0)
})

// Fails without: the list read again when the newest wait is another and as many wait, and at the card's link pressed on the list itself.
test('the list of what waits, where the card of several leads, keeps up with what waits', async ({ page }) => {
  let reads = 0
  await page.route('**/plexus/api/runs?status=waiting', (route) => {
    reads += 1

    return route.fulfill({ json: { runs: [], page: 1, pages: 1, total: 0 } })
  })
  const next = await withWaits(page, '/plexus/runs?status=waiting')
  await expect(page.getByText('No runs match.')).toBeVisible()
  expect(reads).toBe(1)
  await next([listed(2, 2048)])
  await expect.poll(() => reads).toBe(2)

  await next([listed(2, 2048), listed(3, 2051)])
  await expect.poll(() => reads).toBe(3)
  await notice(page).getByRole('link', { name: 'See what waits', exact: true }).click()
  await expect.poll(() => reads).toBe(4)
  await expect(page).toHaveURL(/\/plexus\/runs\?status=waiting$/)
  await expect(notice(page)).toHaveCount(0)
  await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
})

// Each drawing of the list: the rows and the table.
for (const width of [375, 1280]) {
  // Fails without: the focus moved when a read takes the row that held it, to the list or, with no list left, to the heading.
  test(`a row that goes while its link has the focus leaves the focus in the list, with no scroll, ${width} px wide`, async ({ page }) => {
    await page.setViewportSize({ width, height: 400 })
    const { runs } = (await (await page.request.get('/plexus/api/runs')).json()) as { runs: Row[] }
    // Rows below the one that goes: without them the page, shorter by a row, ends above where it stood, and the browser
    // moves it there itself.
    const [first, second, third, ...more] = runs.slice(0, 8) as [Row, Row, Row, ...Row[]]
    let rows = [first, second, third, ...more]
    await page.route('**/plexus/api/runs?status=waiting', (route) => route.fulfill({ json: { runs: rows, page: 1, pages: 1, total: rows.length } }))
    const next = await withWaits(page, '/plexus/runs?status=waiting')
    const list = page.getByRole('region', { name: 'The runs' })
    const linkOf = (run: Row) => list.getByRole('link', { name: `Run ${String(run.id)}`, exact: true })

    const outside = page.getByRole('link', { name: 'Clear the status', exact: true })
    await outside.focus()
    rows = [second, third, ...more]
    await next([listed(2, 2048)])
    await expect(linkOf(first)).toHaveCount(0)
    await expect(outside).toBeFocused()

    await linkOf(second).focus()
    const at = await page.evaluate(() => window.scrollY)
    rows = [third, ...more]
    await next([listed(3, 2048)])
    await expect(linkOf(second)).toHaveCount(0)
    await expect(list).toBeFocused()
    expect(await page.evaluate(() => window.scrollY)).toBe(at)

    await linkOf(third).focus()
    rows = []
    await next([])
    await expect(page.getByText('No runs match.')).toBeVisible()
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
  })
}

// Fails without: the focus handed on when the count goes with it.
test('the Runs link takes the focus of the count when nothing waits any more', async ({ page }) => {
  const next = await withWaits(page, '/plexus/flows')
  await page.getByRole('link', { name: '1 run waits for a person', exact: true }).focus()
  await next([])
  await expect(sectionsOf(page)).toHaveCount(10)
  await expect(sectionsOf(page).filter({ hasText: 'Runs' })).toBeFocused()
})

// Fails without: the button given the focus of the row's count when that goes, and one count shown in each state of the menu.
test('under the head\'s fold the button takes the focus of the count when nothing waits any more, and in the open menu the Runs link does', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  const next = await withWaits(page, '/plexus/flows')
  const count = page.getByRole('banner').getByRole('link', { name: '1 run waits for a person', exact: true })
  await count.focus()
  await next([])
  await expect(count).toHaveCount(0)
  await expect(menuOf(page)).toBeFocused()

  await next([listed(2, 2048)])
  await expect(count).toBeVisible()
  await expect(sectionsOf(page)).toHaveCount(0)

  await openSections(page)
  await count.focus()
  await next([])
  await expect(count).toHaveCount(0)
  await expect(sectionsOf(page).filter({ hasText: 'Runs' })).toBeFocused()

  await next([listed(3, 2051)])
  await expect(sectionsOf(page).and(count)).toBeVisible()
})

// Fails without: the row's count out of the keyboard's reach from the press that opens the menu, while its number still fades.
test('under the head\'s fold the count beside the button takes no focus while the menu unfolds', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 })
  await counted(page, () => 2)
  await page.goto('/plexus/flows')
  await expect(page.getByRole('link', { name: '2 runs wait for a person', exact: true })).toBeVisible()
  await menuOf(page).focus()
  expect(await pressAndHold(page)).toContainEqual({ of: '2', property: 'opacity', delay: 0, duration: 120 })
  await page.keyboard.press('Shift+Tab')
  await expect(page.getByRole('banner').getByRole('link', { name: 'Plexus', exact: true })).toBeFocused()
})

// Fails without: the card at the left on the canvas.
test('on the canvas the card stands clear of the panel of the chosen node', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 })
  const next = await withWaits(page, '/plexus/flows/decide/versions/1')
  await page.locator('.vue-flow__node[data-id="decide"]').click()
  const panel = page.getByRole('complementary')
  await expect(panel).toBeVisible()
  await next([listed(1, 2001), listed(2, 2048)])

  const card = (await notice(page).boundingBox())!
  expect(card.x + card.width).toBeLessThanOrEqual((await panel.boundingBox())!.x)
})

const REVIEWED = '/plexus/flows/reviewed/versions/1'

/**
 * Opens the canvas of `reviewed` and goes on once the list of node types holds its buttons, which is when one who may
 * edit is known.
 */
async function openedReviewed(page: Page): Promise<void> {
  await page.goto(REVIEWED)
  await expect(page.getByRole('region', { name: 'Node types' }).getByRole('button').first()).toBeVisible()
  await expect(page.locator('.vue-flow__node[data-id="review"]')).toBeVisible()
}

test.describe('on the canvas, as one who may edit', () => {
  test.use({ viewport: { width: 1280, height: 900 } })

  // Fails without: the two types in one group of the table, and the registry's helps shown word for word.
  test("the palette offers People and time, and the approval's form shows where each answer leads, its fields and their help", async ({ page }) => {
    await openedReviewed(page)
    const types = page.getByRole('region', { name: 'Node types' })
    await expect(types.getByRole('heading', { name: 'People and time', level: 2 })).toBeVisible()
    await expect(types.getByRole('button', { name: 'Approval', exact: true })).toHaveAccessibleDescription("Waits for a person's yes or no")
    await expect(types.getByRole('button', { name: 'Delay', exact: true })).toHaveAccessibleDescription('Waits a set time')

    await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
    await page.locator('.vue-flow__node[data-id="review"]').click()
    const panel = page.getByRole('complementary')
    await expect(panel.getByRole('heading', { name: 'review', level: 2 })).toBeVisible()

    for (const [port, to] of [['yes', 'published'], ['no', 'draft'], ['none', 'unanswered'], ['exhausted', 'dropped']] as const) {
      await expect(panel.getByLabel(`${port} leads to`, { exact: true })).toHaveValue(to)
    }

    await expect(panel.getByLabel('Question', { exact: true })).toHaveValue('Publish this?')
    await expect(panel.getByLabel('Show', { exact: true })).toBeVisible()
    await expect(panel.getByLabel('Limit', { exact: true })).toHaveAccessibleDescription('How long the run waits for an answer, from 1 hour to 30 days. After that it leaves by the port none. Left empty it is 3 days.')
    await expect(panel.getByLabel('Limit, unit', { exact: true }).locator('option')).toHaveText(['hours', 'days'])
    await expect(panel.getByLabel('Rounds', { exact: true })).toHaveAccessibleDescription('How many times a no may send the run back to be written again, from 1 to 10, before it leaves by exhausted. Left empty it is 3.')
    await expect(panel.getByLabel('Feedback for', { exact: true })).toHaveAccessibleDescription(
      'The agent that is told why the answer was no. On its next call it reads the text that was turned down and the note the person wrote.',
    )
    await expect(page.getByText('A flow with a chat trigger may hold no node that waits.', { exact: true })).toBeVisible()
  })

  // Fails without: the problem the server gives a node that waits beside a chat trigger, shown at that node.
  test("a chat trigger added beside a node that waits is refused at the node, in the server's words", async ({ page }) => {
    await openedReviewed(page)
    await page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: 'Chat trigger', exact: true }).click()

    const problems = page.getByRole('list', { name: 'Problems of the graph' })
    await expect(problems.getByRole('button', { name: 'review: a flow with a chat trigger may hold no node that waits', exact: true })).toBeVisible()
  })
})

// Fails without: the bar keeping room for "Copied." from the start, so the word moves neither the text nor the answers.
for (const width of [1440, 375]) {
  test(`"Copy" of what a person is asked about moves neither the text nor "Yes" at ${width} px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 })
    await withClipboard(page)
    await asWaiting(page)
    const waiting = region(page).getByRole('region', { name: 'Waiting for a person' })
    const text = waiting.getByRole('region', { name: 'What the person reads' }).getByText(SHOWN)
    const yes = waiting.getByRole('button', { name: 'Yes', exact: true })
    const copy = waiting.getByRole('button', { name: 'Copy, What the person reads' })
    await expect(text).toBeVisible()
    // The press must not scroll the page: both boxes are read against the window.
    await copy.scrollIntoViewIfNeeded()
    const before = [await box(text), await box(yes)]

    await copy.click()

    await expect(waiting.getByText('Copied.')).toBeVisible()
    expect([await box(text), await box(yes)]).toEqual(before)
  })
}
