import { expect, test, type Locator, type Page, type Request } from '@playwright/test'
import { STARTED_LINE } from './canvas'
import { VIEWER } from './demo'
import { applied, changed, DECIDE_READ, type Row, recordsDialogs, scan, sideways, SKETCH_READ, timesOf } from './page'
import { STALE_BOX, STALE_FORM, STAMP } from './scheduler'
import { DISCARD, servedAs } from './kept'

// The form of a time, on the flow's page: "Add a time" and each entry's "Edit" in the box that says how the flow is started,
// and the dialog behind them. A save changes a flow's settings, so no request of this file reaches the demo's PUT: every
// PUT …/schedules is answered with a made answer and its body kept (the demo's `decide` keeps its settings). What the demo
// has no row for (an active version, a schedule, a stamp, the ability) is the real answer changed, never the HTML. The check
// of a typed time, POST schedules/check, is the real route: it writes nothing.

type Stored = { name: string; cron: string; timezone: string; input: Row; on: boolean }

const SCHEDULES = /\/plexus\/api\/flows\/decide\/schedules$/
const CHECK = /\/plexus\/api\/schedules\/check$/

const MONDAY: Stored = { name: 'monday-morning', cron: '0 8 * * 1', timezone: 'Europe/Vilnius', input: { text: "Summarise last week's conversations." }, on: true }
const MONTH_END: Stored = { name: 'month-end', cron: '0 7 1 * *', timezone: 'Europe/Vilnius', input: {}, on: false }
const ODD: Stored = { name: 'odd', cron: '0 9-17 * * *', timezone: 'America/New_York', input: {}, on: true }
const STORED = [MONDAY, MONTH_END, ODD]

const SERVED = (entry: Stored): Row => ({
  ...entry, words: null, last: null, next: entry.on ? '2026-12-14T08:00:00+02:00' : null, fault: null,
})

/** What the flow's answer is made to say now: the test changes it between reads. */
interface Say {
  stamp: string
  reads: number
  /** The times the answer holds now: a save made to change them says what they become. */
  list: Stored[]
}

/** The flow's page, its answer about `decide` made one with an active version 4 started at a schedule, and the three times. */
async function opened(page: Page, options: { viewer?: boolean; run?: boolean; list?: Stored[]; takes?: Row; runsNow?: number; misfit?: Record<string, Row> } = {}): Promise<Say> {
  const now: Say = { stamp: STAMP, reads: 0, list: options.list ?? STORED }

  if (options.viewer === true) {
    await page.setExtraHTTPHeaders(VIEWER)
  }

  await page.route(DECIDE_READ, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: Row; can: { run: boolean; trigger: boolean } }>(route, (body) => {
      now.reads += 1
      body.trigger = {
        kind: 'trigger.schedule',
        schedules: now.list.map((entry) => ({ ...SERVED(entry), misfit: options.misfit?.[entry.name] ?? {} })),
        takes: options.takes ?? null,
        runs_now: options.runsNow ?? 4,
        hooks: { address: null, off: 'No address answers on this host.', tokens: [] },
        asleep: [],
        queue: null,
        stamp: now.stamp,
      }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 4 }

      if (options.viewer !== true) {
        body.can = { run: options.run === true, trigger: true }
      }
    }),
  )
  await page.goto('/plexus/flows/decide/versions')

  return now
}

interface Answer {
  status: number
  body: unknown
  /** The stamp the flow's answer carries after this one. */
  stamp?: string
  /** Kept back until this settles: the test lets the answer go, not a timer. */
  held?: Promise<void>
  /** The times the flow's answer holds after this one. */
  list?: Stored[]
}

const SAVED: Answer = { status: 200, body: { saved: true, stamp: 'b'.repeat(64) }, stamp: 'b'.repeat(64) }

/** Every PUT of the times, as it is sent; answered by the next of `answers` (the last stands), no request reaching the demo. */
function saved(page: Page, now: Say, ...answers: Answer[]): Request[] {
  const sent: Request[] = []
  const queue = answers.length === 0 ? [SAVED] : answers

  void page.route(SCHEDULES, async (route) => {
    if (route.request().method() !== 'PUT') {
      return route.fallback()
    }

    sent.push(route.request())
    const answer = queue.length > 1 ? queue.shift()! : queue[0]!

    if (answer.stamp !== undefined) {
      now.stamp = answer.stamp
    }

    if (answer.list !== undefined) {
      now.list = answer.list
    }

    if (answer.held !== undefined) {
      await answer.held
    }

    return route.fulfill({ status: answer.status, json: answer.body })
  })

  return sent
}

/**
 * Runs the page's clock 700 ms (more than twice the form's pause before it asks, which a test that installed the clock
 * before its navigation has run, not waited for), between two requests of the page awaited to their answers: a check the
 * form would send after its pause has been sent, and routed, by the time the second is back.
 */
async function pastTheCheck(page: Page): Promise<void> {
  await applied(page)
  await page.clock.runFor(700)
  await applied(page)
}

/** How many times the check of a typed time was asked. */
function checks(page: Page): { count: () => number } {
  let n = 0

  void page.route(CHECK, (route) => {
    n += 1

    return route.continue()
  })

  return { count: () => n }
}

// A read of the flow still in flight when a test ends is let go, as the other specs that run a clock do.
test.afterEach(async ({ page }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
})

