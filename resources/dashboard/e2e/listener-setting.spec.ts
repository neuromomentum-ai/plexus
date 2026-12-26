import { expect, test, type Page, type Route } from '@playwright/test'
import { setMode, type Mode } from './api'
import { MAIL_FLOW, mailBoxOf } from './mail'
import { FLOW_UNREAD, recordedOf, said, triggerPartOf } from './page'
import { OTHER_FIELDS_NOTE } from './scheduler'

// The mode of a record's trigger and of a mail's, set for real on the flow's page and, at the end of this file, on the Triggers
// page: the question before it is turned on, the way back to watching, and what a save from an old read and a refusal say. It
// writes the modes of the demo's flows `order-follow-up`, from its own page, `order-archive`, from the Triggers page, and
// `support-mail`, from both, and after each test has the first and the last watch again and the second off, also when one
// fails. Each mode it sets, by a press or in putting it back, leaves a line in that flow's history of settings, which stays.
// The seeded counts and firings are the first test's of each flow alone: a trigger that watches again counts from then, and no
// write brings the earlier watch back. It shares the demo of triggers-writing.spec.ts, which reads the flow `decide` alone.
// How the box looks is listener.spec.ts's, and how the Triggers page does triggers-page.spec.ts's.

const PAGE = '/plexus/flows/order-follow-up/versions'
const FLOW = /\/plexus\/api\/flows\/order-follow-up$/
const PUT = /\/plexus\/api\/flows\/order-follow-up\/trigger$/
const STALE = 'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.'

test.afterEach(async ({ page, request }) => {
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  await setMode(request, 'order-follow-up', 'trial')
  await setMode(request, 'order-archive', 'off')
  await setMode(request, 'support-mail', 'trial')
})

test.use({ viewport: { width: 1280, height: 1040 } })

const boxOf = (page: Page) => page.getByRole('region', { name: "How this flow is started: by a record's event", exact: true })
const partOf = (page: Page) => triggerPartOf(boxOf(page))
const button = (page: Page, name: string) => partOf(page).getByRole('button', { name, exact: true })
const questionOf = (page: Page) => page.getByRole('dialog', { name: 'Turn the trigger on?', exact: true })
const rows = (page: Page) => boxOf(page).getByRole('listitem')
const pill = (page: Page, word: string) => partOf(page).getByText(word, { exact: true })

/** Every mode the page asks to set, in order. */
function askedFor(page: Page): Mode[] {
  const modes: Mode[] = []
  page.on('request', (request) => {
    if (request.method() === 'PUT' && PUT.test(request.url())) {
      modes.push((request.postDataJSON() as { mode: Mode }).mode)
    }
  })

  return modes
}

// The first of the file: it alone reads the count and the firings as seeded.
// Fails without: the question before "on", the box read again after each write, its sentence in the live region and the focus kept by the trigger's part.
test('the trigger is turned on after the question, set to watch again and turned off, and each is said and kept in the history', async ({ page }) => {
  // The question counts the days from the browser's clock.
  await page.clock.setFixedTime(new Date('2026-12-13T14:20:00Z'))
  await page.setExtraHTTPHeaders({ 'X-Plexus-Demo-Name': 'e2e@example.com' })
  const sent = askedFor(page)
  await page.goto(PAGE)
  await expect(rows(page)).toHaveCount(5)

  await test.step('Cancel changes nothing and gives the focus back', async () => {
    await button(page, 'Turn on the trigger').click()
    await expect(questionOf(page)).toContainText('From now on each event of orders that is created or updated starts a run of this flow, and a run may spend. While it watched, it would have started 4,012 runs in 4 days.')
    await questionOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()

    await expect(questionOf(page)).toBeHidden()
    await expect(button(page, 'Turn on the trigger')).toBeFocused()
    await expect(pill(page, 'Watching only')).toBeVisible()
    expect(sent).toEqual([])
  })

  await test.step('turned on', async () => {
    await button(page, 'Turn on the trigger').click()
    await questionOf(page).getByRole('button', { name: 'Turn on', exact: true }).click()

    await expect(questionOf(page)).toBeHidden()
    await expect(pill(page, 'On')).toBeVisible()
    await expect(said(page, 'The trigger is on.')).toBeVisible()
    await expect(partOf(page)).toBeFocused()
    await expect(partOf(page).getByRole('button')).toHaveText(['Watch only', 'Turn off'])
    await expect(rows(page)).toHaveCount(0)
    await expect(page.getByRole('list', { name: 'Its last changes' }).getByRole('listitem').first()).toHaveText(/^\d{1,2} [A-Z][a-z]{2} \d{4}, \d\d:\d\d, e2e@example\.com: the trigger, turned on\.$/)
  })

  await test.step('watching again: what was recorded before belongs to the earlier watch', async () => {
    await button(page, 'Have the trigger watch only').click()

    await expect(pill(page, 'Watching only')).toBeVisible()
    await expect(said(page, 'The trigger watches only.')).toBeVisible()
    await expect(partOf(page)).toBeFocused()
    await expect(partOf(page).getByText(/^It starts nothing\. Nothing has happened yet that it would have started, since \d{1,2} [A-Z][a-z]{2} \d{4}, \d\d:\d\d UTC\.$/)).toBeVisible()
    await expect(rows(page)).toHaveCount(0)
  })

  await test.step('turned off, where turning on asks without a count', async () => {
    await button(page, 'Turn off the trigger').click()

    await expect(pill(page, 'Off')).toBeVisible()
    await expect(said(page, 'The trigger is off.')).toBeVisible()
    await expect(partOf(page).getByText('Events start nothing and are not recorded.', { exact: true })).toBeVisible()
    await expect(partOf(page).getByRole('button')).toHaveText(['Watch only', 'Turn on'])
    await button(page, 'Turn on the trigger').click()
    await expect(questionOf(page).getByText(/and a run may spend\.$/)).toBeVisible()
    await page.keyboard.press('Escape')
  })

  expect(sent).toEqual(['on', 'trial', 'off'])
})

