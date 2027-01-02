import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, reactive, ref } from 'vue'
import { ApiError } from '../api'
import { type Entry, saveOutcome } from '../schedules/write'
import type { InputTakes } from '../types'
import ScheduleForm from './ScheduleForm.vue'
import { MISFIT_WARNING, button, choose, configuredAt, control, controlNamed, duplicateIds, mountsApps, type } from '../testing'

const { post, put } = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), post, put }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const entry = (name: string): Entry => ({ name, cron: '0 7 * * *', timezone: 'UTC', input: {}, on: true })
const FLOWS = [{ slug: 'daily-news', name: 'Daily news' }, { slug: 'stock-check', name: 'Stock check' }]
const NOTE = 'The flows whose active version starts at a schedule trigger. One flow is not listed: Old report.'

beforeEach(() => {
  configuredAt()
  post.mockReset().mockResolvedValue({ words: 'Every day at 08:00', next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC'] })
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
})

const { mount, unmount } = mountsApps()

type Opening = Parameters<InstanceType<typeof ScheduleForm>['open']>[0]

/** The form opened as a page opens it; a page that lets the flow be chosen gives the chosen one's times and stamp. */
async function opened(what: Opening, more: { takes?: InputTakes | null; runsNow?: number | null } = {}) {
  const given = reactive<{ entries: Entry[]; stamp: string; flowName: string; takes?: InputTakes | null; runsNow?: number | null }>({ entries: [entry('morning')], stamp: 'of-daily-news', flowName: 'Daily news', ...more })
  const sent: unknown[][] = []
  const form = ref<InstanceType<typeof ScheduleForm> | null>(null)
  const { root } = mount(
    defineComponent({
      setup: () => () =>
        h(ScheduleForm, {
          ref: form, ...given,
          onSaved: (...of: unknown[]) => sent.push(['saved', ...of]),
          onStale: (done: () => void) => {
            sent.push(['stale'])
            done()
          },
          onFlow: (slug: string) => {
            sent.push(['flow', slug])
            Object.assign(given, { entries: [], stamp: `of-${slug}` })
          },
        }),
    }),
  )
  await form.value!.open(what)

  return { root, sent, given, form: () => root.querySelector('form')! }
}

const labels = (root: Element) => [...root.querySelectorAll('label')].map((label) => (label.textContent ?? '').trim())

async function save(form: HTMLFormElement): Promise<void> {
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await new Promise((resolve) => setTimeout(resolve))
}

describe('ScheduleForm: the flow of a new time', () => {
  it('asks for the flow first, with the flows it is given, the chosen one and the note', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })

    expect(root.querySelector('h2')?.textContent).toBe('Add a time')
    expect(labels(root).slice(0, 2)).toEqual(['Flow', 'Name'])
    const select = control<HTMLSelectElement>(root, 'Flow')
    expect([...select.options].map((option) => [option.value, option.text])).toEqual([['daily-news', 'Daily news'], ['stock-check', 'Stock check']])
    expect(select.value).toBe('daily-news')
    expect(document.activeElement).toBe(select)
    expect(root.querySelector(`[id="${select.getAttribute('aria-describedby')}"]`)?.textContent).toBe(NOTE)
  })

  // Fails without: `roomy` given to the input, which has four rows elsewhere.
  it('gives what the run is given three rows', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })

    expect(control<HTMLTextAreaElement>(root, 'What the run is given').rows).toBe(3)
  })

  // Fails without: the flow the form saves to following the choice; the address would stay the first flow's.
  it('says which flow is chosen, keeps what was typed, and saves to that flow from its times and its stamp', async () => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    await type(control<HTMLInputElement>(root, 'Name'), 'evening')
    await type(control<HTMLTextAreaElement>(root, 'What the run is given'), 'Collect the news.')

    await choose(control<HTMLSelectElement>(root, 'Flow'), 'stock-check')
    expect(sent).toEqual([['flow', 'stock-check']])
    expect(control<HTMLInputElement>(root, 'Name').value).toBe('evening')
    expect(control<HTMLTextAreaElement>(root, 'What the run is given').value).toBe('Collect the news.')

    await save(form())
    expect(put.mock.calls).toHaveLength(1)
    expect(put.mock.calls[0]![0]).toBe('flows/stock-check/schedules')
    expect(put.mock.calls[0]![1]).toMatchObject({ stamp: 'of-stock-check', schedules: [{ name: 'evening', input: { text: 'Collect the news.' } }] })
    expect(put.mock.calls[0]![1].schedules).toHaveLength(1)
    expect(sent.at(-1)).toEqual(['saved', 'evening', 'stock-check', []])
  })

  // Fails without: the refusal taken back with the flow it was of.
  it('takes back what a save said of one flow when another is chosen', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    put.mockRejectedValueOnce(new ApiError(422, null, { message: 'The times have problems.', problems: { 1: { name: ['settings.schedules.1.name is taken'] } } }))
    await type(control<HTMLInputElement>(root, 'Name'), 'morning')
    await save(form())
    expect(root.textContent).toContain('name is taken')

    await choose(control<HTMLSelectElement>(root, 'Flow'), 'stock-check')
    expect(root.textContent).not.toContain('name is taken')
    expect(control<HTMLInputElement>(root, 'Name').getAttribute('aria-invalid')).toBeNull()
  })

  // Fails without: a refusal, or no answer, of the save read as what it is; the form would close, or say nothing.
  it.each([
    [new ApiError(403, null, { message: 'Forbidden.' }), 403],
    [new ApiError(500, null, null), 500],
    [new TypeError('Failed to fetch'), 0],
  ])('stays open and says why a save came to nothing: %s', async (error, status) => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    put.mockRejectedValueOnce(error)
    await type(control<HTMLInputElement>(root, 'Name'), 'evening')
    await save(form())

    expect(root.querySelector('form [role="alert"]')?.textContent).toContain(saveOutcome(status, null, 0).alert)
    expect(sent).toEqual([])
  })

  // Fails without: the choice held while a save is in flight; its answer would be read as the other flow's.
  it('keeps the flow while a save is in flight', async () => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    let answer: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    await type(control<HTMLInputElement>(root, 'Name'), 'evening')
    await save(form())

    const select = control<HTMLSelectElement>(root, 'Flow')
    await choose(select, 'stock-check')
    expect(select.value).toBe('daily-news')
    answer({ saved: true, stamp: 'z' })
    await new Promise((resolve) => setTimeout(resolve))
    expect(sent).toEqual([['saved', 'evening', 'daily-news', []]])
  })
})

