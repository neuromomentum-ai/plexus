import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { ApiError } from '../api'
import Schedules from './Schedules.vue'
import type { ScheduleEntry, SchedulesFlow, SchedulesRead } from '../types'
import { MISFIT_WARNING, TIMES_QUEUE, TIMES_READ_AGAIN, TIMES_UNREAD, TIMES_UNSHOWN, configuredAt, mountsApps, LinkStub, NoLinkStub } from '../testing'
import { buttonNamed, pressing, questionOf, storedOf, submitting } from './testing'

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post, put }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const entry = (name: string, change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name, cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'UTC', on: true, last: null, next: '2026-12-13T07:00:00+00:00', fault: null, input: {}, missed: null, ...change,
})
const flow = (slug: string, name: string, schedules: ScheduleEntry[], change: Partial<SchedulesFlow> = {}): SchedulesFlow => ({
  slug, name, active: 1, kind: 'trigger.schedule', asleep: null, stamp: 'a', schedules, ...change,
})
const read = (change: Partial<SchedulesRead> = {}): SchedulesRead => ({
  scheduler: { known: true, ran_at: '2026-12-12T18:00:00+00:00', now: '2026-12-12T18:00:40+00:00' },
  queue: null, can: { trigger: true }, flows: [flow('daily-news', 'Daily news', [entry('morning')])], ...change,
})

let root: HTMLElement