const scheduleBoxOf = (page: Page) => page.getByRole('region', { name: 'How this flow is started: by a schedule' })
const timeDialogOf = (page: Page) => page.getByRole('dialog', { name: 'A time of decide' })
const nameOf = (dialog: Locator) => dialog.getByRole('textbox', { name: 'Name', exact: true })
const repeatsOf = (dialog: Locator) => dialog.getByRole('combobox', { name: 'Repeats' })
const atOf = (dialog: Locator) => dialog.getByLabel('At', { exact: true })
const zoneOf = (dialog: Locator) => dialog.getByRole('combobox', { name: 'By the clock of' })
const cronOf = (dialog: Locator) => dialog.getByRole('textbox', { name: 'Cron expression' })
const inputOf = (dialog: Locator) => dialog.getByRole('textbox', { name: 'What the run is given' })
const daysOf = (dialog: Locator) => dialog.getByRole('group', { name: 'On' })
const switchOf = (dialog: Locator) => dialog.getByRole('checkbox', { name: 'This time is on' })
const saveTimeOf = (dialog: Locator) => dialog.getByRole('button', { name: 'Save the time' })
const addTimeOf = (page: Page) => scheduleBoxOf(page).getByRole('button', { name: 'Add a time', exact: true })
const editOf = (page: Page, name: string) => scheduleBoxOf(page).getByRole('button', { name: `Edit the time ${name}` })

/** The dialog of a new time, opened by the box's button. */
async function adding(page: Page): Promise<Locator> {
  await addTimeOf(page).click()
  const dialog = timeDialogOf(page)
  await expect(dialog).toBeVisible()

  return dialog
}

/** The dialog of a time that is stored, opened by its Edit. */
async function editing(page: Page, name: string): Promise<Locator> {
  await editOf(page, name).click()
  const dialog = timeDialogOf(page)
  await expect(dialog).toBeVisible()
  await expect(nameOf(dialog)).toHaveValue(name)

  return dialog
}

test('Add a time: the form opens on its name, says what is typed in words and its next three times, and saves the whole list with the stamp', async ({ page }) => {
  const now = await opened(page)
  const sent = saved(page, now)

  await expect(addTimeOf(page)).toBeVisible()
  const dialog = await adding(page)

  await expect(dialog.getByRole('heading', { name: 'A time of decide' })).toBeVisible()
  await expect(nameOf(dialog)).toBeFocused()
  await expect(repeatsOf(dialog)).toHaveValue('day')
  await expect(atOf(dialog)).toHaveValue('08:00')
  // The browser of the suite is in UTC, which PHP names too.
  await expect(zoneOf(dialog)).toHaveValue('UTC')
  await expect(switchOf(dialog)).toBeChecked()

  await nameOf(dialog).fill('weekly')
  await repeatsOf(dialog).selectOption({ label: 'Every week' })
  await expect(daysOf(dialog).getByRole('checkbox', { name: 'Mon' })).toBeChecked()
  await atOf(dialog).fill('08:00')
  await zoneOf(dialog).selectOption('Europe/Vilnius')

  const status = timesOf(dialog)
  await expect(status).toContainText('Every Monday at 08:00.')
  await expect(status).toContainText('Kept as')
  await expect(status).toContainText('0 8 * * 1')
  // Three times that cross a year are each said with their year; cron.test.ts holds both sentences whole.
  await expect(status).toContainText(/Its next three: .+ and .+ \d{4},(?: each at)? 08:00\./)

  await inputOf(dialog).fill('Summarise this week.')
  const readsBefore = now.reads
  await saveTimeOf(dialog).click()

  await expect(dialog).toBeHidden()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({
    schedules: [...STORED, { name: 'weekly', cron: '0 8 * * 1', timezone: 'Europe/Vilnius', input: { text: 'Summarise this week.' }, on: true }],
    stamp: STAMP,
  })
  // The flow is read again after the save, and the page says what was saved.
  await expect.poll(() => now.reads).toBe(readsBefore + 1)
  await expect(page.getByText('weekly is saved.')).toBeVisible()
  await expect(addTimeOf(page)).toBeFocused()
})

test('Edit: a time opens as its pickers say it, one the pickers cannot say opens as its expression, and saved untouched it is kept as it was', async ({ page }) => {
  const now = await opened(page)
  const sent = saved(page, now)

  let dialog = await editing(page, 'monday-morning')
  await expect(repeatsOf(dialog)).toHaveValue('week')
  await expect(daysOf(dialog).getByRole('checkbox', { name: 'Mon' })).toBeChecked()

  for (const other of ['Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']) {
    await expect(daysOf(dialog).getByRole('checkbox', { name: other })).not.toBeChecked()
  }

  await expect(atOf(dialog)).toHaveValue('08:00')
  await expect(zoneOf(dialog)).toHaveValue('Europe/Vilnius')
  await expect(inputOf(dialog)).toHaveValue("Summarise last week's conversations.")
  await expect(timesOf(dialog)).toContainText('Every Monday at 08:00.')

  // Saved untouched: the list is the stored one, byte for byte.
  await saveTimeOf(dialog).click()
  await expect(dialog).toBeHidden()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ schedules: STORED, stamp: STAMP })
  expect(sent[0]!.postData()).toBe(JSON.stringify({ schedules: STORED, stamp: STAMP }))
  // The page says so once it has read the flow again: an edit opened before that would carry the stamp of before the save.
  await expect(page.getByText('monday-morning is saved.')).toBeVisible()

  // Its time moved: the entry changes in its place, and no other.
  dialog = await editing(page, 'monday-morning')
  await atOf(dialog).fill('09:30')
  await saveTimeOf(dialog).click()
  await expect(dialog).toBeHidden()
  expect(sent).toHaveLength(2)
  expect(sent[1]!.postDataJSON()).toEqual({ schedules: [{ ...MONDAY, cron: '30 9 * * 1' }, MONTH_END, ODD], stamp: now.stamp })

  // An expression the pickers cannot say: typed, kept as, with no words.
  dialog = await editing(page, 'odd')
  await expect(repeatsOf(dialog)).toHaveValue('cron')
  await expect(cronOf(dialog)).toHaveValue('0 9-17 * * *')
  const status = timesOf(dialog)
  await expect(status).toContainText('Kept as')
  await expect(status).toContainText('0 9-17 * * *')
  await expect(status).not.toContainText('Every')
  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()

  dialog = await editing(page, 'month-end')
  await expect(repeatsOf(dialog)).toHaveValue('month')
  await expect(dialog.getByLabel('On day')).toHaveValue('1')
  await expect(atOf(dialog)).toHaveValue('07:00')
  await expect(inputOf(dialog)).toHaveValue('')
  await expect(switchOf(dialog)).not.toBeChecked()
})

