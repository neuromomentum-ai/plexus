import { expect, test, type Locator, type Page, type Request } from '@playwright/test'
import { STARTED_LINE } from './canvas'
import { type Box, changed, DECIDE_READ, NO_HOOK_ADDRESS, type Row, scan, sideways, SKETCH_READ } from './page'
import { STAMP } from './scheduler'

// How a flow is started, on the flow's page (the Versions page): the box and the flow's latest runs, read only. The
// demo's `decide` holds no schedule and no token, so what it holds none for is the real answer changed in the test,
// never the HTML. It writes nothing. The buttons that run or set are not drawn here: run-now.spec.ts and the specs
// after it test them.

const RUNS = /\/plexus\/api\/runs\?flow=decide$/

const noHooks = { address: null, off: NO_HOOK_ADDRESS, tokens: [] }

const monday = {
  name: 'monday-morning', cron: '0 8 * * 1', words: 'Every Monday at 08:00', timezone: 'Europe/Vilnius', on: true,
  last: { id: 1038, status: 'done', failure: null, expired: false, at: '2026-12-07T08:00:00+02:00', cost_usd: '0.030000', called_model: true },
  next: '2026-12-14T08:00:00+02:00', fault: null,
}
const monthEnd = {
  name: 'month-end', cron: '0 7 1 * *', words: 'On day 1 of every month at 07:00', timezone: 'Europe/Vilnius', on: false,
  last: { id: 1021, status: 'refused', failure: 'budget', expired: false, at: '2026-12-01T07:00:00+02:00', cost_usd: null, called_model: false },
  next: null, fault: null,
}
const odd = { name: 'odd', cron: '0 9-17 * * *', words: null, timezone: 'America/New_York', on: true, last: null, next: '2026-12-07T09:00:00-05:00', fault: null }

const tokens = [
  { id: 1, name: 'crm', last_four: 'k2Qd', author: 'ada@example.com', created_at: '2026-12-04T10:00:00Z', last_used_at: '2026-12-07T08:40:00Z' },
  { id: 2, name: 'website-form', last_four: '9fTa', author: null, created_at: '2026-12-01T10:00:00Z', last_used_at: null },
]

/**
 * The flow's page with the answer about `decide` changed: its `trigger` over the real one, and its active version made
 * version 4 (the demo's `decide` has none active) unless `active` is null.
 */
async function shown(page: Page, trigger: Row, active: number | null = 4): Promise<void> {
  await page.route(DECIDE_READ, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: Row }>(route, (body) => {
      body.trigger = { kind: null, schedules: [], hooks: noHooks, asleep: [], queue: null, ...trigger }
      body.flow.active_version = active === null ? null : { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: active }
    }),
  )
  await page.goto('/plexus/flows/decide/versions')
}

const regionNamed = (page: Page, name: string) => page.getByRole('region', { name })

const SLICE_FIVE = /Add a time|Edit a time|Switch off|Switch on|Make a token|Run now|Copy the address|Delete the token/

async function noButtons(page: Page, region: Locator): Promise<void> {
  await expect(region.getByRole('button')).toHaveCount(0)
  await expect(page.getByText(SLICE_FIVE)).toHaveCount(0)
  await expect(page.getByRole('button', { name: SLICE_FIVE })).toHaveCount(0)
}

// A read the page sends through a route may still be on its way when a test ends, as the quiet read after a save is: it is
// let go of, or its `route.fetch` or its answer's `json()` throws into whichever test runs next in the worker.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

test('a schedule: its times in words, each with its zone, whether it is on, its last run and its next time', async ({ page }) => {
  // One who may neither run nor set sees none of the box's buttons; one who may, sees them (see run-now.spec.ts).
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await shown(page, { kind: 'trigger.schedule', schedules: [monday, monthEnd, odd] })

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  await expect(region).toBeVisible()
  await expect(region.getByText(/^Version 4 starts at a schedule trigger, so the times below run it, on the queue\./)).toBeVisible()
  await expect(region.getByText('by php artisan plexus:settings', { exact: false })).toBeVisible()

  const first = region.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'monday-morning' }) })
  await expect(first.getByText('Every Monday at 08:00', { exact: true })).toBeVisible()
  await expect(first.getByText('Europe/Vilnius')).toBeVisible()
  await expect(first.getByText('On', { exact: true })).toBeVisible()
  await expect(first.getByText('Last:')).toBeVisible()
  await expect(first.getByRole('link', { name: '7 Dec 2026, 08:00' })).toHaveAttribute('href', /\/runs\/1038$/)
  await expect(first.getByText('Done', { exact: true })).toBeVisible()
  await expect(first.getByText('0.03 USD')).toBeVisible()
  await expect(first.getByText('Next: 14 Dec 2026, 08:00.')).toBeVisible()

  const second = region.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'month-end' }) })
  await expect(second.getByText('Off', { exact: true })).toBeVisible()
  await expect(second.getByText('Refused', { exact: true })).toBeVisible()
  await expect(second.getByText('its budget was spent', { exact: true })).toBeVisible()
  await expect(second.getByText('While it is off it has no next time.')).toBeVisible()
  await expect(second.getByText(/Next:/)).toHaveCount(0)

  // An expression the server cannot put in words is shown as it is, and an entry that never ran says so.
  const third = region.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'odd' }) })
  await expect(third.getByText('0 9-17 * * *', { exact: true })).toBeVisible()
  await expect(third.getByText('No run yet.')).toBeVisible()
  await expect(third.getByText('Next: 7 Dec 2026, 09:00.')).toBeVisible()

  await noButtons(page, region)
  await scan(page)
})

test('two entries whose names are not strings are both listed, each with its own time', async ({ page }) => {
  await shown(page, { kind: 'trigger.schedule', schedules: [{ ...monday, name: '' }, { ...odd, name: '' }] })

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  await expect(region.getByRole('listitem')).toHaveCount(2)
  await expect(region.getByText('Every Monday at 08:00', { exact: true })).toBeVisible()
  await expect(region.getByText('0 9-17 * * *', { exact: true })).toBeVisible()
})

test('a schedule with no time says so', async ({ page }) => {
  await shown(page, { kind: 'trigger.schedule', schedules: [] })

  await expect(regionNamed(page, 'How this flow is started: by a schedule').getByText('No time is set, so nothing starts this flow by itself.')).toBeVisible()
  await scan(page)
})

test('an entry that cannot be read says why in place of its next time', async ({ page }) => {
  await shown(page, { kind: 'trigger.schedule', schedules: [{ ...odd, on: true, next: null, fault: 'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.' }] })

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  await expect(region.getByText('This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.')).toBeVisible()
  await expect(region.getByText(/Next:/)).toHaveCount(0)
  await scan(page)
})

test('an entry that is on and awake but names a day no month has says its time never comes, in place of "Next:"', async ({ page }) => {
  await shown(page, { kind: 'trigger.schedule', schedules: [{ ...monday, name: 'never', cron: '0 0 30 2 *', words: null, next: null }] })

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  await expect(region.getByText('This time never comes, so it never runs.')).toBeVisible()
  await expect(region.getByText('This time never comes, so it never runs.')).toHaveClass(/text-warn-ink/)
  await expect(region.getByText(/Next:/)).toHaveCount(0)
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  // Where the host cannot run the times at all, the queue's sentence is the reason, and no entry says it never comes.
  await shown(page, { kind: 'trigger.schedule', schedules: [{ ...monday, next: null }], queue: 'The times cannot run on this host: its queue would play a run inside the scheduler.' })
  await expect(region.getByText('The times cannot run on this host: its queue would play a run inside the scheduler.')).toBeVisible()
  await expect(region.getByText('This time never comes')).toHaveCount(0)
})