beforeEach(() => {
  // A browser's clock ten minutes ahead of the server's: no age is read from it.
  vi.useFakeTimers({ now: new Date('2026-12-12T18:10:40Z') })
  configuredAt()
  get.mockReset()
  post.mockReset().mockResolvedValue({ words: 'Every day at 08:00', next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC'] })
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
})

afterEach(() => {
  vi.useRealTimers()
})

const { mount, unmount } = mountsApps()

async function opened(answer: SchedulesRead): Promise<void> {
  get.mockResolvedValue(answer)
  // The page's heading is looked for in the page's main.
  ;({ root } = mount({ render: () => h(Schedules) }, { tag: 'main', attach: 'replace', before: (app) => app.component('RouterLink', LinkStub) }))
  await vi.advanceTimersByTimeAsync(0)
  await nextTick()
}

const said = () => (root.textContent ?? '').replace(/\s+/g, ' ')

describe('Schedules', () => {
  it('reads the times and shows the sign, the list and the counts, with no button for one who may not set times', async () => {
    await opened(read({ can: { trigger: false } }))

    expect(get.mock.calls.map(([path]) => path)).toEqual(['schedules'])
    expect(root.querySelector('h1')?.textContent).toBe('Schedules')
    expect(said()).toContain('The scheduler ran 40 seconds ago.')
    expect(root.querySelectorAll('tbody tr')).toHaveLength(1)
    expect(said()).toContain('1 time in 1 flow: 1 on.')
    expect(root.querySelectorAll('button')).toHaveLength(0)
  })

  // Fails without: the ticker that counts from the read; the age would stand still between two reads.
  it('counts the age on from the read, and reads again each minute', async () => {
    await opened(read())
    await vi.advanceTimersByTimeAsync(15_000)
    expect(said()).toContain('The scheduler ran 55 seconds ago.')
    expect(get).toHaveBeenCalledTimes(1)

    get.mockResolvedValue(read({ scheduler: { known: true, ran_at: '2026-12-12T18:01:00+00:00', now: '2026-12-12T18:01:40+00:00' } }))
    await vi.advanceTimersByTimeAsync(45_000)
    expect(get).toHaveBeenCalledTimes(2)
    expect(said()).toContain('The scheduler ran 40 seconds ago.')
  })

  // Fails without: the poll that only a tab in sight keeps; a hidden one would read on, and one shown again would wait.
  it('reads nothing while its tab is hidden, and at once when it is shown again', async () => {
    const show = (state: 'hidden' | 'visible') => {
      Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
      document.dispatchEvent(new Event('visibilitychange'))

      return vi.advanceTimersByTimeAsync(0)
    }

    try {
      await opened(read())
      await show('hidden')
      await vi.advanceTimersByTimeAsync(120_000)
      expect(get).toHaveBeenCalledTimes(1)

      await show('visible')
      expect(get).toHaveBeenCalledTimes(2)
    } finally {
      Reflect.deleteProperty(document, 'visibilityState')
    }
  })

  // Fails without: the bound on the time counted since a read; reads that fail would call a healthy scheduler late.
  it('never calls the scheduler late because the page could not read again, and says that it could not', async () => {
    await opened(read())
    get.mockRejectedValue(new ApiError(500))
    await vi.advanceTimersByTimeAsync(600_000)

    expect(said()).toContain('The scheduler ran 1 minute ago.')
    expect(said()).not.toContain('last ran')
    expect(said()).toContain('What this page shows was read at')
    expect(root.querySelectorAll('tbody tr')).toHaveLength(1)
  })

  it("says the queue's sentence, and beside it only that there is no next time", async () => {
    await opened(read({ queue: TIMES_QUEUE, flows: [flow('daily-news', 'Daily news', [entry('morning', { next: null })])] }))

    expect(said()).toContain(TIMES_QUEUE)
    expect(root.querySelector('tbody td:nth-child(4)')?.textContent?.trim()).toBe('None')
  })

  // Fails without: the sign asked whether it says the queue's sentence; nothing on the page would say why there is no next time.
  it.each([
    ['cannot tell when the scheduler ran', { known: false, ran_at: null }],
    ['says that it never ran', { known: true, ran_at: null }],
    ['says that it is late', { known: true, ran_at: '2026-12-12T17:00:00+00:00' }],
  ])('says in the row that the times cannot run when the sign %s', async (_, scheduler) => {
    await opened(read({ scheduler: { ...scheduler, now: '2026-12-12T18:00:40+00:00' }, queue: TIMES_QUEUE, flows: [flow('daily-news', 'Daily news', [entry('morning', { next: null })])] }))

    expect(said()).not.toContain(TIMES_QUEUE)
    expect(root.querySelector('tbody td:nth-child(4)')?.textContent?.trim()).toBe('None while the times cannot run')
  })

  // Fails without: the line under the counts, its second sentence kept to one who may set times, and none where no time is listed.
  it('says under the counts how the list is ordered, and to one who may set times that a change works at once', async () => {
    const order = 'Times that need you stand first, then the soonest.'
    const under = () => [...root.querySelectorAll('p')].map((p) => p.textContent ?? '').filter((line) => line.startsWith('Times that need you'))

    await opened(read())
    expect(under()).toEqual([`${order} A change made here works at once, with no new version.`])

    for (const [answer, lines] of [[read({ can: { trigger: false } }), [order]], [read({ flows: [flow('stock-check', 'Stock check', [])] }), []]] as const) {
      unmount()
      await opened(answer)
      expect(under()).toEqual(lines)
    }
  })

  it('says under the list which flows could not be read, each a link to its own page', async () => {
    const lost = (slug: string, name: string) => flow(slug, name, [], { stamp: '' })
    await opened(read({ flows: [flow('daily-news', 'Daily news', [entry('morning')]), lost('old-report', 'Old report'), lost('stock-check', 'Stock check')] }))

    const lines = [...root.querySelectorAll('p')].filter((p) => /could not be read/.test(p.textContent ?? ''))
    expect(lines.map((p) => (p.textContent ?? '').trim())).toEqual(['The times of Old report could not be read.', 'The times of Stock check could not be read.'])
    expect(lines.map((p) => p.querySelector('a')?.getAttribute('href'))).toEqual(['/flows/old-report/versions', '/flows/stock-check/versions'])
  })

  it('says that no flow has a time yet when one can hold a time', async () => {
    await opened(read({ flows: [flow('stock-check', 'Stock check', [])] }))

    expect(said()).toContain('No flow has a time yet.')
    expect(said()).toContain('A flow can be given a time once its active version starts at a schedule trigger. Then it runs by the clock, on the queue.')
    expect(root.querySelector('table')).toBeNull()
  })

  it('says that no flow can be given a time, and speaks of the button only to one who will see it', async () => {
    const promise = '"Add a time" appears here then.'
    await opened(read({ flows: [] }))
    expect(said()).toContain('No flow can be given a time yet.')
    expect(said()).toContain(`A time belongs to a flow whose active version starts at a schedule trigger, and no flow has one. Give a flow such a version on its canvas and activate it; ${promise}`)

    unmount()
    await opened(read({ flows: [], can: { trigger: false } }))
    expect(said()).toContain('Give a flow such a version on its canvas and activate it.')
    expect(said()).not.toContain(promise)
  })

  // Fails without: the empty states held back while a flow's times are not known; it may hold some.
  it('does not say that no flow has a time when the times of one could not be read', async () => {
    await opened(read({ flows: [flow('old-report', 'Old report', [], { stamp: '' })] }))

    expect(said()).toContain('The times of Old report could not be read.')
    expect(said()).not.toContain('No flow')
  })

  it('says the usual failure when the first read fails', async () => {
    get.mockRejectedValue(new ApiError(500))
    ;({ root } = mount({ render: () => h(Schedules) }, { attach: false, before: (app) => app.component('RouterLink', NoLinkStub) }))
    await vi.advanceTimersByTimeAsync(0)

    expect([...root.querySelectorAll('[role="status"]')].at(-1)?.textContent?.trim()).toBe('The dashboard could not read this. Reload the page.')
  })
})
/** The buttons and fields of the page as a reader finds them: by their names, in what is drawn now. */
const buttonOf = (name: string): HTMLButtonElement => buttonNamed(root, name)
const dialog = () => root.querySelector('dialog[open]')
const fieldOf = <T extends HTMLElement>(label: string): T => {
  const of = [...root.querySelectorAll('dialog[open] label')].find((one) => (one.textContent ?? '').trim() === label)

  return root.querySelector<T>(`[id="${of?.getAttribute('for')}"]`)!
}
const focused = () => document.activeElement?.getAttribute('aria-label') ?? document.activeElement?.textContent?.trim()
const settled = () => vi.advanceTimersByTimeAsync(0)
/** The page's reads since it was opened, the first apart. */
const rereads = () => get.mock.calls.length - 1

const press = pressing(buttonOf, settled)

async function fill(label: string, text: string): Promise<void> {
  const field = fieldOf<HTMLInputElement>(label)
  field.value = text
  field.dispatchEvent(new Event('input'))
  await nextTick()
}

const save = submitting(() => dialog()!.querySelector('form')!, settled)

const stored = storedOf(entry)

/** Two flows with a time of one name each, one that can be given a time, one asleep and one that could not be read. */
const NEWS = flow('daily-news', 'Daily news', [entry('morning'), entry('evening', { next: '2026-12-13T18:00:00+00:00' })], { stamp: 'n1' })
const SORTER = flow('request-sorter', 'Request sorter', [entry('morning', { next: '2026-12-13T09:00:00+00:00' })], { stamp: 's1' })
const CHECK = flow('stock-check', 'Stock check', [], { stamp: 'c1' })
const REPORT = flow('old-report', 'Old report', [entry('nightly')], { kind: 'trigger.manual', asleep: 'It sleeps.' })
const LOST = flow('broken', 'Broken', [], { stamp: '' })
const FLOWS = [NEWS, SORTER, CHECK, REPORT, LOST]
const all = (change: Partial<SchedulesRead> = {}) => read({ flows: FLOWS, ...change })

describe('Schedules: Add a time', () => {
  it('is offered at the heading to one who may, when a flow can be given a time', async () => {
    await opened(all())
    expect(root.querySelector('h1')?.parentElement?.contains(buttonOf('Add a time'))).toBe(true)

    for (const answer of [all({ can: { trigger: false } }), all({ flows: [REPORT, LOST] }), read({ flows: [] })]) {
      unmount()
      await opened(answer)
      expect(said()).not.toMatch(/Add a time(?!")/)
      expect(root.querySelectorAll('button')).toHaveLength(0)
    }
  })

  // Fails without: the heading's button left out beside the box that holds one.
  it('stands in the box of the empty list and not at the heading, and opens the same form', async () => {
    await opened(read({ flows: [CHECK] }))
    expect(root.querySelectorAll('button')).toHaveLength(1)
    expect(buttonOf('Add a time').parentElement?.textContent).toContain('No flow has a time yet.')

    await press('Add a time')
    expect(fieldOf<HTMLSelectElement>('Flow').value).toBe('stock-check')
  })

  it('stays at the heading when no time is listed because the times of a flow could not be read', async () => {
    await opened(read({ flows: [CHECK, LOST] }))

    expect(root.querySelector('h1')?.parentElement?.contains(buttonOf('Add a time'))).toBe(true)
  })

  it('opens the form with the flows that can be given one, the first chosen, and says which is not listed', async () => {
    await opened(all())
    await press('Add a time')

    const select = fieldOf<HTMLSelectElement>('Flow')
    expect([...select.options].map((one) => one.value)).toEqual(['daily-news', 'request-sorter', 'stock-check'])
    expect(select.value).toBe('daily-news')
    expect(dialog()?.textContent).toContain('One flow is not listed: Old report.')
  })

  // Fails without: the slug beside a name that two flows share; a time could be added to the wrong one, or deleted from it.
  it('tells two flows of one name apart by their slugs, in the buttons and in the choice, and no other flow', async () => {
    const other = flow('daily-news-2', 'Daily news', [entry('morning')], { stamp: 'd2' })
    await opened(all({ flows: [NEWS, other, SORTER] }))
    const edits = [...root.querySelectorAll('tbody button')].map((one) => one.getAttribute('aria-label')).filter((one) => one?.startsWith('Edit the time morning'))
    expect(edits.sort()).toEqual(['Edit the time morning of Daily news (daily-news)', 'Edit the time morning of Daily news (daily-news-2)', 'Edit the time morning of Request sorter'])

    await press('Add a time')
    expect([...fieldOf<HTMLSelectElement>('Flow').options].map((one) => one.text)).toEqual(['Daily news (daily-news)', 'Daily news (daily-news-2)', 'Request sorter'])
  })

  // Fails without: the slug in a row, beside a name that two flows share; a person could not see which row is which.
  it('shows the slug beside a name that two flows share, in their rows, their links and what could not be read, and no other flow', async () => {
    const asleep = flow('daily-news-2', 'Daily news', [entry('nightly')], { kind: 'trigger.manual', asleep: 'It sleeps.' })
    const lost = flow('daily-news-3', 'Daily news', [], { stamp: '' })
    await opened(all({ flows: [{ ...NEWS, schedules: [entry('morning')] }, asleep, lost, SORTER, LOST] }))
    const links = (of: string) => [...root.querySelectorAll(`${of} a`)].map((one) => one.getAttribute('aria-label') ?? one.textContent)

    for (const of of ['tbody', 'ul']) {
      expect(links(of)).toEqual(['Daily news (daily-news)', 'Request sorter', 'Daily news (daily-news-2)', 'Open the flow Daily news (daily-news-2)'])
    }
    expect(said()).toContain('The times of Daily news (daily-news-3) could not be read.')
    expect(said()).toContain('The times of Broken could not be read.')
  })

  // Fails without: the slug in the name of a flow in what the page asks and says; it would not tell which flow is meant.
  it('tells them apart in the question of a delete, in what was done and in the alert', async () => {
    const other = flow('daily-news-2', 'Daily news', [entry('morning')], { stamp: 'd2' })
    await opened(all({ flows: [NEWS, other, SORTER] }))
    await press('Delete the time morning of Daily news (daily-news-2)')
    expect(dialog()?.querySelector('h2')?.textContent).toBe('Delete the time morning of Daily news (daily-news-2)?')
    await press('Keep it')

    await press('Switch off the time morning of Daily news (daily-news-2)')
    expect(said()).toContain('morning of Daily news (daily-news-2) is off.')

    put.mockRejectedValueOnce(new ApiError(403, null, {}))
    await press('Switch off the time morning of Daily news (daily-news)')
    expect(root.querySelector('[role="alert"]')?.textContent?.trim()).toBe("Daily news (daily-news): You may not set this flow's times.")

    await press('Switch off the time morning of Request sorter')
    expect(said()).toContain('morning of Request sorter is off.')
  })

  // Fails without: the names of the choice taken from all the flows listed; it would say less than the rows and its own note.
  it('adds the slug in the choice and in its note when the other flow of that name is one that is not offered', async () => {
    const asleep = flow('daily-news-2', 'Daily news', [entry('nightly')], { kind: 'trigger.manual', asleep: 'It sleeps.' })
    await opened(all({ flows: [NEWS, SORTER, asleep] }))
    await press('Add a time')

    expect([...fieldOf<HTMLSelectElement>('Flow').options].map((one) => one.text)).toEqual(['Daily news (daily-news)', 'Request sorter'])
    expect(dialog()?.textContent).toContain('One flow is not listed: Daily news (daily-news-2).')
  })

  it("saves to the chosen flow from that flow's times and stamp, reads again, says so with the flow, and goes to the new row", async () => {
    await opened(all())
    await press('Add a time')
    const select = fieldOf<HTMLSelectElement>('Flow')
    select.value = 'request-sorter'
    select.dispatchEvent(new Event('change'))
    await fill('Name', 'noon')
    get.mockResolvedValue(all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [...SORTER.schedules, entry('noon', { next: '2026-12-13T12:00:00+00:00' })] }, CHECK] }))
    await save()

    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0]![0]).toBe('flows/request-sorter/schedules')
    expect(put.mock.calls[0]![1]).toEqual({ schedules: [stored('morning'), stored('noon', { cron: '0 8 * * *' })], stamp: 's1' })
    expect(dialog()).toBeNull()
    expect(rereads()).toBe(1)
    expect([...root.querySelectorAll('[role="status"]')].map((one) => one.textContent)).toContain('noon of Request sorter is saved.')
    expect(focused()).toBe('Edit the time noon of Request sorter')
  })
})