test('a typed expression that is wrong says so under its field, and a week with no day says so and sends nothing', async ({ page }) => {
  // The page's clock is the test's: the form asks after 300 ms of pause (CHECK_WAIT), so each window of 700 ms is run on
  // the page's clock, past that, and then a request of the page awaited, so that a check it sent has been counted.
  await page.clock.install()
  const now = await opened(page)
  const sent = saved(page, now)
  const asked = checks(page)
  const dialog = await adding(page)

  await repeatsOf(dialog).selectOption({ label: 'As a cron expression' })
  await cronOf(dialog).fill('0 8 * *')
  await expect(dialog.getByText('cron must be five fields with one space between them, at most 100 characters')).toBeVisible()
  await expect(cronOf(dialog)).toHaveAccessibleDescription(/cron must be five fields with one space between them, at most 100 characters/)
  await expect(cronOf(dialog)).toHaveAttribute('aria-invalid', 'true')

  // Typed right, it is said in words.
  await cronOf(dialog).fill('0 8 * * 1,4')
  await expect(timesOf(dialog)).toContainText('Kept as')
  await expect(dialog.getByText('cron must be five fields')).toHaveCount(0)

  await repeatsOf(dialog).selectOption({ label: 'Every week' })
  await expect(timesOf(dialog)).toContainText('0 8 * * 1,4')
  await daysOf(dialog).getByRole('checkbox', { name: 'Mon' }).uncheck()
  await daysOf(dialog).getByRole('checkbox', { name: 'Thu' }).uncheck()
  await expect(dialog.getByText('Choose at least one day.')).toBeVisible()

  // Nothing is asked of the server for it, however long the dialog waits, and a press of Save sends nothing.
  await pastTheCheck(page)
  const before = asked.count()
  await pastTheCheck(page)
  expect(asked.count()).toBe(before)
  await nameOf(dialog).fill('empty')
  await saveTimeOf(dialog).click()
  await expect(dialog.getByText('Choose at least one day.')).toBeVisible()
  await pastTheCheck(page)
  expect(asked.count()).toBe(before)
  expect(sent).toHaveLength(0)
})

test('a stored input that holds more than a text keeps its other keys, the box names them, and no button offers JSON', async ({ page }) => {
  const kept: Stored = { ...ODD, input: { text: 'Count them.', city: 'Vilnius' } }
  const now = await opened(page, { list: [MONDAY, MONTH_END, kept] })
  const sent = saved(page, now)
  const dialog = await editing(page, 'odd')

  await expect(dialog.getByRole('button', { name: 'Give a JSON object instead' })).toHaveCount(0)
  await expect(inputOf(dialog)).toHaveValue('Count them.')
  await expect(inputOf(dialog)).toHaveAccessibleDescription("Sent as the run's text. The run is also given city, which this box does not show.")

  await inputOf(dialog).fill('Count them all.')
  await saveTimeOf(dialog).click()
  await expect(dialog).toBeHidden()
  expect((sent[0]!.postDataJSON() as { schedules: Stored[] }).schedules[2]).toEqual({ ...kept, input: { text: 'Count them all.', city: 'Vilnius' } })
})

/** What version 5 of the flow takes: the fields of order-note. */
const ORDER_NOTE: Row = {
  version: 5,
  trigger: 'trigger.schedule',
  source: null,
  on: [],
  named: [],
  fields: [{ name: 'order', type: 'integer', required: true }, { name: 'tone', type: 'string', one_of: ['warm', 'plain'] }, { name: 'tags', type: 'string', list: true }],
}

test('a time of a flow whose newest version names fields: its fields, whose list they are, and the stored misfit under its field', async ({ page }) => {
  const now = await opened(page, { takes: ORDER_NOTE, runsNow: 4, misfit: { 'monday-morning': { order: ['order is required'] } } })
  const sent = saved(page, now)
  const dialog = await editing(page, 'monday-morning')

  await expect(dialog.getByText('The fields are those version 5 names, the newest version of the flow. Version 4, the active one, runs this time now.', { exact: true })).toBeVisible()
  const order = dialog.getByRole('textbox', { name: /^order/ })
  await expect(order).toHaveAttribute('aria-invalid', 'true')
  await expect(order).toHaveAccessibleDescription(/order is required/)
  await expect(dialog.getByRole('combobox', { name: /^tone/ })).toHaveValue('')
  await expect(dialog.getByText('The run is also given text, which this form does not show.', { exact: true })).toBeVisible()
  await expect(dialog.getByRole('button', { name: 'Give a JSON object instead' })).toHaveCount(0)
  await scan(page)

  await order.fill('1042')
  await expect(order).not.toHaveAttribute('aria-invalid', 'true')
  await saveTimeOf(dialog).click()
  await expect(dialog).toBeHidden()
  expect((sent[0]!.postDataJSON() as { schedules: Stored[] }).schedules[0]!.input).toEqual({ order: 1042, text: "Summarise last week's conversations." })
})