test('where the host cannot run the times, the lead does not say that the times below run it', async ({ page }) => {
  // One who may neither run nor set reads the console's words; one who may, reads them in schedules-writing.spec.ts.
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  const queue = 'The times cannot run on this host: its queue would play a run inside the scheduler.'
  await shown(page, { kind: 'trigger.schedule', schedules: [monday], queue })

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  await expect(region.getByText(/^Version 4 starts at a schedule trigger\. A time is changed at once/)).toBeVisible()
  await expect(region).not.toContainText('so the times below run it')
  await expect(region.getByText(queue)).toBeVisible()
})

test('what is asleep, and a host whose queue would play the run in the scheduler, are said', async ({ page }) => {
  const asleep = ['Version 5 of this flow does not start at a schedule trigger, so these 2 times start nothing.']
  const queue = 'The times cannot run on this host: its queue would play a run inside the scheduler.'
  await shown(page, { kind: 'trigger.chat', schedules: [monday, odd], asleep, queue })

  const region = regionNamed(page, 'How this flow is started: by a chat')
  await expect(region.getByText(asleep[0]!)).toBeVisible()
  await expect(region.getByText(queue)).toBeVisible()
  await expect(region.getByText(asleep[0]!)).toHaveClass(/text-warn-ink/)
  await expect(region.getByText(queue)).toHaveClass(/text-warn-ink/)
  await scan(page)
})

test('a webhook: its address, how to call it, and its tokens without their secrets', async ({ page }) => {
  // One who may neither run nor set sees none of the box's buttons; one who may, sees them (see run-now.spec.ts).
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await shown(page, { kind: 'trigger.webhook', hooks: { address: 'https://example.test/hooks/decide', off: null, tokens } })

  const region = regionNamed(page, 'How this flow is started: by a webhook')
  await expect(region.getByText(/^Version 4 starts at a webhook trigger, so a service that holds one of the tokens below/)).toBeVisible()
  await expect(region.getByText('The address', { exact: true })).toBeVisible()
  await expect(region.locator('code', { hasText: 'POST https://example.test/hooks/decide' })).toBeVisible()
  await expect(region.getByText('A service that may send the same notice twice names it in an Idempotency-Key header', { exact: false })).toBeVisible()
  await expect(region.getByText('Tokens', { exact: true })).toBeVisible()

  const crm = region.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'crm' }) })
  await expect(crm.getByText('plx_…k2Qd')).toBeVisible()
  await expect(crm.getByText('Made on 4 Dec 2026 by ada@example.com. Last used 7 Dec 2026, 08:40 UTC.')).toBeVisible()

  const form = region.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'website-form' }) })
  await expect(form.getByText('plx_…9fTa')).toBeVisible()
  await expect(form.getByText('Made on 1 Dec 2026. Never used.')).toBeVisible()

  await expect(region.getByText('A token is shown once, when it is made. php artisan plexus:hook-token decide <name> makes one, and with --revoke deletes it.')).toBeVisible()
  await expect(page.getByText(/Bearer plx_/)).toHaveCount(0)
  // The address is copied by every reader: it writes nothing. No other button of the box is drawn for this reader.
  await expect(region.getByRole('button')).toHaveCount(1)
  await expect(region.getByRole('button', { name: 'Copy the address' })).toBeVisible()
  await expect(page.getByRole('button', { name: /Add a time|Edit a time|Switch off|Switch on|Make a token|Run now|Delete the token/ })).toHaveCount(0)
  await scan(page)
})

test('a webhook with no token, and one whose host answers no address', async ({ page }) => {
  await shown(page, { kind: 'trigger.webhook', hooks: { address: 'https://example.test/hooks/decide', off: null, tokens: [] } })
  await expect(regionNamed(page, 'How this flow is started: by a webhook').getByText('No token is made yet.')).toBeVisible()
  await scan(page)

  const off = NO_HOOK_ADDRESS
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await shown(page, { kind: 'trigger.webhook', hooks: { address: null, off, tokens } })

  const region = regionNamed(page, 'How this flow is started: by a webhook')
  await expect(region.getByText(off)).toBeVisible()
  await expect(region.getByText(off)).toHaveClass(/text-warn-ink/)
  await expect(region.getByText('The address', { exact: true })).toHaveCount(0)
  await expect(region.locator('code')).toHaveCount(0)
  await expect(region.getByText('plx_…k2Qd')).toBeVisible()
  await scan(page)
})

test('a flow started by a chat, the real answer unchanged: its heading and nothing else', async ({ page }) => {
  // `harbour` is the demo's flow with an active version that starts at a chat, and holds no time and no token.
  // One who may neither run nor set sees none of the box's buttons; one who may, sees them (see run-now.spec.ts).
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await page.goto('/plexus/flows/harbour/versions')

  const region = regionNamed(page, 'How this flow is started: by a chat')
  await expect(region).toBeVisible()
  await expect(region.locator('p, ul, h3, code, table')).toHaveCount(0)
  await expect(region).toHaveText('How this flow is started: by a chat')
  await scan(page)
})

test('a flow started by hand, by a type of the host, with no version active, and one whose version cannot be read', async ({ page }) => {
  await shown(page, { kind: 'trigger.manual' })
  await expect(regionNamed(page, "How this flow is started: by hand, from the application's code or the console")).toBeVisible()
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await shown(page, { kind: 'trigger.custom' })
  const custom = regionNamed(page, 'How this flow is started: at its trigger trigger.custom')
  await expect(custom).toBeVisible()
  await expect(custom.locator('code', { hasText: 'trigger.custom' })).toBeVisible()
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await shown(page, { kind: null }, null)
  const none = regionNamed(page, 'How this flow is started: not yet, as no version is active')
  await expect(none).toBeVisible()
  await scan(page)
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await shown(page, { kind: null })
  await expect(regionNamed(page, 'How this flow is started: not known, as its active version cannot be read here')).toBeVisible()
  await scan(page)
})

/** The runs of `decide` as the API answers them, made into `many` rows; the second of them read as expired when asked. */
async function runsOf(page: Page, many: number): Promise<void> {
  await page.route(RUNS, (route) =>
    changed<{ runs: Row[] }>(route, (body) => {
      const base = body.runs[0]!
      body.runs = Array.from({ length: many }, (_, i) => ({
        ...base, id: 9000 + i, status: i === 1 ? 'queued' : 'done', failure: null, expired: i === 1, cost_usd: i === 1 ? null : '0.010000', called_model: i !== 1,
      }))
    }),
  )
}

test('its latest runs: five rows in the words of the runs list, one of them Expired, and the way to all of them', async ({ page }) => {
  await runsOf(page, 7)
  await page.goto('/plexus/flows/decide/versions')

  const region = page.getByRole('region', { name: 'Its latest runs' })
  await expect(region).toBeVisible()
  const rows = region.getByRole('row')
  await expect(rows).toHaveCount(6)
  await expect(rows.nth(2).getByText('Expired', { exact: true })).toBeVisible()
  await expect(rows.nth(1).getByText('Done', { exact: true })).toBeVisible()
  await expect(rows.nth(1).getByRole('link', { name: 'Run 9000' })).toHaveAttribute('href', /\/runs\/9000$/)
  await expect(region.getByRole('link', { name: 'All runs of this flow' })).toHaveAttribute('href', /\/runs\?flow=decide$/)
  await expect(region.getByRole('columnheader')).toHaveText(['Run', 'Status', 'Triggered by', 'Started', 'Cost'])
  await scan(page)
})

