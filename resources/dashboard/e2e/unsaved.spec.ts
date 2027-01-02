import { expect, test, type BrowserContext, type Locator, type Page, type Request } from '@playwright/test'
import { choose, idField, instructions, saveOf, openConnections } from './canvas'
import { isSave, ORIGINAL, PATH } from './editable'
import { atRest, openSections } from './head'
import { DISCARD, drafts, heldOf, kept, lineOf, markOf, outdated, overtaken, pressLine, rowsOf, servedAs, staysAsKept } from './kept'
import { atEveryWidth, changed, dialogOf, field, groupOf, openGroup, panelGroupOf, panelOf, recordsDialogs, scan, sideways } from './page'
import { typeInto } from './values'

// The edits kept in the browser, walked as a person walks them. A test's browser is new, so nothing is left over in it. It
// saves versions of `editable` and of `paid-order-thanks`, a case of `cased` and the time of `order-note`, which
// documents.spec.ts does not read: project `documents`.

const ORDERS = '/plexus/flows/paid-order-thanks/versions/1'
const CASES = '/plexus/flows/cased/cases'
const NEW_CASE = `${CASES}/new`

const conditions = (page: Page) => panelGroupOf(page, 'Conditions')

/** Looked at beside each width: the box comes into view, and nothing in it is wider than it. */
const holdsItsWords = (box: Locator) => ({
  also: async (): Promise<void> => {
    await box.scrollIntoViewIfNeeded()
    await expect(box).toBeInViewport()
    expect(await box.evaluate((one) => one.scrollWidth - one.clientWidth)).toBeLessThanOrEqual(0)
  },
})

async function agent(page: Page): Promise<void> {
  await page.goto(PATH)
  await choose(page, 'answer')
  await expect(instructions(page)).toBeVisible()
}

/** A condition added to the record trigger, with its field chosen and no way of comparing. */
async function halfRow(page: Page): Promise<void> {
  await page.goto(ORDERS)
  await choose(page, 'trigger')
  await conditions(page).getByRole('button', { name: 'Add a condition', exact: true }).click()
  await conditions(page).getByRole('combobox', { name: 'Field', exact: true }).nth(2).selectOption('total')
}

// Fails without: the draft still there for a page opened after this one is gone, the canvas for reading until "Continue", the half-made row in it, and the draft gone after its save.
test('a version edited with a row half made is offered when the page is opened again, continued, mended and saved', async ({ context, page }) => {
  await halfRow(page)
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  await kept(page)
  await page.close()

  const again = await context.newPage()
  await again.goto(ORDERS)
  await expect(lineOf(again)).toContainText('There are unsaved edits to this version from today, ')
  await expect(markOf(again)).toHaveText(/Unsaved edits\s*1/)
  await choose(again, 'trigger')
  await expect(conditions(again).getByRole('combobox', { name: 'Field', exact: true })).toHaveCount(0)
  await expect(saveOf(again)).toHaveCount(0)

  await pressLine(again, 'Continue')
  await choose(again, 'trigger')
  await expect(conditions(again).getByRole('combobox', { name: 'Field', exact: true }).nth(2)).toHaveValue('total')
  await expect(saveOf(again)).toHaveAttribute('aria-disabled', 'true')

  await conditions(again).getByRole('combobox', { name: 'How it is compared', exact: true }).nth(2).selectOption('changed')
  await expect(saveOf(again)).not.toHaveAttribute('aria-disabled', 'true')
  await saveOf(again).click()
  await expect(again.getByRole('heading', { level: 1, name: /, version 2$/ })).toBeVisible()
  await expect(markOf(again)).toHaveCount(0)
  expect(await drafts(again)).toEqual([])
})