// Fails without: the stamp of the read the question was asked from: the second tab's change would be written over, or said of nowhere.
test('what another tab changed is not written over: the answer says so in the box, which is read again as it is now', async ({ page, context }) => {
  await page.goto(PAGE)
  await button(page, 'Turn on the trigger').click()
  await expect(questionOf(page)).toBeVisible()
  const tab = await context.newPage()
  await tab.goto(PAGE)
  await button(tab, 'Turn on the trigger').click()
  await questionOf(tab).getByRole('button', { name: 'Turn on', exact: true }).click()
  await expect(pill(tab, 'On')).toBeVisible()

  const alert = boxOf(page).getByRole('alert')
  await questionOf(page).getByRole('button', { name: 'Turn on', exact: true }).click()
  await expect(questionOf(page)).toBeHidden()
  await expect(alert).toHaveText(STALE)
  await expect(alert).toBeFocused()
  await expect(pill(page, 'On')).toBeVisible()

  // A press that asks nothing first is refused in the same words.
  await button(tab, 'Turn off the trigger').click()
  await expect(pill(tab, 'Off')).toBeVisible()
  await button(page, 'Have the trigger watch only').click()
  await expect(pill(page, 'Off')).toBeVisible()
  await expect(alert).toHaveText(STALE)
  await expect(alert).toBeFocused()
})

// Fails without: the flow read again before the question: it would be asked of the trigger as it was when the page was opened.
test('a page left open asks nothing of a trigger that is on by now, and says where the flow cannot be read again', async ({ page, context }) => {
  await page.goto(PAGE)
  await expect(pill(page, 'Watching only')).toBeVisible()

  await page.route(FLOW, (route: Route) => route.fulfill({ status: 500, json: {} }))
  await button(page, 'Turn on the trigger').click()
  await expect(boxOf(page).getByRole('alert')).toHaveText(FLOW_UNREAD)
  await expect(questionOf(page)).toBeHidden()
  await page.unroute(FLOW)

  await button(page, 'Turn on the trigger').click()
  await expect(questionOf(page)).toBeVisible()
  await expect(page.getByText(FLOW_UNREAD, { exact: true })).toHaveCount(0)
  await page.keyboard.press('Escape')

  const tab = await context.newPage()
  await tab.goto(PAGE)
  await button(tab, 'Turn on the trigger').click()
  await questionOf(tab).getByRole('button', { name: 'Turn on', exact: true }).click()
  await expect(pill(tab, 'On')).toBeVisible()

  await expect(pill(page, 'Watching only')).toBeVisible()
  await button(page, 'Turn on the trigger').click()
  await expect(pill(page, 'On')).toBeVisible()
  await expect(partOf(page)).toBeFocused()
  await expect(questionOf(page)).toBeHidden()
})