test('its latest runs with none, and with the read refused: the versions are still shown', async ({ page }) => {
  await page.route(RUNS, (route) => changed<{ runs: Row[] }>(route, (body) => { body.runs = [] }))
  await page.goto('/plexus/flows/decide/versions')
  await expect(page.getByText('No runs yet.')).toBeVisible()
  await expect(page.getByRole('region', { name: /^Versions of / })).toBeVisible()
  await scan(page)
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await page.route(RUNS, (route) => route.fulfill({ status: 500, json: { message: 'no' } }))
  await page.goto('/plexus/flows/decide/versions')
  await expect(page.getByText('The runs could not be read.')).toBeVisible()
  await expect(page.getByRole('region', { name: /^Versions of / })).toBeVisible()
  await scan(page)
})

// Fails without: "mail" among the starts the runs are filtered by, and the words of who asked for a run a mail started.
test('the runs a mail started are found by the filter, and the page of a refused one says for which mailbox the mail was', async ({ page }) => {
  const byMail = { triggered_by: 'mail', caller: 'mailbox:support', queued_at: '2026-12-14T08:30:00+00:00', status: 'refused', failure: 'rate' }
  await page.route(/\/plexus\/api\/runs\?.*triggered_by=mail/, async (route) => {
    const real = await route.fetch({ url: route.request().url().replace('triggered_by=mail', 'flow=decide&triggered_by=manual') })
    const body = (await real.json()) as { runs: Row[] }
    await route.fulfill({ response: real, json: { ...body, runs: [{ ...body.runs[0], ...byMail }] } })
  })
  await page.route(/\/plexus\/api\/runs\/\d+$/, (route) => changed<{ run: Row }>(route, (body) => { Object.assign(body.run, byMail) }))
  await page.goto('/plexus/runs')
  await page.getByLabel('Triggered by').selectOption('mail')
  await page.getByRole('button', { name: 'Show', exact: true }).click()

  const row = page.getByRole('region', { name: 'The runs' }).getByRole('row').filter({ has: page.getByRole('cell') })
  await expect(row).toHaveCount(1)
  await expect(row.getByRole('cell', { name: 'mail', exact: true })).toBeVisible()
  await row.getByRole('link', { name: /^Run \d+$/ }).click()
  await expect(page.getByText(/^Asked for on 14 Dec 2026, 08:30 UTC by a mail for the mailbox support\./)).toBeVisible()
})

test('a flow whose answer is refused says so, and the versions are still shown', async ({ page }) => {
  await page.route(DECIDE_READ, (route) => route.fulfill({ status: 500, json: { message: 'no' } }))
  await page.goto('/plexus/flows/decide/versions')

  await expect(page.getByText('How this flow is started could not be read.')).toBeVisible()
  await expect(page.getByRole('region', { name: /^Versions of / })).toBeVisible()
  await expect(page.getByRole('region', { name: /^How this flow is started/ })).toHaveCount(0)
  await scan(page)
})

test('a quiet read that fails says when the box was read, and the next read that gets an answer takes the sentence away', async ({ page }) => {
  // The flow's read answers with a 500 while `failing` is set; the save is a made answer, so the demo keeps its settings. A switch
  // reads the flow again, quietly: that is the read that fails. The wait of the page's own timer (60 seconds at least) is not waited for.
  let failing = false
  await page.route(DECIDE_READ, (route) => {
    if (failing) {
      return route.fulfill({ status: 500, json: { message: 'no' } })
    }

    return changed<{ flow: { active_version: Row | null }; trigger: Row; can: { run: boolean; trigger: boolean } }>(route, (body) => {
      body.trigger = { kind: 'trigger.schedule', schedules: [monday], hooks: noHooks, asleep: [], queue: null, stamp: 'a'.repeat(64) }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 4 }
      body.can = { run: false, trigger: true }
    })
  })
  await page.route(/\/plexus\/api\/flows\/decide\/schedules$/, (route) =>
    route.request().method() === 'PUT' ? route.fulfill({ json: { saved: true, stamp: 'b'.repeat(64) } }) : route.fallback(),
  )
  await page.goto('/plexus/flows/decide/versions')

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  const sentence = region.getByText(/^What this box says was read at \d\d:\d\d\. Reading it again failed, so it may be out of date\.$/)
  await expect(region.getByText('Next: 14 Dec 2026, 08:00.')).toBeVisible()
  await expect(sentence).toHaveCount(0)

  failing = true
  await region.getByRole('button', { name: 'Switch off the time monday-morning' }).click()
  await expect(sentence).toBeVisible()
  // The box keeps what it showed.
  await expect(region.getByText('Next: 14 Dec 2026, 08:00.')).toBeVisible()

  failing = false
  await region.getByRole('button', { name: 'Switch off the time monday-morning' }).click()
  await expect(sentence).toHaveCount(0)
  await expect(region.getByText('Next: 14 Dec 2026, 08:00.')).toBeVisible()
})

test.describe('at 375 px', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('a schedule with a long zone and name, and the runs, do not scroll the page sideways', async ({ page }) => {
    await runsOf(page, 7)
    const long = { ...monday, name: 'a-time-with-a-name-that-goes-on-and-on-and-on-and-on', timezone: 'America/Argentina/ComodRivadavia' }
    await shown(page, { kind: 'trigger.schedule', schedules: [long, monthEnd, odd], queue: 'The times cannot run on this host: its queue would play a run inside the scheduler.' })

    await expect(regionNamed(page, 'How this flow is started: by a schedule')).toBeVisible()
    await expect(page.getByRole('region', { name: 'Its latest runs' }).getByRole('listitem')).toHaveCount(5)
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })

  test('a webhook with a long address and tokens does not scroll the page sideways', async ({ page }) => {
    const address = `https://a-host-with-a-long-name.example.test/${'a-long-path-'.repeat(8)}decide`
    await shown(page, { kind: 'trigger.webhook', hooks: { address, off: null, tokens: [{ ...tokens[0]!, name: 'a-token-named-by-a-person-with-a-long-name-indeed', author: 'a.very.long.address.of.an.author@example.test' }, tokens[1]!] } })

    await expect(page.locator('code', { hasText: 'POST https://' })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  })
})

test('a time that came and started no run says so in its line, after "Last:" and before "Next:", from 375 to 2560 px', async ({ page }) => {
  // The site's own time: every morning at 07:00 in Vilnius, its run of the day before kept, this morning's never started.
  const morning = {
    name: 'morning', cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'Europe/Vilnius', on: true,
    last: { id: 1040, status: 'done', failure: null, expired: false, at: '2026-12-06T07:00:00+02:00', cost_usd: null, called_model: false },
    next: '2026-12-08T07:00:00+02:00', fault: null, input: {}, missed: '2026-12-07T07:00:00+02:00',
  }
  const said = "Its time of 7 Dec 2026, 07:00 came and started no run: the host's scheduler may not be running php artisan plexus:schedule."
  await shown(page, { kind: 'trigger.schedule', schedules: [morning, { ...monday, missed: null }, odd] })

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  const item = region.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'morning', exact: true }) })
  await expect(item.getByText(said)).toBeVisible()
  await expect(item.getByText(said)).toHaveClass(/text-warn-ink/)
  await expect(region.getByText(/came and started no run/)).toHaveCount(1)

  const top = async (locator: Locator): Promise<number> => (await locator.boundingBox())?.y ?? Number.NaN
  const [last, missed, next] = [await top(item.getByText('Last:')), await top(item.getByText(said)), await top(item.getByText('Next: 8 Dec 2026, 07:00.'))]
  expect(last).toBeLessThan(missed)
  expect(missed).toBeLessThan(next)

  for (const width of [375, 2560]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(item.getByText(said)).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  }
})

