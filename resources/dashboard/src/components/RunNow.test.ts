import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { ApiError } from '../api'
import type { RunNowRead } from '../types'
import RunNow from './RunNow.vue'
import { button, controlNamed, duplicateIds, mountsApps, type } from '../testing'
import { MAIL, MAIL_FIELDS } from './fields/testing'

const { get, postKeyed } = vi.hoisted(() => ({ get: vi.fn(), postKeyed: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, postKeyed }))
vi.mock('vue-router', async () => ({ RouterLink: (await import('../testing')).AnchorStub }))

/** The flow order-note: a whole number that is required, a text that is one of two values, a list of texts. */
const ORDER_NOTE = [
  { name: 'order', type: 'integer', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
  { name: 'tags', type: 'string', list: true },
]

const read = (fields: unknown[] | null): RunNowRead => ({
  version: 4,
  calls_model: false,
  refusal: null,
  reason: null,
  spent: { amount: '0.41', currency: 'USD', day: null },
  takes: { version: 4, trigger: 'trigger.manual', source: null, on: [], named: [], fields },
})

beforeEach(() => {
  postKeyed.mockReset().mockResolvedValue({ status: 202, body: { run: 9001, status: 'queued' } })
  get.mockReset().mockImplementation(async (path: string) => (path.endsWith('/starts') ? { starts: [] } : { fields: [] }))
})

const { mount } = mountsApps()

async function opened(what: RunNowRead, draft: { state: string } | null = null): Promise<{ root: HTMLElement; asked: number[] }> {
  const dialog = ref<InstanceType<typeof RunNow> | null>(null)
  const asked: number[] = []
  const { root } = mount(defineComponent({ setup: () => () => h(RunNow, { ref: dialog, slug: 'order-note', onAsked: (run: number) => asked.push(run) }) }))
  await dialog.value!.open(what, 'trigger.manual', 'dashboard:gp', draft)
  await nextTick()

  return { root, asked }
}

async function press(root: Element): Promise<void> {
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

describe('RunNow: a page that goes to another flow under the window', () => {
  // Fails without: the slug the window was opened with posted to, though the page's prop has moved on.
  it('posts to the flow it was opened for', async () => {
    const slug = ref('order-note')
    const dialog = ref<InstanceType<typeof RunNow> | null>(null)
    mount(defineComponent({ setup: () => () => h(RunNow, { ref: dialog, slug: slug.value }) }))
    await dialog.value!.open(read(null), 'trigger.manual', 'dashboard:gp')
    await nextTick()

    slug.value = 'other-flow'
    await nextTick()
    await press(document.querySelector('dialog')!)

    expect(postKeyed.mock.calls[0]![0]).toBe('flows/order-note/runs')
  })

  // Fails without: an answer dropped that came after the window was left; it would be told as the next window's.
  it('drops the answer of a press whose window was left, and its next window can be pressed', async () => {
    const told: [string, number][] = []
    const dialog = ref<InstanceType<typeof RunNow> | null>(null)
    mount(defineComponent({ setup: () => () => h(RunNow, { ref: dialog, slug: 'order-note', onAsked: (run: number) => told.push(['asked', run]), onAlready: (run: number) => told.push(['already', run]) }) }))
    let answer = (_: { status: number; body: unknown }): void => {}
    postKeyed.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)))
    await dialog.value!.open(read(null), 'trigger.manual', 'dashboard:gp')
    await press(document.querySelector('dialog')!)

    dialog.value!.leave()
    await dialog.value!.open(read(null), 'trigger.manual', 'dashboard:gp')
    answer({ status: 202, body: { run: 412, status: 'queued' } })
    await nextTick()
    await nextTick()

    expect(told).toEqual([])
    expect(document.querySelector('dialog[open]')).not.toBeNull()
    await press(document.querySelector('dialog')!)
    expect(postKeyed).toHaveBeenCalledTimes(2)
  })
})