describe('Schedules: Edit', () => {
  it("opens the form for the row's flow, with no choice of a flow", async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')

    expect(dialog()?.querySelector('h2')?.textContent).toBe('A time of request-sorter')
    expect(fieldOf<HTMLInputElement>('Name').value).toBe('morning')
    expect(dialog()?.textContent).not.toContain('Flow')
    await save()
    expect(put.mock.calls).toEqual([['flows/request-sorter/schedules', { schedules: [stored('morning')], stamp: 's1' }]])
  })

  // Fails without: the row looked for by the name the time was saved under.
  it('goes to the row of the new name after a time is renamed', async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')
    await fill('Name', 'early')
    get.mockResolvedValue(all({ flows: [NEWS, { ...SORTER, schedules: [entry('early')] }] }))
    await save()

    expect(focused()).toBe('Edit the time early of Request sorter')
  })

  it('reads nothing while the form is open, and once when it closes', async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')
    await vi.advanceTimersByTimeAsync(300_000)
    expect(rereads()).toBe(0)

    await press('Cancel')
    expect(dialog()).toBeNull()
    expect(rereads()).toBe(1)
    expect(focused()).toBe('Edit the time morning of Request sorter')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(rereads()).toBe(2)
  })

  // Fails without: the flows held from the opening; the save would carry a stamp the reader never saw, over another's change.
  it('saves from the read it was opened with, also when a read sent before comes back meanwhile', async () => {
    await opened(all())
    let answer: (body: SchedulesRead) => void = () => {}
    get.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    await vi.advanceTimersByTimeAsync(60_000)
    await press('Edit the time morning of Request sorter')
    answer(all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [...SORTER.schedules, entry('noon')] }] }))
    await settled()
    expect(root.querySelectorAll('tbody tr')).toHaveLength(4)

    await save()
    expect(put.mock.calls[0]![1]).toEqual({ schedules: [stored('morning')], stamp: 's1' })
  })

  // Fails without: the flows held anew after a stale answer; each save would be refused again.
  it('keeps the form open after a stale save, says why, reads again, and saves from the new read', async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')
    await fill('Name', 'early')
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    get.mockResolvedValue(all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [...SORTER.schedules, entry('noon')] }] }))
    await save()

    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toBe(
      'The times of this flow have been changed since the page read them. They have been read again: save again to put this time among them as they are now.',
    )
    expect(fieldOf<HTMLInputElement>('Name').value).toBe('early')
    expect(rereads()).toBe(1)

    await save()
    expect(put.mock.calls[1]![1]).toEqual({ schedules: [stored('early'), stored('noon')], stamp: 's2' })
  })

  // Fails without: the form kept busy until the page has read the times again; a save pressed meanwhile was made from the old list and refused again.
  it('sends nothing more after a stale save until the times have been read again', async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')
    await fill('Name', 'early')
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    let answer: (value: unknown) => void = () => {}
    get.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    await save()

    expect(dialog()?.querySelector('[role="alert"]')).toBeNull()
    expect(dialog()?.querySelector('button[type="submit"]')?.getAttribute('aria-disabled')).toBe('true')
    await save()
    expect(put).toHaveBeenCalledTimes(1)

    answer(all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [...SORTER.schedules, entry('noon')] }] }))
    await settled()
    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toContain('They have been read again')
    await save()
    expect(put.mock.calls[1]![1]).toEqual({ schedules: [stored('early'), stored('noon')], stamp: 's2' })
  })

  // Fails without: the new read kept to the opening that went stale; a form opened meanwhile would write over another's change.
  it('gives the read after a stale save to no form that was opened since', async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    const answers: ((body: SchedulesRead) => void)[] = []
    get.mockImplementation(() => new Promise((resolve) => answers.push(resolve)))
    await save()
    await press('Cancel')
    await press('Edit the time morning of Request sorter')
    const theirs = all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [entry('morning', { cron: '0 5 * * *' })] }] })
    answers.forEach((answer) => answer(theirs))
    await settled()

    await save()
    expect(put.mock.calls.map(([, body]) => body)).toEqual([0, 1].map(() => ({ schedules: [stored('morning')], stamp: 's1' })))
  })

  // Fails without: a form kept while it is open; the new read would take it away with what was typed.
  it('keeps the form open, and never saves with an empty stamp, when the read after a stale save knows the flow no more', async () => {
    await opened(all())
    await press('Edit the time morning of Request sorter')
    await fill('Name', 'early')
    put.mockRejectedValue(new ApiError(409, null, {}))
    get.mockResolvedValue(all({ can: { trigger: false }, flows: [NEWS, { ...SORTER, stamp: '', schedules: [] }] }))
    await save()
    expect(fieldOf<HTMLInputElement>('Name').value).toBe('early')

    await save()
    expect(put.mock.calls.map(([, body]) => body.stamp)).toEqual(['s1', 's1'])
  })
})