// What is asleep, with its buttons: a flow started by a chat holds a time and a token. The answers are the demo's, changed; the
// save and the delete are answered here, so the demo's flow is never written.
const asleepTime = { name: 'monday-morning', cron: '0 8 * * 1', timezone: 'Europe/Vilnius', input: {}, on: true }
const asleepToken = { id: 11, name: 'crm', last_four: 'k2Qd', author: 'ada@example.com', created_at: '2026-12-04T10:00:00Z', last_used_at: null }
const ASLEEP_SENTENCES = [
  'Version 5 of this flow does not start at a schedule trigger, so this time starts nothing.',
  'This flow holds 1 token, and its address answers nobody: its active version, 5, is started by a chat, not by a webhook.',
]

interface Held {
  on: boolean
  tokens: Row[]
  stamp: string
}

/** The page of a chat flow holding one time and one token; the box reads what `held` says now, and may be set by one who is not the viewer. */
async function asleep(page: Page, viewer = false): Promise<{ held: Held; saves: Request[]; deletes: Request[] }> {
  const held: Held = { on: true, tokens: [asleepToken], stamp: STAMP }
  const saves: Request[] = []
  const deletes: Request[] = []

  if (viewer) {
    await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  }

  await page.route(DECIDE_READ, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: Row; can: { run: boolean; trigger: boolean } }>(route, (body) => {
      body.trigger = {
        kind: 'trigger.chat',
        schedules: [{ ...asleepTime, on: held.on, words: 'Every Monday at 08:00', last: null, next: null, fault: null }],
        hooks: { address: null, off: noHooks.off, tokens: held.tokens },
        asleep: ASLEEP_SENTENCES,
        queue: null,
        stamp: held.stamp,
      }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 5 }
      body.can = viewer ? { ...body.can, trigger: false } : { ...body.can, trigger: true }
    }),
  )
  await page.route(/\/plexus\/api\/flows\/decide\/schedules$/, (route) => {
    saves.push(route.request())
    held.on = (route.request().postDataJSON() as { schedules: { on: boolean }[] }).schedules[0]!.on
    held.stamp = 'b'.repeat(64)

    return route.fulfill({ status: 200, json: { saved: true, stamp: held.stamp } })
  })
  await page.route(/\/plexus\/api\/flows\/decide\/hook-tokens\/\d+$/, (route) => {
    deletes.push(route.request())
    held.tokens = []

    return route.fulfill({ status: 200, json: { deleted: true } })
  })
  await page.goto('/plexus/flows/decide/versions')

  return { held, saves, deletes }
}

const CONSOLE_TIMES = 'A time is changed at once, with no new version, by php artisan plexus:settings. It runs once a version that starts at a schedule trigger is active.'