describe('RunNow: a flow whose trigger names fields', () => {
  // Fails without: the form of the list drawn in the place of the text box.
  it('draws a control for each field, in the list\'s order, and no text box of its own', async () => {
    const { root } = await opened(read(ORDER_NOTE))

    expect([...root.querySelectorAll('code')].map((code) => code.textContent)).toEqual(['order', 'tone', 'tags'])
    expect(root.textContent).not.toContain("Sent as the run's text.")
    expect(controlNamed(root, 'order').tagName).toBe('INPUT')
    expect(document.activeElement).toBe(controlNamed(root, 'order'))
  })

  // Fails without: the form's ids of its own; its heading would take the id of the dialog's heading.
  it('gives the form ids that no other element of the dialog has', async () => {
    const { root } = await opened(read(ORDER_NOTE))
    expect(duplicateIds(root)).toEqual([])
  })

  // Fails without: the form's input sent, so the run would be given a text the list does not name.
  it('sends what the form holds', async () => {
    const { root, asked } = await opened(read(ORDER_NOTE))
    const order = controlNamed(root, 'order') as HTMLInputElement
    order.value = '1042'
    order.dispatchEvent(new Event('input'))
    await nextTick()

    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { order: 1042 } })
    expect(asked).toEqual([9001])
  })

  // Fails without: a field named like a member of every object read and written as the form's own key.
  it('opens a field named toString or __proto__ empty, and sends what is typed in it under its name', async () => {
    const { root } = await opened(read([{ name: 'toString', type: 'string' }, { name: '__proto__', type: 'string' }]))
    const proto = controlNamed(root, '__proto__') as HTMLInputElement

    expect((controlNamed(root, 'toString') as HTMLInputElement).value).toBe('')
    proto.value = 'd'
    proto.dispatchEvent(new Event('input'))
    await nextTick()

    await press(root)
    expect(JSON.stringify(postKeyed.mock.calls[0]![1])).toBe('{"input":{"__proto__":"d"}}')
  })

  // Fails without: a 422's problems put under the fields they name; they would stand in the alert, under no field.
  it('puts the server\'s sentence under the field it names, and says the whole input\'s elsewhere', async () => {
    postKeyed.mockRejectedValueOnce(new ApiError(422, null, { message: 'The input does not fit what the flow takes.', problems: { 'input.order': ['order is required'] } }))
    const { root } = await opened(read(ORDER_NOTE))

    await press(root)
    const order = controlNamed(root, 'order')
    expect(order.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(`${order.id}--problem`)?.textContent).toContain('order is required')
    expect(root.querySelector('[role="alert"][tabindex="-1"]')).toBeNull()

    postKeyed.mockRejectedValueOnce(new ApiError(422, null, { message: 'Bad.', problems: { input: ['input must be a JSON object.'] } }))
    await press(root)
    expect(root.querySelector('[role="alert"][tabindex="-1"]')?.textContent?.trim()).toBe('input must be a JSON object.')
  })

  // Fails without: a required text left empty sent as '', so the server would not refuse it and say why under its box.
  it('sends no required text left empty, and says the server\'s "is required" under its box', async () => {
    postKeyed.mockRejectedValueOnce(new ApiError(422, null, { message: 'The input does not fit what the flow takes.', problems: { 'input.title': ['title is required'] } }))
    const { root } = await opened(read([{ name: 'title', type: 'string', required: true }]))

    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: {} })
    expect(document.getElementById(`${controlNamed(root, 'title').id}--problem`)?.textContent).toContain('title is required')
  })

  // Fails without: the focus given to the form where a 422 names only paths the form does not draw, so it is left nowhere.
  it('moves the focus into the form where the refused paths are none it draws', async () => {
    postKeyed.mockRejectedValueOnce(new ApiError(422, null, { message: 'The input does not fit what the flow takes.', problems: { 'input.nope': ['nope is not taken'] } }))
    const { root } = await opened(read(ORDER_NOTE))

    ;(document.activeElement as HTMLElement | null)?.blur()
    await press(root)
    expect(root.textContent).toContain('nope is not taken')
    expect(document.activeElement).toBe(controlNamed(root, 'order'))
  })
})