describe('Schedules: the lines of what was done and refused', () => {
  // Fails without: the two paragraphs under the heading, their classes and attributes, empty, with what was done and with what was refused.
  it('stand between the heading and the list', async () => {
    const drawn = () => [...root.children].slice(0, 3).map((one) => (one.tagName === 'P' ? one.outerHTML : one.tagName))
    const alert = () => root.querySelector('[role="alert"]')
    await opened(all())
    expect(drawn()).toEqual(['DIV', '<p role="status" class="sr-only"></p>', expect.any(String)])
    expect(alert()).toBeNull()

    await press('Switch off the time morning of Daily news')
    expect(drawn()[1]).toBe('<p role="status" class="m-0 text-muted [overflow-wrap:anywhere]">morning of Daily news is off.</p>')
    expect(alert()).toBeNull()

    put.mockRejectedValueOnce(new ApiError(403, null, {}))
    await press('Switch off the time morning of Daily news')
    expect(drawn()[2]).toBe(
      `<p role="alert" tabindex="-1" class="m-0 max-w-[80ch] text-[13px] text-fail-ink [overflow-wrap:anywhere]"><b class="font-semibold">Daily news:</b> You may not set this flow's times.</p>`,
    )
  })
})

describe('Schedules: a switch', () => {
  it("sends the flow's whole list with one time turned over, reads again, says so with the flow, and goes to the row", async () => {
    await opened(all())
    const moved = { ...NEWS, stamp: 'n2', schedules: [entry('morning', { on: false, next: null }), NEWS.schedules[1]!] }
    get.mockResolvedValue(all({ flows: [moved, SORTER] }))
    await press('Switch off the time morning of Daily news')

    expect(put.mock.calls).toEqual([['flows/daily-news/schedules', { schedules: [stored('morning', { on: false }), stored('evening')], stamp: 'n1' }]])
    expect(rereads()).toBe(1)
    expect([...root.querySelectorAll('[role="status"]')].map((one) => one.textContent)).toContain('morning of Daily news is off.')
    expect(focused()).toBe('Edit the time morning of Daily news')
  })

  // Fails without: one write at a time on the whole page, until its read is back.
  it('lets nothing else be done while the write or its read is on its way', async () => {
    await opened(all())
    let wrote: (body: unknown) => void = () => {}
    let came: (body: SchedulesRead) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    get.mockReturnValueOnce(new Promise((resolve) => (came = resolve)))
    await press('Switch off the time morning of Daily news')

    for (const step of [() => wrote({}), () => came(all())]) {
      for (const name of ['Switch off the time morning of Daily news', 'Switch off the time morning of Request sorter', 'Delete the time evening of Daily news', 'Edit the time evening of Daily news', 'Add a time']) {
        await press(name)
        expect(buttonOf(name).getAttribute('aria-disabled')).toBe('true')
        expect(dialog()).toBeNull()
      }
      expect(put).toHaveBeenCalledTimes(1)
      step()
      await settled()
    }

    expect(buttonOf('Add a time').getAttribute('aria-disabled')).toBeNull()
    expect(rereads()).toBe(1)
  })

  it('answered as stale is said as an alert that names the flow and has the focus, and the page is read again', async () => {
    await opened(all())
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await press('Switch off the time morning of Daily news')

    const alert = root.querySelector('[role="alert"]')!
    expect(alert.textContent?.trim()).toBe(
      'Daily news: The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.',
    )
    expect(document.activeElement).toBe(alert)
    expect(rereads()).toBe(1)
    expect(said()).not.toContain('is off.')
  })

  it('refused for another reason says it, reads nothing again, and is taken back by the next write', async () => {
    await opened(all())
    put.mockRejectedValueOnce(new ApiError(403, null, {}))
    await press('Switch off the time morning of Daily news')
    expect(root.querySelector('[role="alert"]')?.textContent?.trim()).toBe("Daily news: You may not set this flow's times.")
    expect(document.activeElement).toBe(root.querySelector('[role="alert"]'))
    expect(rereads()).toBe(0)

    await press('Switch off the time morning of Request sorter')
    expect(root.querySelector('[role="alert"]')).toBeNull()
  })

  // Fails without: the page read again before the alert is drawn, and the focus placed after it; or a later read leaving the focus to that write.
  it('that got no answer is said as an alert with the focus once the page is read again, and a later read minds the focus as before', async () => {
    await opened(all())
    put.mockRejectedValueOnce(new ApiError(502, null, null))
    await press('Switch off the time morning of Daily news')

    const alert = root.querySelector('[role="alert"]')!
    expect(alert.textContent?.trim()).toBe(`Daily news: ${TIMES_UNSHOWN}`)
    expect(document.activeElement).toBe(alert)
    expect(rereads()).toBe(1)

    buttonOf('Switch off the time morning of Request sorter').focus()
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await vi.advanceTimersByTimeAsync(60_000)
    expect(focused()).toBe('The times')
  })

  // Fails without: the reading after a lost answer told in the page's status line, and what was done before it emptied for good.
  it('that got no answer says so while the page is read again, with no alert yet and the focus where it was', async () => {
    const pressed = 'Switch off the time morning of Daily news'
    await opened(all())
    await press('Switch off the time morning of Request sorter')
    const status = root.querySelector('[role="status"]')!
    expect(status.textContent).toBe('morning of Request sorter is off.')

    let came: (body: SchedulesRead) => void = () => {}
    put.mockRejectedValueOnce(new ApiError(502, null, null))
    get.mockReturnValueOnce(new Promise((resolve) => (came = resolve)))
    await press(pressed)
    expect(status.textContent).toBe(TIMES_READ_AGAIN)
    expect(status.querySelector('svg.plexus-wait')).not.toBeNull()
    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect(focused()).toBe(pressed)

    came(all())
    await settled()
    expect(status.textContent).toBe('')
    expect(root.querySelector('[role="alert"]')?.textContent?.trim()).toBe(`Daily news: ${TIMES_UNSHOWN}`)
  })

  // Fails without: the switch looked for in the times read again.
  it('that got no answer and was made is said as done, with the focus on the row', async () => {
    await opened(all())
    put.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    get.mockResolvedValue(all({ flows: [{ ...NEWS, stamp: 'n2', schedules: [entry('morning', { on: false, next: null })] }] }))
    await press('Switch off the time morning of Daily news')

    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect(said()).toContain('morning of Daily news is off.')
    expect(focused()).toBe('Edit the time morning of Daily news')
  })

  // Fails without: the flow's name kept with the refusal it is of; the question of another flow would take it over.
  it('refused is still said of its own flow after a question about another', async () => {
    await opened(all())
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await press('Switch off the time morning of Daily news')
    await press('Delete the time morning of Request sorter')
    const words = () => root.querySelector('[role="alert"]')?.textContent?.trim()
    expect(words()).toMatch(/^Daily news: The times of this flow had been changed/)

    await press('Keep it')
    expect(words()).toMatch(/^Daily news: The times of this flow had been changed/)
  })

  // Fails without: the look at where the focus is; a person who went on would be taken back to the row.
  it('leaves the focus where the reader has gone meanwhile', async () => {
    await opened(all())
    let wrote: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    await press('Switch off the time morning of Daily news')
    const link = root.querySelector<HTMLElement>('a[href="/flows/old-report/versions"]')!
    link.focus()
    wrote({})
    await settled()

    expect(said()).toContain('morning of Daily news is off.')
    expect(document.activeElement).toBe(link)
  })

  // Fails without: the list's own box counted as a focus that fell: it takes it when a width hides the button that was pressed.
  // Fails without: the button asked whether it is still drawn; a press on the list's words gives the list the focus too.
  it.each([
    ['goes to the row when the list itself has the focus, for a width hid the button that was pressed', [], 'Edit the time morning of Daily news'],
    ['stays on the list when the reader pressed its words, with the button still there', [new DOMRect(0, 0, 80, 32)], 'The times'],
  ])('%s', async (_, drawn, to) => {
    await opened(all())
    buttonOf('Switch off the time morning of Daily news').getClientRects = () => drawn as unknown as DOMRectList
    let wrote: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    await press('Switch off the time morning of Daily news')
    root.querySelector<HTMLElement>('section[aria-label="The times"]')!.focus()
    wrote({})
    await settled()

    expect(focused()).toBe(to)
  })
})