describe("ScheduleForm: on a flow's own page", () => {
  it('draws no choice of a flow, opens on the name, and saves to the flow it was opened for', async () => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: entry('morning') })

    expect(root.querySelector('h2')?.textContent).toBe('A time of daily-news')
    expect(labels(root)).toEqual(['Name', 'Repeats', 'At', 'By the clock of', 'What the run is given', 'This time is on'])
    expect(document.activeElement).toBe(control(root, 'Name'))

    await save(form())
    expect(put).toHaveBeenCalledWith('flows/daily-news/schedules', { schedules: [entry('morning')], stamp: 'of-daily-news' })
    expect(sent).toEqual([['saved', 'morning', 'daily-news', []]])
  })

  it('opened for a new time with no flows, keeps the heading that names the flow', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: null })

    expect(root.querySelector('h2')?.textContent).toBe('A time of daily-news')
    expect(labels(root)[0]).toBe('Name')
  })
})

describe('ScheduleForm: a browser zone the host does not know', () => {
  // Fails without: the zone alone taken as opened anew; what was typed before the first check answers would read as no edit.
  it('opens at UTC, and still asks about what was typed before the host answered', async () => {
    vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone: 'Moon/Base' } as Intl.ResolvedDateTimeFormatOptions)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    let answer: (body: unknown) => void = () => {}
    post.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    const { root } = await opened({ slug: 'daily-news', entry: null })
    await type(control<HTMLInputElement>(root, 'Name'), 'evening')

    answer({ words: null, next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC'] })
    await new Promise((resolve) => setTimeout(resolve))
    expect(control<HTMLSelectElement>(root, 'By the clock of').value).toBe('UTC')

    button(root, 'Cancel').click()
    expect(confirm).toHaveBeenCalledTimes(1)
    vi.restoreAllMocks()
  })
})

describe('ScheduleForm: what the run is given, as a text', () => {
  // Fails without: the JSON switch taken away; a flow that names no field is given a text alone.
  it('draws one text box and no button that offers JSON', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: entry('morning') })

    expect(root.querySelectorAll('textarea')).toHaveLength(1)
    expect([...root.querySelectorAll('button')].map((button) => (button.textContent ?? '').trim())).not.toContain('Give a JSON object instead')
    expect(root.textContent).not.toContain('The run is also given')
  })

  // Fails without: the other keys' line under the box and the stored keys written back, so a save would drop locale unseen.
  it('names the stored keys the box does not show, and saves them back', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { text: 'Hi', locale: 'lt' } } })
    const box = control<HTMLTextAreaElement>(root, 'What the run is given')
    const line = root.querySelector(`[id="${box.id.replace(/-field$/, '-more')}"]`)!

    expect(box.value).toBe('Hi')
    expect(line.textContent).toBe('The run is also given locale, which this box does not show.')
    expect([...line.querySelectorAll('code')].map((code) => code.textContent)).toEqual(['locale'])
    expect(box.getAttribute('aria-describedby')!.split(' ')).toEqual([box.id.replace(/-field$/, '-help'), line.id])

    await type(box, 'Hello')
    await save(form())
    expect(put.mock.calls[0]![1].schedules[0].input).toEqual({ text: 'Hello', locale: 'lt' })
  })
})