describe('RunNow: a flow whose trigger names no field', () => {
  // Fails without: the box drawn where the list is null, and its text sent as the run's text.
  it('draws the text box alone and sends its text', async () => {
    const { root } = await opened(read(null))

    expect(root.querySelectorAll('textarea')).toHaveLength(1)
    expect(root.querySelectorAll('input, select')).toHaveLength(0)
    const box = root.querySelector('textarea')!
    box.value = 'Hi'
    box.dispatchEvent(new Event('input'))
    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { text: 'Hi' } })
  })
})

describe("RunNow: a flow that starts at a record, an event or the end of a flow's run", () => {
  const ORDER = [
    { name: 'id', type: 'integer' as const, list: false },
    { name: 'status', type: 'string' as const, list: false },
    { name: 'total', type: 'any' as const, list: false },
  ]
  const FIRING = {
    at: '2026-12-15T14:20:00Z',
    by: 'record',
    version: null,
    source: 'orders',
    event: 'updated',
    subject: '1042',
    input: { record: 'orders', event: 'updated', key: '1042', fields: { id: 1042, status: 'paid', total: 184.5 }, changed: ['status'] },
  }
  const started = (trigger: string, source: string, more: Partial<NonNullable<RunNowRead['takes']>> = {}): RunNowRead => ({
    ...read(null),
    takes: { version: 4, trigger, source, on: [], named: [], fields: null, ...more },
  })

  // Fails without: the firing's choice and the form of what a record gives, so a person would type its JSON.
  it('fills the form of what the record gives from a firing, and sends that input with the record named', async () => {
    get.mockImplementation(async (path: string) => (path.endsWith('/starts') ? { starts: [FIRING] } : { fields: [] }))
    const { root } = await opened(started('trigger.record', 'orders', { on: ['created', 'updated'], named: ORDER }))
    await vi.waitFor(() => expect(root.querySelector('select option[value="0"]')).not.toBeNull())
    const choice = [...root.querySelectorAll('label')].find((label) => label.textContent === 'Fill it from a firing')!
    const select = document.getElementById(choice.htmlFor) as HTMLSelectElement

    select.value = '0'
    select.dispatchEvent(new Event('change'))
    await nextTick()

    expect(get).toHaveBeenCalledWith('flows/order-note/starts')
    expect([...root.querySelectorAll('code')].map((code) => code.textContent)).toEqual(['event', 'key', 'fields', 'id', 'status', 'total', 'changed'])
    expect(root.textContent).not.toContain("Sent as the run's text.")

    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: FIRING.input })
  })

  /** The form filled from the firing that the flow's starts hold first. */
  async function filledFrom(root: HTMLElement): Promise<void> {
    await vi.waitFor(() => expect(root.querySelector('select option[value="0"]')).not.toBeNull())
    const choice = [...root.querySelectorAll('label')].find((label) => label.textContent === 'Fill it from a firing')!
    const select = document.getElementById(choice.htmlFor) as HTMLSelectElement

    select.value = '0'
    select.dispatchEvent(new Event('change'))
    await nextTick()
  }

  // Fails without: each field left untouched after a fill written back as the firing held it, not through its box.
  it('sends the untouched fields of a record registered as a list of names as the firing held them, with their types', async () => {
    const names = ['paid', 'zip', 'total', 'parts', 'note'].map((name) => ({ name, type: 'any' as const, list: false }))
    const firing = { ...FIRING, input: { record: 'orders', event: 'updated', key: '1042', fields: { paid: true, zip: '01234', total: '12.50', parts: [{ a: 1 }], note: null }, changed: [] } }
    get.mockImplementation(async (path: string) => (path.endsWith('/starts') ? { starts: [firing] } : { fields: [] }))
    const { root } = await opened(started('trigger.record', 'orders', { on: ['updated'], named: names }))

    await filledFrom(root)
    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: firing.input })
  })

  // Fails without: a field held as null or empty written back as the firing held it, not left out of the run.
  it('keeps a typed field held as null or empty after a fill, and writes the one the person edits from the form', async () => {
    postKeyed.mockRejectedValueOnce(new ApiError(422, null, { message: 'The input does not fit what the flow takes.', problems: { 'input.fields.id': ['fields.id must be a whole number'] } }))
    const firing = { ...FIRING, input: { record: 'orders', event: 'updated', key: '1042', fields: { id: null, status: '', total: 184.5 }, changed: [] } }
    get.mockImplementation(async (path: string) => (path.endsWith('/starts') ? { starts: [firing] } : { fields: [] }))
    const { root } = await opened(started('trigger.record', 'orders', { on: ['updated'], named: ORDER }))

    await filledFrom(root)
    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: firing.input })

    const id = controlNamed(root, 'id') as HTMLInputElement
    id.value = '7'
    id.dispatchEvent(new Event('input'))
    await nextTick()
    await press(root)
    expect(postKeyed.mock.calls[1]![1]).toEqual({ input: { ...firing.input, fields: { id: 7, status: '', total: 184.5 } } })
  })

  // Fails without: a flow trigger's start drawn as a form, its paths nested, and an untouched field sent as the firing held it, a group whose type is not known among them.
  it('fills the form of what the end of a flow gives, and sends it with the flow named and the untouched fields as they were', async () => {
    const input = { flow: 'order-follow-up', run: 3, status: 'done', failure: null, fields: { order: { id: 1042 }, extra: { gift: true } } }
    const named = [
      { name: 'order.id', type: 'integer' as const, list: false },
      { name: 'extra', type: 'any' as const, list: false },
    ]
    get.mockImplementation(async (path: string) => (path.endsWith('/starts') ? { starts: [{ ...FIRING, by: 'flow', source: 'order-follow-up', event: 'done', subject: '3', input }] } : { fields: [] }))
    const { root } = await opened(started('trigger.flow', 'order-follow-up', { on: ['done', 'failed'], named }))

    await filledFrom(root)
    expect([...root.querySelectorAll('code')].map((code) => code.textContent)).toEqual(['run', 'status', 'failure', 'fields', 'order', 'id', 'extra'])

    const id = controlNamed(root, 'id') as HTMLInputElement
    id.value = '7'
    id.dispatchEvent(new Event('input'))
    await nextTick()
    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { ...input, fields: { order: { id: 7 }, extra: { gift: true } } } })
  })

  // Fails without: an event's fields read from the flow's newest kept start, and its input sent as the trigger gives it.
  it("asks for the fields of the event's newest kept start where nothing names them, and sends them under the event's name", async () => {
    get.mockImplementation(async (path: string) => (path.endsWith('/starts') ? { starts: [] } : { fields: [{ name: 'order', type: 'integer', list: false }] }))
    const { root } = await opened(started('trigger.event', 'order-paid'))
    const order = controlNamed(root, 'order') as HTMLInputElement

    expect(get).toHaveBeenCalledWith('flows/order-note/event-fields/order-paid')
    order.value = '7'
    order.dispatchEvent(new Event('input'))
    await nextTick()
    await press(root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { event: 'order-paid', fields: { order: 7 } } })
  })

  // Fails without: the box that says nothing names the event's fields, and a button that is off and sends nothing.
  it('says that nothing names the fields of an event never caught, and its button is off', async () => {
    const { root } = await opened(started('trigger.event', 'order-paid'))
    const run = button(root, 'Run now')

    expect(root.textContent).toContain(
      'Nothing says which fields the event order-paid holds: your application\'s code does not name them, and none has been caught yet. Name them where the event is registered, or run this once one has been caught.',
    )
    expect(root.querySelector('code')?.textContent).toBe('order-paid')
    expect(root.querySelectorAll('textarea, input, select')).toHaveLength(0)
    expect(run.getAttribute('aria-disabled')).toBe('true')

    run.click()
    await press(root)
    expect(postKeyed).not.toHaveBeenCalled()
  })

  // Fails without: a failed read of the event's kept fields said as a failure, not as an event never caught.
  it('says that the fields of the event could not be read where the read fails, and its button is off', async () => {
    get.mockImplementation(async (path: string) => {
      if (path.endsWith('/starts')) {
        return { starts: [] }
      }

      throw new ApiError(500)
    })
    const { root } = await opened(started('trigger.event', 'order-paid'))
    const run = button(root, 'Run now')

    expect(root.textContent).toContain('The fields of the event order-paid could not be read: try once more, or reload the page.')
    expect(root.textContent).not.toContain('none has been caught yet')
    expect(run.getAttribute('aria-disabled')).toBe('true')
  })
})