test('the times and tokens that are asleep are listed with their buttons, a switch saves, a delete asks first, from 375 to 2560 px', async ({ page }) => {
  const { saves, deletes } = await asleep(page)
  const region = regionNamed(page, 'How this flow is started: by a chat')

  // The server's sentences stay as they were, and the lists stand under them.
  await expect(region.getByText(ASLEEP_SENTENCES[0]!, { exact: true })).toBeVisible()
  await expect(region.getByText(ASLEEP_SENTENCES[1]!, { exact: true })).toBeVisible()
  await expect(region.getByText('Times, asleep', { exact: true })).toBeVisible()
  await expect(region.getByText('Tokens, asleep', { exact: true })).toBeVisible()
  await expect(region.getByText('A time is changed here at once, with no new version. It runs once a version that starts at a schedule trigger is active.', { exact: true })).toBeVisible()
  await expect(region.getByText('Next:')).toHaveCount(0)
  await expect(region.getByRole('button', { name: 'Edit the time monday-morning' })).toBeVisible()
  await expect(region.getByRole('button', { name: 'Delete the time monday-morning' })).toBeVisible()
  await expect(region.getByRole('button', { name: 'Delete the token crm' })).toBeVisible()
  await expect(region.getByRole('button', { name: /Add a time|Make a token/ })).toHaveCount(0)
  await expect(region.getByText('A token is shown once, when it is made. Deleting one shuts out whoever holds it, at once.', { exact: true })).toBeVisible()

  for (const width of [375, 2560]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(region.getByText('Tokens, asleep', { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  }

  // Switch off sends the whole list with the stamp, and the list shows the time off.
  await region.getByRole('button', { name: 'Switch off the time monday-morning' }).click()
  await expect.poll(() => saves.length).toBe(1)
  expect(saves[0]!.postDataJSON()).toEqual({ schedules: [{ ...asleepTime, on: false }], stamp: STAMP })
  await expect(region.getByText('Off', { exact: true })).toBeVisible()
  await expect(region.getByRole('button', { name: 'Switch on the time monday-morning' })).toBeVisible()

  // Delete the token asks, as the awake list's does: Keep it sends nothing, Delete the token does.
  await region.getByRole('button', { name: 'Delete the token crm' }).click()
  const question = page.getByRole('dialog', { name: 'Delete the token crm?' })
  await expect(question.getByText('Whoever sends with it is refused from now on. This cannot be undone.')).toBeVisible()
  await question.getByRole('button', { name: 'Keep it' }).click()
  await expect(question).toBeHidden()
  expect(deletes).toHaveLength(0)

  await region.getByRole('button', { name: 'Delete the token crm' }).click()
  await question.getByRole('button', { name: 'Delete the token' }).click()
  await expect(question).toBeHidden()
  await expect.poll(() => deletes.length).toBe(1)
  await expect(region.getByRole('heading', { name: 'crm' })).toHaveCount(0)
  await expect(region.getByText('Tokens, asleep', { exact: true })).toHaveCount(0)
})

test('Edit on a time that is asleep opens the form of the awake one, and its save sends the schedules with the stamp', async ({ page }) => {
  const { saves } = await asleep(page)
  const region = regionNamed(page, 'How this flow is started: by a chat')

  await region.getByRole('button', { name: 'Edit the time monday-morning' }).click()
  const dialog = page.getByRole('dialog', { name: 'A time of decide' })
  await expect(dialog).toBeVisible()
  await expect(dialog.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue('monday-morning')
  await expect(dialog.getByLabel('At', { exact: true })).toHaveValue('08:00')
  await expect(dialog.getByRole('combobox', { name: 'By the clock of' })).toHaveValue('Europe/Vilnius')
  await expect(dialog.getByRole('checkbox', { name: 'This time is on' })).toBeChecked()

  // Saved untouched: the list is the stored one, with the stamp the box read.
  await dialog.getByRole('button', { name: 'Save the time' }).click()
  await expect(dialog).toBeHidden()
  await expect.poll(() => saves.length).toBe(1)
  expect(saves[0]!.postDataJSON()).toEqual({ schedules: [asleepTime], stamp: STAMP })
})

test('a tab seen again while the time form is open reads nothing, and the read it held is made once the form closes', async ({ page }) => {
  // The page's reads of the flow are counted where they are sent, so a read that is not made is known at once.
  await page.addInitScript(() => {
    const send = window.fetch.bind(window)
    const counted = window as unknown as { flowReads: number }
    counted.flowReads = 0
    window.fetch = (input, init) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url

      if ((init?.method ?? 'GET') === 'GET' && /\/plexus\/api\/flows\/decide$/.test(url)) {
        counted.flowReads += 1
      }

      return send(input, init)
    }
  })
  await page.clock.install()
  await asleep(page)
  const region = regionNamed(page, 'How this flow is started: by a chat')
  const reads = () => page.evaluate(() => (window as unknown as { flowReads: number }).flowReads)

  await region.getByRole('button', { name: 'Edit the time monday-morning' }).click()
  const dialog = page.getByRole('dialog', { name: 'A time of decide' })
  await expect(dialog).toBeVisible()
  const before = await reads()

  // Six minutes on, the tab is seen again: an answer that old is read again, but not under the open form.
  await page.clock.fastForward('06:00')
  const seen = await page.evaluate(() => {
    document.dispatchEvent(new Event('visibilitychange'))

    return (window as unknown as { flowReads: number }).flowReads
  })
  expect(seen).toBe(before)

  // Closed untouched: the read held is made, once.
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialog).toBeHidden()
  await expect.poll(reads).toBe(before + 1)
  await expect(region.getByRole('button', { name: 'Edit the time monday-morning' })).toBeVisible()
  expect(await reads()).toBe(before + 1)
})

test('one who may not set sees the asleep lists without buttons, and the words of the console, from 375 to 2560 px', async ({ page }) => {
  await asleep(page, true)
  const region = regionNamed(page, 'How this flow is started: by a chat')

  await expect(region.getByText('Times, asleep', { exact: true })).toBeVisible()
  await expect(region.getByRole('heading', { name: 'monday-morning' })).toBeVisible()
  await expect(region.getByRole('heading', { name: 'crm' })).toBeVisible()
  await expect(region.getByText(CONSOLE_TIMES, { exact: true })).toBeVisible()
  await expect(region.getByRole('button')).toHaveCount(0)

  for (const width of [375, 2560]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(region.getByText('Tokens, asleep', { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
  }
})

// The canvas: the line beside a schedule or webhook trigger's card, in its panel, and in the list of nodes. The demo holds no
// schedule trigger and no token, so the version's answer is changed to start at one (its trigger node's type) and the flow's
// answer to say how it is started; the layout the page stores of a canvas it opens is answered without being written.
// `sketch` is the demo's flow of two small versions: the first a trigger and an output, the second four nodes.

const SEE = "See the flow's page"

/** The layout bodies the page sent, whole, in the order sent. */
async function canvas(
  page: Page,
  type: string | null,
  trigger: Row,
  number = 2,
  positions?: Record<string, { x: number; y: number }>,
  active: number | null = 2,
  graph?: (graph: { nodes: Row[]; edges: Row[] }) => void,
): Promise<Row[]> {
  const sent: Row[] = []

  await page.route(/\/plexus\/api\/versions\/\d+\/layout$/, (route) => {
    sent.push(route.request().postDataJSON() as Row)
    return route.fulfill({ json: { positions: {} } })
  })

  if (type !== null) {
    await page.route(/\/plexus\/api\/versions\/\d+$/, (route) =>
      changed<{ version: { graph: { nodes: { id: string; type: string }[]; edges: Row[] }; positions: Record<string, { x: number; y: number }> } }>(route, (body) => {
        body.version.graph.nodes.find((node) => node.id === 'start')!.type = type
        graph?.(body.version.graph as unknown as { nodes: Row[]; edges: Row[] })

        if (positions !== undefined) {
          body.version.positions = positions
        }
      }),
    )
  }

  await page.route(SKETCH_READ, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: Row }>(route, (body) => {
      body.trigger = { kind: null, schedules: [], hooks: noHooks, asleep: [], queue: null, ...trigger }
      body.flow.active_version = active === null ? null : { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: active }
    }),
  )
  await page.goto(`/plexus/flows/sketch/versions/${number}`)
  await expect(page.locator('.vue-flow__node-card, ol > li').first()).toBeVisible()
  await page.waitForLoadState('networkidle')

  return sent
}

/** Whether two boxes share an area (touching is not): read from the page, so zoom and panning count as they are shown. */
function overlaps(a: Box, b: Box): boolean {
  return a.x < b.x + b.width - 0.5 && b.x < a.x + a.width - 0.5 && a.y < b.y + b.height - 0.5 && b.y < a.y + a.height - 0.5
}

/**
 * Whether the line covers a card's box, or any point of a connection's path, as shown. A path is walked point by point:
 * a connection back runs round three sides of a space, and its box would take in the line it goes round.
 */
async function covers(page: Page): Promise<string[]> {
  const line = (await page.locator(STARTED_LINE).boundingBox())!
  const found: string[] = []

  for (const card of await page.locator('.vue-flow__node-card').all()) {
    if (overlaps(line, (await card.boundingBox())!)) {
      found.push(`card ${await card.getAttribute('data-id')}`)
    }
  }

  for (const [i, path] of (await page.locator('.vue-flow__edge-path').all()).entries()) {
    const points = await path.evaluate((element) => {
      const drawn = element as SVGPathElement
      const matrix = drawn.getScreenCTM()!
      const length = drawn.getTotalLength()
      const walked: { x: number; y: number }[] = []

      for (let at = 0; at <= length; at += 2) {
        const point = drawn.getPointAtLength(at).matrixTransform(matrix)
        walked.push({ x: point.x, y: point.y })
      }

      return walked
    })

    if (points.some((point) => overlaps(line, { x: point.x - 0.5, y: point.y - 0.5, width: 1, height: 1 }))) {
      found.push(`connection ${i}`)
    }
  }

  return found
}

const scheduled = { kind: 'trigger.schedule', schedules: [monday, monthEnd] }
const hooked = { kind: 'trigger.webhook', hooks: { address: 'https://example.test/hooks/sketch', off: null, tokens } }

test('a schedule trigger: its first time, its zone, the others counted, and the way to the flow\'s page, covering no card and no connection', async ({ page }) => {
  // One who may not set reads "See the flow's page"; the demo's reader, who may set, reads "Set on the flow's page": schedules-writing.spec.ts.
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await canvas(page, 'trigger.schedule', scheduled)

  const line = page.locator(STARTED_LINE)
  await expect(line).toBeVisible()
  await expect(line.getByText('Every Monday at 08:00', { exact: true })).toHaveCSS('font-weight', '600')
  await expect(line).toContainText('Every Monday at 08:00, Europe/Vilnius, on')
  await expect(line).toContainText('and 1 more time, off.')
  await expect(line.getByText(SEE)).toHaveAttribute('href', '/plexus/flows/sketch/versions')
  await expect(line.getByText(SEE)).toHaveAttribute('tabindex', '-1')
  expect(await covers(page)).toEqual([])

  // At every zoom the canvas can be put at: the place is reckoned in the drawing's own units.
  await page.getByRole('button', { name: 'Fit to view' }).click()
  expect(await covers(page)).toEqual([])
  await page.getByRole('button', { name: 'Zoom out' }).click()
  await page.getByRole('button', { name: 'Zoom out' }).click()
  expect(await covers(page)).toEqual([])
  await page.getByRole('button', { name: /zoom to 100%/ }).click()
  expect(await covers(page)).toEqual([])

  await scan(page)
})

test('the line stands where it covers nothing on the first version too, with a card above and connections near, and the same line stands beside every version of the flow', async ({ page }) => {
  await canvas(page, 'trigger.schedule', scheduled, 1)

  await test.step('the line stands where it covers nothing on the first version too, with a card above and connections near', async () => {
    await expect(page.locator(STARTED_LINE)).toBeVisible()
    expect(await covers(page)).toEqual([])
  })

  await test.step('the same line stands beside every version of the flow', async () => {
    const first = await page.locator(STARTED_LINE).innerText()
    await page.unrouteAll({ behavior: 'ignoreErrors' })

    await canvas(page, 'trigger.schedule', scheduled, 2)
    expect(await page.locator(STARTED_LINE).innerText()).toBe(first)
  })
})

test('the way to the flow\'s page leads to the Versions page', async ({ page }) => {
  // The viewer's words, as above.
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await canvas(page, 'trigger.schedule', scheduled)
  // The page it leads to reads the real answers: what the canvas was changed by is let go of before the way is taken.
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await page.locator(STARTED_LINE).getByText(SEE).click()

  await expect(page).toHaveURL(/\/plexus\/flows\/sketch\/versions$/)
  await expect(page.getByRole('region', { name: /^How this flow is started/ })).toBeVisible()
})

test('a schedule trigger of a flow with no time says so, in the warning words', async ({ page }) => {
  await canvas(page, 'trigger.schedule', { kind: 'trigger.schedule', schedules: [] })

  const line = page.locator(STARTED_LINE)
  await expect(line).toContainText('No time is set, so nothing starts this flow by itself.')
  await expect(line.locator('.text-warn-ink').first()).toBeVisible()
  expect(await covers(page)).toEqual([])
})

test('a time that has no words is shown as the expression itself', async ({ page }) => {
  await canvas(page, 'trigger.schedule', { kind: 'trigger.schedule', schedules: [odd] })

  await expect(page.locator(STARTED_LINE).locator('code', { hasText: '0 9-17 * * *' })).toBeVisible()
  await expect(page.locator(STARTED_LINE)).toContainText('0 9-17 * * *, America/New_York, on')
})

test('a webhook trigger: how many tokens, when the latest was used, and that no address answers', async ({ page }) => {
  await canvas(page, 'trigger.webhook', hooked)

  await expect(page.locator(STARTED_LINE)).toContainText('2 tokens, last used 7 Dec 2026, 08:40 UTC')
  await expect(page.locator(STARTED_LINE)).not.toContainText('No address answers')
  await expect(page.locator(STARTED_LINE).locator('.text-warn-ink')).toHaveCount(0)
  expect(await covers(page)).toEqual([])
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await canvas(page, 'trigger.webhook', { kind: 'trigger.webhook', hooks: { address: null, off: 'No address answers on this host: its configuration names no path for hooks.', tokens } })
  await expect(page.locator(STARTED_LINE)).toContainText('2 tokens, last used 7 Dec 2026, 08:40 UTC')
  await expect(page.locator(STARTED_LINE).getByText('No address.', { exact: true })).toHaveAttribute('title', 'No address answers on this host.')
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await canvas(page, 'trigger.webhook', { kind: 'trigger.webhook', hooks: { address: 'https://example.test/hooks/sketch', off: null, tokens: [tokens[1]!] } })
  await expect(page.locator(STARTED_LINE)).toContainText('1 token, never used yet')
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await canvas(page, 'trigger.webhook', { kind: 'trigger.webhook', hooks: { address: 'https://example.test/hooks/sketch', off: null, tokens: [] } })
  await expect(page.locator(STARTED_LINE)).toContainText('No token is made, so nothing starts this flow by itself.')
  await expect(page.locator(STARTED_LINE).locator('.text-warn-ink').first()).toBeVisible()
})

test('a flow started by another kind says the trigger is asleep', async ({ page }) => {
  await canvas(page, 'trigger.schedule', { kind: 'trigger.chat', schedules: [monday] })

  await expect(page.locator(STARTED_LINE)).toContainText('Every Monday at 08:00, Europe/Vilnius, on')
  await expect(page.locator(STARTED_LINE).getByText('Asleep.', { exact: true })).toHaveAttribute('title', 'Asleep: the active version does not start at a schedule trigger.')
  await expect(page.locator(STARTED_LINE).locator('.text-warn-ink').first()).toBeVisible()
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await canvas(page, 'trigger.webhook', { kind: 'trigger.schedule', hooks: { address: 'https://example.test/hooks/sketch', off: null, tokens } })
  await expect(page.locator(STARTED_LINE).getByText('Asleep.', { exact: true })).toHaveAttribute('title', 'Asleep: the active version does not start at a webhook trigger.')
})

test('a flow with no active version says so, not that the active version starts elsewhere: in the drawing, the panel and the list', async ({ page }) => {
  await canvas(page, 'trigger.schedule', { kind: null, schedules: [monday] }, 2, undefined, null)

  await expect(page.locator(STARTED_LINE).getByText('Asleep.', { exact: true })).toHaveAttribute('title', 'Asleep: the flow has no active version.')
  await expect(page.locator(STARTED_LINE)).not.toContainText('does not start at')
  await page.locator('.vue-flow__node-card[data-id="start"]').click({ position: { x: 20, y: 14 } })
  await expect(page.getByRole('complementary').getByRole('group', { name: 'How the flow is started' })).toContainText('Asleep: the flow has no active version.')
  await page.getByRole('button', { name: 'Show as a list' }).click()
  const entry = page.locator('ol > li').filter({ has: page.getByRole('button', { name: /^start/ }) })
  await expect(entry).toContainText('Asleep: the flow has no active version.')
  await expect(entry).not.toContainText('does not start at')
})

/** Whether the drawing's box holds its words whole: none cut, none outside, nothing grown past its box. */
async function holdsWhole(page: Page, word: string): Promise<void> {
  const line = page.locator(STARTED_LINE)
  const said = line.getByText(word, { exact: true })

  await expect(said).toBeVisible()
  expect(await said.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)

  const inside = await said.evaluate((element, started) => {
    const box = element.closest(started)!.firstElementChild!.getBoundingClientRect()
    const own = element.getBoundingClientRect()
    const link = element.parentElement!.querySelector('a')!.getBoundingClientRect()
    const grown = element.closest(started)!.firstElementChild!

    return {
      word: own.left >= box.left - 0.5 && own.right <= box.right + 0.5 && own.bottom <= box.bottom + 0.5,
      link: link.left >= own.right - 0.5 && link.right <= box.right + 0.5 && link.bottom <= box.bottom + 0.5,
      box: grown.scrollHeight - grown.clientHeight <= 0 && grown.scrollWidth - grown.clientWidth <= 0,
    }
  }, STARTED_LINE)

  expect(inside).toEqual({ word: true, link: true, box: true })
  expect(await covers(page)).toEqual([])
}

test('a warning in the drawing is told by a word that is always whole, before anything that may be cut', async ({ page }) => {
  await canvas(page, 'trigger.schedule', { kind: 'trigger.chat', schedules: [monday, monthEnd] })
  await holdsWhole(page, 'Asleep.')
  await expect(page.locator(STARTED_LINE).getByText('Asleep.', { exact: true })).toHaveAttribute('title', /Asleep: the active version does not start at a schedule trigger\./)
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await canvas(page, 'trigger.webhook', { kind: 'trigger.webhook', hooks: { address: null, off: 'No address answers on this host: its configuration names no path for hooks.', tokens } })
  await holdsWhole(page, 'No address.')
  await expect(page.locator(STARTED_LINE).getByText('No address.', { exact: true })).toHaveAttribute('title', 'No address answers on this host.')
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await canvas(page, 'trigger.webhook', { kind: 'trigger.chat', hooks: { address: null, off: 'x', tokens } })
  await holdsWhole(page, 'Asleep.')
})

test('a host whose queue would play the run where nobody waits: the drawing says Not run here., the panel and the list the sentence', async ({ page }) => {
  const queue = 'The times cannot run on this host: its queue would play a run inside the scheduler.'
  await canvas(page, 'trigger.schedule', { kind: 'trigger.schedule', schedules: [monday, monthEnd], queue })

  await holdsWhole(page, 'Not run here.')
  await expect(page.locator(STARTED_LINE).getByText('Not run here.', { exact: true })).toHaveAttribute('title', new RegExp(`${queue.replace(/\./g, '\\.')}$`))
  await page.locator('.vue-flow__node-card[data-id="start"]').click({ position: { x: 20, y: 14 } })
  await expect(page.getByRole('complementary').getByRole('group', { name: 'How the flow is started' })).toContainText(queue)
  await page.getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.locator('ol > li').filter({ has: page.getByRole('button', { name: /^start/ }) })).toContainText(queue)
})

test('the drawing\'s second line holds the warning word whole, then the start of the rest, then the link', async ({ page }) => {
  // The viewer's words, as above.
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await canvas(page, 'trigger.schedule', { kind: 'trigger.chat', schedules: [monday, monthEnd] })
  await holdsWhole(page, 'Asleep.')

  const rest = page.locator(STARTED_LINE).locator('span.truncate')
  await expect(rest).toBeVisible()
  await expect(rest).toHaveText('and 1 more time, off.')
  const word = (await page.locator(STARTED_LINE).getByText('Asleep.', { exact: true }).boundingBox())!
  const cut = (await rest.boundingBox())!
  const link = (await page.locator(STARTED_LINE).getByText(SEE).boundingBox())!
  expect(cut.x).toBeGreaterThanOrEqual(word.x + word.width - 0.5)
  expect(link.x).toBeGreaterThanOrEqual(cut.x + cut.width - 0.5)
})

test('with a card close above the trigger the line stands under it, and covers nothing there either', async ({ page }) => {
  // The cards are arranged so that `check` ends 50 px over `start`, which leaves no room for the line above it.
  await canvas(page, 'trigger.schedule', scheduled, 2, { start: { x: 0, y: 300 }, check: { x: 0, y: 146 }, shout: { x: 400, y: 100 }, reply: { x: 400, y: 300 } })

  const line = (await page.locator(STARTED_LINE).boundingBox())!
  const start = (await page.locator('.vue-flow__node-card[data-id="start"]').boundingBox())!
  expect(line.y).toBeGreaterThanOrEqual(start.y + start.height - 0.5)
  expect(await covers(page)).toEqual([])
})

test('a card with no connection close above the trigger keeps the line off it: the line stands under the trigger', async ({ page }) => {
  // `loose` joins nothing and ends 50 px over `start`, so no connection's box keeps the line from the place above it: only the card does.
  await canvas(
    page,
    'trigger.schedule',
    scheduled,
    2,
    { start: { x: 0, y: 300 }, check: { x: 400, y: 300 }, shout: { x: 800, y: 200 }, reply: { x: 800, y: 400 }, loose: { x: 0, y: 170 } },
    2,
    (graph) => {
      graph.nodes.push({ ...graph.nodes.find((node) => node.id === 'reply')!, id: 'loose' })
    },
  )

  await expect(page.locator('.vue-flow__node-card[data-id="loose"]')).toBeVisible()
  const line = (await page.locator(STARTED_LINE).boundingBox())!
  const start = (await page.locator('.vue-flow__node-card[data-id="start"]').boundingBox())!
  const loose = (await page.locator('.vue-flow__node-card[data-id="loose"]').boundingBox())!
  expect(loose.y + loose.height).toBeLessThanOrEqual(start.y)
  expect(line.y).toBeGreaterThanOrEqual(start.y + start.height - 0.5)
  expect(await covers(page)).toEqual([])
})

test('the small map of the whole draws a shape for each card and none for the line, and a click on the line chooses nothing: the panel stays with the node it had', async ({ page }) => {
  await canvas(page, 'trigger.schedule', scheduled)

  await test.step('the small map of the whole draws a shape for each card and none for the line', async () => {
    await expect(page.locator(STARTED_LINE)).toBeVisible()
    await expect(page.locator('.vue-flow__minimap')).toBeVisible()
    const cards = await page.locator('.vue-flow__node-card').count()
    expect(cards).toBe(4)
    await expect(page.locator('.vue-flow__minimap-node:visible')).toHaveCount(cards)
  })

  await test.step('a click on the line chooses nothing: the panel stays with the node it had', async () => {
    const panel = page.getByRole('complementary')
    await expect(panel.getByRole('heading', { name: 'start', exact: true })).toBeVisible()
    await page.locator(STARTED_LINE).getByText('Every Monday at 08:00', { exact: true }).click()

    await expect(panel.getByRole('heading', { name: 'start', exact: true })).toBeVisible()
    // A click on a card still chooses it.
    await page.locator('.vue-flow__node-card[data-id="check"]').click({ position: { x: 20, y: 14 } })
    await expect(panel.getByRole('heading', { name: 'check', exact: true })).toBeVisible()
  })
})

test('the canvas opens fitted when its cards fit, though they and the line together would not', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 })
  await canvas(page, 'trigger.schedule', scheduled)
  const view = (await page.locator('.plexus-graph').boundingBox())!
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  // The cards are as tall as a fit leaves room for (with its padding), and the line above the trigger makes the whole 64 px taller.
  const width = 760
  const height = Math.floor(view.height / 1.1) - 2
  expect(view.width / 1.1).toBeGreaterThan(width)
  await canvas(page, 'trigger.schedule', scheduled, 2, {
    start: { x: 0, y: 100 },
    check: { x: 260, y: 100 },
    reply: { x: width - 240, y: 100 },
    shout: { x: 260, y: 100 + height - 80 },
  })

  // Fitted, the cards stand in the middle; opened at 100% from the start, the start would stand 48 px from the left.
  const at = (await page.locator('.vue-flow__node-card[data-id="start"]').boundingBox())!
  expect(at.x - view.x).toBeGreaterThan(100)
})

