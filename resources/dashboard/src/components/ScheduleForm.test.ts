import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, reactive, ref, type App } from 'vue'
import { ApiError } from '../api'
import type { Entry } from '../schedules/write'
import ScheduleForm from './ScheduleForm.vue'

const { post, put } = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), post, put }))
vi.mock('../leaving', () => ({ useLeaving: () => undefined }))

// jsdom may lack the dialog's methods: a closing is heard as the browser says it, by a `close` event, and only of a
// dialog that is open.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  if (this.hasAttribute('open')) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}

const entry = (name: string): Entry => ({ name, cron: '0 7 * * *', timezone: 'UTC', input: {}, on: true })
const FLOWS = [{ slug: 'daily-news', name: 'Daily news' }, { slug: 'stock-check', name: 'Stock check' }]
const NOTE = 'The flows whose active version starts at a schedule trigger. One flow is not listed: Old report.'

let app: App | null = null

beforeEach(() => {
  post.mockReset().mockResolvedValue({ words: 'Every day at 08:00', next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC'] })
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

type Opening = Parameters<InstanceType<typeof ScheduleForm>['open']>[0]

/** The form opened as a page opens it; a page that lets the flow be chosen gives the chosen one's times and stamp. */
async function opened(what: Opening) {
  const given = reactive<{ entries: Entry[]; stamp: string }>({ entries: [entry('morning')], stamp: 'of-daily-news' })
  const sent: unknown[][] = []
  const form = ref<InstanceType<typeof ScheduleForm> | null>(null)
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp(
    defineComponent({
      setup: () => () =>
        h(ScheduleForm, {
          ref: form, ...given,
          onSaved: (...of: unknown[]) => sent.push(['saved', ...of]),
          onStale: () => sent.push(['stale']),
          onFlow: (slug: string) => {
            sent.push(['flow', slug])
            Object.assign(given, { entries: [], stamp: `of-${slug}` })
          },
        }),
    }),
  )
  app.mount(root)
  await form.value!.open(what)

  return { root, sent, form: () => root.querySelector('form')! }
}

const labels = (root: Element) => [...root.querySelectorAll('label')].map((label) => (label.textContent ?? '').trim())
const field = <T extends HTMLElement>(root: Element, label: string): T => {
  const of = [...root.querySelectorAll('label')].find((one) => (one.textContent ?? '').trim() === label)!

  return root.querySelector<T>(`[id="${of.getAttribute('for')}"]`)!
}

async function type(control: HTMLInputElement | HTMLTextAreaElement, text: string): Promise<void> {
  control.value = text
  control.dispatchEvent(new Event('input'))
  await nextTick()
}

async function choose(control: HTMLSelectElement, value: string): Promise<void> {
  control.value = value
  control.dispatchEvent(new Event('change'))
  await nextTick()
}

async function save(form: HTMLFormElement): Promise<void> {
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await new Promise((resolve) => setTimeout(resolve))
}

describe('ScheduleForm: the flow of a new time', () => {
  it('asks for the flow first, with the flows it is given, the chosen one and the note', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })

    expect(root.querySelector('h2')?.textContent).toBe('Add a time')
    expect(labels(root).slice(0, 2)).toEqual(['Flow', 'Name'])
    const select = field<HTMLSelectElement>(root, 'Flow')
    expect([...select.options].map((option) => [option.value, option.text])).toEqual([['daily-news', 'Daily news'], ['stock-check', 'Stock check']])
    expect(select.value).toBe('daily-news')
    expect(document.activeElement).toBe(select)
    expect(root.querySelector(`[id="${select.getAttribute('aria-describedby')}"]`)?.textContent).toBe(NOTE)
  })

  // Fails without: `roomy` given to the input, which has four rows elsewhere.
  it('gives what the run is given three rows', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })

    expect(field<HTMLTextAreaElement>(root, 'What the run is given').rows).toBe(3)
  })

  // Fails without: the flow the form saves to following the choice; the address would stay the first flow's.
  it('says which flow is chosen, keeps what was typed, and saves to that flow from its times and its stamp', async () => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    await type(field<HTMLInputElement>(root, 'Name'), 'evening')
    await type(field<HTMLTextAreaElement>(root, 'What the run is given'), 'Collect the news.')

    await choose(field<HTMLSelectElement>(root, 'Flow'), 'stock-check')
    expect(sent).toEqual([['flow', 'stock-check']])
    expect(field<HTMLInputElement>(root, 'Name').value).toBe('evening')
    expect(field<HTMLTextAreaElement>(root, 'What the run is given').value).toBe('Collect the news.')

    await save(form())
    expect(put.mock.calls).toHaveLength(1)
    expect(put.mock.calls[0]![0]).toBe('flows/stock-check/schedules')
    expect(put.mock.calls[0]![1]).toMatchObject({ stamp: 'of-stock-check', schedules: [{ name: 'evening', input: { text: 'Collect the news.' } }] })
    expect(put.mock.calls[0]![1].schedules).toHaveLength(1)
    expect(sent.at(-1)).toEqual(['saved', 'evening', 'stock-check'])
  })

  // Fails without: the refusal taken back with the flow it was of.
  it('takes back what a save said of one flow when another is chosen', async () => {
    const { root, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    put.mockRejectedValueOnce(new ApiError(422, null, { message: 'The times have problems.', problems: { 1: { name: ['settings.schedules.1.name is taken'] } } }))
    await type(field<HTMLInputElement>(root, 'Name'), 'morning')
    await save(form())
    expect(root.textContent).toContain('name is taken')

    await choose(field<HTMLSelectElement>(root, 'Flow'), 'stock-check')
    expect(root.textContent).not.toContain('name is taken')
    expect(field<HTMLInputElement>(root, 'Name').getAttribute('aria-invalid')).toBeNull()
  })

  // Fails without: the choice held while a save is in flight; its answer would be read as the other flow's.
  it('keeps the flow while a save is in flight', async () => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: null, flows: FLOWS, note: NOTE })
    let answer: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    await type(field<HTMLInputElement>(root, 'Name'), 'evening')
    await save(form())

    const select = field<HTMLSelectElement>(root, 'Flow')
    await choose(select, 'stock-check')
    expect(select.value).toBe('daily-news')
    answer({ saved: true, stamp: 'z' })
    await new Promise((resolve) => setTimeout(resolve))
    expect(sent).toEqual([['saved', 'evening', 'daily-news']])
  })
})

describe("ScheduleForm: on a flow's own page", () => {
  it('draws no choice of a flow, opens on the name, and saves to the flow it was opened for', async () => {
    const { root, sent, form } = await opened({ slug: 'daily-news', entry: entry('morning') })

    expect(root.querySelector('h2')?.textContent).toBe('A time of daily-news')
    expect(labels(root)).toEqual(['Name', 'Repeats', 'At', 'By the clock of', 'What the run is given', 'This time is on'])
    expect(document.activeElement).toBe(field(root, 'Name'))

    await save(form())
    expect(put).toHaveBeenCalledWith('flows/daily-news/schedules', { schedules: [entry('morning')], stamp: 'of-daily-news' })
    expect(sent).toEqual([['saved', 'morning', 'daily-news']])
  })

  it('opened for a new time with no flows, keeps the heading that names the flow', async () => {
    const { root } = await opened({ slug: 'daily-news', entry: null })

    expect(root.querySelector('h2')?.textContent).toBe('A time of daily-news')
    expect(labels(root)[0]).toBe('Name')
  })
})