// Fails without: the box of a text whose field is gone, that text holding the save until "Remove", and the draft gone with it.
test('a kept text whose field is gone stands in the panel after "Continue", and "Remove" takes it and the draft', async ({ page }) => {
  test.setTimeout(60_000)
  const typed = `{"endpoint": "https://example.test/${'a-long-path-'.repeat(12)}"`
  const extra = { key: 'extra', label: 'Extra', kind: 'json' }
  await page.route('**/plexus/api/registry', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { nodes: { type: string; form: object[] }[] }
    body.nodes.find((node) => node.type === 'agent')!.form.push(extra)
    await route.fulfill({ response, json: body })
  })
  await agent(page)
  await panelOf(page).getByLabel('Extra', { exact: true }).fill(typed)
  await kept(page)

  // The field goes, as after an update of the application.
  await page.unroute('**/plexus/api/registry')
  await page.goto(PATH)
  await pressLine(page, 'Continue')
  await choose(page, 'answer')
  const box = panelGroupOf(page, 'Kept text without a field')
  await expect(box).toContainText('This node no longer has the field "extra". You had typed:')
  await expect(box.getByText(typed, { exact: true })).toBeVisible()
  await expect(page.getByText('A field of "answer" holds what cannot be sent: mend it to save.', { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  await atEveryWidth(page, 'a kept text without a field', holdsItsWords(box))
  expect(await heldOf(page)).toContain('a-long-path-')

  await box.getByRole('button', { name: 'Remove the text typed for "extra"', exact: true }).click()
  await expect(box).toHaveCount(0)
  await expect(panelOf(page).getByText('The text typed for "extra" is removed.', { exact: true })).toBeVisible()
  await expect(panelOf(page).locator('p:focus')).toHaveText('The text typed for "extra" is removed.')
  await expect(page.getByText('Nothing is edited.', { exact: true })).toBeVisible()
  await expect.poll(() => drafts(page)).toEqual([])
  await atEveryWidth(page, 'the text removed')
})

// Fails without: a text typed in a setting the judge's model has no more seen on the form, the save held by it and led to its "Remove", and the save free once it is taken.
test('a kept text of the judge whose field is gone stands under its settings after "Continue", and "Remove" frees the save', async ({ page }) => {
  await page.route('**/plexus/api/registry', async (route) => {
    const response = await route.fetch()
    const body = (await response.json()) as { model_settings: object[] }
    body.model_settings.push({ key: 'top_k', label: 'Top k', kind: 'number', path: ['top_k'], models: ['demo-judge'], max: 10 })
    await route.fulfill({ response, json: body })
  })
  await page.goto('/plexus/flows/cased/case-set')
  await page.getByLabel('Top k', { exact: true }).fill('900')
  await kept(page)

  // The setting goes, as after an update of the application.
  await page.unroute('**/plexus/api/registry')
  await page.reload()
  await pressLine(page, 'Continue')
  const box = groupOf(page, 'Kept text without a field')
  const save = page.getByRole('button', { name: 'Save runs, groups and judge', exact: true })
  const remove = box.getByRole('button', { name: 'Remove the text typed for "top_k"', exact: true })
  await expect(box).toContainText('The judge no longer has the field "top_k". You had typed:900')
  await expect(save).toHaveAttribute('aria-disabled', 'true')
  await save.click({ force: true })
  await expect(remove).toBeFocused()
  await atEveryWidth(page, "a kept text of the judge's without a field", holdsItsWords(box))

  await remove.click()
  await expect(box).toHaveCount(0)
  await expect(page.locator('p:focus')).toHaveText('The text typed for "top_k" is removed.')
  await expect(save).not.toHaveAttribute('aria-disabled', 'true')
  await expect.poll(() => drafts(page)).toEqual([])
})

// Fails without: the write as the page is hidden or unloaded: leaving asks nothing, so it is all that stands between the edit and its loss.
for (const [way, leave] of [
  ['closed', async (page: Page) => page.close({ runBeforeUnload: true })],
  ['reloaded', async (page: Page) => void (await page.reload())],
  ['left for another site', async (page: Page) => void (await page.goto('about:blank'))],
] as const) {
  test(`an edit is kept when the page is ${way} inside the two seconds, with no question`, async ({ context, page }) => {
    const { asked } = recordsDialogs(page, 'accept')
    await agent(page)
    await instructions(page).fill(`${ORIGINAL} Typed just before.`)
    expect(await drafts(page), 'nothing is written yet').toEqual([])
    const gone = way === 'closed' ? page.waitForEvent('close') : Promise.resolve()
    await leave(page)
    await gone

    const again = await context.newPage()
    await again.goto(PATH)
    await expect.poll(() => heldOf(again)).toContain('Typed just before.')
    await expect(lineOf(again)).toBeVisible()
    expect(asked).toEqual([])
  })
}

// Fails without: a new case's edits kept, leaving by a link unasked, its row in the list, and "Open" leading to its line.
test('a case begun and left by a link is found in the list, opened, continued and saved', async ({ page }) => {
  const { asked } = recordsDialogs(page)
  await page.goto(NEW_CASE)
  await field(page, 'Its id').fill('kept-1')
  await field(page, 'Turn 1').fill('Where is my order?')
  await page.getByRole('button', { name: 'Add a check', exact: true }).click()
  await page.getByRole('combobox', { name: 'Check', exact: true }).selectOption('is_fixed')
  await groupOf(page, 'Good example 1').getByRole('textbox', { name: 'Its text', exact: true }).fill('On its way.')
  await groupOf(page, 'Good example 1').getByRole('checkbox', { name: "The flow's own fixed text" }).check()
  await groupOf(page, 'Bad example 1').getByRole('textbox', { name: 'Its text', exact: true }).fill('No idea.')
  await page.getByRole('banner').getByRole('link', { name: 'Flows', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/flows$/)
  expect(asked).toEqual([])

  await markOf(page).click()
  await expect(rowsOf(page)).toHaveCount(1)
  await expect(rowsOf(page)).toContainText('A case of Cased')
  await rowsOf(page).getByRole('link', { name: /^Open/ }).click()
  await expect(lineOf(page)).toContainText('There is an unsaved new case from today, ')
  await expect(field(page, 'Turn 1')).toHaveCount(0)

  await pressLine(page, 'Continue')
  await expect(field(page, 'Turn 1')).toHaveValue('Where is my order?')
  await expect(page.getByRole('heading', { level: 1 })).toBeFocused()
  await page.getByRole('button', { name: 'Save the case', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`${CASES}$`))
  await expect(markOf(page)).toHaveCount(0)
  expect(await drafts(page)).toEqual([])
})

/**
 * Version 1 with an edit of it kept, and a second page of the same person with that edit continued and on its agent.
 * Each test that saves the first page's edit gives words of its own: a save of what is a version already makes none.
 */
async function openedInTwo(context: BrowserContext, page: Page, words = 'From the first page.'): Promise<Page> {
  await agent(page)
  await instructions(page).fill(`${ORIGINAL} ${words}`)
  await kept(page)
  const other = await context.newPage()
  await other.goto(PATH)
  await pressLine(other, 'Continue')
  await choose(other, 'answer')

  return other
}

// Fails without: a page told of the other tab's write and removal, and asking as it is left once its edits are not kept.
test('two pages of one version: a write and a save in one are said in the other, which then asks as it is left', async ({ context, page }) => {
  const other = await openedInTwo(context, page)
  await instructions(other).fill(`${ORIGINAL} From the second page.`)
  await expect(page.getByText(/^Another tab changed the kept edits of this version at \d\d:\d\d\. What is kept is that tab's\.$/)).toBeVisible()

  await saveOf(other).click()
  await expect(page.getByText('The kept edits of this version were removed in another tab. This page still holds them.', { exact: true })).toBeVisible()
  await expect(instructions(page)).toHaveValue(`${ORIGINAL} From the first page.`)

  const { asked } = recordsDialogs(page)
  await page.getByRole('banner').getByRole('link', { name: 'Runs', exact: true }).click()
  await expect.poll(() => asked).toEqual(['Leave without saving? Your edits to version 1 are not stored.'])
})

// Fails without: the edits another tab wrote last left where they are by this one's save, and found in the list.
test('a save in one of two pages leaves the edits the other wrote last, though that one is closed', async ({ context, page }) => {
  const other = await openedInTwo(context, page, 'Saved over the edits of another page.')
  await instructions(other).fill(`${ORIGINAL} Last, from the second page.`)
  await kept(other)
  await other.close()

  await saveOf(page).click()
  await expect(page).not.toHaveURL(new RegExp(`${PATH}$`))
  await page.goto('/plexus/unsaved')
  await expect(rowsOf(page)).toHaveCount(1)
  expect(await heldOf(page)).toContain('Last, from the second page.')
})

// Fails without: a write that waits for its two seconds dropped when another tab removes the draft, so that leaving does not write it back.
test('a save in one of two pages drops the write the other had waiting, even as that one is left at once', async ({ context, page }) => {
  const other = await openedInTwo(context, page)
  await instructions(other).fill(`${ORIGINAL} Waiting in the second page.`)

  await saveOf(page).click()
  await expect.poll(() => drafts(page)).toEqual([])

  recordsDialogs(other, 'accept')
  const gone = other.waitForEvent('close')
  await other.close({ runBeforeUnload: true })
  await gone
  expect(await drafts(page)).toEqual([])
})

// Fails without: the draft kept under the person the page was served to, so that it comes back after a session ended and is shown to nobody else.
// The demo has no login: the ended session is the answer of a save, and another person is another key in the page's data block.
test('after a session ended the edits are offered again to the same person, and to nobody else', async ({ context, page }) => {
  await page.route('**/plexus/api/flows/editable/versions', (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 419, json: { message: 'CSRF token mismatch.' } }) : route.fallback()))
  await agent(page)
  await instructions(page).fill(`${ORIGINAL} Before the session ended.`)
  await saveOf(page).click()
  await expect(page.getByText('Your session has ended: reload the page to save. Your edits are still here.', { exact: true })).toBeVisible()

  await page.reload()
  await expect(lineOf(page)).toBeVisible()
  await pressLine(page, 'Continue')
  await choose(page, 'answer')
  await expect(instructions(page)).toHaveValue(`${ORIGINAL} Before the session ended.`)

  const stranger = await context.newPage()
  await servedAs(stranger, 'somebodyelse')
  await stranger.goto(PATH)
  await choose(stranger, 'answer')
  await expect(instructions(stranger)).toHaveValue(ORIGINAL)
  await expect(lineOf(stranger)).toHaveCount(0)
  await expect(markOf(stranger)).toHaveCount(0)
  await stranger.goto('/plexus/unsaved')
  await expect(stranger.getByText('No unsaved edits are kept in this browser.', { exact: true })).toBeVisible()
})

// Fails without: nothing written and the question asked where the host keeps no edits.
test('where the host turns the keeping off, nothing is written and leaving asks', async ({ page }) => {
  await servedAs(page, null)
  const { asked } = recordsDialogs(page)
  await agent(page)
  await instructions(page).fill(`${ORIGINAL} Not to be kept.`)
  await page.getByRole('banner').getByRole('link', { name: 'Runs', exact: true }).click()
  await expect.poll(() => asked).toEqual(['Leave without saving? Your edits to version 1 are not stored.'])
  await expect(page).toHaveURL(new RegExp(`${PATH}$`))
  await expect(markOf(page)).toHaveCount(0)
  expect(await drafts(page)).toEqual([])
})

const fillStorage = async (page: Page): Promise<void> => {
  await page.evaluate(() => {
    for (let size = 1 << 20, at = 0; size >= 1; at++) {
      try {
        localStorage.setItem(`fill-${at}`, 'x'.repeat(size))
      } catch {
        size >>= 1
      }
    }
  })
}

const NOT_KEPT = 'This browser could not keep these edits: its storage is full or turned off. They are held only while this page is open.'

// Fails without: the storage's refusal said on the page, leaving asked again, and no error thrown.
for (const [state, broken] of [
  ['full', fillStorage],
  ['turned off', async (page: Page) => {
    await page.addInitScript(() => Object.defineProperty(window, 'localStorage', { get: () => { throw new DOMException('denied', 'SecurityError') } }))
    await page.reload()
    await choose(page, 'answer')
  }],
] as const) {
  test(`where the storage is ${state}, the page says that the edits are not kept and asks as they are left`, async ({ page }) => {
    const thrown: string[] = []
    page.on('pageerror', (error) => thrown.push(error.message))
    const { asked } = recordsDialogs(page)
    await agent(page)
    await broken(page)
    await instructions(page).fill(`${ORIGINAL} Nowhere to go.`)
    await expect(page.getByText(NOT_KEPT, { exact: true })).toBeVisible()
    await page.getByRole('banner').getByRole('link', { name: 'Runs', exact: true }).click()
    await expect.poll(() => asked).toEqual(['Leave without saving? Your edits to version 1 are not stored.'])
    expect(thrown).toEqual([])
  })
}

/** Each form whose edits are kept: its address, a box of it, and what is typed there. */
const FORMS = [
  // A stored case is drawn for reading while its line waits, a new document has nothing to show, and the settings' boxes take no typing.
  { place: 'case', path: `${CASES}/declining-1`, label: 'Turn 1', typed: 'What does a berth cost?', waits: 'gone' },
  { place: 'case set', path: '/plexus/flows/cased/case-set', label: 'Each case is played', typed: '7' },
  { place: 'fences', path: '/plexus/flows/fenced/fences', label: 'A day', typed: '2' },
  { place: 'skill', path: '/plexus/skills/office-hours/edit', label: 'What it is for, and when to load it', typed: 'When the office is open.' },
  { place: 'knowledge base', path: '/plexus/knowledge/harbour-office/edit', label: 'Description', typed: 'What the office says of itself.' },
  { place: 'document', path: '/plexus/knowledge/harbour-office/documents/new', label: 'Name', typed: 'Tides.md', waits: 'gone' },
  { place: 'settings', path: '/plexus/settings', label: 'Runs are kept, days', typed: '120', waits: 'readonly' },
  { place: 'time', path: '/plexus/schedules?time=order-note/morning', label: 'Name', typed: 'evening' },
] as const

type Waits = 'off' | 'gone' | 'readonly'

/** The window of these tests, given back after a state is shown at every width. */
const WINDOW = { back: { width: 1280, height: 900 } }

const box = (page: Page, label: string) => page.getByLabel(label, { exact: true })

// Fails without: each form's edits kept and offered, its fields off while the line waits, the line and what it shows within every width, and the focus kept on the page.
for (const { place, path, label, typed, ...form } of FORMS) {
  const waits: Waits = 'waits' in form ? form.waits : 'off'

  test(`the ${place}: kept edits wait with the fields off, are continued, shown and discarded`, async ({ page }) => {
    test.slow()
    const { asked } = recordsDialogs(page, 'accept')
    await page.goto(path)
    const before = await box(page, label).inputValue()
    await box(page, label).fill(typed)
    await kept(page)
    await page.setViewportSize({ width: 375, height: 812 })
    expect(await sideways(page), 'the foot wraps').toBeLessThanOrEqual(0)

    // Opened anew by the address: a time's dialog leaves it.
    await page.goto(path)
    await expect(lineOf(page)).toContainText('kept in this browser.')

    if (waits === 'gone') {
      await expect(box(page, label)).toHaveCount(0)
    } else {
      await expect(box(page, label)).toHaveValue(before)
      await (waits === 'off' ? expect(box(page, label)).toBeDisabled() : expect(box(page, label)).toHaveAttribute('readonly', ''))
    }

    // The mockup's box: the ground with a strong line, no sign, and the list's buttons of 28 px.
    const line = lineOf(page).locator(':scope > div').first()
    await expect(line).toHaveCSS('background-color', 'rgb(250, 250, 250)')
    await expect(line).toHaveCSS('border-top-color', 'rgb(161, 161, 170)')
    await expect(line.locator('svg')).toHaveCount(0)
    await expect(lineOf(page).getByRole('button', { name: 'Continue', exact: true })).toHaveCSS('height', '28px')

    if (waits === 'off') {
      const inside = await page.locator('fieldset:disabled').locator('input:not([type="checkbox"], [type="radio"]), select, textarea, button').all()
      const saves = await page.getByRole('button', { name: /^Save/ }).all()
      expect(inside.length).toBeGreaterThan(0)
      expect(saves.length).toBeGreaterThan(0)

      for (const control of [...inside, ...saves]) {
        await expect(control).toHaveCSS('background-color', 'rgb(244, 244, 245)')
        await expect(control).toHaveCSS('color', 'rgb(82, 82, 91)')
      }
    }

    await atEveryWidth(page, `${place}, the line`, WINDOW)

    await pressLine(page, 'Continue')
    await expect(box(page, label)).toHaveValue(typed)
    await expect(lineOf(page)).toHaveCount(0)
    await expect(place === 'time' ? box(page, 'Name') : page.getByRole('heading', { level: 1 })).toBeFocused()
    expect(asked, 'nothing was asked so far').toEqual([])

    // Written again, so the reload has nothing left to write over the other shape.
    await kept(page)
    await outdated(page)
    await page.goto(path)
    await pressLine(page, 'Show them')
    await expect(page.getByRole('heading', { name: 'The edits, as they were kept', level: 3 })).toBeVisible()
    await atEveryWidth(page, `${place}, the edits shown`, WINDOW)
    await pressLine(page, 'Discard')
    expect(asked.at(-1)).toEqual(DISCARD)
    expect(await drafts(page)).toEqual([])
    await expect(lineOf(page)).toHaveCount(0)
  })
}

/** What stands under the line in the forms where something does. */
const UNDER = [
  { at: FORMS[5], under: (page: Page) => page.getByRole('heading', { name: 'What a node is sent', exact: true }) },
  { at: FORMS[6], under: (page: Page) => page.getByRole('heading', { name: "The application's wiring", exact: true }) },
  { at: FORMS[7], under: (page: Page) => page.getByRole('button', { name: 'Save the time', exact: true }), drawn: (page: Page) => expect(page.getByText(/^Its next three: /)).toBeVisible() },
]

for (const { at, under, drawn } of UNDER as readonly { at: (typeof FORMS)[number]; under: (page: Page) => Locator; drawn?: (page: Page) => Promise<void> }[]) {
  // Fails without: the place of "Kept in this browser at …" held from the first edit, so the line moves what is under it as it comes.
  test(`the ${at.place}: what stands under the line stays where it is as the edits are kept`, async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await page.clock.install()
    await page.goto(at.path)
    await expect(box(page, at.label)).toBeEditable()
    // What a form reads as it opens is drawn first: it would move what stands under it, whenever it comes.
    await drawn?.(page)
    await staysAsKept(page, under(page), () => box(page, at.label).fill(at.typed))
  })
}

const READ_CASES = /\/plexus\/api\/flows\/cased\/cases$/

// Fails without: the kept edits of a thing that is gone or not to be changed read and discarded, and no form opened for them.
for (const [state, change, sentence] of [
  ['gone', (body: { set: { cases: { id: string }[] } }) => (body.set.cases = body.set.cases.filter(({ id }) => id !== 'declining-1')), 'to a case no longer there.'],
  ['no longer the person\'s to change', (body: { can_change: boolean }) => (body.can_change = false), 'You may no longer change it.'],
] as const) {
  test(`kept edits of a case that is ${state} are shown to be read and discarded, not put into a form`, async ({ page }) => {
    recordsDialogs(page, 'accept')
    await page.goto(`${CASES}/declining-1`)
    await field(page, 'Turn 1').fill('Kept, and then the case went.')
    await kept(page)

    await page.route(READ_CASES, (route) => changed(route, change as (body: never) => void))
    await page.reload()
    await expect(lineOf(page).locator('p, [role="status"]').first()).toContainText(sentence)
    await expect(page.getByRole('button', { name: 'Continue', exact: true })).toHaveCount(0)
    await expect(field(page, 'Turn 1')).toHaveCount(0)
    await atEveryWidth(page, `a case ${state}`, WINDOW)
    await pressLine(page, 'Show them')
    await expect(page.getByRole('main')).toContainText('Kept, and then the case went.')
    await pressLine(page, 'Discard')
    expect(await drafts(page)).toEqual([])
  })
}

// Fails without: "Cancel" asking and keeping the form on a no, and the draft gone and the form closed on a yes.
test('Cancel asks before the kept edits go, and leaves them on a no', async ({ page }) => {
  const { asked, answerWith } = recordsDialogs(page)
  await page.goto('/plexus/skills/office-hours/edit')
  await field(page, 'What it is for, and when to load it').fill('Typed and then given up.')
  await kept(page)
  await page.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/skills\/office-hours\/edit$/)
  expect(asked).toEqual([DISCARD])
  expect(await drafts(page)).toHaveLength(1)

  answerWith('accept')
  await page.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(page).toHaveURL(/\/plexus\/skills\/office-hours$/)
  expect(await drafts(page)).toEqual([])
})

// Fails without: Escape in the dialog asking, the dialog kept on a no, and the focus left on the page after it closes, after "Continue" and after "Discard".
test('in a time\'s dialog Escape asks, and the focus stays on the page after Continue, Discard and Escape', async ({ page }) => {
  const { asked, answerWith } = recordsDialogs(page)
  const focused = () => page.evaluate(() => (document.activeElement === document.body ? 'body' : (document.activeElement?.textContent || document.activeElement?.id || document.activeElement?.tagName || '').trim()))
  const opener = page.getByRole('button', { name: /^Edit/ }).first()

  await page.goto('/plexus/schedules')
  await opener.click()
  const dialog = dialogOf(page)
  await field(page, 'Name').fill('evening')
  await kept(page)

  await page.keyboard.press('Escape')
  await expect(dialog).toBeVisible()
  await expect(field(page, 'Name')).toHaveValue('evening')
  // A second Escape within a quarter of a second of the question is taken for the first one's repeat.
  await page.waitForTimeout(400)
  await page.keyboard.press('Escape')
  await expect(dialog).toBeVisible()
  expect(asked, 'a second Escape asks again').toHaveLength(2)

  answerWith('accept')
  await page.waitForTimeout(400)
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(opener).toBeFocused()
  expect(await drafts(page)).toEqual([])

  await opener.click()
  await field(page, 'Name').fill('later')
  await kept(page)
  await page.reload()
  await opener.click()
  await expect(lineOf(page)).toBeVisible()
  await pressLine(page, 'Continue')
  await expect(field(page, 'Name')).toBeFocused()

  await page.reload()
  await opener.click()
  await pressLine(page, 'Discard')
  await expect(field(page, 'Name')).toBeFocused()
  await expect(lineOf(page)).toHaveCount(0)
  expect(await focused()).not.toBe('body')
  expect(await drafts(page)).toEqual([])
})

// Fails without: a save after a second "Continue" sending what the box shows; it would send the order the edits were made over.
test('a time continued twice after another person saved the same order sends what its boxes show', async ({ context, page }) => {
  const { path } = FORMS[7]
  const order = (on: Page) => dialogOf(on).getByRole('textbox', { name: /^order/ })
  const saveTime = (on: Page) => dialogOf(on).getByRole('button', { name: 'Save the time', exact: true })
  const isTimes = (request: Request) => request.method() === 'PUT' && request.url().endsWith('/plexus/api/flows/order-note/schedules')
  await page.goto(path)
  await order(page).fill('2001')
  await box(page, 'At').fill('09:30')
  await kept(page)
  await page.close()

  const other = await context.newPage()
  await servedAs(other, 'somebodyelse')
  await other.goto(path)
  await order(other).fill('2001')
  await saveTime(other).click()
  await expect(dialogOf(other)).toHaveCount(0)
  await other.close()

  const again = await context.newPage()

  // Only the first line says it: continued, the edits are kept against what is stored now.
  for (const says of [/have been saved since/, /kept in this browser\.ContinueDiscard$/]) {
    await again.goto(path)
    await expect(lineOf(again)).toHaveText(says)
    await pressLine(again, 'Continue')
    await expect(order(again)).toHaveValue('2001')
    await expect(box(again, 'At')).toHaveValue('09:30')
  }

  const sent = again.waitForRequest(isTimes)
  await saveTime(again).click()
  expect((await sent).postDataJSON()).toMatchObject({ schedules: [{ name: 'morning', cron: '30 9 * * *', input: { order: 2001, tone: 'warm', tags: ['late', 'fragile'] } }] })
  await expect(dialogOf(again)).toHaveCount(0)
  expect(await drafts(again)).toEqual([])
  await again.goto(path)
  await expect(order(again)).toHaveValue('2001')
})

// Fails without: the texts kept of rows that cannot be sent following a rename; the version saved would read the node that has the old id now.
test('rows of one name read the renamed node still, where another node took its id', async ({ page }) => {
  const data = panelGroupOf(page, 'Data')
  const names = data.getByLabel('Name', { exact: true })
  const renamed = async (from: string, to: string): Promise<void> => {
    await choose(page, from)
    await openConnections(page)
    await idField(page).fill(to)
    await panelOf(page).getByRole('button', { name: 'Rename', exact: true }).click()
    await expect(panelOf(page).getByRole('heading', { name: to, level: 2 })).toBeVisible()
  }

  // Wide enough for the small map to cover no card.
  await page.setViewportSize({ width: 1920, height: 1080 })
  await page.goto(PATH)
  await choose(page, 'answered')

  for (const [index, text] of ['{{ nodes.answer.structured.text }}', 'As it is.'].entries()) {
    await data.getByRole('button', { name: 'Add a value', exact: true }).click()
    await names.nth(index).fill('said')
    await typeInto(data.getByRole('textbox', { name: 'said', exact: true }).nth(index), text)
  }
  await expect(data.getByText('Two values are named said.', { exact: true })).toBeVisible()

  await renamed('answer', 'writer')
  await renamed('route', 'answer')
  await kept(page)
  expect(await heldOf(page)).not.toContain('nodes.answer.structured')
  await page.reload()
  await pressLine(page, 'Continue')
  await choose(page, 'answered')
  await names.nth(1).fill('more')

  const sent = page.waitForRequest(isSave)
  await saveOf(page).click()
  const { graph } = (await sent).postDataJSON() as { graph: { nodes: { id: string; config: Record<string, unknown> }[] } }
  expect(graph.nodes.find((node) => node.id === 'answered')!.config.data).toEqual({ said: '{{ nodes.writer.structured.text }}', more: 'As it is.' })
  await expect(page.getByRole('heading', { level: 1, name: /, version ([2-9]|\d\d)$/ })).toBeVisible()
})

// Fails without: "Cancel" outside the fields that are off; pressed while the line waits it would do nothing.
test('"Cancel" leaves a form whose line waits, asks nothing and keeps the edits', async ({ page }) => {
  const { path, label, typed } = FORMS[3]
  const { asked } = recordsDialogs(page)
  const cancel = page.getByRole('button', { name: 'Cancel', exact: true })
  const save = page.getByRole('button', { name: 'Save the skill', exact: true })
  /** How far under the form's last box each button stands. */
  const under = async (): Promise<number[]> => {
    const box = (await page.locator('main form').getByRole('textbox').last().boundingBox())!

    return Promise.all([cancel, save].map(async (button) => Math.round((await button.boundingBox())!.y - box.y)))
  }

  await page.goto(path)
  await field(page, label).fill(typed)
  await kept(page)
  const asDrawn = await cancel.evaluate((one) => [getComputedStyle(one).color, getComputedStyle(one).backgroundColor])
  await page.reload()
  await expect(lineOf(page)).toBeVisible()
  await expect(cancel).toBeEnabled()
  await expect(save).toBeDisabled()
  expect(await cancel.evaluate((one) => [getComputedStyle(one).color, getComputedStyle(one).backgroundColor])).toEqual(asDrawn)
  const waiting = await under()

  await pressLine(page, 'Continue')
  await expect(save).toBeEnabled()
  expect(await under(), 'the foot stands where it stood').toEqual(waiting)

  await page.reload()
  await cancel.click()
  await expect(page).toHaveURL(/\/plexus\/skills\/office-hours$/)
  expect(asked).toEqual([])
  expect(await heldOf(page)).toContain(typed)
})

// Fails without: a new time's fields left undrawn until its line is answered, its heading, line and "Cancel" fitting every width.
test('a new time\'s dialog shows its line alone until it is answered', async ({ page }) => {
  test.slow()
  await page.goto('/plexus/schedules?time=~new')
  await field(page, 'Name').fill('evening')
  await kept(page)
  await page.goto('/plexus/schedules?time=~new')

  const dialog = dialogOf(page)
  await expect(lineOf(page)).toContainText('There is an unsaved new ')
  await expect(dialog.getByRole('heading', { level: 2 })).toBeVisible()
  await expect(dialog.locator('input, select, textarea')).toHaveCount(0)
  await expect(dialog.getByRole('button', { name: 'Cancel', exact: true })).toBeEnabled()
  await atEveryWidth(page, 'a new time, its line alone', WINDOW)

  await pressLine(page, 'Continue')
  await expect(field(page, 'Name')).toHaveValue('evening')
})

// Fails without: the text a number box cannot send kept as such, so that the box comes back empty, says so and blocks the save.
test('a number box holding what is no number comes back empty, says so and holds the save', async ({ page }) => {
  const tokens = () => panelOf(page).getByLabel('Max tokens', { exact: true })
  await agent(page)
  await openGroup(page, 'Model')
  await tokens().click()
  // A browser drops a letter other than "e" from a number box, so "12a" arrives as 12 and only "12e" is no number.
  await page.keyboard.type('12e')
  await expect(panelOf(page).getByText('This is not a number.', { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
  await kept(page)
  await page.reload()
  await pressLine(page, 'Continue')
  await choose(page, 'answer')
  await openGroup(page, 'Model')
  await expect(tokens()).toHaveValue('')
  await expect(panelOf(page).getByText('This is not a number.', { exact: true })).toBeVisible()
  await expect(saveOf(page)).toHaveAttribute('aria-disabled', 'true')
})

/** A version made of the first one's words by another person's page, which sees no draft of this one: the new version's address. */
async function savedByAnother(context: BrowserContext): Promise<string> {
  const other = await context.newPage()
  await servedAs(other, 'somebodyelse')
  await agent(other)
  await instructions(other).fill(`${ORIGINAL} ${Date.now()}`)
  await saveOf(other).click()
  await expect(other.getByRole('heading', { level: 1, name: /, version ([2-9]|\d\d)$/ })).toBeVisible()
  const address = other.url()
  await other.close()

  return address
}

/** As openedInTwo, with the second page's edit written. */
async function keptInTwo(context: BrowserContext, page: Page): Promise<Page> {
  const other = await openedInTwo(context, page)
  // Words of no version yet, so that a save of this page makes one.
  await instructions(other).fill(`${ORIGINAL} From the second page, ${Date.now()}.`)
  await kept(other)

  return other
}

const keptAndReloaded = async (page: Page): Promise<void> => {
  await agent(page)
  await instructions(page).fill(`${ORIGINAL} For the line.`)
  await kept(page)
  await page.reload()
}

/** What the canvas, and a form saved since, say of kept edits, each with the way to it. */
const STATES: { state: string; reach: (page: Page, context: BrowserContext) => Promise<void> }[] = [
  {
    state: 'the line of this version',
    reach: async (page) => {
      await keptAndReloaded(page)
      await expect(lineOf(page)).toContainText('There are unsaved edits to this version from today, ')
    },
  },
  {
    state: 'the edits of another shape, shown',
    reach: async (page) => {
      await keptAndReloaded(page)
      await outdated(page)
      await page.reload()
      await pressLine(page, 'Show them')
      await expect(page.getByRole('heading', { name: 'The edits, as they were kept', level: 3 })).toBeVisible()
    },
  },
  {
    state: 'the line of another version',
    reach: async (page, context) => {
      await keptAndReloaded(page)
      await page.goto(await savedByAnother(context))
      await expect(lineOf(page)).toContainText('Version 1 has unsaved edits from today, ')
      await expect(lineOf(page).getByRole('button', { name: 'Open version 1', exact: true })).toBeVisible()
    },
  },
  {
    state: 'the line of a version saved since',
    reach: async (page, context) => {
      await keptAndReloaded(page)
      await savedByAnother(context)
      await page.reload()
      await expect(lineOf(page)).toContainText(/Version \d+ has been saved since\. Saving these edits makes version \d+\./)
    },
  },
  {
    state: 'the line of a form saved since',
    reach: async (page) => {
      await page.goto('/plexus/skills/office-hours/edit')
      await field(page, 'What it is for, and when to load it').fill('For the line.')
      await kept(page)
      await overtaken(page)
      await page.reload()
      await expect(lineOf(page)).toContainText('This skill has been saved since. Continuing shows it as you left it')
    },
  },
  {
    state: 'that the edits could not be kept',
    reach: async (page) => {
      await agent(page)
      await fillStorage(page)
      await instructions(page).fill(`${ORIGINAL} Nowhere to go.`)
      await expect(page.getByText(NOT_KEPT, { exact: true })).toBeVisible()
    },
  },
  {
    state: 'that another tab changed the kept edits',
    reach: async (page, context) => {
      await keptInTwo(context, page)
      await expect(page.getByText(/^Another tab changed the kept edits of this version at /)).toBeVisible()
    },
  },
  {
    state: 'that another tab removed the kept edits',
    reach: async (page, context) => {
      const other = await keptInTwo(context, page)
      await saveOf(other).click()
      await expect(page.getByText('The kept edits of this version were removed in another tab. This page still holds them.', { exact: true })).toBeVisible()
    },
  },
]

// Fails without: each of these lines and sentences within every width, their words and buttons read by axe.
for (const { state, reach } of STATES) {
  test(`the page saying ${state} fits every width`, async ({ context, page }) => {
    test.slow()
    await reach(page, context)
    await atEveryWidth(page, state, WINDOW)
  })
}

// Fails without: the picker and the browser's back leaving the edits kept and offered, with no question.
test('another version opened by the picker, and the browser\'s back, leave with no question', async ({ context, page }) => {
  const newer = await savedByAnother(context)
  const { asked } = recordsDialogs(page)
  await agent(page)
  await instructions(page).fill(`${ORIGINAL} Before the picker.`)
  await page.getByLabel('Version', { exact: true }).selectOption(newer.split('/').at(-1)!)
  await page.getByRole('button', { name: 'Open', exact: true }).click()
  await expect(page).toHaveURL(newer)
  await expect(lineOf(page)).toContainText('Version 1 has unsaved edits from today, ')
  expect(await heldOf(page)).toContain('Before the picker.')

  await pressLine(page, 'Open version 1')
  await pressLine(page, 'Continue')
  await choose(page, 'answer')
  await instructions(page).fill(`${ORIGINAL} Before the back.`)
  await page.goBack()
  await expect(page).toHaveURL(newer)
  await expect(lineOf(page)).toContainText('Version 1 has unsaved edits from today, ')
  expect(await heldOf(page)).toContain('Before the back.')
  expect(asked).toEqual([])
})

/** A draft of each of these, begun by typing: what the list and the head's mark then count. */
async function threeKept(page: Page): Promise<void> {
  for (const { path, label, typed } of [FORMS[0], FORMS[3], FORMS[6]]) {
    await page.goto(path)
    await box(page, label).fill(typed)
    await kept(page)
  }
}

// Fails without: the head's mark with its count, the list and its rows within every width, and the mark a row of the menu under the fold.
test('the head\'s mark and the list of three fit every width', async ({ page }) => {
  await threeKept(page)
  await page.goto('/plexus/unsaved')
  await expect(rowsOf(page)).toHaveCount(3)
  await expect(markOf(page)).toHaveText(/Unsaved edits\s*3/)
  // As the mockup draws it: one card holds the heading and the rows, its buttons are 28 px, and the current mark has no line under it.
  const card = page.getByRole('main').locator('.rounded-xl', { has: page.getByRole('heading', { level: 1 }) })
  await expect(card.getByRole('listitem')).toHaveCount(3)
  await expect(rowsOf(page).first().getByRole('button', { name: /^Discard/ })).toHaveCSS('height', '28px')
  await expect(rowsOf(page).first().getByRole('link', { name: /^Open/ })).toHaveCSS('height', '28px')
  await expect(markOf(page)).toHaveAttribute('aria-current', 'page')
  // No shadow to be seen: Tailwind writes "none" as layers of nothing.
  await expect(markOf(page)).toHaveCSS('box-shadow', /^(none|rgba\(0, 0, 0, 0\) 0px 0px 0px 0px(, rgba\(0, 0, 0, 0\) 0px 0px 0px 0px)*)$/)
  await atEveryWidth(page, 'the list', WINDOW)

  await page.setViewportSize({ width: 375, height: 812 })
  await openSections(page)
  await expect(markOf(page)).toBeVisible()
  await scan(page)
  expect(await sideways(page)).toBeLessThanOrEqual(0)
})

// Fails without: the mark standing after the sections in one row just above the fold. A host's way back is left out: beside it the head takes two rows.
test('the head with the mark stays one row from the fold up', async ({ page }) => {
  await threeKept(page)
  await page.goto('/plexus/flows')
  await expect(markOf(page)).toBeVisible()
  const heights: [number, number][] = []

  for (const width of [1000, 1024, 1100, 1152, 1200, 1280]) {
    await page.setViewportSize({ width, height: 800 })
    await atRest(page)
    heights.push([width, (await page.getByRole('banner').boundingBox())!.height])
  }
  expect(heights.filter(([, height]) => height > 64)).toEqual([])
})