test('a save whose input the newest version refuses says the sentence under its field', async ({ page }) => {
  const now = await opened(page, { takes: ORDER_NOTE })
  const sent = saved(page, now, { status: 422, body: { message: 'The times have problems.', problems: { 3: { 'input.order': ['order is required'] } } } })
  const dialog = await adding(page)

  await nameOf(dialog).fill('evening')
  await saveTimeOf(dialog).click()
  const order = dialog.getByRole('textbox', { name: /^order/ })
  await expect(order).toHaveAccessibleDescription(/order is required/)
  await expect(order).toBeFocused()
  expect(sent).toHaveLength(1)
})

test('a save that goes through with a warning says it with the save and under its time', async ({ page }) => {
  const warning = "Version 4, which runs now, does not take this: order is required. This time's runs are refused until version 5 is activated."
  const now = await opened(page, { takes: ORDER_NOTE, runsNow: 4 })
  const evening: Stored = { name: 'evening', cron: '0 8 * * *', timezone: 'UTC', input: { order: 7 }, on: true }
  saved(page, now, { ...SAVED, body: { saved: true, stamp: 'b'.repeat(64), warnings: { 3: [warning] } }, list: [...STORED, evening] })
  const dialog = await adding(page)

  await nameOf(dialog).fill('evening')
  await dialog.getByRole('textbox', { name: /^order/ }).fill('7')
  await saveTimeOf(dialog).click()
  await expect(dialog).toBeHidden()
  await expect(page.getByText(`evening is saved. ${warning}`, { exact: true })).toBeVisible()
  await expect(timeEntryOf(page, 'evening')).toContainText(warning)
  await expect(timeEntryOf(page, 'monday-morning')).not.toContainText(warning)
})