/** The flow order-note, as version 5 names it. */
const ORDER_NOTE = (version = 5): InputTakes => ({
  version,
  trigger: 'trigger.schedule',
  source: null,
  on: [],
  named: [],
  fields: [{ name: 'order', type: 'integer', required: true }, { name: 'tone', type: 'string', one_of: ['warm', 'plain'] }, { name: 'tags', type: 'string', list: true }],
})

describe('ScheduleForm: a flow whose newest version names fields', () => {
  // Fails without: the form of the list drawn in the place of the box, and its input saved.
  it('draws the fields, and saves what they hold as the entry\'s input', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: null }, { takes: ORDER_NOTE(), runsNow: 5 })

    expect([...root.querySelectorAll('code')].map((code) => code.textContent)).toEqual(['order', 'tone', 'tags'])
    expect(root.querySelector('textarea')).toBeNull()
    expect(duplicateIds(root)).toEqual([])
    await type(controlNamed(root, 'order') as HTMLInputElement, '1042')
    await type(control<HTMLInputElement>(root, 'Name'), 'evening')
    await save(form())
    expect(put.mock.calls[0]![1].schedules[1]).toMatchObject({ name: 'evening', input: { order: 1042 } })
  })

  // Fails without: the sentence of whose list the form draws, and the second one only where another version runs the time.
  it('says whose list it draws, and which version runs the time where that is another', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: entry('morning') }, { takes: ORDER_NOTE(), runsNow: 4 })

    expect(root.textContent).toContain('The fields are those version 5 names, the newest version of the flow. Version 4, the active one, runs this time now.')
    unmount()
    const same = await opened({ slug: 'daily-news', entry: entry('morning') }, { takes: ORDER_NOTE(), runsNow: 5 })
    expect(same.root.textContent).toContain('The fields are those version 5 names, the newest version of the flow.')
    expect(same.root.textContent).not.toContain('the active one, runs this time now')
  })

  // Fails without: the entry's misfit put under the field it names as the form opens.
  it('opens with the stored input\'s misfit under its field', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: entry('morning'), misfit: { order: ['order is required'] } }, { takes: ORDER_NOTE() })
    const order = controlNamed(root, 'order')

    expect(order.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(`${order.id}--problem`)?.textContent).toContain('order is required')
  })

  // Fails without: a 422's sentence of a field read by its path, and the input's own said above the form.
  it('puts a refused save\'s sentence under its field, and the input\'s own above the form', async () => {
    put.mockRejectedValueOnce(new ApiError(422, null, { message: 'The times have problems.', problems: { 0: { 'input.order': ['order is required'], input: ['settings.schedules.0.input must be an object'] } } }))
    const { root, form } = await opened({ slug: 'daily-news', entry: entry('morning') }, { takes: ORDER_NOTE() })

    await save(form())
    expect(document.getElementById(`${controlNamed(root, 'order').id}--problem`)?.textContent).toContain('order is required')
    expect(root.textContent).toContain('input must be an object')
    expect(root.textContent).not.toContain('settings.schedules.0.input')
  })

  // Fails without: the other keys' line under the form, and the keys no field names saved back.
  it('names the stored keys the form does not show, and saves them back', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { order: 7, locale: 'lt' } } }, { takes: ORDER_NOTE() })

    expect(root.textContent).toContain('The run is also given locale, which this form does not show.')
    const group = root.querySelector('[role="group"][aria-describedby]')!
    expect(document.getElementById(group.getAttribute('aria-describedby')!)?.textContent).toBe('The run is also given locale, which this form does not show.')
    await save(form())
    expect(put.mock.calls[0]![1].schedules[0].input).toEqual({ order: 7, locale: 'lt' })
  })

  // Fails without: the warnings of a save given to the page, which says them with the save.
  it('gives the page the warnings of a save that went through', async () => {
    put.mockResolvedValueOnce({ saved: true, stamp: 'z', warnings: { 0: [MISFIT_WARNING] } })
    const { sent, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { order: 7 } } }, { takes: ORDER_NOTE(), runsNow: 4 })

    await save(form())
    expect(sent).toEqual([['saved', 'morning', 'daily-news', [MISFIT_WARNING]]])
  })
})

