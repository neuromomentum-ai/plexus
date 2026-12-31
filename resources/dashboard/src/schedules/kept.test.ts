import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, ref } from 'vue'
import { ApiError } from '../api'
import { drawn, keepsItsEdits, leaves, line, pressed, replace, route, save, typeIn } from '../drafts/testing'
import { read, write, type Entry as Draft } from '../drafts/store'
import { notOffered } from '../offers/fixture'
import Schedules from '../pages/Schedules.vue'
import Versions from '../pages/Versions.vue'
import { RUN_INPUT } from '../runInput'
import { AnchorStub, button, choose, control, controlNamed, labelled, mountsApps } from '../testing'
import type { FlowShown, InputTakes, ScheduleEntry, SchedulesFlow, SchedulesRead } from '../types'
import { TIME, TIME_SHAPE } from './write'

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post, put }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const entry = (name: string, change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name, cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'UTC', on: true, last: null, next: null, fault: null, input: {}, missed: null, ...change,
})
const taking = (...names: string[]): InputTakes => ({ version: 5, trigger: 'trigger.schedule', source: null, on: [], named: [], fields: names.map((name) => ({ name, type: name === 'order' ? 'integer' : 'string' })) })
const flow = (slug: string, name: string, change: Partial<SchedulesFlow> = {}): SchedulesFlow => ({
  slug, name, active: 5, kind: 'trigger.schedule', asleep: null, stamp: 'a', schedules: [entry('morning'), entry('noon')], takes: taking('order'), runs_now: 5, ...change,
})
const NEWS = flow('daily-news', 'Daily news')
const CHECK = flow('stock-check', 'Stock check', { stamp: 'c1', schedules: [], takes: taking('shelf') })

/** What the server answers now of the flows and of what the person may do. */
let flows: SchedulesFlow[]
let may: boolean

const listed = (): SchedulesRead => ({ scheduler: { known: true, ran_at: '2026-12-23T09:59:00+00:00', now: '2026-12-23T09:59:40+00:00' }, queue: null, can: { trigger: may }, flows })
const shown = ({ slug, name, kind, schedules, stamp, takes, runs_now }: SchedulesFlow): FlowShown => ({
  flow: { slug, name, active_version: null, latest_version: null },
  trigger: { kind, schedules, hooks: { address: null, off: null, tokens: [] }, asleep: [], queue: null, stamp, takes, runs_now },
  can: { run: false, trigger: may, fences: false },
  fences: { settings: {}, stamp: 'f', spend: null, resting_until: null, problems: [], changes: [] },
  cases_box: { count: 0, groups: 0, runs: null, readable: true, can_read: false, can_change: false, threw: null },
  threads_box: null,
  actor: null,
  run_now: null,
  tool: notOffered,
})

/** The flow whose page is open: the route gives the same page another one. */
const slug = ref('daily-news')