// Fails without: the form of a time held to its dialog's width, with the sentences of whose list it is and a misfit.
for (const width of [375, 768, 1280, 1920, 2560]) {
  test(`at ${width} px the form of a time with fields, and with a stored misfit, stands in its dialog`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1040 })
    await opened(page, { takes: ORDER_NOTE, runsNow: 4, misfit: { 'monday-morning': { order: ['order is required'] } } })

    let dialog = await adding(page)
    await expect(dialog.getByRole('textbox', { name: /^order/ })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/schedules-writing/fields-${width}.png`, animations: 'disabled' })
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toBeHidden()

    dialog = await editing(page, 'monday-morning')
    await expect(dialog.getByText('order is required', { exact: true })).toBeVisible()
    expect(await sideways(page)).toBeLessThanOrEqual(0)
    await scan(page)
    await page.screenshot({ path: `test-results/schedules-writing/misfit-${width}.png`, animations: 'disabled' })
  })
}

test('a save the server refuses: a field says its sentence, a list read before another save is read again, and a refusal of the ability stands', async ({ page }) => {
  const now = await opened(page)
  const sent = saved(
    page,
    now,
    { status: 422, body: { message: 'The times have problems.', problems: { 3: { name: ['settings.schedules.3.name must be letters, digits, - and _'] } } } },
    { status: 409, body: { message: 'The times of this flow have been changed since the page read them: read them again.' }, stamp: 'c'.repeat(64) },
    { status: 403, body: { message: 'This action is unauthorized.' } },
    { status: 422, body: { message: 'The times have problems.', problems: { 0: { name: ['settings.schedules.0.name is taken'] } } } },
  )
  const dialog = await adding(page)

  await nameOf(dialog).fill('bad name!')
  await saveTimeOf(dialog).click()

  await expect(dialog.getByText('name must be letters, digits, - and _', { exact: true })).toBeVisible()
  await expect(nameOf(dialog)).toBeFocused()
  await expect(nameOf(dialog)).toHaveAccessibleDescription(/name must be letters, digits, - and _/)
  await expect(dialog.getByText('settings.schedules.3.name')).toHaveCount(0)

  // Another save came first: the flow is read again, what was typed is kept, and the next save carries the new stamp.
  const reads = now.reads
  await nameOf(dialog).fill('later')
  await saveTimeOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText(STALE_FORM)
  await expect(nameOf(dialog)).toHaveValue('later')
  await expect.poll(() => now.reads).toBe(reads + 1)

  await saveTimeOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText("You may not set this flow's times.")
  expect(sent).toHaveLength(3)
  expect((sent[0]!.postDataJSON() as { stamp: string }).stamp).toBe(STAMP)
  expect((sent[2]!.postDataJSON() as { stamp: string }).stamp).toBe('c'.repeat(64))

  // A sentence of another place is said whole, in the alert.
  await saveTimeOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText('settings.schedules.0.name is taken')
  await expect(dialog).toBeVisible()
})

test("a time the application refuses: its sentences stand above the fields, under the refusal, and the focus is on them", async ({ page }) => {
  const now = await opened(page)
  const refusal = 'decide must keep monday-morning on: the site sends its weekly summary by it.'
  saved(page, now, { status: 422, body: { message: 'The application refused these times.', problems: { application: [refusal, 'Ask the site first.'] } } })
  const dialog = await editing(page, 'monday-morning')

  await switchOf(dialog).uncheck()
  await saveTimeOf(dialog).click()

  const said = dialog.getByRole('alert')
  await expect(said).toBeFocused()
  await expect(said.getByText('The application refused these times.', { exact: true })).toBeVisible()
  await expect(said.getByRole('listitem')).toHaveText([refusal, 'Ask the site first.'])
  await expect(dialog.getByRole('alert')).toHaveCount(1)
  // Above every field: before the name, in the order of the page.
  const box = (await said.boundingBox())!
  const name = (await nameOf(dialog).boundingBox())!
  expect(box.y + box.height).toBeLessThanOrEqual(name.y)
  await expect(dialog).toBeVisible()
  await scan(page)
})

test('while a save is in flight a second press sends nothing, and Cancel and Escape close nothing', async ({ page }) => {
  const now = await opened(page)
  // The save is answered when the test lets it go, after the presses made while it is in flight.
  let release: () => void = () => {}
  const sent = saved(page, now, { ...SAVED, held: new Promise<void>((resolve) => (release = resolve)) })
  // Cancel and Escape with edits ask a question when they act; while a save is in flight they act on nothing, and ask nothing.
  const { asked } = recordsDialogs(page)
  const dialog = await adding(page)

  await nameOf(dialog).fill('slow')
  await saveTimeOf(dialog).click()
  await expect(dialog.getByRole('button', { name: 'Saving…' })).toHaveAttribute('aria-disabled', 'true')
  await expect(dialog.getByRole('button', { name: 'Cancel' })).toHaveAttribute('aria-disabled', 'true')

  await dialog.getByRole('button', { name: 'Saving…' }).click({ force: true })
  await dialog.getByRole('button', { name: 'Cancel' }).click({ force: true })
  await page.keyboard.press('Escape')
  await expect(dialog).toBeVisible()
  expect(asked).toEqual([])

  release()
  await expect(dialog).toBeHidden()
  expect(sent).toHaveLength(1)
})

test('closing or leaving the form with edits asks first, and with none asks nothing', async ({ page }) => {
  await servedAs(page, null)
  await opened(page)
  const { asked, answerWith } = recordsDialogs(page)

  // Nothing typed: Cancel asks nothing.
  let dialog = await adding(page)
  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()
  expect(asked).toEqual([])

  // A name typed: the question, dismissed, keeps the dialog open; accepted, closes it.
  dialog = await adding(page)
  await nameOf(dialog).fill('draft')
  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeVisible()
  expect(asked).toEqual([DISCARD])
  await expect(nameOf(dialog)).toHaveValue('draft')

  answerWith('accept')
  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()
  expect(asked).toHaveLength(2)

  // Escape asks the same.
  answerWith('dismiss')
  dialog = await adding(page)
  await atOf(dialog).fill('10:15')
  await page.keyboard.press('Escape')
  await expect(dialog).toBeVisible()
  expect(asked).toHaveLength(3)
  expect(asked[2]).toEqual(DISCARD)

  // A link of the page's head followed with the edits: the other question, and the page stays unless it is accepted.
  const head = page.locator('nav[aria-label="Breadcrumb"] a[href$="/plexus/flows"]')
  await head.dispatchEvent('click')
  await expect.poll(() => asked.length).toBe(4)
  expect(asked[3]).toBe('Leave without saving? Your edits to this time are not stored.')
  await expect(page).toHaveURL(/\/plexus\/flows\/decide\/versions$/)

  answerWith('accept')
  await head.dispatchEvent('click')
  await expect(page).toHaveURL(/\/plexus\/flows$/)
  expect(asked[4]).toBe('Leave without saving? Your edits to this time are not stored.')
})

test('one who may not set the times is shown neither Add a time nor any Edit, no switch, no delete, and the words of the console', async ({ page }) => {
  await opened(page, { viewer: true })

  await test.step('one who may not set the times is shown neither Add a time nor any Edit', async () => {
    await expect(scheduleBoxOf(page)).toBeVisible()
    await expect(scheduleBoxOf(page).getByRole('heading', { name: 'monday-morning' })).toBeVisible()
    await expect(page.getByRole('button', { name: /Add a time|Edit/ })).toHaveCount(0)
    await expect(page.getByText('Add a time')).toHaveCount(0)
    await scan(page)
  })

  await test.step('one who may not set is shown no switch, no delete, and the words of the console', async () => {
    await expect(scheduleBoxOf(page)).toBeVisible()
    await expect(page.getByRole('button', { name: /Switch off|Switch on|Delete/ })).toHaveCount(0)
    await expect(scheduleBoxOf(page).getByText('by php artisan plexus:settings', { exact: false })).toBeVisible()
  })
})

test('the box with its buttons and the form in each state hold under axe, and nothing scrolls sideways from 375 to 2560 px', async ({ page }) => {
  // Its own work is long: scans under axe, then each of four states of the form at each of four widths. On a machine held
  // to one CPU it takes 16 seconds alone and up to 38 in the whole suite at a runner's size (measured 38.1, 35.7 and 34.3, with five widths),
  // which is past the 30 of a test; the trace of a test that ran out showed the steps going on, each a scan or a width,
  // and none stuck.
  test.setTimeout(90_000)
  const now = await opened(page)
  saved(
    page,
    now,
    { status: 422, body: { message: 'The times have problems.', problems: { 3: { name: ['settings.schedules.3.name must be letters, digits, - and _'] } } } },
    { status: 409, body: { message: 'The times of this flow have been changed since the page read them: read them again.' }, stamp: 'c'.repeat(64) },
  )
  // The edits of a form closed in a state under test are given up.
  page.on('dialog', (question) => void question.accept())

  await expect(addTimeOf(page)).toBeVisible()
  await scan(page)

  // A new time, a week, the cron choice with its fault, a field's fault, then a stale save.
  const dialog = await adding(page)
  await expect(timesOf(dialog)).toContainText('Its next three')
  await scan(page)
  await repeatsOf(dialog).selectOption({ label: 'Every week' })
  await expect(timesOf(dialog)).toContainText('Kept as')
  await scan(page)
  await repeatsOf(dialog).selectOption({ label: 'As a cron expression' })
  await cronOf(dialog).fill('0 8 * *')
  await expect(dialog.getByText('cron must be five fields')).toBeVisible()
  await scan(page)
  await cronOf(dialog).fill('0 8 * * *')
  await nameOf(dialog).fill('x y')
  await saveTimeOf(dialog).click()
  await expect(dialog.getByText('name must be letters, digits, - and _', { exact: true })).toBeVisible()
  await scan(page)
  await saveTimeOf(dialog).click()
  await expect(dialog.getByRole('alert')).toHaveText(STALE_FORM)
  await scan(page)
  await dialog.getByRole('button', { name: 'Cancel' }).click()
  await expect(dialog).toBeHidden()

  // The page, and each state of the form, at each width: the seven days wrap and the long names of zones stay in their select.
  // 1920 px is not run: it is 2560 px (the frame of a page stops at 1760 px, so both are one box).
  for (const width of [375, 768, 1280, 2560]) {
    await page.setViewportSize({ width, height: width === 375 ? 800 : 1000 })
    expect(await sideways(page), `${width}px, the page`).toBeLessThanOrEqual(0)

    for (const state of ['week', 'month', 'cron', 'stale'] as const) {
      const form = state === 'week' ? await editing(page, 'monday-morning') : state === 'month' ? await editing(page, 'month-end') : state === 'cron' ? await editing(page, 'odd') : await adding(page)

      if (state === 'stale') {
        await nameOf(form).fill('x y')
        await saveTimeOf(form).click()
        await expect(form.getByRole('alert')).toBeVisible()
      }

      await expect(timesOf(form)).toBeAttached()
      expect(await sideways(page), `${width}px, ${state}`).toBeLessThanOrEqual(0)
      expect(await form.evaluate((node) => node.scrollWidth - node.clientWidth), `${width}px, ${state}, the dialog`).toBeLessThanOrEqual(0)

      // The dialog lies within the window, with a gutter at each side.
      const rect = (await form.boundingBox())!
      expect(rect.x, `${width}px, ${state}, the dialog's left`).toBeGreaterThanOrEqual(16)
      expect(rect.x + rect.width, `${width}px, ${state}, the dialog's right`).toBeLessThanOrEqual(width - 16)
      await form.getByRole('button', { name: 'Cancel' }).click()
      await expect(form).toBeHidden()
    }
  }
})