test('a connection that runs back past the trigger keeps the line off its path', async ({ page }) => {
  // `start` leads to `check`, which is up and to the left of it: a connection back, which leaves `start` to the right, runs under the cards and comes into `check` from the left.
  await canvas(page, 'trigger.schedule', scheduled, 2, { start: { x: 0, y: 300 }, check: { x: -400, y: 100 }, shout: { x: 400, y: 100 }, reply: { x: 400, y: 300 } })

  await expect(page.locator(STARTED_LINE)).toBeVisible()
  expect(await covers(page)).toEqual([])
})

test('with nothing near the trigger the line stands above it', async ({ page }) => {
  await canvas(page, 'trigger.schedule', scheduled, 2, { start: { x: 0, y: 300 }, check: { x: 400, y: 300 }, shout: { x: 800, y: 200 }, reply: { x: 800, y: 400 } })

  const line = (await page.locator(STARTED_LINE).boundingBox())!
  const start = (await page.locator('.vue-flow__node-card[data-id="start"]').boundingBox())!
  expect(line.y + line.height).toBeLessThanOrEqual(start.y + 0.5)
  expect(Math.abs(line.x - start.x)).toBeLessThanOrEqual(1.5)
  expect(await covers(page)).toEqual([])
})

test('a flow whose answer cannot be read draws no line, and the canvas is drawn as it was', async ({ page }) => {
  await page.route(/\/plexus\/api\/versions\/\d+\/layout$/, (route) => route.fulfill({ json: { positions: {} } }))
  await page.route(/\/plexus\/api\/versions\/\d+$/, (route) =>
    changed<{ version: { graph: { nodes: { id: string; type: string }[] } } }>(route, (body) => {
      body.version.graph.nodes.find((node) => node.id === 'start')!.type = 'trigger.schedule'
    }),
  )
  await page.route(SKETCH_READ, (route) => route.fulfill({ status: 500, json: { message: 'no' } }))
  await page.goto('/plexus/flows/sketch/versions/2')

  await expect(page.locator('.vue-flow__node-card')).toHaveCount(4)
  await page.waitForLoadState('networkidle')
  await expect(page.locator(STARTED_LINE)).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'How the flow is started' })).toHaveCount(0)
})