beforeEach(() => {
  flows = [NEWS, CHECK]
  may = true
  slug.value = 'daily-news'
  replace.mockClear()
  post.mockReset().mockResolvedValue({ words: 'Every day at 08:00', next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC', 'Europe/Vilnius'] })
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
  get.mockReset().mockImplementation(async (path: string) => {
    if (path === 'schedules') {
      return listed()
    }

    if (path.endsWith('/versions')) {
      return { flow: { slug: slug.value, name: slug.value }, versions: [], can: { export: false, edit: false, activate: false, evaluate: false } }
    }

    const found = flows.find((one) => path === `flows/${one.slug}`)

    return found === undefined ? { runs: [], page: 1, pages: 1, total: 0 } : shown(found)
  })
})

const { mount, unmount } = mountsApps()

/** Opens a page anew at an address that asks for a time, or for none. */
async function open(page: typeof Schedules | typeof Versions, query: Record<string, string>): Promise<HTMLElement> {
  unmount()
  document.querySelector('main')?.remove()
  leaves.length = 0
  route.query = query
  const { root } = mount({ render: () => (page === Versions ? h(Versions, { slug: slug.value }) : h(Schedules)) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
  await drawn()

  return root
}

const onSchedules = (time: string) => open(Schedules, { time })
const onFlow = (time: string) => open(Versions, { time })
const dialog = (root: ParentNode) => root.querySelector<HTMLDialogElement>('dialog[open]')
const nameOf = (root: ParentNode) => labelled<HTMLInputElement>(root, 'Name')[0]
const orderOf = (root: ParentNode) => controlNamed(root, 'order') as HTMLInputElement
const draft = (id: string) => read('time', id) as Draft<{ form: Record<string, unknown>; unsent: unknown[] }> | null
const waited = () => vi.advanceTimersByTimeAsync(2000)
/** Escape as a browser tells it: the dialog is asked, and closes where it does not refuse. */
const escape = async (root: ParentNode): Promise<void> => {
  const event = new Event('cancel', { cancelable: true })

  if (dialog(root)!.dispatchEvent(event)) {
    dialog(root)!.close()
  }

  await drawn()
}
/** Leaves an edit of the time's name in the browser, on the page that `reach` opens. */
const leaveEdit = async (reach: () => Promise<HTMLElement>, name = 'left here'): Promise<void> => {
  await typeIn(nameOf(await reach())!, name)
  await waited()
}

// Its fake clock and empty storage are every test's of this file.
keepsItsEdits({
  place: 'time',
  id: 'daily-news/morning',
  shape: TIME_SHAPE,
  open: () => onSchedules('daily-news/morning'),
  box: nameOf,
  sends: put,
  savedSince: () => (flows = [{ ...NEWS, stamp: 'b' }, CHECK]),
  stale: TIME.stale,
  denied: () => (may = false),
  question: TIME.leaveQuestion,
  since: "This flow's times have",
  wentOn: (root) => dialog(root) === null,
  fresh: { id: '~new', open: () => onSchedules('~new'), boxes: (root) => [nameOf(root)!, orderOf(root)], values: ['evening', '7'], sends: put, unnamed: orderOf },
})

describe('a time whose edits are kept', () => {
  // Fails without: the name the time had, what of its input was touched, or the input it had, in what is held; or an address that opens another page.
  it('holds what the fields hold, and says where it is opened again', async () => {
    flows = [{ ...NEWS, schedules: [entry('morning', { input: { order: 5, locale: 'lt' } })] }]
    const root = await onFlow('morning')
    await typeIn(orderOf(root), '7')
    await waited()

    expect(draft('daily-news/morning')).toMatchObject({ name: 'morning', of: 'Daily news', against: 'a', to: `address of ${JSON.stringify({ name: 'schedules', query: { time: 'daily-news/morning' } })}` })
    expect(draft('daily-news/morning')!.held).toEqual({
      form: {
        slug: 'daily-news',
        had: 'morning',
        name: 'morning',
        picked: { repeats: 'day', at: '07:00', days: [1], dayOfMonth: 1, cron: '' },
        zone: 'UTC',
        typed: '',
        state: expect.objectContaining({ order: expect.anything() }),
        touched: ['order'],
        stored: { order: 5, locale: 'lt' },
        written: { order: 7, locale: 'lt' },
        on: true,
      },
      unsent: [],
    })
  })

  // Fails without: a field changed and changed back told from an edit; its draft would stay though nothing differs.
  it('removes the draft when a field of the input is typed back', async () => {
    const root = await onSchedules('daily-news/morning')
    await typeIn(orderOf(root), '7')
    await waited()
    expect(draft('daily-news/morning')).not.toBeNull()

    await typeIn(orderOf(root), '')
    await waited()
    expect(draft('daily-news/morning')).toBeNull()
  })

  // Fails without: an id of its own for a new time by the page it was begun on; one flow's page would offer another's.
  it.each([
    ["a flow's page", () => onFlow('~new'), 'daily-news/~new', { name: 'versions', params: { slug: 'daily-news' }, query: { time: '~new' } }],
    ['Schedules', () => onSchedules('~new'), '~new', { name: 'schedules', query: { time: '~new' } }],
  ])('keeps a new time begun on %s under its own id, and says where it is opened again', async (_, reach, id, place) => {
    const root = await reach()
    await typeIn(orderOf(root), '7')
    await waited()

    expect(draft(id)).toMatchObject({ name: 'A new time', of: 'Daily news', to: `address of ${JSON.stringify(place)}` })
    expect(line(await reach())).toContain('There is an unsaved new time from ')
  })
})

describe("a time's dialog, closed", () => {
  const morning = () => onSchedules('daily-news/morning')

  // Fails without: Escape closing over edits unasked, asking twice of one press, or leaving a draft it was told to give up.
  it('asks on Escape where it holds edits, once a press, and removes and closes on a yes alone', async () => {
    const root = await morning()
    await typeIn(nameOf(root)!, 'left here')
    await waited()
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)

    await escape(root)
    await escape(root)
    expect(confirm.mock.calls).toEqual([['Discard the unsaved edits from today, 10:00? They cannot be brought back.']])
    expect(dialog(root)).not.toBeNull()
    expect(draft('daily-news/morning')).not.toBeNull()

    await vi.advanceTimersByTimeAsync(300)
    confirm.mockReturnValue(true)
    await escape(root)
    expect(dialog(root)).toBeNull()
    expect(draft('daily-news/morning')).toBeNull()
  })

  // Fails without: a closing by Escape that takes edits nobody was shown.
  it('closes on Escape while its line waits, asks nothing and keeps the draft', async () => {
    await leaveEdit(morning)
    const root = await morning()
    const confirm = vi.spyOn(window, 'confirm')

    await escape(root)

    expect(dialog(root)).toBeNull()
    expect(confirm).not.toHaveBeenCalled()
    expect(draft('daily-news/morning')).not.toBeNull()
  })

  // Fails without: the dialog held open where a browser closes it with no Escape to answer; the edits would go unseen.
  it('is held open with its edits where a browser closes it by itself', async () => {
    const root = await morning()
    await typeIn(nameOf(root)!, 'left here')

    dialog(root)!.close()
    await drawn()

    expect(dialog(root)).not.toBeNull()
    expect(nameOf(root)!.value).toBe('left here')
  })

  // Fails without: the write as the page goes; what was typed in the last two seconds would be lost.
  it('keeps what was typed when the page goes inside the two seconds', async () => {
    await typeIn(nameOf(await morning())!, 'left here')
    unmount()

    expect(draft('daily-news/morning')!.held.form.name).toBe('left here')
  })

  // Fails without: the dialog closed with the flow it is of, or its last edit written under that flow first.
  it("closes and keeps its edits when the route gives a flow's page to another flow", async () => {
    const root = await onFlow('morning')
    await typeIn(nameOf(root)!, 'left here')

    slug.value = 'stock-check'
    await drawn()

    expect(dialog(root)).toBeNull()
    expect(draft('daily-news/morning')!.held.form.name).toBe('left here')
  })

  // Fails without: each opening begun anew; the next time would open under the line of the one before, not to be typed in.
  it('opens another time after this one as that time is stored, and offers this one again', async () => {
    await leaveEdit(morning)
    const root = await morning()
    await pressed(root, 'Cancel')

    await pressed(root, 'Edit the time noon of Daily news')
    expect(line(root)).toBeNull()
    expect([nameOf(root)!.value, nameOf(root)!.matches(':disabled')]).toEqual(['noon', false])

    await pressed(root, 'Cancel')
    await pressed(root, 'Edit the time morning of Daily news')
    expect(line(root)).toContain('There are unsaved edits to this time from ')
  })

  // Fails without: the edit of the last two seconds written under the time it was made in, as another is opened over it.
  it('keeps what was typed in one time when another is opened over it at once', async () => {
    const root = await onFlow('morning')
    await typeIn(nameOf(root)!, 'left here')
    await pressed(root, 'Edit the time noon')
    await waited()

    expect([line(root), nameOf(root)!.value]).toEqual([null, 'noon'])
    expect(draft('daily-news/morning')!.held.form.name).toBe('left here')
    expect(draft('daily-news/noon')).toBeNull()
  })

  // Fails without: the time still open let go before the page gives the other flow's fields; its edits would be kept with those.
  it("keeps what was typed in one flow's time when another flow's is opened over it at once", async () => {
    flows = [NEWS, { ...CHECK, schedules: [entry('late', { input: { shelf: 'top' } })] }]
    const root = await onSchedules('daily-news/morning')
    await typeIn(orderOf(root), '7')
    await pressed(root, 'Edit the time late of Stock check')
    await waited()

    expect([line(root), nameOf(root)!.value]).toEqual([null, 'late'])
    expect(draft('stock-check/late')).toBeNull()
    expect(draft('daily-news/morning')).toMatchObject({ of: 'Daily news', held: { form: { slug: 'daily-news', name: 'morning', state: { order: { text: '7' } }, written: { order: 7 } } } })
  })

  // Fails without: the form of the time before let go; the line of one that is gone would stand over its edits, and leaving would ask.
  it("shows the line of another flow's time that is gone, and asks nothing, after a form with edits", async () => {
    flows = [NEWS, { ...CHECK, schedules: [entry('late')] }]
    slug.value = 'stock-check'
    await leaveEdit(() => onFlow('late'))
    flows = [NEWS, CHECK]
    slug.value = 'daily-news'
    const root = await onFlow('morning')
    await typeIn(nameOf(root)!, 'left here')

    route.query = { time: 'late' }
    slug.value = 'stock-check'
    await drawn()

    expect(line(root)).toContain('to a time no longer there.')
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    leaves.forEach((leave) => leave())
    expect(confirm).not.toHaveBeenCalled()
    expect(draft('daily-news/morning')).not.toBeNull()
  })
})

describe("a time's dialog, while the page behind it reads again", () => {
  // Fails without: the draft left on the stamp it was made from; another person's save read in the meantime would go unsaid.
  it("still says after a reload that another person saved, where the page read that save behind the edits", async () => {
    const root = await onSchedules('daily-news/morning')
    await typeIn(nameOf(root)!, 'left here')
    await waited()
    flows = [{ ...NEWS, stamp: 'b' }, CHECK]
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    const reads = get.mock.calls.length
    await save(root)
    await waited()
    expect(get.mock.calls.length).toBeGreaterThan(reads)

    expect(line(await onSchedules('daily-news/morning'))).toContain("This flow's times have been saved since.")
  })

  // Fails without: the form kept while it is open, whatever the page reads; the edits would go with a right lost meanwhile.
  it("stays with its edits when a flow's page reads that the person may no longer set times", async () => {
    const root = await onFlow('morning')
    await typeIn(nameOf(root)!, 'left here')
    may = false
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await save(root)

    expect(nameOf(root)!.value).toBe('left here')
    await typeIn(nameOf(root)!, 'typed later')
    await waited()
    expect(draft('daily-news/morning')!.held.form.name).toBe('typed later')
  })
})

describe('"Continue" on a time', () => {
  /** A new time for Stock check, begun on Schedules, left in the browser. */
  async function newForStockCheck(): Promise<void> {
    const root = await onSchedules('~new')
    await choose(control(root, 'Flow'), 'stock-check')
    await drawn()
    await typeIn(nameOf(root)!, 'evening')
    await typeIn(controlNamed(root, 'shelf') as HTMLInputElement, 'top')
    await waited()
    expect(draft('~new')).toMatchObject({ of: 'Stock check' })
  }

  // Fails without: the kept flow chosen before its values are put back; they would meet the first flow's fields and stamp.
  it('goes back to the flow a new time was for, and saves it there', async () => {
    await newForStockCheck()
    const root = await onSchedules('~new')

    await pressed(root, 'Continue')
    expect(control(root, 'Flow').value).toBe('stock-check')
    expect((controlNamed(root, 'shelf') as HTMLInputElement).value).toBe('top')

    await save(root)
    expect(put.mock.calls).toEqual([['flows/stock-check/schedules', { schedules: [expect.objectContaining({ name: 'evening', input: { shelf: 'top' } })], stamp: 'c1' }]])
  })

  // Fails without: the sentence under a flow that is offered no more, or a save to it held; the kept input would be lost as another is chosen.
  it('says that the kept flow can be given no time now, and saves to another once chosen', async () => {
    await newForStockCheck()
    flows = [NEWS]
    const root = await onSchedules('~new')
    await pressed(root, 'Continue')

    const select = control<HTMLSelectElement>(root, 'Flow')
    expect([select.value, select.getAttribute('aria-invalid')]).toEqual(['stock-check', 'true'])
    expect(document.getElementById(select.getAttribute('aria-describedby')!.split(' ').at(-1)!)?.textContent).toContain(TIME.notOffered)
    await save(root)
    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(select)

    await choose(select, 'daily-news')
    expect(select.getAttribute('aria-invalid')).toBeNull()
    await save(root)
    expect(put.mock.calls[0]).toMatchObject(['flows/daily-news/schedules', { schedules: [{ name: 'morning' }, { name: 'noon' }, { name: 'evening', input: { shelf: 'top' } }], stamp: 'a' }])
  })

  // Fails without: the kept input read by the fields named now; a value of a field no longer named would go unseen.
  it('shows the kept input by the fields the newest version names now, and names what they do not show', async () => {
    const first = await onSchedules('daily-news/morning')
    await typeIn(orderOf(first), '7')
    await waited()
    flows = [{ ...NEWS, takes: taking('tone') }, CHECK]

    const root = await onSchedules('daily-news/morning')
    await pressed(root, 'Continue')
    expect((controlNamed(root, 'tone') as HTMLInputElement).value).toBe('')
    expect(root.textContent).toContain('The run is also given order, which this form does not show.')

    await save(root)
    expect(put.mock.calls[0]![1].schedules[0].input).toEqual({ order: 7 })
  })

  /** The input of the time stored now, in the flow whose newest version names `names`. */
  const storedWith = (input: Record<string, unknown>, stamp: string, ...names: string[]): void => {
    flows = [{ ...NEWS, stamp, takes: names.length === 0 ? null : taking(...names), schedules: [entry('morning', { input })] }, CHECK]
  }
  const morning = () => onSchedules('daily-news/morning')
  const boxOf = (root: ParentNode, name: string) => (name === RUN_INPUT.label ? control(root, name) : controlNamed(root, name)) as HTMLInputElement
  const sentInput = () => put.mock.calls.at(-1)![1].schedules[0].input

  // Fails without: what was typed told apart from the input it was typed over; a save would send that one, with the fresh stamp.
  it.each([
    ['a field', ['topic'], 'topic', { topic: 'a' }, { topic: 'b' }],
    ['the box of a text', [], RUN_INPUT.label, { text: 'a', locale: 'lt' }, { text: 'b', locale: 'en' }],
  ])('sends what %s shows after two times "Continue", where the time became what had been typed', async (_, names, name, before, since) => {
    storedWith(before, 'a', ...names)
    await typeIn(boxOf(await morning(), name), 'b')
    await waited()
    storedWith(since, 'b', ...names)
    await leaveEdit(async () => {
      const root = await morning()
      await pressed(root, 'Continue')

      return root
    })

    const root = await morning()
    await pressed(root, 'Continue')
    expect(boxOf(root, name).value).toBe('b')
    await save(root)
    expect(sentInput()).toEqual({ ...before, [Object.keys(before)[0]!]: 'b' })
  })

  // Fails without: a field nobody touched sent as the form shows it, once the time has another value there.
  it('sends the fields nobody touched as the form shows them, whatever the time has by now', async () => {
    storedWith({ topic: 'a', tone: 'calm' }, 'a', 'topic', 'tone')
    await leaveEdit(morning)
    storedWith({ topic: 'b', tone: 'loud' }, 'b', 'topic', 'tone')

    const root = await morning()
    await pressed(root, 'Continue')
    expect([boxOf(root, 'topic').value, boxOf(root, 'tone').value]).toEqual(['a', 'calm'])
    await typeIn(boxOf(root, 'tone'), 'soft')
    await save(root)
    expect(sentInput()).toEqual({ topic: 'a', tone: 'soft' })
  })

  // Fails without: a draft that holds just what the time has by now let go; it would be offered though nothing differs.
  it.each([
    ['fields', ['topic', 'tone'], 'topic', { topic: 'a', tone: 'calm' }, { tone: 'calm', topic: 'b' }],
    ['the box of a text', [], RUN_INPUT.label, { text: 'a', locale: 'lt' }, { locale: 'lt', text: 'b' }],
  ])('drops the kept edits of %s on "Continue" where the time became what they hold', async (_, names, name, before, since) => {
    storedWith(before, 'a', ...names)
    await typeIn(boxOf(await morning(), name), 'b')
    await waited()
    storedWith(since, 'b', ...names)

    await pressed(await morning(), 'Continue')

    expect(draft('daily-news/morning')).toBeNull()
  })

  // Fails without: the edits compared with the time as it was read, once the newest version names other fields; they would be let go as the name is typed back.
  it('keeps an older input where the fields change after "Continue" and the name is typed back', async () => {
    storedWith({ topic: 'a' }, 'a', 'topic')
    await leaveEdit(morning)
    storedWith({ topic: 'b' }, 'b', 'topic')
    const root = await morning()
    await pressed(root, 'Continue')

    storedWith({ topic: 'b' }, 'b', 'topic', 'tone')
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await save(root)
    expect(boxOf(root, 'tone')).not.toBeNull()
    await typeIn(nameOf(root)!, 'morning')
    await waited()

    expect(draft('daily-news/morning')!.held.form.written).toEqual({ topic: 'a' })
  })

  // Fails without: the kept zone among those offered; the box would stand empty until the host's list is read, or for good.
  it('shows a kept zone the host does not know as it does a stored one', async () => {
    await leaveEdit(() => onSchedules('daily-news/morning'))
    const kept = draft('daily-news/morning')!
    write({ ...kept, held: { ...kept.held, form: { ...kept.held.form, zone: 'Moon/Base' } } })

    const root = await onSchedules('daily-news/morning')
    await pressed(root, 'Continue')

    expect(control<HTMLSelectElement>(root, 'By the clock of').selectedOptions[0]?.text).toBe('Moon/Base (not known on this host)')
  })

  // Fails without: a place in the dialog for the focus, which falls to nothing as the pressed button goes.
  it.each(['Continue', 'Discard'])('puts the focus on the first field after "%s"', async (answer) => {
    await leaveEdit(() => onSchedules('daily-news/morning'))
    const root = await onSchedules('daily-news/morning')
    vi.spyOn(window, 'confirm').mockReturnValue(true)

    button(root, answer).focus()
    await pressed(root, answer)

    expect(document.activeElement).toBe(nameOf(root))
  })
})

describe('the time an address asks for', () => {
  // Fails without: `time` taken out of the address, and `time` alone; a reload would open the dialog again, or the pair compared would go.
  it("opens once, and only its part leaves the address of a flow's page", async () => {
    const root = await open(Versions, { compare: '1-2', time: 'morning' })

    expect(nameOf(root)!.value).toBe('morning')
    expect(route.query).toEqual({ compare: '1-2' })
    expect(replace).toHaveBeenCalledTimes(1)
  })

  // Fails without: an address that names no flow told from one that asks for a new time.
  it('opens nothing on Schedules where it names no time, and is taken out of the address', async () => {
    const root = await onSchedules('morning')

    expect(dialog(root)).toBeNull()
    expect(route.query).toEqual({})
  })

  // Fails without: the form opened for a time that is asleep, whose row offers no "Edit"; its kept edits could not be saved from the list.
  it('opens the form of a time that is asleep, and saves it', async () => {
    flows = [{ ...NEWS, kind: 'trigger.manual', asleep: 'It sleeps.', schedules: [entry('morning')] }]
    await leaveEdit(() => onSchedules('daily-news/morning'))
    const root = await onSchedules('daily-news/morning')
    expect(dialog(root)).not.toBeNull()

    await pressed(root, 'Continue')
    await save(root)
    expect(put).toHaveBeenCalledWith('flows/daily-news/schedules', { stamp: 'a', schedules: [expect.objectContaining({ name: 'left here' })] })
  })

  // Fails without: a time whose name is `new` told from one that is not stored yet.
  it('opens the stored time named new', async () => {
    flows = [{ ...NEWS, schedules: [entry('new')] }]

    expect(nameOf(await onSchedules('daily-news/new'))!.value).toBe('new')
  })

  const PAGES = [
    ['Schedules', () => onSchedules('daily-news/morning')],
    ["the flow's page", () => onFlow('morning')],
  ] as const

  // Fails without: the line in the place of the dialog of a time that is gone; its edits could not be read or given up there.
  it.each(PAGES)('shows the line of a time that is gone in the place of its dialog on %s', async (_, reach) => {
    await leaveEdit(reach)
    flows = [{ ...NEWS, schedules: [entry('noon')] }, CHECK]
    const root = await reach()

    expect(dialog(root)).toBeNull()
    expect(line(root)).toContain('to a time no longer there.')
    await pressed(root, 'Show them')
    expect(line(root)).toContain('"left here"')
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    expect(leaves.map((leave) => leave())).not.toContain(false)
    expect(confirm).not.toHaveBeenCalled()

    await pressed(root, 'Discard')
    expect(line(root)).toBeNull()
    expect(draft('daily-news/morning')).toBeNull()
  })

  // Fails without: the line of a time the person may not change on a flow's page, which had no form without the right.
  it("shows the line of a time that is no longer the person's to change on a flow's page", async () => {
    await leaveEdit(() => onFlow('morning'))
    may = false
    const root = await onFlow('morning')

    expect(dialog(root)).toBeNull()
    expect(line(root)).toContain('You may no longer change it.')
  })

  // Fails without: the address waiting for the flow the page goes to; the time would be looked for in the flow it leaves.
  it("opens a time of the flow the route gives a flow's page to, from that flow's times", async () => {
    flows = [NEWS, { ...CHECK, schedules: [entry('late')] }]
    const root = await onFlow('')
    route.query = { time: 'late' }
    slug.value = 'stock-check'
    await drawn()

    expect(nameOf(root)?.value).toBe('late')
    await typeIn(nameOf(root)!, 'later')
    await save(root)
    expect(put).toHaveBeenCalledWith('flows/stock-check/schedules', { stamp: 'c1', schedules: [expect.objectContaining({ name: 'later' })] })
  })

  // Fails without: the line let go with the flow; one of the flow left would stand on the page of another.
  it('takes the line of a time that is gone away when the route gives the page to another flow', async () => {
    await leaveEdit(() => onFlow('morning'))
    flows = [{ ...NEWS, schedules: [] }, CHECK]
    const root = await onFlow('morning')
    expect(line(root)).not.toBeNull()

    slug.value = 'stock-check'
    await drawn()
    expect(line(root)).toBeNull()
    expect(draft('daily-news/morning')).not.toBeNull()
  })

  // Fails without: the condition of the button "Add a time"; the address would open a form the page offers to nobody.
  it("shows the line of a new time on the page of a flow that starts at no schedule trigger", async () => {
    await leaveEdit(() => onFlow('~new'))
    flows = [{ ...NEWS, kind: 'trigger.webhook' }]
    const root = await onFlow('~new')

    expect(dialog(root)).toBeNull()
    expect(line(root)).not.toBeNull()
    expect(draft('daily-news/~new')).not.toBeNull()
  })

  // Fails without: the edits of a new time begun on a flow's page that is gone are shown nowhere, behind "not found" alone.
  it('shows the line of a new time in the place of "not found" where its flow is gone', async () => {
    await leaveEdit(() => onFlow('~new'))
    get.mockRejectedValue(new ApiError(404))
    const root = await onFlow('~new')

    expect(line(root)).toContain('to a time no longer there.')
    expect(root.textContent).not.toContain('There is no such thing here.')

    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await pressed(root, 'Discard')

    expect(draft('daily-news/~new')).toBeNull()
    expect(root.textContent).toContain('There is no such thing here.')
  })

  // Fails without: a way to read a new time's edits where no flow can be given one; the dialog has no flow to open for.
  it('shows the line of a new time where no flow can be given one', async () => {
    await leaveEdit(() => onSchedules('~new'))
    flows = []
    const root = await onSchedules('~new')

    expect(dialog(root)).toBeNull()
    expect(line(root)).toContain('You may no longer change it.')
  })

  // Fails without: a flow whose times could not be read told from one that has lost the time.
  it('says nothing of a time whose flow could not be read, and keeps its draft', async () => {
    await leaveEdit(() => onSchedules('daily-news/morning'))
    flows = [{ ...NEWS, stamp: '', schedules: [] }, CHECK]
    const root = await onSchedules('daily-news/morning')

    expect([dialog(root), line(root)]).toEqual([null, null])
    expect(draft('daily-news/morning')).not.toBeNull()
  })
})