// Switching a time on or off and deleting it, from the box: each saves the whole list with the stamp, as the form does. A
// switch is saved at once; a delete asks first. Every PUT is a made answer, so the demo keeps its settings.

const flipOf = (page: Page, name: string, word = 'Switch off') => scheduleBoxOf(page).getByRole('button', { name: `${word} the time ${name}` })
const deleteTimeOf = (page: Page, name: string) => scheduleBoxOf(page).getByRole('button', { name: `Delete the time ${name}` })
const questionOf = (page: Page, name: string) => page.getByRole('dialog', { name: `Delete the time ${name}?` })
const timeEntryOf = (page: Page, name: string) => scheduleBoxOf(page).getByRole('listitem').filter({ has: page.getByRole('heading', { name, exact: true }) })

test('Switch off: the whole list is sent with the entry off and nothing else changed, the flow is read again, and the page says so', async ({ page }) => {
  const now = await opened(page)
  const sent = saved(page, now, { ...SAVED, list: [{ ...MONDAY, on: false }, MONTH_END, ODD] })

  await expect(timeEntryOf(page, 'monday-morning').getByText('On', { exact: true })).toBeVisible()
  await expect(flipOf(page, 'monday-morning')).toHaveText('Switch off')
  await expect(flipOf(page, 'month-end', 'Switch on')).toHaveText('Switch on')

  const reads = now.reads
  await flipOf(page, 'monday-morning').click()

  await expect(page.getByText('monday-morning is off.', { exact: true })).toBeVisible()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ schedules: [{ ...MONDAY, on: false }, MONTH_END, ODD], stamp: STAMP })
  expect(now.reads).toBeGreaterThan(reads)
  await expect(timeEntryOf(page, 'monday-morning').getByText('Off', { exact: true })).toBeVisible()
  await expect(flipOf(page, 'monday-morning', 'Switch on')).toHaveText('Switch on')

  // The stamp the flow's answer now carries is the one the next write sends.
  await flipOf(page, 'monday-morning', 'Switch on').click()
  await expect(page.getByText('monday-morning is on.', { exact: true })).toBeVisible()
  expect((sent[1]!.postDataJSON() as { stamp: string }).stamp).toBe('b'.repeat(64))
})

test('the line under the box takes no gap while it is empty, and is seen while it says something', async ({ page }) => {
  const now = await opened(page)
  saved(page, now, { ...SAVED, list: [{ ...MONDAY, on: false }, MONTH_END, ODD] })
  // The block the page puts next under the box: the flow's fences.
  const next = page.getByRole('region', { name: 'Its fences', exact: true })

  /** The distance between the bottom of the box and the top of the next block, and the gap the page puts between its blocks. */
  const distance = async () => {
    const above = (await scheduleBoxOf(page).boundingBox())!
    const below = (await next.boundingBox())!
    const gap = await page.evaluate(() => parseFloat(getComputedStyle(document.querySelector('main')!).rowGap))

    return { between: Math.round((below.y - (above.y + above.height)) * 10) / 10, gap }
  }

  await expect(next).toBeVisible()
  const empty = await distance()
  expect(empty.gap).toBeGreaterThan(0)
  expect(empty.between, 'an empty line leaves the flow: no 20 px of its own').toBe(empty.gap)

  await flipOf(page, 'monday-morning').click()
  const said = page.getByRole('status').filter({ hasText: 'monday-morning is off.' })
  await expect(said).toBeVisible()
  await expect(said).not.toHaveClass(/sr-only/)
  expect((await distance()).between).toBeGreaterThan(empty.gap)
})