describe('Schedules: a delete', () => {
  const question = 'Delete the time morning of Request sorter'

  it("asks with the flow page's words and the flow, reads nothing while it asks, and Keep it changes nothing", async () => {
    await opened(all())
    await press(question)

    expect(dialog()?.querySelector('h2')?.textContent).toBe(`${question}?`)
    expect(dialog()?.textContent).toContain('It runs no more. The runs it started stay on the runs page. This cannot be undone.')
    await vi.advanceTimersByTimeAsync(120_000)
    expect(rereads()).toBe(0)

    await press('Keep it')
    expect(put).not.toHaveBeenCalled()
    expect(focused()).toBe(question)
    expect(rereads()).toBe(1)
  })

  // Fails without: the focus put on "Add a time" when the row is gone, and the one read after the write.
  it('sends the list without the time, reads once, says so, and goes to Add a time, for the row is gone', async () => {
    await opened(all())
    await press(question)
    get.mockResolvedValue(all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [] }] }))
    await save()

    expect(put.mock.calls).toEqual([['flows/request-sorter/schedules', { schedules: [], stamp: 's1' }]])
    expect(dialog()).toBeNull()
    expect(rereads()).toBe(1)
    expect(said()).toContain('morning of Request sorter is deleted.')
    expect(focused()).toBe('Add a time')
  })

  it("goes to the button of the empty list's box when the last time is deleted", async () => {
    await opened(read({ flows: [SORTER] }))
    await press(question)
    get.mockResolvedValue(read({ flows: [{ ...SORTER, stamp: 's2', schedules: [] }] }))
    await save()

    expect(focused()).toBe('Add a time')
    expect(document.activeElement?.parentElement?.textContent).toContain('No flow has a time yet.')
  })

  it('goes to the heading when the button is gone too', async () => {
    await opened(read({ flows: [SORTER] }))
    await press(question)
    get.mockResolvedValue(read({ flows: [] }))
    await save()

    expect(said()).toContain('No flow can be given a time yet.')
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  // Fails without: the times held when the question was asked; a read that comes while it stands would swap the stamp.
  // Fails without: a question kept while it is open; a read that takes the right away would close it under the hand.
  it('deletes from the times it was asked over, and says it when the flow is gone, though a read without the right came meanwhile', async () => {
    await opened(all())
    let answer: (body: SchedulesRead) => void = () => {}
    get.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    await vi.advanceTimersByTimeAsync(60_000)
    await press(question)
    answer(all({ can: { trigger: false }, flows: [NEWS] }))
    await settled()

    put.mockRejectedValueOnce(new ApiError(404, null, {}))
    await save()
    expect(put.mock.calls).toEqual([['flows/request-sorter/schedules', { schedules: [], stamp: 's1' }]])
    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toBe('The times could not be saved.')
  })

  // Fails without: the write forgotten once the question says its refusal: Keep it would move the focus to the time's row, or to the button for a new one, and no read would follow.
  it('that got no answer is said in the question once the page is read again, and Keep it gives the focus back', async () => {
    await opened(all())
    await press(question)
    put.mockRejectedValueOnce(new ApiError(504, null, null))
    await save()

    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toBe(TIMES_UNSHOWN)
    expect(rereads()).toBe(1)

    await press('Keep it')
    expect(dialog()).toBeNull()
    expect(focused()).toBe(question)
    expect(rereads()).toBe(2)

    get.mockResolvedValue(all({ flows: [NEWS] }))
    await vi.advanceTimersByTimeAsync(60_000)
    expect(focused()).toBe('The times')
  })

  // Fails without: the reading told to the question, and the ending said by what the reading found.
  it.each<[string, SchedulesRead | Error, string | null]>([
    ['is gone from them', all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [] }] }), null],
    ['is still in them', all(), TIMES_UNSHOWN],
    ['is not known, for that read fails', new ApiError(500), TIMES_UNREAD],
  ])('that got no answer says in the question that the times are read again, and then that the time %s', async (_, now, alert) => {
    await opened(all())
    await press(question)
    let came: () => void = () => {}
    put.mockRejectedValueOnce(new ApiError(504, null, null))
    get.mockReturnValueOnce(new Promise((resolve, reject) => (came = () => (now instanceof Error ? reject(now) : resolve(now)))))
    await save()
    expect(questionOf(root)).toEqual({ reading: TIMES_READ_AGAIN, mark: true, alert: null, waits: ['true', 'true'], focus: 'Keep it' })
    expect(said().split(TIMES_READ_AGAIN)).toHaveLength(2)

    came()
    await settled()
    expect(questionOf(root)).toEqual(alert === null ? null : { reading: '', mark: false, alert, waits: [null, null], focus: alert })
    expect(said().includes('morning of Request sorter is deleted.')).toBe(alert === null)
  })

  // Fails without: the time looked for in the times read again.
  it('that got no answer and was made closes the question as done', async () => {
    await opened(all())
    await press(question)
    put.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    get.mockResolvedValue(all({ flows: [NEWS, { ...SORTER, stamp: 's2', schedules: [] }] }))
    await save()

    expect(dialog()).toBeNull()
    expect(said()).toContain('morning of Request sorter is deleted.')
    expect(focused()).toBe('Add a time')
  })

  it('answered as stale closes the question, and the page says why', async () => {
    await opened(all())
    await press(question)
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await save()

    expect(dialog()).toBeNull()
    expect(root.querySelector('[role="alert"]')?.textContent).toMatch(/^Request sorter: .* nothing was changed\.$/)
    expect(document.activeElement).toBe(root.querySelector('[role="alert"]'))
    expect(rereads()).toBe(1)
  })
})