describe('RunNow: a flow that a mail starts', () => {
  async function typed(values: Record<string, string>): Promise<Element> {
    const { root } = await opened({ ...read(null), takes: { version: 4, trigger: 'trigger.mail', source: 'support', on: [], named: MAIL_FIELDS, fields: null } })

    for (const [name, value] of Object.entries(values)) {
      await type(controlNamed(root, name) as HTMLElement, value)
    }
    await press(root)

    return root
  }

  // Fails without: the four fields of a mail drawn by startForm(), and its mailbox written as the input's name.
  it('sends the four fields of a mail', async () => {
    await typed(MAIL)

    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { mailbox: 'support', fields: MAIL } })
  })

  // Fails without: an empty box left out of what is sent.
  it('leaves an empty subject out', async () => {
    const { subject, ...rest } = MAIL
    await typed({ ...rest, subject: '' })

    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { mailbox: 'support', fields: rest } })
  })
})

describe('RunNow: a version that is not the active one', () => {
  const seven = { ...read(null), version: 7 }
  const heading = (root: Element) => root.querySelector('h2')!.textContent!.trim()

  // Fails without: the version named in the press of a draft's run, and none in a run of the active version.
  it('names the version in its heading and in the press, and neither for the active one', async () => {
    const draft = await opened(seven, { state: 'draft' })
    expect(heading(draft.root)).toBe('Run version 7 of order-note')
    expect(draft.root.textContent).toContain('Version 7, a draft, is run once on the queue.')
    await type(draft.root.querySelector('textarea')!, 'Hello')
    await press(draft.root)
    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { text: 'Hello' }, version: 7 })

    const active = await opened(seven)
    expect(heading(active.root)).toBe('Run order-note now')
    await type(active.root.querySelector('textarea')!, 'Hello')
    await press(active.root)
    expect(postKeyed.mock.calls[1]![1]).toEqual({ input: { text: 'Hello' } })

    for (const named of [{ state: 'draft' }, null]) {
      const { root } = await opened({ ...seven, refusal: 'This flow rests.', reason: 'resting' }, named)
      expect(root.querySelector('[role="alert"]')!.textContent).toContain('This flow rests.')
      expect(root.querySelector('button[type="submit"]')).toBeNull()
    }
  })

  // Fails without: the active version named in a press from the editor, so that another one activated meanwhile is not run in its place.
  it('names the active version too where the window was opened for it', async () => {
    const { root } = await opened(seven, { state: 'active' })
    expect(heading(root)).toBe('Run order-note now')
    expect(root.textContent).toContain('Version 7, the active one, is run once on the queue.')
    await type(root.querySelector('textarea')!, 'Hello')
    await press(root)

    expect(postKeyed.mock.calls[0]![1]).toEqual({ input: { text: 'Hello' }, version: 7 })
  })
})