test('the trigger\'s panel says it, with a link a keyboard reaches', async ({ page }) => {
  // The viewer's words, as above.
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await canvas(page, 'trigger.schedule', scheduled)

  const panel = page.getByRole('complementary')
  const block = panel.getByRole('group', { name: 'How the flow is started' })
  await expect(panel.getByRole('heading', { name: 'How the flow is started' })).toBeVisible()
  await expect(block).toContainText('Every Monday at 08:00, Europe/Vilnius, on and 1 more time, off.')
  const link = panel.getByRole('link', { name: SEE })
  await expect(link).toHaveAttribute('href', '/plexus/flows/sketch/versions')

  await panel.getByRole('heading', { name: 'start', exact: true }).focus()

  for (let i = 0; i < 12 && !(await link.evaluate((element) => element === document.activeElement)); i++) {
    await page.keyboard.press('Tab')
  }

  await expect(link).toBeFocused()
  await scan(page)
})

test('the list of nodes says it under the trigger\'s entry', async ({ page }) => {
  // The viewer's words, as above.
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Viewer': '1' })
  await canvas(page, 'trigger.schedule', scheduled)
  await page.getByRole('button', { name: 'Show as a list' }).click()

  const entry = page.locator('ol > li').filter({ has: page.getByRole('button', { name: /^start/ }) })
  await expect(entry).toContainText('Every Monday at 08:00, Europe/Vilnius, on and 1 more time, off.')
  await expect(entry.getByRole('link', { name: SEE })).toHaveAttribute('href', '/plexus/flows/sketch/versions')
  await expect(page.locator('ol > li').filter({ has: page.getByRole('button', { name: /^reply Output/ }) })).not.toContainText('How the flow is started')
  await expect(page.locator(STARTED_LINE)).toHaveCount(0)
  await scan(page)
})