test('Delete: it asks first, Keep it sends nothing and gives the focus back, and Delete the time sends the list without it', async ({ page }) => {
  const now = await opened(page)
  const sent = saved(page, now, { ...SAVED, list: [MONDAY, ODD] })

  await deleteTimeOf(page, 'month-end').click()
  const question = questionOf(page, 'month-end')
  await expect(question).toBeVisible()
  await expect(question.getByText('It runs no more. The runs it started stay on the runs page. This cannot be undone.', { exact: true })).toBeVisible()
  await expect(question.getByRole('button', { name: 'Keep it' })).toBeFocused()
  await expect(question.getByRole('button', { name: 'Delete the time', exact: true })).toBeVisible()

  await question.getByRole('button', { name: 'Keep it' }).click()
  await expect(question).toBeHidden()
  await expect(deleteTimeOf(page, 'month-end')).toBeFocused()
  expect(sent).toHaveLength(0)

  await deleteTimeOf(page, 'month-end').click()
  await question.getByRole('button', { name: 'Delete the time', exact: true }).click()
  await expect(question).toBeHidden()
  await expect(page.getByText('month-end is deleted.', { exact: true })).toBeVisible()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.postDataJSON()).toEqual({ schedules: [MONDAY, ODD], stamp: STAMP })
  await expect(scheduleBoxOf(page).getByRole('heading', { name: 'month-end' })).toHaveCount(0)
})

test('a switch answered as stale says so in the box, reads the flow again and says nothing else', async ({ page }) => {
  const now = await opened(page)
  saved(page, now, { status: 409, body: { message: 'Stale.' }, stamp: 'c'.repeat(64) })

  const reads = now.reads
  await flipOf(page, 'monday-morning').click()

  await expect(scheduleBoxOf(page).getByRole('alert')).toHaveText(STALE_BOX)
  await expect.poll(() => now.reads).toBeGreaterThan(reads)
  await expect(page.getByText(/ is (off|on|deleted)\./)).toHaveCount(0)
  await expect(timeEntryOf(page, 'monday-morning').getByText('On', { exact: true })).toBeVisible()
})

/** Has every save of the times get no answer, and holds the reads of the flow until what it gives is called. */
async function unanswered(page: Page): Promise<() => void> {
  // The first read is over by then: it is neither held nor given what the test sets for the one after the save.
  await expect(flipOf(page, 'monday-morning')).toBeVisible()
  await page.route(SCHEDULES, (route) => (route.request().method() === 'PUT' ? route.abort() : route.fallback()))
  let release: () => void = () => {}
  const held = new Promise<void>((resolve) => (release = resolve))
  await page.route(DECIDE_READ, async (route) => {
    await held

    return route.fallback()
  })

  return () => release()
}

test('a switch that got no answer says that the times are read again until they are, and then that it is made', async ({ page }) => {
  const now = await opened(page)
  const release = await unanswered(page)
  // By the time they are read the times have the switch.
  now.list = [{ ...MONDAY, on: false }, MONTH_END, ODD]

  await flipOf(page, 'monday-morning').click()
  const line = page.getByRole('status').filter({ hasText: 'No answer came. Reading the times again…' })
  await expect(line).toBeVisible()
  await expect(line.locator('svg.plexus-wait')).toBeAttached()
  await expect(scheduleBoxOf(page).getByRole('alert')).toHaveCount(0)
  await expect(flipOf(page, 'monday-morning')).toBeFocused()

  release()
  await expect(page.getByText('monday-morning is off.', { exact: true })).toBeVisible()
  await expect(line).toHaveCount(0)
  await expect(scheduleBoxOf(page).getByRole('alert')).toHaveCount(0)
})

test('a delete that got no answer says in its question that the times are read again, and then that they do not show it', async ({ page }) => {
  await opened(page)
  const release = await unanswered(page)

  await deleteTimeOf(page, 'month-end').click()
  const question = questionOf(page, 'month-end')
  const act = question.getByRole('button', { name: 'Delete the time', exact: true })
  await act.click()
  const line = question.getByRole('status')
  await expect(line).toHaveText('No answer came. Reading the times again…')
  await expect(line.locator('svg.plexus-wait')).toBeAttached()
  await expect(question.getByRole('alert')).toHaveCount(0)
  await expect(act).toBeFocused()
  await expect(act).toHaveAttribute('aria-disabled', 'true')

  // It stands between the question's text and its buttons.
  const [text, says, button] = await Promise.all([question.getByText('It runs no more.'), line, act].map((one) => one.boundingBox()))
  expect(says!.y).toBeGreaterThanOrEqual(text!.y + text!.height)
  expect(button!.y).toBeGreaterThanOrEqual(says!.y + says!.height)

  release()
  const alert = question.getByRole('alert')
  await expect(alert).toHaveText('No answer came, and the times read again do not show the change. Try it again.')
  await expect(alert).toBeFocused()
  await expect(line).toHaveText('')
})