describe("Schedules: the focus over the minute's read", () => {
  const minute = () => vi.advanceTimersByTimeAsync(60_000)

  // Fails without: the focus given back to a row that the new order moved; it is taken out of the page and put in again.
  it('stays on a row that moves', async () => {
    await opened(all())
    const link = root.querySelector<HTMLElement>('tbody tr a')!
    expect(link.textContent).toBe('Daily news')
    link.focus()
    get.mockResolvedValue(all({ flows: [{ ...NEWS, schedules: [entry('morning', { next: '2026-12-14T07:00:00+00:00' }), NEWS.schedules[1]!] }, SORTER] }))
    await minute()

    expect(root.querySelector('tbody tr a')?.textContent).toBe('Request sorter')
    expect(document.activeElement).toBe(link)
  })

  // Fails without: a row's buttons keyed by their place; one whose name changes would be another button, and lose the focus.
  it('stays on a button whose words change, when the time is switched or the flow renamed by another', async () => {
    await opened(read({ flows: [SORTER] }))
    buttonOf('Switch off the time morning of Request sorter').focus()
    get.mockResolvedValue(read({ flows: [{ ...SORTER, schedules: [entry('morning', { on: false, next: null })] }] }))
    await minute()
    expect(focused()).toBe('Switch on the time morning of Request sorter')

    get.mockResolvedValue(read({ flows: [{ ...SORTER, name: 'Sorter', schedules: [entry('morning', { on: false, next: null })] }] }))
    await minute()
    expect(focused()).toBe('Switch on the time morning of Sorter')
  })

  // Fails without: the guard of the list; the keyboard would start at the top of the page again.
  it('goes to the list when its row is gone, and to the heading when no row is left', async () => {
    await opened(all())
    buttonOf('Edit the time morning of Request sorter').focus()
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await minute()
    expect(document.activeElement).toBe(root.querySelector('section[aria-label="The times"]'))

    buttonOf('Edit the time morning of Daily news').focus()
    get.mockResolvedValue(read({ flows: [] }))
    await minute()
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  it('takes the focus from nobody who is elsewhere', async () => {
    await opened(all())
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await minute()

    expect(document.activeElement).toBe(document.body)
  })
})

describe('Schedules: a flow whose newest version names fields', () => {
  const TAKES = { version: 5, trigger: 'trigger.schedule', source: null, on: [], named: [], fields: [{ name: 'order', type: 'integer', required: true }] }
  const ORDERED = flow('request-sorter', 'Request sorter', [entry('morning', { input: { text: 'Hi' }, misfit: { order: ['order is required'] } })], { stamp: 's1', takes: TAKES, runs_now: 4 })

  // Fails without: the flow's takes and the entry's misfit handed from the page to the form it opens.
  it('opens Edit with the fields of the newest version and the misfit under its field', async () => {
    await opened(all({ flows: [NEWS, ORDERED] }))
    await press('Edit the time morning of Request sorter')
    await nextTick()

    expect(dialog()?.textContent).toContain('The fields are those version 5 names, the newest version of the flow. Version 4, the active one, runs this time now.')
    const order = dialog()!.querySelector<HTMLInputElement>('input[inputmode="numeric"]')!
    expect(order.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(`${order.id}--problem`)?.textContent).toContain('order is required')
  })

  // Fails without: a save's warnings drawn under the time's row, where they stay once the dialog is gone.
  it("says a save's warnings under the time's row", async () => {
    put.mockResolvedValueOnce({ saved: true, stamp: 's2', warnings: { 0: [MISFIT_WARNING] } })
    await opened(all({ flows: [NEWS, ORDERED] }))
    await press('Edit the time morning of Request sorter')
    await nextTick()
    const order = dialog()!.querySelector<HTMLInputElement>('input[inputmode="numeric"]')!
    order.value = '7'
    order.dispatchEvent(new Event('input'))
    await nextTick()
    await save()

    expect(dialog()).toBeNull()
    const row = root.querySelector('tr[data-time="request-sorter/morning"]')!
    expect(row.textContent).toContain(MISFIT_WARNING)
    expect(root.querySelector('tr[data-time="daily-news/morning"]')!.textContent).not.toContain(MISFIT_WARNING)
    expect(row.querySelector('[role="alert"]')).toBeNull()
  })
})

describe('Schedules: the focus through a new reading', () => {
  const minute = () => vi.advanceTimersByTimeAsync(60_000)
  const MENU = 'Actions for the time morning of Request sorter'
  const EDIT = 'Edit the time morning of Request sorter'
  const FLIP = 'Switch off the time morning of Request sorter'
  const menu = () => document.querySelector('[role="menu"]')
  const link = () => root.querySelector<HTMLElement>('tbody [data-time="request-sorter/morning"] a')!
  /** Holds the next answer of a read or a write until the test gives it. */
  const held = (call: typeof get): ((answer: unknown) => Promise<void>) => {
    let give: (answer: unknown) => void = () => {}
    call.mockReturnValueOnce(new Promise((resolve) => (give = resolve)))

    return async (answer) => {
      give(answer)
      await settled()
    }
  }

  // Fails without: the focus left where it is by a read that keeps its place or fails, and minded by one that takes it away.
  it.each([
    ["a row's menu button", async () => buttonOf(MENU).focus(), 'The times'],
    ["an item of a row's open menu", () => press(MENU), 'The times'],
    ["a row's link", async () => link().focus(), 'The times'],
    ['a button outside the list', async () => buttonOf('Add a time').focus(), 'Add a time'],
  ])('on %s it stays while its row does or the read fails', async (_, place, gone) => {
    await opened(all())
    await place()
    const on = document.activeElement
    expect(on).not.toBe(document.body)

    get.mockResolvedValue(all({ flows: [{ ...NEWS, stamp: 'n2' }, SORTER] }))
    await minute()
    expect(document.activeElement).toBe(on)

    get.mockRejectedValue(new ApiError(500))
    await minute()
    expect(document.activeElement).toBe(on)

    get.mockResolvedValue(all({ flows: [NEWS] }))
    await minute()
    expect([rereads(), focused()]).toEqual([3, gone])
  })

  // Fails without: the focus placed after a write whose read fails, as after one that came.
  it.each([
    ['done goes to the row', {}, EDIT],
    ['that got no answer goes to the alert', new TypeError('Failed to fetch'), `Request sorter: ${TIMES_UNREAD}`],
  ])('a switch %s when the read after it fails', async (_, answer, to) => {
    await opened(all())
    put.mockImplementationOnce(() => (answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer)))
    get.mockRejectedValue(new ApiError(500))
    await press(FLIP)

    expect([rereads(), focused()]).toEqual([1, to])
  })

  // Fails without: the alert before every other place; the row gone, the focus would go to "Add a time".
  it('goes to the alert after a switch that got no answer, when its row is gone', async () => {
    await opened(all())
    put.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await press(FLIP)

    expect(focused()).toBe(`Request sorter: ${TIMES_UNREAD}`)
  })

  // Fails without: the time that was written kept while the read after it is on its way; the focus would go to "Add a time", for the new row is not there yet.
  it('waits after a save for the read of it, and then goes to the row', async () => {
    await opened(all())
    await press(EDIT)
    await fill('Name', 'early')
    const came = held(get)
    await save()
    expect([dialog(), focused()]).toEqual([null, EDIT])

    await came(all({ flows: [NEWS, { ...SORTER, schedules: [entry('early')] }] }))
    expect(focused()).toBe('Edit the time early of Request sorter')
  })

  // Fails without: the list given the focus when a question closed with nothing written has no button to go back to.
  it('goes to the list, which may scroll, when a read has taken the row of the form that is cancelled', async () => {
    await opened(all())
    const late = held(get)
    await minute()
    await press(EDIT)
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await late(all({ flows: [NEWS] }))
    const focus = vi.spyOn(HTMLElement.prototype, 'focus')
    // Pressed without the focus of a press: what is counted is what the page gives.
    buttonOf('Cancel').click()
    await settled()

    expect(focused()).toBe('The times')
    expect(focus.mock.calls.flat()).toEqual([undefined])
    focus.mockRestore()
  })

  // Fails without: a save that holds neither the reads nor the focus; the list has it at once when its row is gone.
  it('is minded by a read that comes while a switch is on its way, and goes on to the place of the write', async () => {
    await opened(all())
    const wrote = held(put)
    await press(FLIP)
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await minute()
    expect([rereads(), focused()]).toEqual([1, 'The times'])

    await wrote({})
    expect([rereads(), focused()]).toEqual([2, 'Add a time'])
  })

  // Fails without: the read that a closing form owes made at once, whatever save is on its way.
  it('reads as the form closes also while a switch is on its way', async () => {
    await opened(all())
    await press(EDIT)
    const wrote = held(put)
    buttonOf(FLIP).click()
    await press('Cancel')
    expect(rereads()).toBe(1)

    await wrote({})
    expect([rereads(), focused()]).toEqual([2, EDIT])
  })

  // Fails without: a refusal that asks for no read left without one; the read waits for the save alone, and is made as the question closes.
  it('owes one read after a refused delete, made as the question closes', async () => {
    await opened(all())
    await press('Delete the time morning of Request sorter')
    put.mockRejectedValueOnce(new ApiError(403, null, {}))
    await save()
    expect([rereads(), focused()]).toEqual([0, "You may not set this flow's times."])

    await press('Keep it')
    expect([rereads(), focused()]).toEqual([1, 'Delete the time morning of Request sorter'])
  })

  // Fails without: the focus left to the write by the read after it; the list would take it first, and a screen reader would say the list.
  it('is not given to the list on the way from a switch whose row is gone', async () => {
    await opened(all())
    const listFocused = vi.fn()
    root.querySelector('section[aria-label="The times"]')!.addEventListener('focus', listFocused)
    get.mockResolvedValue(all({ flows: [NEWS] }))
    await press(FLIP)

    expect(focused()).toBe('Add a time')
    expect(listFocused).not.toHaveBeenCalled()
  })

  // Fails without: the menu's button taken for what was pressed by a choice from its menu; the focus would stay on it, or fall with it.
  it.each([
    ['the row', [NEWS, SORTER], EDIT],
    ['"Add a time" when the row is gone', [NEWS], 'Add a time'],
  ])("goes after a switch chosen from a row's menu to %s", async (_, flows, to) => {
    await opened(all())
    await press(MENU)
    get.mockResolvedValue(all({ flows }))
    document.querySelectorAll<HTMLElement>('[role="menuitem"]')[1]!.click()
    await settled()

    expect([put.mock.calls.length, menu(), focused()]).toEqual([1, null, to])
  })

  // Fails without: a row's menu left to itself; a press outside it that takes no focus would be answered with one.
  it("places nothing when a press outside closes a row's menu", async () => {
    await opened(all())
    await press(MENU)
    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    await settled()

    expect([menu(), rereads(), document.activeElement]).toEqual([null, 0, document.body])
  })

  // Fails without: a row's menu left out of what holds the reads.
  it("reads by the minute while a row's menu is open, and owes nothing when it closes", async () => {
    await opened(all())
    await press(MENU)
    await minute()
    expect([menu() !== null, rereads()]).toEqual([true, 1])

    await press(MENU)
    expect([menu(), rereads(), focused()]).toEqual([null, 1, MENU])
  })
})