test('a chat trigger, the demo as it is: no line, and nothing under "How the flow is started"', async ({ page }) => {
  await page.route(/\/plexus\/api\/versions\/\d+\/layout$/, (route) => route.fulfill({ json: { positions: {} } }))
  await page.goto('/plexus/flows/sketch/versions/2')
  await expect(page.locator('.vue-flow__node-card')).not.toHaveCount(0)

  await expect(page.locator(STARTED_LINE)).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'How the flow is started' })).toHaveCount(0)
  await page.getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.getByText('How the flow is started')).toHaveCount(0)
  await expect(page.getByText(SEE)).toHaveCount(0)
})

test('a card with a schedule trigger that is dropped: the line stands beside it again, and the layout saved holds none of it', async ({ page }) => {
  const sent = await canvas(page, 'trigger.schedule', scheduled)
  const card = page.locator('.vue-flow__node-card[data-id="start"]')
  const head = (await card.boundingBox())!
  const from = { x: head.x + 20, y: head.y + 14 }

  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + 60, from.y + 90, { steps: 8 })
  await page.mouse.up()

  await expect.poll(() => sent.length).toBeGreaterThan(0)
  const moved = (await card.boundingBox())!
  expect(moved.y).toBeGreaterThan(head.y + 40)
  const line = (await page.locator(STARTED_LINE).boundingBox())!
  expect(Math.abs(line.x - moved.x)).toBeLessThanOrEqual(1.5)
  expect(line.y + line.height <= moved.y + 0.5 || line.y >= moved.y + moved.height - 0.5).toBe(true)
  expect(await covers(page)).toEqual([])

  for (const body of sent) {
    expect(Object.keys((body as { positions: Row }).positions).filter((key) => key.startsWith('started'))).toEqual([])
    expect(JSON.stringify(body)).not.toContain('started:')
  }
})

test('the canvas with the line, under axe, and the list at 375 px, does not scroll sideways', async ({ page }) => {
  await canvas(page, 'trigger.schedule', scheduled)
  await expect(page.locator(STARTED_LINE)).toBeVisible()
  await scan(page)
  await page.unrouteAll({ behavior: 'ignoreErrors' })

  await page.setViewportSize({ width: 375, height: 812 })
  await canvas(page, 'trigger.webhook', { kind: 'trigger.webhook', hooks: { address: null, off: 'No address answers on this host.', tokens } })
  await expect(page.locator('ol > li').filter({ has: page.getByRole('button', { name: /^start/ }) })).toContainText('2 tokens, last used 7 Dec 2026, 08:40 UTC No address answers on this host.')
  expect(await sideways(page)).toBeLessThanOrEqual(0)
  await scan(page)
})

// The box on the Versions page is read again with the list after an activation, so it never says what the activation changed
// wrongly. The demo's `sketch` is used (two drafts that call no model, so either may be activated, and no other test activates one); the activation itself is
// answered here, so nothing is written, and the flow's answer is the one of before the press until the press has been answered.

async function activatedWithAnswer(page: Page, before: Row, after: Row, activeBefore: number, activeAfter: number, refuse = false): Promise<void> {
  let pressed = false

  await page.route('**/plexus/api/versions/*/activate', (route) => {
    pressed = true

    if (refuse) {
      return route.fulfill({ status: 409, json: { message: 'Another version was activated first.', notes: [] } })
    }

    return route.fulfill({
      status: 200,
      json: { version: { id: 0, number: 2, state: 'active' }, flow: { slug: 'sketch', name: 'Sketch', active_version: { id: 0, number: 2 } }, retired: null, notes: [] },
    })
  })
  await page.route(SKETCH_READ, (route) =>
    changed<{ flow: { active_version: Row }; trigger: Row }>(route, (body) => {
      body.trigger = { kind: null, schedules: [], hooks: noHooks, asleep: [], queue: null, ...(pressed ? after : before) }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: pressed ? activeAfter : activeBefore }
    }),
  )
  await page.goto('/plexus/flows/sketch/versions')
}

async function activateTwo(page: Page): Promise<void> {
  await page.getByRole('button', { name: 'Activate version 2', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Activate version 2?', exact: true })
  await expect(dialog).toBeVisible()
  await dialog.getByRole('button', { name: 'Activate version 2', exact: true }).click()
}

test('after an activation on the Versions page the box says how the flow is started now: a chat version replaced by a schedule one', async ({ page }) => {
  const asleep = ['Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.']
  await activatedWithAnswer(page, { kind: 'trigger.chat', schedules: [monday], asleep }, { kind: 'trigger.schedule', schedules: [monday], asleep: [] }, 1, 2)

  await expect(regionNamed(page, 'How this flow is started: by a chat').getByText(asleep[0]!)).toBeVisible()
  await expect(page.getByText(/Next:/)).toHaveCount(0)
  await activateTwo(page)

  const region = regionNamed(page, 'How this flow is started: by a schedule')
  await expect(region).toBeVisible()
  await expect(region.getByText(asleep[0]!)).toHaveCount(0)
  await expect(region.getByText('Next: 14 Dec 2026, 08:00.')).toBeVisible()
  await expect(regionNamed(page, 'How this flow is started: by a chat')).toHaveCount(0)
})

test('after an activation on the Versions page no "Next:" stays for a time that no longer runs: a schedule version replaced by a chat one', async ({ page }) => {
  const asleep = ['Version 2 of this flow does not start at a schedule trigger, so this time starts nothing.']
  await activatedWithAnswer(page, { kind: 'trigger.schedule', schedules: [monday] }, { kind: 'trigger.chat', schedules: [monday], asleep }, 1, 2)

  await expect(regionNamed(page, 'How this flow is started: by a schedule').getByText('Next: 14 Dec 2026, 08:00.')).toBeVisible()
  await activateTwo(page)

  const region = regionNamed(page, 'How this flow is started: by a chat')
  await expect(region.getByText(asleep[0]!)).toBeVisible()
  await expect(page.getByText(/Next:/)).toHaveCount(0)
})

test('after an activation that is refused on the Versions page the box is read again with the list', async ({ page }) => {
  const asleep = ['Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.']
  await activatedWithAnswer(page, { kind: 'trigger.chat', schedules: [monday], asleep }, { kind: 'trigger.schedule', schedules: [monday], asleep: [] }, 1, 2, true)

  await expect(page.getByText('How this flow is started: by a chat')).toBeVisible()
  await activateTwo(page)

  await expect(page.getByRole('dialog', { name: 'Activate version 2?', exact: true }).getByRole('alert')).toHaveText('Another version was activated first.')
  await expect(page.getByText('How this flow is started: by a schedule')).toBeVisible()
  await expect(page.getByText('How this flow is started: by a chat')).toHaveCount(0)
})