/** A list with a required yes or no, a whole number and a group, as a newer version may name it. */
const ALERT = (): InputTakes => ({
  version: 6,
  trigger: 'trigger.schedule',
  source: null,
  on: [],
  named: [],
  fields: [
    { name: 'urgent', type: 'boolean', required: true },
    { name: 'count', type: 'integer' },
    { name: 'meta', type: 'group', fields: [{ name: 'who', type: 'string' }, { name: 'where', type: 'string' }] },
  ],
})

describe('ScheduleForm: a stored input the person has not touched', () => {
  // Fails without: a save that left the input untouched sending the stored input back as it was stored.
  it('saves the stored input as stored when only the name changed', async () => {
    const stored = { count: 3, locale: 'lt' }
    const { root, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: stored } }, { takes: ALERT() })

    await type(control<HTMLInputElement>(root, 'Name'), 'evening')
    await save(form())
    expect(JSON.stringify(put.mock.calls[0]![1].schedules[0].input)).toBe(JSON.stringify(stored))
  })

  // Fails without: an untouched field kept as stored when another field is touched.
  it('keeps an untouched field\'s stored value beside a touched one', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { urgent: false, count: '5' } } }, { takes: ALERT() })

    await choose(controlNamed(root, 'urgent') as HTMLSelectElement, 'true')
    await save(form())
    expect(JSON.stringify(put.mock.calls[0]![1].schedules[0].input)).toBe(JSON.stringify({ urgent: true, count: '5' }))
  })

  // Fails without: a required yes or no the stored input lacks shown at Yes, a value that is not stored.
  it('opens a required yes or no the stored input lacks at "Choose", and saves nothing for it untouched', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { count: 3 } } }, { takes: ALERT() })
    const urgent = controlNamed(root, 'urgent') as HTMLSelectElement

    expect(urgent.value).toBe('')
    expect(urgent.options[0]!.text).toBe('Choose')
    await type(controlNamed(root, 'count') as HTMLInputElement, '4')
    await save(form())
    expect(put.mock.calls[0]![1].schedules[0].input).toEqual({ count: 4 })
  })

  // Fails without: a new time's untouched required yes or no saved at Yes, which nobody chose.
  it('saves nothing for a new time\'s required yes or no left at "Choose"', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: null }, { takes: ALERT() })

    await type(control<HTMLInputElement>(root, 'Name'), 'evening')
    await type(controlNamed(root, 'count') as HTMLInputElement, '2')
    await save(form())
    expect(put.mock.calls[0]![1].schedules[1].input).toEqual({ count: 2 })
  })

  // Fails without: untouched judged by path, so a group's other fields keep their stored values.
  it('keeps a group\'s untouched fields as stored when one of its fields is touched', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { urgent: false, meta: { who: 'Ann', where: 5 } } } }, { takes: ALERT() })

    await type(controlNamed(root, 'who') as HTMLInputElement, 'Bo')
    await save(form())
    expect(put.mock.calls[0]![1].schedules[0].input).toEqual({ urgent: false, meta: { who: 'Bo', where: 5 } })
  })

  // Fails without: a re-read of the same list leaving the form's state as it was, so nothing reads as edited.
  it('does not rebuild the form when the page reads the same list again', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { root, given } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { urgent: false, count: ' 5 ' } } }, { takes: ALERT() })

    given.takes = ALERT()
    await nextTick()
    button(root, 'Cancel').click()
    expect(confirm).not.toHaveBeenCalled()
    confirm.mockRestore()
  })

  // Fails without: a form the page fills again by another list, as the person left it, counts as edited; or an edit made before that is let go unasked.
  it.each([
    ['nothing', 0, async () => {}],
    ['a field changed and changed back', 0, async (root: HTMLElement) => {
      await type(controlNamed(root, 'count') as HTMLInputElement, '6')
      await type(controlNamed(root, 'count') as HTMLInputElement, ' 5 ')
    }],
    ['a field of the input', 1, async (root: HTMLElement) => type(controlNamed(root, 'count') as HTMLInputElement, '6')],
    ['the name', 1, async (root: HTMLElement) => type(root.querySelector('input')!, 'evening')],
  ])('asks on Cancel of what the person edited, not of another list read behind the form: %s edited', async (_, asked, edit) => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { root, given } = await opened({ slug: 'daily-news', entry: { ...entry('morning'), input: { urgent: false, count: ' 5 ' } } }, { takes: ALERT() })
    await edit(root)

    given.takes = ORDER_NOTE()
    await nextTick()
    button(root, 'Cancel').click()

    expect(confirm).toHaveBeenCalledTimes(asked)
    confirm.mockRestore()
  })
})