// Fails without: the question's opening, its first focus, its Escape and its send for one who has no mouse.
test('with the keyboard alone the question opens, Escape gives the focus back to the button, and Enter turns the trigger on', async ({ page }) => {
  await page.goto(PAGE)
  const turnOn = button(page, 'Turn on the trigger')
  await boxOf(page).getByRole('button', { name: 'Run now', exact: true }).focus()
  await page.keyboard.press('Tab')
  await expect(turnOn).toBeFocused()

  await page.keyboard.press('Enter')
  await expect(questionOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(questionOf(page)).toBeHidden()
  await expect(turnOn).toBeFocused()
  await expect(pill(page, 'Watching only')).toBeVisible()

  await page.keyboard.press('Enter')
  await expect(questionOf(page).getByRole('button', { name: 'Cancel', exact: true })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(questionOf(page).getByRole('button', { name: 'Turn on', exact: true })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(pill(page, 'On')).toBeVisible()
  await expect(partOf(page)).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(button(page, 'Have the trigger watch only')).toBeFocused()
})

// Fails without: the box read again behind a refused question, and the focus given to the trigger's part where the button that asked is gone.
test('a refusal stands in the question, the box behind it is read again, and after Cancel the focus is on the trigger', async ({ page }) => {
  const sentence = 'What the application registers now is not what this version was made with, so its trigger cannot be turned on: make a new version.'
  let refused = false
  await page.route(PUT, (route: Route) => {
    refused = true

    return route.fulfill({ status: 422, json: { message: sentence } })
  })
  await page.route(FLOW, async (route: Route) => {
    const real = await route.fetch()
    const body = (await real.json()) as { trigger: { listener: Record<string, unknown> } }
    if (refused) {
      Object.assign(body.trigger.listener, { fixed: true, note: OTHER_FIELDS_NOTE, watched: null, watched_since: null, firings: [], more: false, kept: 0 })
    }
    await route.fulfill({ response: real, json: body })
  })
  await page.goto(PAGE)
  await button(page, 'Turn on the trigger').click()
  await questionOf(page).getByRole('button', { name: 'Turn on', exact: true }).click()

  const alert = questionOf(page).getByRole('alert')
  await expect(alert).toHaveText(sentence)
  await expect(alert).toBeFocused()
  // The page behind an open question is inert, so it is read by its words.
  await expect(page.getByText('email was added', { exact: false })).toBeVisible()

  await questionOf(page).getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(questionOf(page)).toBeHidden()
  await expect(partOf(page).getByRole('button')).toHaveText(['Turn off'])
  await expect(partOf(page)).toBeFocused()
})

// It alone reads the count and the mail of `support-mail` as seeded.
// Fails without: the question of a mail's trigger with its count, or the words of one that is on, on the flow's page.
test("a mail's trigger is turned on after the question and set to watch again", async ({ page }) => {
  // The question counts the days from the browser's clock.
  await page.clock.setFixedTime(new Date('2026-12-13T09:10:00Z'))
  await page.goto(`${MAIL_FLOW}/versions`)
  const box = mailBoxOf(page)
  const part = triggerPartOf(box)
  await expect(recordedOf(box).getByRole('listitem')).toHaveCount(1)

  await part.getByRole('button', { name: 'Turn on the trigger', exact: true }).click()
  await expect(questionOf(page)).toContainText('From now on each time the application hands over a mail for support and it meets the conditions, a run of this flow starts, and a run may spend. While it watched, it would have started 1 run in 1 day.')
  await questionOf(page).getByRole('button', { name: 'Turn on', exact: true }).click()
  await expect(part.getByText('On', { exact: true })).toBeVisible()
  await expect(part.getByText('It starts a run for each mail that meets its conditions. Its runs are in the list of runs.', { exact: true })).toBeVisible()
  await expect(recordedOf(box)).toHaveCount(0)

  await part.getByRole('button', { name: 'Have the trigger watch only', exact: true }).click()
  await expect(part.getByText('Watching only', { exact: true })).toBeVisible()
  await expect(said(page, 'The trigger watches only.')).toBeVisible()
})

// Fails without: the write of the Triggers page, its sentence, the list read again after it and the focus kept in the row.
for (const { name, before, asks, back, saidBack, buttons } of [
  {
    name: 'Order archive', before: /^Off$/, asks: 'From now on each event of orders that is deleted starts a run of this flow, and a run may spend.',
    back: 'Turn off the trigger of Order archive', saidBack: 'The trigger of Order archive is off.', buttons: ['Watch only', 'Turn on'],
  },
  {
    name: 'Support mail', before: /^Watching only/, asks: 'From now on each time the application hands over a mail for support and it meets the conditions, a run of this flow starts, and a run may spend.',
    back: 'Have the trigger of Support mail watch only', saidBack: 'The trigger of Support mail watches only.', buttons: ['Turn on', 'Turn off'],
  },
]) {
  test(`on the Triggers page the trigger of ${name} is turned on after the question and put back, and its row says so`, async ({ page }) => {
    await page.goto('/plexus/triggers')
    const row = page.getByRole('region', { name: 'The triggers', exact: true }).getByRole('row').filter({ has: page.getByRole('link', { name, exact: true }) })
    const modeOf = row.getByRole('cell').nth(2)
    await expect(modeOf).toHaveText(before)

    await row.getByRole('button', { name: `Turn on the trigger of ${name}`, exact: true }).click()
    const question = page.getByRole('dialog', { name: `Turn the trigger of ${name} on?`, exact: true })
    await expect(question).toContainText(asks)
    await question.getByRole('button', { name: 'Turn on', exact: true }).click()

    await expect(question).toBeHidden()
    await expect(said(page, `The trigger of ${name} is on.`)).toBeVisible()
    await expect(modeOf).toHaveText('On')
    await expect(row.getByRole('button')).toHaveText(['Watch only', 'Turn off'])
    await expect(row.getByRole('button', { name: `Have the trigger of ${name} watch only`, exact: true })).toBeFocused()

    await row.getByRole('button', { name: back, exact: true }).click()
    await expect(said(page, saidBack)).toBeVisible()
    await expect(modeOf).toHaveText(before)
    await expect(row.getByRole('button')).toHaveText(buttons)
  })
}