test('while a write is in flight a second press of a switch, and the delete, send nothing', async ({ page }) => {
  const now = await opened(page)
  // The write is answered when the test lets it go, after the presses made while it is in flight.
  let release: () => void = () => {}
  const sent = saved(page, now, { ...SAVED, held: new Promise<void>((resolve) => (release = resolve)) })

  await flipOf(page, 'monday-morning').click()
  await expect(flipOf(page, 'monday-morning')).toHaveAttribute('aria-disabled', 'true')
  await flipOf(page, 'monday-morning').click({ force: true })
  await flipOf(page, 'monday-morning').click({ force: true })
  await deleteTimeOf(page, 'month-end').click({ force: true })
  await expect(questionOf(page, 'month-end')).toBeHidden()

  release()
  await expect(page.getByText('monday-morning is off.', { exact: true })).toBeVisible()
  expect(sent).toHaveLength(1)
})

test('the box says its lead in the words of one who may set, with Run now named when he may run', async ({ page }) => {
  const lead = 'Version 4 starts at a schedule trigger, so the times below run it, on the queue. A time is changed here at once, with no new version.'

  await opened(page, { run: true })
  await expect(scheduleBoxOf(page).getByText(`${lead} "Run now" and the application's own code can start it too.`, { exact: true })).toBeVisible()
  await expect(scheduleBoxOf(page).getByText('php artisan plexus:settings')).toHaveCount(0)

  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await opened(page)
  await expect(scheduleBoxOf(page).getByText(`${lead} The application's own code and the console can start it too.`, { exact: true })).toBeVisible()
})

/** The canvas of `sketch`'s second version, started by a schedule, for the demo's reader or for a viewer. */
async function canvasOf(page: Page, viewer: boolean): Promise<void> {
  if (viewer) {
    await page.setExtraHTTPHeaders(VIEWER)
  }

  await page.route(/\/plexus\/api\/versions\/\d+\/layout$/, (route) => route.fulfill({ json: { positions: {} } }))
  await page.route(/\/plexus\/api\/versions\/\d+$/, (route) =>
    changed<{ version: { graph: { nodes: { id: string; type: string }[] } } }>(route, (body) => {
      body.version.graph.nodes.find((node) => node.id === 'start')!.type = 'trigger.schedule'
    }),
  )
  await page.route(SKETCH_READ, (route) =>
    changed<{ flow: { active_version: Row | null }; trigger: Row }>(route, (body) => {
      body.trigger = { kind: 'trigger.schedule', schedules: [SERVED(MONDAY)], hooks: { address: null, off: null, tokens: [] }, asleep: [], queue: null, stamp: STAMP }
      body.flow.active_version = { id: 1, hash: '0'.repeat(64), evaluation: null, documents: {}, number: 2 }
    }),
  )
  await page.goto('/plexus/flows/sketch/versions/2')
  await expect(page.locator(STARTED_LINE)).toBeVisible()
}

test("the canvas's link reads Set on the flow's page to one who may set, See the flow's page to anyone else, and each leads to the flow's page", async ({ page }) => {
  await canvasOf(page, false)

  // The drawing's line, the trigger's panel and the list of nodes say the same.
  await expect(page.locator(STARTED_LINE).getByText("Set on the flow's page", { exact: true })).toBeVisible()
  await expect(page.getByRole('complementary').getByRole('link', { name: "Set on the flow's page" })).toBeVisible()
  await page.getByRole('button', { name: 'Show as a list' }).click()
  await expect(page.locator('ol > li').getByRole('link', { name: "Set on the flow's page" })).toBeVisible()
  await expect(page.getByText("See the flow's page")).toHaveCount(0)
  await page.getByRole('button', { name: 'Show as a drawing' }).click()
  await page.locator(STARTED_LINE).getByText("Set on the flow's page", { exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/flows\/sketch\/versions$/)

  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await canvasOf(page, true)
  await expect(page.locator(STARTED_LINE).getByText("See the flow's page", { exact: true })).toBeVisible()
  await expect(page.getByText("Set on the flow's page")).toHaveCount(0)
  await page.locator(STARTED_LINE).getByText("See the flow's page", { exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/flows\/sketch\/versions$/)
})

test('the box with its buttons, the question and the stale alert hold under axe, and nothing scrolls sideways from 375 to 2560 px', async ({ page }) => {
  const now = await opened(page, { run: true })
  saved(page, now, { status: 409, body: { message: 'Stale.' }, stamp: 'c'.repeat(64) })

  await expect(flipOf(page, 'monday-morning')).toBeVisible()
  await scan(page)

  await deleteTimeOf(page, 'odd').click()
  await expect(questionOf(page, 'odd')).toBeVisible()
  await scan(page)
  await questionOf(page, 'odd').getByRole('button', { name: 'Keep it' }).click()

  await flipOf(page, 'monday-morning').click()
  await expect(scheduleBoxOf(page).getByRole('alert')).toHaveText(STALE_BOX)
  await scan(page)

  // 1920 px is not run: it is 2560 px (the frame of a page stops at 1760 px, so both are one box).
  for (const width of [375, 768, 1280, 2560]) {
    await page.setViewportSize({ width, height: width === 375 ? 800 : 1000 })
    expect(await sideways(page), `${width}px, the page`).toBeLessThanOrEqual(0)
    await deleteTimeOf(page, 'odd').click()
    const question = questionOf(page, 'odd')
    await expect(question).toBeVisible()
    expect(await sideways(page), `${width}px, the question`).toBeLessThanOrEqual(0)
    expect(await question.evaluate((node) => node.scrollWidth - node.clientWidth), `${width}px, the question itself`).toBeLessThanOrEqual(0)
    await question.getByRole('button', { name: 'Keep it' }).click()
    await expect(question).toBeHidden()
  }
})
